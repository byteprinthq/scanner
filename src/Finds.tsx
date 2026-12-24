import { useState } from 'react';
import { Button, Checkbox, Dialog } from '@pterodactyl/sdk';
import type { Act, Can, Find } from './api';
import { ago, exactly, useWords } from './words';

/** One list of finds. The same for the person and for the owner of the panel. */
export default function Finds({ finds, can, owner = false, busy, act, again }: { finds: Find[]; can: Can; owner?: boolean; busy: boolean; act: (find: Find, what: Act) => Promise<unknown>; again?: () => Promise<unknown> }) {
    const [ask, setAsk] = useState<{ find: Find; what: Act } | null>(null);
    return (
        <>
            <ul className='scanx-list'>
                {finds.map((find) => (
                    <One key={find.id} find={find} can={can} busy={busy} ask={(what) => (what === 'not-fine' ? void act(find, what) : setAsk({ find, what }))} />
                ))}
            </ul>
            {ask && <Ask {...ask} owner={owner} busy={busy} onClose={() => setAsk(null)} again={again && (() => again().then(() => setAsk(null)))} act={async (what) => { const failure = await act(ask.find, what); if (!failure) setAsk(null); return failure; }} />}
        </>
    );
}

export function usePlace() {
    const { t } = useWords();
    return (find: Pick<Find, 'path' | 'rule'>) => (find.path === null ? t(find.rule === 'start' ? 'startup' : 'whole_server') : find.path === '?' ? t('hidden_name') : find.path);
}

function One({ find, can, busy, ask }: { find: Find; can: Can; busy: boolean; ask: (what: Act) => void }) {
    const { t, locale } = useWords();
    const place = usePlace();
    const own = find.rule === 'own';
    const known = own ? null : find.name;
    const [more, setMore] = useState(false);
    const id = `scanx-more-${find.id}`;
    return (
        <li className='scanx-find' data-level={find.level} data-state={find.state}>
            <div className='scanx-find-top'>
                <span className='scanx-level'>
                    <i className='scanx-dot' aria-hidden />
                    {t(find.rule === 'test' ? 'levels.test' : `levels.${find.level}`)}
                </span>
                <div className='scanx-find-head'>
                    <span className='scanx-name'>{own ? find.name : t(`rules.${find.rule}.name`)}</span>
                    <bdi className={find.path && find.path !== '?' ? 'scanx-path' : 'scanx-help'}>{place(find)}</bdi>
                </div>
                <button type='button' className='scanx-link scanx-more' aria-expanded={more} aria-controls={id} onClick={() => setMore(!more)}>{t('details')}</button>
            </div>
            <div className='scanx-find-body'>
                <p>{own ? (find.text ?? t('rules.own.what')) : t(`rules.${find.rule}.what`)}</p>
                <dl><Fact name={t('todo')}>{t(`rules.${find.rule}.do`)}</Fact></dl>
                <div id={id} hidden={!more} className='scanx-find-more'>
                    <dl>
                        {known && <Fact name={t('known_as')}><bdi>{known}</bdi></Fact>}
                        {find.inside && <Fact name={t('inside')}><bdi className='scanx-path'>{find.inside}</bdi></Fact>}
                        {find.places > 1 && <Fact name=''>{t('places', { count: find.places })}</Fact>}
                        {find.proof && <Fact name={t('proof')}><code dir='ltr'>{find.proof}</code></Fact>}
                    </dl>
                    <p className='scanx-help' title={exactly(find.first, locale)}>{t('first', { when: ago(find.first, locale) })}</p>
                </div>
                {find.state === 'open' && find.level === 'sure' && can.fine && !can.sure && <p className='scanx-help'>{t('only_owner')}</p>}
            </div>
            <div className='scanx-buttons'>
                {find.state === 'open' && find.file && can.away && <Button.Text disabled={busy} onClick={() => ask('away')}>{t('away')}</Button.Text>}
                {find.state === 'open' && find.marked && can.fine && (find.level !== 'sure' || can.sure) && <button type='button' className='scanx-link' disabled={busy} onClick={() => ask('fine')}>{t('fine')}</button>}
                {find.state === 'away' && can.back && <Button.Text disabled={busy} onClick={() => ask('back')}>{t('back')}</Button.Text>}
                {find.state === 'away' && can.away && <button type='button' className='scanx-link' disabled={busy} onClick={() => ask('delete')}>{t('delete')}</button>}
                {find.state === 'fine' && can.fine && <button type='button' className='scanx-link' disabled={busy} onClick={() => ask('not-fine')}>{t('not_fine')}</button>}
                {find.state !== 'open' && find.by && <span className='scanx-help'>{t('fine_by', { name: find.by })}</span>}
            </div>
        </li>
    );
}

const Fact = ({ name, children }: { name: string; children: React.ReactNode }) => (
    <div>
        <dt>{name}</dt>
        <dd>{children}</dd>
    </div>
);

/** The file is not the one that was checked: then only a new check helps. */
const isChanged = (failure: unknown) => (failure as { response?: { data?: { errors?: { why?: string }[] } } } | null)?.response?.data?.errors?.[0]?.why === 'changed';

/** Every step is asked for once, with what it means. */
function Ask({ find, what, owner, busy, act, again, onClose }: { find: Find; what: Act; owner: boolean; busy: boolean; act: (what: Act) => Promise<unknown>; again?: () => Promise<unknown>; onClose: () => void }) {
    const { t, dir, problem } = useWords();
    const place = usePlace();
    const [failure, setFailure] = useState<unknown>(null);
    const go = (what: Act) => (setFailure(null), void act(what).then(setFailure));
    const [everywhere, setEverywhere] = useState(false);
    const kind = what as 'away' | 'back' | 'delete' | 'fine';
    return (
        <Dialog open onClose={onClose} title={<span className='scanx-heading' dir={dir}>{t(`${kind}_ask`)}</span>}>
            <div className='scanx-dialog' dir={dir}>
                <bdi className='scanx-path'>{place(find)}</bdi>
                <p>{t(`${kind}_text`)}</p>
                {kind === 'fine' && <p>{t(owner ? 'fine_undo_owner' : 'fine_undo')}</p>}
                {kind === 'fine' && owner && find.file && (
                    <label className='scanx-check'>
                        <Checkbox checked={everywhere} onChange={(on) => setEverywhere(on === true)} />
                        {t('fine_everywhere')}
                    </label>
                )}
                {failure !== null && <p className='scanx-refused' role='alert'>{problem(failure)}</p>}
            </div>
            <Dialog.Footer>
                <div className='scanx-foot' dir={dir}>
                    <Button.Text onClick={onClose}>{t('cancel')}</Button.Text>
                    {again && isChanged(failure) ? (
                        <Button onClick={() => void again().catch(setFailure)}>{t('check')}</Button>
                    ) : kind === 'delete' ? (
                        <Button.Danger disabled={busy} onClick={() => go('delete')}>{t('delete')}</Button.Danger>
                    ) : (
                        <Button disabled={busy} onClick={() => go(everywhere ? 'fine-everywhere' : what)}>{t(kind)}</Button>
                    )}
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}

/** What is said when it is done. */
export const doneWords: Record<Act, string> = { away: 'away_done', back: 'back_done', delete: 'delete_done', fine: 'fine_done', 'fine-everywhere': 'fine_done', 'not-fine': 'not_fine_done' };
