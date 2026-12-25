import { Alert, Button, Card, Input, Select, Switch, toast, useCurrentServerRequired, useNavigationBlocker, usePanelNavigate, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { sure } from './address';
import { useApi, useChange, useRead, type Field, type Sheet, type Value } from './api';
import { Ask, Dot, Name, Pending, Quiet, Small } from './ui';
import { exactly, listed, useWords } from './words';

interface Data {
    sheet: Sheet;
    state: string;
}
interface Saved extends Data {
    names: string[];
    later: string[];
}

const GROUPS = ['about', 'who', 'play', 'save', 'net'];
/** The name of a setting as part of the name of a word: "visibility.public" is "visibility_public" there. */
const word = (key: string) => key.replace('.', '_');
const same = (a: Value, b: Value) => (Array.isArray(a) && Array.isArray(b) ? a.join('\n') === b.join('\n') : a === b);

/** The file itself, in the editor of the panel. */
export function useEditor() {
    const { identifier } = useCurrentServerRequired().attributes;
    const navigate = usePanelNavigate();
    return (path: string) => void navigate({ to: '/server/$id/files/$action', params: { id: identifier, action: 'edit' }, hash: `/${path}` } as Parameters<typeof navigate>[0]);
}

export function Settings() {
    const { t, locale, dir } = useWords();
    const api = useApi();
    const editor = useEditor();
    const create = useServerPermission('file.create');
    const update = useServerPermission('file.update');
    const writes = create && update;
    const query = useRead<Data>('settings', 'settings');
    const [values, setValues] = useState<Record<string, Value>>({});
    const [search, setSearch] = useState('');
    const [review, setReview] = useState(false);
    const [back, setBack] = useState(false);
    const [later, setLater] = useState<string[]>([]);
    const took = (saved: Saved) => {
        api.client.setQueryData(api.key('settings'), saved);
        setValues({});
        setReview(false);
        setBack(false);
        setLater(saved.later);
        toast.success(t(saved.names.length === 0 ? 'settings.same' : saved.later.length ? 'settings.saved' : 'settings.live'));
    };
    const save = useChange(null, (api, _: void) => api.send<Saved>('put', 'settings', { sum: query.data!.sheet.sum, values: Object.fromEntries(changed.map((one) => [one.key, values[one.key]])) }), took);
    const undo = useChange(null, (api, _: void) => api.send<Saved>('post', 'settings/undo'), took);
    const data = query.data?.sheet;
    const changed = (data?.fields ?? []).filter((one) => one.key in values && (one.kind === 'secret' || !same(values[one.key]!, one.value)));
    useNavigationBlocker(changed.length > 0, { confirm: sure(t('settings.leave')) });
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    const plain = <Small onClick={() => editor(data.path)}>{t('settings.plain')}</Small>;
    if (!data.readable) return <div className='factx-stack'><Alert type='warning' title={t('settings.unreadable')}>{t('settings.unreadable_about', { path: data.path })}</Alert>{plain}</div>;

    const wrong = changed.filter((one) => {
        const value = values[one.key];
        return one.kind === 'number' && (typeof value !== 'number' || !Number.isInteger(value) || value < (one.min ?? 0) || value > (one.max ?? Infinity));
    });
    const named = (one: Field) => t(`field.${word(one.key)}`);
    const said = (one: Field, value: Value) => {
        if (one.kind === 'secret') return t(value ? 'settings.new_secret' : 'settings.no_secret');
        if (one.kind === 'switch') return t(value ? 'on' : 'off');
        if (one.kind === 'choice') return t(`commands.${String(value) || 'admins-only'}`);
        if (Array.isArray(value)) return value.length ? listed(value, locale) : t('settings.empty');
        return value === null || value === '' ? t('settings.empty') : String(value);
    };
    const wanted = search.trim().toLowerCase();
    const shown = data.fields.filter((one) => !wanted || `${one.key} ${named(one)} ${t(`help.${word(one.key)}`)}`.toLowerCase().includes(wanted));
    const field = (one: Field) => {
        const value = one.key in values ? values[one.key]! : one.value;
        const set = (next: Value) => setValues({ ...values, [one.key]: next });
        const id = `factx-f-${word(one.key)}`;
        const open = one.open && writes;
        return (
            <div key={one.key} className='factx-field'>
                <div className='factx-about'>
                    <label htmlFor={one.kind === 'switch' ? undefined : id}>
                        {changed.includes(one) && <Dot tone='warn' />}
                        {named(one)}
                    </label>
                    <Quiet>{t(`help.${word(one.key)}`)}</Quiet>
                    {!one.open && <Quiet>{t(one.why === 'startup' ? 'stops.startup' : 'settings.fixed')}</Quiet>}
                </div>
                <div className='factx-control'>
                    {one.kind === 'switch' ? (
                        <Switch checked={value === true} disabled={!open} onChange={set} label={t(value ? 'on' : 'off')} aria-label={named(one)} />
                    ) : one.kind === 'choice' ? (
                        <Select id={id} disabled={!open} value={String(value || 'admins-only')} onChange={(next) => set(String(next))} options={one.choices!.map((each) => ({ value: each, label: t(`commands.${each}`) }))} />
                    ) : one.kind === 'number' ? (
                        <Input id={id} type='number' dir='ltr' disabled={!open} min={one.min ?? undefined} max={one.max ?? undefined} step={1} aria-invalid={wrong.includes(one)} value={value === null ? '' : String(value)} onChange={(event) => set(event.target.value === '' ? null : Number(event.target.value))} />
                    ) : one.kind === 'secret' ? (
                        <>
                            {/* What is set now is never sent to the browser. */}
                            <Input id={id} type='password' autoComplete='new-password' maxLength={100} disabled={!open} placeholder={t(one.set ? 'settings.is_set' : 'settings.not_set')} value={String(values[one.key] ?? '')} onChange={(event) => (event.target.value === '' ? setValues(Object.fromEntries(Object.entries(values).filter(([key]) => key !== one.key))) : set(event.target.value))} />
                            {one.set && open && <button type='button' className='factx-link' onClick={() => set('')}>{t(values[one.key] === '' ? 'settings.no_secret' : 'settings.take_secret')}</button>}
                        </>
                    ) : one.kind === 'list' ? (
                        <Input id={id} dir='auto' disabled={!open} value={(value as string[]).join(', ')} onChange={(event) => set(event.target.value.split(/,\s?/).slice(0, one.max ?? 20))} onBlur={() => set((value as string[]).map((each) => each.trim()).filter(Boolean))} />
                    ) : (
                        <Input id={id} dir='auto' maxLength={one.max ?? 200} disabled={!open} value={String(value ?? '')} onChange={(event) => set(event.target.value)} />
                    )}
                    {wrong.includes(one) && <p className='factx-wrong'>{t('settings.between', { min: one.min ?? 0, max: one.max ?? 0 })}</p>}
                </div>
            </div>
        );
    };

    return (
        <div className='factx-stack'>
            {later.length > 0 && <Alert type='info' title={t('settings.at_restart')}>{listed(data.fields.filter((one) => later.includes(one.key)).map(named), locale)}</Alert>}
            {!data.made && <Quiet>{t('settings.none', { path: data.path })}</Quiet>}
            <div className='factx-bar'>
                <Input type='search' aria-label={t('settings.search')} placeholder={t('settings.search')} value={search} onChange={(event) => setSearch(event.target.value)} />
                {data.back !== null && writes && <Small onClick={() => { undo.reset(); setBack(true); }}>{t('settings.back')}</Small>}
                {data.made && plain}
            </div>
            {shown.length === 0 && <Quiet>{t('settings.nothing')}</Quiet>}
            {GROUPS.filter((group) => shown.some((one) => one.group === group)).map((group) => (
                <Card key={group} title={t(`group.${group}`)}>{shown.filter((one) => one.group === group).map(field)}</Card>
            ))}
            {data.others.length > 0 && <Quiet>{t('settings.others', { names: listed(data.others, locale) })}</Quiet>}
            {changed.length > 0 && (
                <div className='factx-save'>
                    <span>{t('settings.changed', { count: changed.length })}</span>
                    <Button isSecondary color='grey' className='factx-text' onClick={() => setValues({})}>{t('discard')}</Button>
                    <Button disabled={wrong.length > 0} onClick={() => { save.reset(); setReview(true); }}>{t('review')}</Button>
                </div>
            )}
            <Ask open={review} title={t('settings.ask')} go={t('save')} pending={save.isPending} error={save.error} onClose={() => setReview(false)} onGo={() => save.mutate()}>
                <ul className='factx-list factx-scroll' dir={dir}>
                    {changed.map((one) => (
                        <li key={one.key}>
                            <span>{named(one)}</span>
                            {one.kind !== 'secret' && <span className='factx-was'><Name>{said(one, one.value)}</Name></span>}
                            <Name>{said(one, values[one.key]!)}</Name>
                        </li>
                    ))}
                </ul>
                {query.data!.state !== 'offline' && changed.some((one) => !one.live) && <Quiet>{t('settings.some_later')}</Quiet>}
            </Ask>
            <Ask open={back} title={t('settings.back')} go={t('settings.back')} pending={undo.isPending} error={undo.error} onClose={() => setBack(false)} onGo={() => undo.mutate()}>
                <p>{t('settings.back_about', { time: data.back === null ? '' : exactly(new Date(data.back * 1000).toISOString(), locale) })}</p>
            </Ask>
        </div>
    );
}
