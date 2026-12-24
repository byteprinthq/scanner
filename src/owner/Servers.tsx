import { useEffect, useState } from 'react';
import { Button, Dialog, Input, PanelLink, Select, Spinner, toast } from '@pterodactyl/sdk';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { LEVELS, owner, type Act, type Find, type OwnerServer } from '../api';
import Finds, { doneWords } from '../Finds';
import { ago, exactly, number, useWords } from '../words';
import { Ask, Empty, Pages, Wait } from './parts';

const all = { scan: true, away: true, back: true, fine: true, sure: true };

export default function Servers() {
    const { t, locale, problem } = useWords();
    const [typed, setTyped] = useState('');
    const [search, setSearch] = useState('');
    const [only, setOnly] = useState('');
    const [page, setPage] = useState(1);
    const [shown, setShown] = useState<OwnerServer | null>(null);
    const [ask, setAsk] = useState(false);
    useEffect(() => {
        const wait = setTimeout(() => (setSearch(typed.trim()), setPage(1)), 300);
        return () => clearTimeout(wait);
    }, [typed]);
    const { data, error, refetch } = useQuery({
        queryKey: ['scanner', 'owner', 'servers', page, search, only],
        queryFn: () => owner.servers({ page, search: search || undefined, only: only || undefined }),
        placeholderData: keepPreviousData,
        refetchInterval: ({ state }) => (state.data && (state.data.sum.waiting > 0 || state.data.servers.some((one) => one.look && ['waiting', 'running'].includes(one.look.status))) ? 4000 : false),
    });
    const every = useMutation({
        mutationFn: owner.all,
        onSuccess: ({ count }) => (toast.success(t('owner.all_done', { count: number(count, locale) })), setAsk(false), void refetch()),
    });
    const one = useMutation({ mutationFn: owner.look, onSettled: () => void refetch(), onError: (failure) => toast.error(problem(failure)) });
    if (!data) return <Wait error={error} again={refetch} />;
    return (
        <div className='scanx-stack'>
            <dl className='scanx-sums'>
                {([...LEVELS, 'never'] as const).map((level) => (
                    <div key={level} data-level={level} data-none={data.sum[level] === 0 || undefined}>
                        <dt>{t(`owner.sum.${level}`)}</dt>
                        <dd>{number(data.sum[level], locale)}</dd>
                    </div>
                ))}
            </dl>
            <div className='scanx-tools'>
                <div className='scanx-search'>
                    <Input type='search' value={typed} placeholder={t('owner.search')} aria-label={t('owner.search')} onChange={(event) => setTyped(event.currentTarget.value)} />
                </div>
                <div className='scanx-only'>
                    <Select aria-label={t('owner.only.label')} value={only} options={['', 'finds', 'never'].map((value) => ({ value, label: t(`owner.only.${value || 'all'}`) }))} onChange={(value) => (setOnly(String(value)), setPage(1))} />
                </div>
                <Button onClick={() => (every.reset(), setAsk(true))}>{t('owner.all')}</Button>
            </div>
            {data.servers.length > 0 && <p className='scanx-about'>{t(data.servers.some((one) => one.sure + one.likely + one.hint > 0) || page > 1 ? 'owner.order' : 'owner.order_none')}</p>}
            {data.servers.length === 0 ? (
                <Empty>{t('owner.none')}</Empty>
            ) : (
                <ul className='scanx-list'>
                    {data.servers.map((server) => (
                        <Row key={server.id} server={server} busy={one.isPending} show={() => setShown(server)} look={() => one.mutate(server.id)} />
                    ))}
                </ul>
            )}
            <Pages page={data.page} pages={data.pages} go={setPage} />
            <p className='scanx-about'>{t('owner.settings')}</p>
            <AsideAll />
            {ask && <Ask title={t('owner.all_ask')} text={t('owner.all_text')} go={t('owner.all')} pending={every.isPending} failure={every.error} onClose={() => setAsk(false)} onGo={() => every.mutate()} />}
            {shown && <Shown server={shown} onClose={() => (setShown(null), void refetch())} />}
        </div>
    );
}

