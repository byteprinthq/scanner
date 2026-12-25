import { createContext, useContext, useEffect, useId, useRef, useState } from 'react';
import { Button, Checkbox, Dialog, http, Input, Select, Switch, TextArea, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { admin, LEVELS, owner, type Level, type List, type OwnRule, type Rules as Data } from '../api';
import { ago, number, useWords, wrongFields } from '../words';
import { Ask, Wait } from './parts';

const key = ['scanner', 'owner', 'rules'];

/** Every change answers with all rules, so the page never shows an old state. */
function useChange(done: () => void) {
    const { t } = useWords();
    const client = useQueryClient();
    return useMutation({
        mutationFn: async ({ method, path, body }: { method: 'put' | 'post' | 'delete'; path: string; body?: object }) => (await http.request<Data>({ method, url: `${admin}${path}`, data: body })).data,
        onSuccess: (data) => (client.setQueryData(key, data), toast.success(t('owner.saved')), done()),
    });
}

type Open = { rule: OwnRule | null } | { list: true } | { gone: OwnRule | List; path: string; ask: 'delete_rule' | 'delete_list' };

export default function Rules() {
    const { t, locale, problem } = useWords();
    const { data, error, refetch } = useQuery({ queryKey: key, queryFn: owner.rules });
    const [open, setOpen] = useState<Open | null>(null);
    // A switch has no dialog to say it in.
    const turn = useChange(() => undefined);
    const change = { ...turn, mutate: (what: Parameters<typeof turn.mutate>[0], after?: () => void) => turn.mutate(what, { onSuccess: after, onError: (failure) => toast.error(problem(failure)) }) };
    const gone = useChange(() => setOpen(null));
    if (!data) return <Wait error={error} again={refetch} />;
    const close = () => setOpen(null);
    const setGone = (what: Open) => (gone.reset(), setOpen(what));
    return (
        <div className='scanx-stack'>
            <section className='scanx-section'>
                <h2>{t('owner.rules')}</h2>
                <p className='scanx-about'>{t('owner.rules_about')}</p>
                <ul className='scanx-list'>
                    {data.rules.map((rule) => (
                        <li key={rule.id} className='scanx-row'>
                            <div>
                                <p className='scanx-name'>{t(`rules.${rule.id}.name`)}</p>
                                <p className='scanx-help'>{t(`rules.${rule.id}.what`)}</p>
                            </div>
                            <Switch checked={rule.on} disabled={change.isPending} aria-label={t(`rules.${rule.id}.name`)} onChange={(on) => change.mutate({ method: 'put', path: `/rules/${rule.id}`, body: { on } })} />
                        </li>
                    ))}
                </ul>
            </section>

            <section className='scanx-section'>
                <h2>{t('owner.own')}</h2>
                <p className='scanx-about'>{t('owner.own_about')}</p>
                {data.own.length === 0 ? (
                    <p className='scanx-about'>{t('owner.own_none')}</p>
                ) : (
                    <ul className='scanx-list'>
                        {data.own.map((rule) => (
                            <li key={rule.id} className='scanx-row'>
                                <div>
                                    <p className='scanx-name'><bdi>{rule.name}</bdi></p>
                                    <span className='scanx-level' data-level={rule.level}><i className='scanx-dot' aria-hidden />{t(`levels.${rule.level}`)}</span>
                                </div>
                                <div className='scanx-buttons'>
                                    <button type='button' className='scanx-link' onClick={() => setOpen({ rule })}>{t('owner.edit')}</button>
                                    <button type='button' className='scanx-link' onClick={() => setGone({ gone: rule, path: `/own/${rule.id}`, ask: 'delete_rule' })}>{t('owner.delete')}</button>
                                    <Switch checked={rule.on} disabled={change.isPending} aria-label={rule.name} onChange={(on) => change.mutate({ method: 'put', path: `/own/${rule.id}`, body: { ...rule, on } })} />
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
                <div className='scanx-buttons'><Button onClick={() => setOpen({ rule: null })}>{t('owner.add_rule')}</Button></div>
            </section>

            <section className='scanx-section'>
                <h2>{t('owner.lists')}</h2>
                <p className='scanx-about'>{t('owner.lists_about')}</p>
                <ul className='scanx-list'>
                    {data.ours.map((list) => (
                        <li key={list.id} className='scanx-row'>
                            <div>
                                <p className='scanx-name'><bdi>{list.name}</bdi></p>
                                <p className='scanx-help'>{t('owner.sums', { count: number(list.sums, locale) })}. {t('owner.comes')}. <bdi>{list.licence}</bdi></p>
                            </div>
                            <a className='scanx-link' href={list.source} target='_blank' rel='noreferrer noopener'>{t('owner.source')}</a>
                        </li>
                    ))}
                    {data.lists.map((list) => (
                        <li key={list.id} className='scanx-row'>
                            <div>
                                <p className='scanx-name'><bdi>{list.name}</bdi></p>
                                {list.about && <p className='scanx-help'><bdi>{list.about}</bdi></p>}
                                <p className='scanx-help scanx-facts'>
                                    <span>{t('owner.sums', { count: number(list.sums, locale) })}</span>
                                    {list.host !== null && <><bdi>{list.host}</bdi><span>{list.read ? t('owner.read', { when: ago(list.read, locale) }) : t('owner.waiting')}</span></>}
                                </p>
                                {list.problem && <p className='scanx-help'>{t('owner.list_failed', { why: t(`owner.why.${list.problem.split(' ')[0]}`, { code: list.problem.split(' ')[1] ?? '' }) })}{list.read && ` ${t('owner.list_old')}`}</p>}
                            </div>
                            <div className='scanx-buttons'>
                                {list.host !== null && <button type='button' className='scanx-link' disabled={change.isPending} onClick={() => change.mutate({ method: 'post', path: `/lists/${list.id}/renew` }, () => void setTimeout(() => void refetch(), 4000))}>{t('owner.renew')}</button>}
                                <button type='button' className='scanx-link' onClick={() => setGone({ gone: list, path: `/lists/${list.id}`, ask: 'delete_list' })}>{t('owner.delete')}</button>
                                <Switch checked={list.on} disabled={change.isPending} aria-label={list.name} onChange={(on) => change.mutate({ method: 'put', path: `/lists/${list.id}`, body: { on } })} />
                            </div>
                        </li>
                    ))}
                </ul>
                <div className='scanx-buttons'><Button onClick={() => setOpen({ list: true })}>{t('owner.add_list')}</Button></div>
            </section>

            {open && 'rule' in open && <RuleForm rule={open.rule} onClose={close} />}
            {open && 'list' in open && <ListForm onClose={close} />}
            {open && 'gone' in open && <Ask danger title={t(`owner.${open.ask}`, { name: open.gone.name })} text={t('delete_text')} go={t('owner.delete')} pending={gone.isPending} failure={gone.error} onClose={close} onGo={() => gone.mutate({ method: 'delete', path: open.path })} />}
        </div>
    );
}

/** The field that is wrong, and what the server says about it. */
const Wrong = createContext<Record<string, string>>({});

type Bound = { id: string; 'aria-describedby'?: string; 'aria-invalid'?: true };

function Field({ name, label, help, children }: { name?: string; label: string; help?: string; children: (bound: Bound) => React.ReactNode }) {
    const id = useId();
    const wrong = useContext(Wrong)[name ?? ''];
    return (
        <div className='scanx-field'>
            <label htmlFor={id}>{label}</label>
            {children({ id, 'aria-describedby': [wrong && `${id}-wrong`, help && `${id}-help`].filter(Boolean).join(' ') || undefined, 'aria-invalid': wrong ? true : undefined })}
            {wrong && <p id={`${id}-wrong`} className='scanx-refused' role='alert'>{wrong}</p>}
            {help && <p id={`${id}-help`} className='scanx-help'>{help}</p>}
        </div>
    );
}

/** What was typed stays until it is saved. What the server refuses stands at its field, everything else at the end. */
function Form({ title, fields, ready, pending, failure, save, onClose, children }: { title: string; fields: string[]; ready: boolean; pending: boolean; failure: unknown; save: () => void; onClose: () => void; children: React.ReactNode }) {
    const { t, dir, problem } = useWords();
    const id = useId();
    const form = useRef<HTMLFormElement>(null);
    const [typed, setTyped] = useState(false);
    const wrong = wrongFields(failure);
    useEffect(() => {
        if (failure) (form.current?.querySelector<HTMLElement>('[aria-invalid]') ?? form.current?.querySelector('.scanx-refused'))?.scrollIntoView({ block: 'center' });
        if (failure) form.current?.querySelector<HTMLElement>('[aria-invalid]')?.focus();
    }, [failure]);
    return (
        <Dialog open onClose={onClose} title={<span className='scanx-heading'>{title}</span>} preventExternalClose={typed}>
            <Wrong value={wrong}>
                <form ref={form} id={id} noValidate autoComplete='off' className='scanx-dialog scanx-form' dir={dir} onInput={() => setTyped(true)} onSubmit={(event) => (event.preventDefault(), event.stopPropagation(), ready && !pending && save())}>
                    {children}
                    {!!failure && !fields.some((one) => wrong[one]) && <p className='scanx-refused' role='alert'>{problem(failure)}</p>}
                </form>
            </Wrong>
            <Dialog.Footer>
                <div className='scanx-foot' dir={dir}>
                    <Button.Text onClick={onClose}>{t('cancel')}</Button.Text>
                    <Button type='submit' form={id} disabled={!ready || pending}>{t('save')}</Button>
                </div>
            </Dialog.Footer>
        </Dialog>
    );
}

const lines = (text: string) => text.split('\n').map((one) => one.trim()).filter(Boolean);

function RuleForm({ rule, onClose }: { rule: OwnRule | null; onClose: () => void }) {
    const { t } = useWords();
    const save = useChange(onClose);
    const [name, setName] = useState(rule?.name ?? '');
    const [level, setLevel] = useState<Level>(rule?.level ?? 'hint');
    const [files, setFiles] = useState(rule?.files.join(', ') ?? '');
    const [words, setWords] = useState(rule?.words.join('\n') ?? '');
    const [every, setEvery] = useState(rule?.every ?? false);
    const [pattern, setPattern] = useState(rule?.pattern ?? '');
    const [text, setText] = useState(rule?.text ?? '');
    const body = { name: name.trim(), on: rule?.on ?? true, level, files: files.split(',').map((one) => one.trim()).filter(Boolean), words: lines(words), every, pattern: pattern || null, text: text.trim() };
    return (
        <Form fields={['name', 'level', 'words', 'pattern', 'files', 'text']} failure={save.error} title={rule ? rule.name : t('owner.add_rule')} ready={body.name !== '' && body.text !== '' && (body.words.length > 0 || pattern !== '')} pending={save.isPending} onClose={onClose} save={() => save.mutate({ method: rule ? 'put' : 'post', path: rule ? `/own/${rule.id}` : '/own', body })}>
            <Field name='name' label={t('owner.form.name')}>{(bound) => <Input {...bound} value={name} maxLength={80} autoComplete='off' onChange={(event) => setName(event.currentTarget.value)} />}</Field>
            <Field name='level' label={t('owner.form.level')}>{(bound) => <Select {...bound} value={level} options={LEVELS.map((value) => ({ value, label: t(`levels.${value}`) }))} onChange={(value) => setLevel(value as Level)} />}</Field>
            <Field name='words' label={t('owner.form.words')} help={t('owner.form.words_help')}>{(bound) => <TextArea {...bound} dir='ltr' rows={4} value={words} onChange={(event) => setWords(event.currentTarget.value)} />}</Field>
            <label className='scanx-check'><Checkbox checked={every} onChange={(on) => setEvery(on === true)} />{t('owner.form.every')}</label>
            <Field name='pattern' label={t('owner.form.pattern')} help={t('owner.form.pattern_help')}>{(bound) => <Input {...bound} dir='ltr' autoComplete='off' spellCheck={false} value={pattern} maxLength={500} onChange={(event) => setPattern(event.currentTarget.value)} />}</Field>
            <Field name='files' label={t('owner.form.files')} help={t('owner.form.files_help')}>{(bound) => <Input {...bound} dir='ltr' autoComplete='off' value={files} onChange={(event) => setFiles(event.currentTarget.value)} />}</Field>
            <Field name='text' label={t('owner.form.text')} help={t('owner.form.text_help')}>{(bound) => <TextArea {...bound} rows={3} value={text} maxLength={500} onChange={(event) => setText(event.currentTarget.value)} />}</Field>
        </Form>
    );
}

function ListForm({ onClose }: { onClose: () => void }) {
    const { t } = useWords();
    const save = useChange(onClose);
    const [name, setName] = useState('');
    const [about, setAbout] = useState('');
    const [kind, setKind] = useState<'address' | 'text'>('address');
    const [value, setValue] = useState('');
    return (
        <Form fields={['name', 'about', kind]} failure={save.error} title={t('owner.add_list')} ready={name.trim() !== '' && value.trim() !== ''} pending={save.isPending} onClose={onClose} save={() => save.mutate({ method: 'post', path: '/lists', body: { name: name.trim(), about: about.trim() || null, [kind]: value } })}>
            <Field name='name' label={t('owner.form.name')}>{(bound) => <Input {...bound} value={name} maxLength={80} autoComplete='off' onChange={(event) => setName(event.currentTarget.value)} />}</Field>
            <Field name='about' label={t('owner.form.about')}>{(bound) => <Input {...bound} value={about} maxLength={300} onChange={(event) => setAbout(event.currentTarget.value)} />}</Field>
            <Field label={t('owner.form.kind')}>{(bound) => <Select {...bound} value={kind} options={(['address', 'text'] as const).map((one) => ({ value: one, label: t(`owner.form.by_${one}`) }))} onChange={(one) => (setKind(one as 'address' | 'text'), setValue(''))} />}</Field>
            {kind === 'address' ? (
                <Field name='address' label={t('owner.form.address')} help={t('owner.form.address_help')}>{(bound) => <Input {...bound} dir='ltr' type='url' autoComplete='off' value={value} onChange={(event) => setValue(event.currentTarget.value)} />}</Field>
            ) : (
                <Field name='text' label={t('owner.form.sums')} help={t('owner.form.sums_help')}>{(bound) => <TextArea {...bound} dir='ltr' rows={8} value={value} onChange={(event) => setValue(event.currentTarget.value)} />}</Field>
            )}
        </Form>
    );
}
