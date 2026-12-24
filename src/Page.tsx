import { useEffect, useRef } from 'react';
import { Alert, Button, Card, PageHeading, PanelLink, ProgressBar, ServerContentBlock, Spinner, toast, useCurrentServerRequired, useServerPermission, type PanelDestination } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, type Act, type Count, type Find, type Hint, type Level, type Look, type Page as Data } from './api';
import Finds, { doneWords } from './Finds';
import { askAgain } from './plans';
import { Wordless } from './Wordless';
import { ago, exactly, hour, number, useWords } from './words';

export default function Page() {
    const { t, dir, problem, speaks } = useWords();
    const { uuid } = useCurrentServerRequired().attributes;
    const client = useQueryClient();
    const key = ['scanner', uuid, 'page'];
    const { data, error, refetch } = useQuery({ queryKey: key, queryFn: () => api.page(uuid), refetchInterval: ({ state }) => (state.data?.now ? 2000 : state.data?.soon ? 20_000 : false) });
    const put = (next: Data) => {
        client.setQueryData(key, next);
        // The number in the menu changes with the list.
        const many = (level: Level) => next.finds.filter((one) => one.state === 'open' && one.level === level).length;
        client.setQueryData<Count>(['scanner', uuid, 'count'], { sure: many('sure'), likely: many('likely'), hint: many('hint') });
        askAgain();
    };
    const act = useMutation({ mutationFn: ({ find, what }: { find: Find; what: Act }) => api.act(uuid, find.id, what), onSuccess: put });
    const run = (find: Find, what: Act) => act.mutateAsync({ find, what }).then(() => (toast.success(t(doneWords[what])), null), (failure: unknown) => {
        // A question on the screen shows it itself.
        if (what === 'not-fine') toast.error(problem(failure));
        void refetch();
        return failure;
    });
    const look = useMutation({ mutationFn: (whole: boolean) => api.look(uuid, whole), onSuccess: () => void refetch(), onError: (failure) => toast.error(problem(failure)) });

    // The look that runs has ended: say so once, and count again.
    const running = useRef<number | null>(null);
    useEffect(() => {
        if (!data) return;
        const ended = data.looks.find((one) => one.id === running.current);
        if (ended && !data.now) {
            if (ended.status === 'done') toast.success(t('finished'));
            void client.invalidateQueries({ queryKey: ['scanner', uuid, 'count'] });
            askAgain();
        }
        running.current = data.now?.id ?? null;
    }, [data]);

    const of = (state: Find['state']) => data?.finds.filter((one) => one.state === state) ?? [];
    const [open, away, fine] = [of('open'), of('away'), of('fine')];
    if (!speaks) return <Wordless />;
    return (
        <ServerContentBlock title={t('title')}>
            <div className='scanx-page' dir={dir}>
                <PageHeading title={t('title')} description={t('about')} />
                {error && !data ? (
                    <Card className='scanx-none'>
                        <p>{problem(error)}</p>
                        <Button onClick={() => void refetch()}>{t('again')}</Button>
                    </Card>
                ) : !data ? (
                    <Spinner size='large' centered />
                ) : (
                    <>
                        <State data={data} open={open} busy={look.isPending} look={look.mutate} />
                        {open.length > 0 && <section className='scanx-section scanx-open'><h2>{t('finds')}</h2><Finds finds={open} can={data.can} busy={act.isPending} act={run} again={data.can.scan ? () => api.look(uuid, false).then(() => refetch()) : undefined} /></section>}
                        {away.length > 0 && <section className='scanx-section scanx-away'><h2>{t('away_list')}</h2><p className='scanx-about'>{t('away_about')}</p><Finds finds={away} can={data.can} busy={act.isPending} act={run} /></section>}
                        <Advice uuid={uuid} calm={data.looks[0]?.status !== 'failed' && !data.looks[0]?.unread && !open.some((one) => one.level !== 'hint')} />
                        {fine.length > 0 && <section className='scanx-section scanx-fine'><h2>{t('fine_list')}</h2><Finds finds={fine} can={data.can} busy={act.isPending} act={run} /></section>}
                        <History looks={data.looks} />
                    </>
                )}
            </div>
        </ServerContentBlock>
    );
}