function Row({ server, busy, show, look }: { server: OwnerServer; busy: boolean; show: () => void; look: () => void }) {
    const { t, locale } = useWords();
    const going = server.look && ['waiting', 'running'].includes(server.look.status) ? server.look : null;
    const open = server.sure + server.likely + server.hint;
    return (
        <li className='scanx-server' data-level={server.sure ? 'sure' : server.likely ? 'likely' : server.hint ? 'hint' : server.look?.status === 'failed' || server.look?.unread ? 'never' : 'calm'}>
            <div className='scanx-server-who'>
                <PanelLink className='scanx-link scanx-name' title={t('owner.open_server')} destination={{ extension: 'scanner', screen: 'main', params: { id: server.id } }}>
                    <bdi>{server.name}</bdi>
                </PanelLink>
                <span className='scanx-help scanx-who'><bdi>{server.owner}</bdi><bdi>{server.node}</bdi></span>
            </div>
            <div className='scanx-server-what'>
                {open === 0 ? (
                    <span className='scanx-help'>{t(!server.checked ? 'never' : server.look?.status === 'failed' ? 'unsure' : server.look?.unread ? 'calm_part' : 'owner.clean')}</span>
                ) : (
                    LEVELS.filter((level) => server[level] > 0).map((level) => (
                        <span key={level} className='scanx-level' data-level={level}>
                            <i className='scanx-dot' aria-hidden />
                            {t(`levels.${level}`)} <b>{number(server[level], locale)}</b>
                        </span>
                    ))
                )}
                {server.fine > 0 && <span className='scanx-help'>{t('owner.quiet', { count: number(server.fine, locale) })}</span>}
                {going ? (
                    <span className='scanx-help' role='status'>{t(`steps.${going.status === 'waiting' ? 'waiting' : going.step}`)}</span>
                ) : server.look?.status === 'failed' ? (
                    <span className='scanx-help'>{t(server.look.blind ? 'blind' : 'failed', { why: server.look.problem ?? '' })}</span>
                ) : (
                    server.checked && <span className='scanx-help' title={exactly(server.checked, locale)}>{t('checked', { when: ago(server.checked, locale) })}</span>
                )}
            </div>
            <div className='scanx-buttons'>
                {open + server.fine > 0 && <Button.Text onClick={show}>{t('owner.show')}</Button.Text>}
                {!going && !server.why_not && <Button.Text disabled={busy} onClick={look}>{t('check')}</Button.Text>}
            </div>
            {server.why_not && <p className='scanx-help scanx-server-not'>{server.why_not}</p>}
        </li>
    );
}

function Shown({ server, onClose }: { server: OwnerServer; onClose: () => void }) {
    const { t, dir, problem } = useWords();
    const client = useQueryClient();
    const key = ['scanner', 'owner', 'finds', server.id];
    const { data, error } = useQuery({ queryKey: key, queryFn: () => owner.finds(server.id) });
    const act = useMutation({ mutationFn: ({ find, what }: { find: Find; what: Act }) => owner.act(server.id, find.id, what), onSuccess: (finds) => client.setQueryData(key, finds) });
    const run = (find: Find, what: Act) => act.mutateAsync({ find, what }).then(() => (toast.success(t(doneWords[what])), null), (failure: unknown) => {
        if (what === 'not-fine') toast.error(problem(failure));
        return failure;
    });
    return (
        <Dialog open onClose={onClose} title={<bdi className='scanx-heading'>{server.name}</bdi>}>
            <div className='scanx-dialog scanx-shown' dir={dir}>
                {error ? <p>{problem(error)}</p> : !data ? <Spinner centered /> : data.length === 0 ? <p>{t('owner.nothing_here')}</p> : <Finds finds={data} can={all} owner busy={act.isPending} act={run} again={() => owner.look(server.id).then(onClose)} />}
            </div>
            <Dialog.Footer>
                <div className='scanx-foot' dir={dir}>
                    <Button.Text onClick={onClose}>{t('owner.close')}</Button.Text>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}

/** What lies on the nodes does not go away with the extension. So the owner decides about it before. */
function AsideAll() {
    const { t, locale } = useWords();
    const client = useQueryClient();
    const [ask, setAsk] = useState<'back' | 'delete' | null>(null);
    const [left, setLeft] = useState('');
    const { data, refetch } = useQuery({ queryKey: ['scanner', 'owner', 'aside'], queryFn: owner.aside });
    const all = useMutation({
        // Many files take more than one request.
        mutationFn: async (what: 'back' | 'delete') => {
            let done = 0;
            for (;;) {
                const now = await owner.asideAll(what);
                done += now.done;
                if (now.files === 0 || now.done === 0 || now.failed > 0) return { ...now, done };
            }
        },
        onSuccess: ({ done, files, why }) => {
            // What could not be done is said in the question, which stays.
            if (files > 0) return setLeft(t('owner.aside_left', { count: number(files, locale), why: why ?? '' }));
            toast.success(t('owner.aside_done', { count: number(done, locale) }));
            setAsk(null);
        },
        onSettled: () => (void refetch(), void client.invalidateQueries({ queryKey: ['scanner', 'owner'] })),
    });
    if (!data) return null;
    const begin = (what: 'back' | 'delete') => (all.reset(), setLeft(''), setAsk(what));
    return (
        <section className='scanx-section scanx-aside'>
            <h2>{t('owner.aside')}</h2>
            <p className='scanx-about'>{data.files === 0 ? t('owner.aside_none') : t('owner.aside_text', { count: number(data.files, locale), servers: number(data.servers, locale) })}</p>
            {data.files > 0 && (
                <div className='scanx-buttons'>
                    <Button.Text onClick={() => begin('back')}>{t('owner.aside_back')}</Button.Text>
                    <Button.Text onClick={() => begin('delete')}>{t('owner.aside_delete')}</Button.Text>
                </div>
            )}
            {ask && <Ask danger={ask === 'delete'} title={t(`owner.aside_${ask}_ask`)} text={left || t(`owner.aside_${ask}_text`)} go={t(`owner.aside_${ask}`)} pending={all.isPending} failure={all.error} onClose={() => setAsk(null)} onGo={() => (setLeft(''), all.mutate(ask))} />}
        </section>
    );
}