/** The first thing people see: is it all right, and when was it looked at. */
function State({ data, open, busy, look }: { data: Data; open: Find[]; busy: boolean; look: (whole: boolean) => void }) {
    const { t, many, locale } = useWords();
    const last = data.looks[0];
    const worst = open.some((one) => one.level === 'sure') ? 'sure' : open.some((one) => one.level === 'likely') ? 'likely' : open.length > 0 ? 'hint' : data.checked && last?.status !== 'failed' && !last?.unread ? 'calm' : 'never';
    const night = data.night && { from: hour(data.night.from, locale), until: hour(data.night.until, locale), zone: data.night.zone };
    return (
        <Card className='scanx-state'>
            <div className='scanx-state-top'>
                <div className='scanx-state-words'>
                    <p className='scanx-verdict' data-level={worst}>
                        <i className='scanx-dot' aria-hidden />
                        {open.length > 0 ? many('open', open.length) : t(!data.checked ? 'never' : last?.status === 'failed' ? 'unsure' : last?.unread ? 'calm_part' : 'calm')}
                    </p>
                    {data.checked && (
                        <p className='scanx-help scanx-facts'>
                            <span title={exactly(data.checked, locale)}>{t('checked', { when: ago(data.checked, locale) })}</span>
                            {last?.status === 'done' && !last.early && <span>{t('files', { count: number(last.files, locale) })}</span>}
                        </p>
                    )}
                </div>
                {data.can.scan && !data.why_not && !data.now && (
                    <div className='scanx-buttons'>
                        {data.checked && <button type='button' className='scanx-link' disabled={busy} onClick={() => look(true)}>{t('check_all')}</button>}
                        <Button disabled={busy} onClick={() => look(false)}>{t('check')}</Button>
                    </div>
                )}
            </div>
            {data.now && <Running look={data.now} />}
            {data.why_not && <Alert type='warning'>{data.why_not}</Alert>}
            {!data.now && last?.status === 'failed' && !data.why_not && <Alert type='warning'>{t(last.blind ? 'blind' : 'failed', { why: last.problem ?? '' })}</Alert>}
            {!data.now && last?.early && <p className='scanx-help'>{t('result.early')}</p>}
            <div className='scanx-small'>
                {data.soon && !data.now && <p>{t('soon')}</p>}
                <p>{t(data.changes && night ? 'when_all' : data.changes ? 'when_change' : night ? 'when_night' : 'when_never', night ?? undefined)}</p>
                {data.part.count > 0 && (
                    <p>
                        {t('part', { count: number(data.part.count, locale) })} {data.part.names.map((name) => <bdi key={name} className='scanx-path'>{name}</bdi>)}
                    </p>
                )}
                <p>{t('not_proof')}</p>
            </div>
        </Card>
    );
}

function Running({ look }: { look: Look }) {
    const { t, locale } = useWords();
    const counts = look.status === 'running' && look.total > 0 && (look.step === 'scanning' || look.step === 'reading');
    // Two halves: the program on the node reads, then the panel looks closely.
    const part = look.total > 0 ? Math.min(1, look.done / look.total) : 0;
    const percent = look.status === 'waiting' ? 0 : { listing: 3, scanning: 5 + part * 45, reading: 50 + part * 45, ending: 98 }[look.step];
    return (
        <div className='scanx-running' role='status'>
            <div>
                <span>{t(`steps.${look.status === 'waiting' ? 'waiting' : look.step}`)}</span>
                {counts && <span className='scanx-help'>{t('progress', { done: number(Math.min(look.done, look.total), locale), total: number(look.total, locale) })}</span>}
            </div>
            <ProgressBar value={percent} tone='accent' label={t(`steps.${look.status === 'waiting' ? 'waiting' : look.step}`)} />
        </div>
    );
}

function Advice({ uuid, calm }: { uuid: string; calm: boolean }) {
    const { t, locale, problem } = useWords();
    const { identifier } = useCurrentServerRequired().attributes;
    const may = useServerPermission('file.read-content');
    const { data, error } = useQuery({ queryKey: ['scanner', uuid, 'advice'], queryFn: () => api.advice(uuid), enabled: may, retry: false, staleTime: 30_000 });
    if (!may) return null;
    const link = (hint: Hint): PanelDestination | null => {
        if (hint.link?.extension) return { extension: hint.link.extension, screen: 'main', params: { id: identifier } };
        return hint.link?.file ? { to: '/server/$id/files/$action', params: { id: identifier, action: 'edit' }, hash: `/${hint.link.file}` } : null;
    };
    return (
        <section className='scanx-section scanx-advice'>
            <h2>{t('advice')}</h2>
            {error ? (
                <p className='scanx-about'>{problem(error)}</p>
            ) : !data ? (
                <p className='scanx-about' role='status'>{t('advice_wait')}</p>
            ) : data.items.length === 0 ? (
                <p className='scanx-about'>{t(!data.game ? 'advice_other' : calm ? 'advice_good' : 'advice_none')}</p>
            ) : (
                <ul className='scanx-list'>
                    {data.items.map((hint) => {
                        const to = link(hint);
                        return (
                            <li key={hint.id} className='scanx-hint' data-level={hint.weight === 'act' ? 'likely' : 'hint'}>
                                <i className='scanx-dot' aria-hidden />
                                <div>
                                    <p className='scanx-name'>{t(`advices.${hint.id}.name`, hint.names)}</p>
                                    <p className='scanx-about'>{t(`advices.${hint.id}.text`, { ...hint.names, who: hint.who.join(t('comma') + (/^zh/.test(locale) ? '' : ' ')) })}</p>
                                </div>
                                {to && <PanelLink className='scanx-link' destination={to} aria-label={`${t('change_file', { file: hint.link?.file ?? '' })}: ${t(`advices.${hint.id}.name`, hint.names)}`}>{t('change_file', { file: hint.link?.file ?? '' })}</PanelLink>}
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

function History({ looks }: { looks: Look[] }) {
    const { t } = useWords();
    if (looks.length === 0) return null;
    return (
        <section className='scanx-section scanx-history'>
            <h2>{t('history')}</h2>
            <ul className='scanx-list'>{looks.map((look) => <OldLook key={look.id} look={look} />)}</ul>
        </section>
    );
}

export function OldLook({ look, server }: { look: Look; server?: string | null }) {
    const { t, locale } = useWords();
    const at = look.ended ?? look.created;
    return (
        <li className='scanx-old'>
            <div>
                {server && <bdi className='scanx-name'>{server}</bdi>}
                <time className={server ? 'scanx-help' : 'scanx-name'} dateTime={at}><bdi>{exactly(at, locale)}</bdi></time>
                <span className='scanx-help'>{t(`why.${look.why}`)}</span>
                {look.by && <span className='scanx-help'>{t('fine_by', { name: look.by })}</span>}
            </div>
            {look.status === 'failed' ? (
                <p className='scanx-help'>{t(look.blind ? 'blind' : 'failed', { why: look.problem ?? '' })}</p>
            ) : (
                <p className='scanx-numbers'>
                    <span>{t('result.read', { count: number(look.total, locale) })}</span>
                    <span data-fresh={look.fresh > 0 || undefined}>{t('result.fresh', { count: number(look.fresh, locale) })}</span>
                    {look.left_out > 0 && <span>{t('result.left', { count: number(look.left_out, locale) })}</span>}
                </p>
            )}
        </li>
    );
}
