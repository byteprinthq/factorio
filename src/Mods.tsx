import { Alert, Button, Card, Input, Switch, toast, useNavigationBlocker, useServerPermission } from '@pterodactyl/sdk';
import { useRef, useState } from 'react';
import { sure } from './address';
import { stopOf, upload, useApi, useChange, useRead, type Fetched, type Hits, type Mod, type Mods as Data, type ModValues, type Release, type Wish } from './api';
import { Num } from './Num';
import { bytes } from './size';
import { Ask, Dot, Line, Name, Pending, Quiet, Row, Small } from './ui';
import { day, exactly, listed, useWords } from './words';

/** What the game brings itself. The names are the ones it uses. */
const OWN: Record<string, string> = { 'space-age': 'Space Age', quality: 'Quality', 'elevated-rails': 'Elevated Rails', recycler: 'Recycler' };
const link = (name: string) => `https://mods.factorio.com/mod/${encodeURIComponent(name)}`;

const Portal = ({ name }: { name: string }) => {
    const { t } = useWords();
    return <a className='factx-link' href={link(name)} target='_blank' rel='noreferrer noopener'>{t('mods.portal')}</a>;
};

export function Mods() {
    const { t } = useWords();
    const create = useServerPermission('file.create');
    const update = useServerPermission('file.update');
    const remove = useServerPermission('file.delete');
    const query = useRead<Data>('mods', 'mods');
    const [wish, setWish] = useState<Wish | null>(null);
    const [open, setOpen] = useState<string | null>(null);
    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    const writes = create && update;
    const change = writes && remove;
    return (
        <div className='factx-stack'>
            {!data.readable && <Alert type='warning' title={t('stops.mods_unreadable')}>{t('mods.unreadable_about')}</Alert>}
            {data.state !== 'offline' && <Alert type='info'>{t('mods.running')}</Alert>}
            <Needs data={data} may={change && data.open} want={() => setWish({ how: 'save' })} />
            <Installed data={data} writes={writes} change={change} want={setWish} look={setOpen} />
            {data.own.length > 1 && <Own data={data} writes={writes} />}
            {data.open ? <Search data={data} look={setOpen} /> : <Quiet>{t('stops.plan')}</Quiet>}
            {writes && <Account data={data} />}
            {data.settings && <Values key={data.settings.sum} data={data.settings} writes={writes} />}
            {open !== null && <One name={open} data={data} may={change && data.open} close={() => setOpen(null)} want={(next) => { setOpen(null); setWish(next); }} />}
            {wish && <Get wish={wish} data={data} close={() => setWish(null)} />}
        </div>
    );
}

/** What the save that is loaded was played with, against what is there. */
function Needs({ data, may, want }: { data: Data; may: boolean; want: () => void }) {
    const { t, locale } = useWords();
    if (!data.needs) return null;
    const there = new Map(data.list.filter((one) => one.on).map((one) => [one.name, one.version]));
    const missing = data.needs.mods.filter((one) => !there.has(one.name));
    const other = data.needs.mods.filter((one) => there.has(one.name) && there.get(one.name) !== one.version);
    const wanted = new Set([...data.needs.mods.map((one) => one.name), ...data.needs.own]);
    const more = [...data.list.filter((one) => one.on && !wanted.has(one.name)).map((one) => one.title), ...data.own.filter((one) => one.on && !wanted.has(one.name)).map((one) => OWN[one.name] ?? one.name)];
    const lost = data.needs.own.filter((name) => !data.own.some((one) => one.name === name && one.on));
    if (missing.length + other.length + more.length + lost.length === 0) return null;
    const names = (all: { name: string; version: string }[]) => listed([...all.slice(0, 12).map((one) => `\u2068${one.name} ${one.version}\u2069`), ...(all.length > 12 ? [t('mods.and_more', { count: all.length - 12 })] : [])], locale);
    return (
        <Card title={t('mods.needs', { name: data.needs.save })}>
            <Quiet>{t('mods.needs_about')}</Quiet>
            <ul className='factx-rows'>
                {missing.length > 0 && <Row tone='bad' title={t('mods.needs_missing')} about={names(missing)} />}
                {lost.length > 0 && <Row tone='bad' title={t('mods.needs_own')} about={listed(lost.map((one) => OWN[one] ?? one), locale)} />}
                {other.length > 0 && <Row tone='warn' title={t('mods.needs_other')} about={names(other)} />}
                {more.length > 0 && <Row tone='off' title={t('mods.needs_more')} about={listed(more.slice(0, 12), locale)} />}
            </ul>
            {may && <Button disabled={data.busy} onClick={want}>{t('mods.take_save')}</Button>}
        </Card>
    );
}

function Installed({ data, writes, change, want, look }: { data: Data; writes: boolean; change: boolean; want: (wish: Wish) => void; look: (name: string) => void }) {
    const { t, locale, problem } = useWords();
    const [gone, setGone] = useState<Mod | null>(null);
    const [back, setBack] = useState(false);
    const [sent, setSent] = useState(0);
    const picker = useRef<HTMLInputElement>(null);
    const updates = useRead<{ updates: Record<string, string> }>('mod-updates', 'mods/updates', { enabled: data.list.length > 0 });
    const newer = updates.data?.updates ?? {};
    const turn = useChange('mods', (api, value: { name: string; on: boolean }) => api.send<Data>('post', 'mods/turn', value));
    const drop = useChange('mods', (api, name: string) => api.send<Data>('post', 'mods/drop', { name }), () => setGone(null));
    const undo = useChange('mods', (api, _: void) => api.send<Data>('post', 'mods/back'), () => setBack(false));
    const take = useChange('mods', async (api, files: File[]) => {
        setSent(0);
        await upload(api, 'mods/upload', files, setSent);
        let last: Data | undefined;
        for (const file of files) last = await api.send<Data>('post', 'mods/take', { file: file.name });
        return last!;
    }, () => toast.success(t('mods.taken')));
    const off = data.state === 'offline';
    const waits = turn.isPending || take.isPending || data.busy;
    const count = data.list.filter((one) => newer[one.name]).length;
    const about = (one: Mod) => listed([
        ...(one.author ? [`\u2068${one.author}\u2069`] : []),
        bytes(one.size, locale),
        ...(!one.good ? [t('mods.broken')] : []),
        ...(!one.fits ? [t('mods.other_line', { line: one.line ?? '' })] : []),
        ...(one.missing.length ? [t('mods.missing', { names: listed(one.missing, locale) })] : []),
        ...(one.on && one.against.length ? [t('mods.against', { names: listed(one.against, locale) })] : []),
        ...(newer[one.name] ? [t('mods.newer', { version: newer[one.name]! })] : []),
    ], locale);
    return (
        <Card title={t('mods.installed')}>
            {data.list.length === 0 ? <Quiet>{t('mods.none')}</Quiet> : (
                <ul className='factx-rows'>
                    {data.list.map((one) => (
                        <Row
                            key={one.name}
                            tone={one.on && (!one.good || !one.fits || one.missing.length || one.against.length) ? 'bad' : one.on ? 'good' : 'off'}
                            title={<><Name>{one.title}</Name>{one.version && <span className='factx-tag'><bdi dir='ltr'>{one.version}</bdi></span>}</>}
                            about={about(one)}
                        >
                            {change && data.open && newer[one.name] && <Small disabled={waits || !off} onClick={() => want({ how: 'one', name: one.name, version: newer[one.name]! })}>{t('mods.update')}</Small>}
                            {writes && data.readable && <Small disabled={waits || !off} aria-pressed={one.on} onClick={() => turn.mutate({ name: one.name, on: !one.on })}>{t(one.on ? 'mods.turn_off' : 'mods.turn_on')}</Small>}
                            {one.good && <Small onClick={() => look(one.name)}>{t('mods.versions')}</Small>}
                            {change && <Small disabled={waits || !off} onClick={() => { drop.reset(); setGone(one); }}>{t('delete')}</Small>}
                        </Row>
                    ))}
                </ul>
            )}
            <div className='factx-row'>
                {change && data.open && count > 0 && <Button disabled={waits || !off} onClick={() => want({ how: 'updates' })}>{t('mods.update_all', { count })}</Button>}
                {change && data.open && <Button isSecondary color='grey' className='factx-text' disabled={waits || !off} isLoading={take.isPending} onClick={() => picker.current?.click()}>{t('mods.upload')}</Button>}
                {change && data.back && <Button isSecondary color='grey' className='factx-text' disabled={waits || !off} onClick={() => { undo.reset(); setBack(true); }}>{t('mods.back')}</Button>}
                <input ref={picker} hidden multiple type='file' accept='.zip' onChange={(event) => { const files = [...(event.target.files ?? [])]; event.target.value = ''; if (files.length) take.mutate(files); }} />
                {take.isPending && <Quiet>{t('saves.sent', { percent: sent })}</Quiet>}
            </div>
            {!!(turn.error ?? take.error) && <p role='alert' className='factx-wrong'>{problem(turn.error ?? take.error)}</p>}
            {updates.error && stopOf(updates.error) !== undefined && <Quiet>{problem(updates.error)}</Quiet>}
            <Ask open={gone !== null} title={t('mods.ask_drop', { name: gone?.title ?? '' })} go={t('delete')} danger pending={drop.isPending} error={drop.error} onClose={() => setGone(null)} onGo={() => drop.mutate(gone!.name)}>
                <p>{t('mods.drop_about')}</p>
                {!!gone?.users.length && <Alert type='warning'>{t('mods.used_by', { names: listed(gone.users, locale) })}</Alert>}
            </Ask>
            <Ask open={back} title={t('mods.back')} go={t('mods.back')} pending={undo.isPending} error={undo.error} onClose={() => setBack(false)} onGo={() => undo.mutate()}>
                <p>{t('mods.back_about')}</p>
            </Ask>
        </Card>
    );
}

/** Space Age and the other parts the game brings itself. */
function Own({ data, writes }: { data: Data; writes: boolean }) {
    const { t, locale, problem } = useWords();
    const turn = useChange('mods', (api, value: { name: string; on: boolean }) => api.send<Data>('post', 'mods/turn', value));
    return (
        <Card title={t('mods.own')}>
            <Quiet>{t('mods.own_about')}</Quiet>
            <ul className='factx-rows'>
                {data.own.filter((one) => one.name !== 'base').map((one) => (
                    <Row key={one.name} tone={one.on ? 'good' : 'off'} title={<Name>{OWN[one.name] ?? one.name}</Name>} about={one.needs.length ? t('mods.own_needs', { names: listed(one.needs.map((name) => OWN[name] ?? name), locale) }) : undefined}>
                        {writes && data.readable && <Small disabled={turn.isPending || data.busy || data.state !== 'offline'} aria-pressed={one.on} onClick={() => turn.mutate({ name: one.name, on: !one.on })}>{t(one.on ? 'mods.turn_off' : 'mods.turn_on')}</Small>}
                    </Row>
                ))}
            </ul>
            {!!turn.error && <p role='alert' className='factx-wrong'>{problem(turn.error)}</p>}
        </Card>
    );
}

function Search({ data, look }: { data: Data; look: (name: string) => void }) {
    const { t, locale, problem } = useWords();
    const [text, setText] = useState('');
    const [words, setWords] = useState('');
    const [page, setPage] = useState(1);
    const query = useRead<Hits>(`mod-search:${words}:${page}`, 'mods/search', { params: { words, page } });
    const hits = query.data;
    // The list of the portal is fetched once a day; the first time that takes a moment.
    useRead<Hits>(`mod-search:${words}:${page}`, 'mods/search', { params: { words, page }, every: 5000, enabled: hits?.state === 'coming' });
    const there = new Set(data.list.map((one) => one.name));
    return (
        <Card title={t('mods.search')}>
            <form className='factx-bar' onSubmit={(event) => { event.preventDefault(); setWords(text.trim()); setPage(1); }}>
                <Input type='search' dir='auto' maxLength={80} aria-label={t('mods.search')} placeholder={t('mods.search_hint')} value={text} onChange={(event) => setText(event.target.value)} />
                <Button type='submit' isLoading={query.isFetching && hits?.state !== 'coming'}>{t('mods.find')}</Button>
            </form>
            {query.error ? <p role='alert' className='factx-wrong'>{problem(query.error)}</p> : !hits ? <Pending error={null} again={() => undefined} /> : hits.state !== 'ready' ? (
                <Quiet>{t(hits.state === 'coming' ? 'mods.coming' : 'stops.portal_away')}</Quiet>
            ) : hits.list.length === 0 ? (
                <Quiet>{t('mods.nothing', { line: data.line ?? '' })}</Quiet>
            ) : (
                <>
                    {!words && <Quiet>{t('mods.liked', { line: data.line ?? '' })}</Quiet>}
                    <ul className='factx-rows'>
                        {hits.list.map((one) => (
                            <Row key={one.name} title={<><Name>{one.title}</Name><span className='factx-tag'>{t('mods.by', { name: one.owner })}</span></>} about={<><span dir='auto' className='factx-lines'>{one.summary}</span>{t('mods.downloads', { number: new Intl.NumberFormat(locale).format(one.downloads) })}</>}>
                                <Small onClick={() => look(one.name)}>{t(there.has(one.name) ? 'mods.there' : 'mods.look')}</Small>
                            </Row>
                        ))}
                    </ul>
                    {(page > 1 || hits.more) && (
                        <div className='factx-row'>
                            <Small disabled={page === 1} onClick={() => setPage(page - 1)}>{t('mods.before')}</Small>
                            <Small disabled={!hits.more} onClick={() => setPage(page + 1)}>{t('mods.after')}</Small>
                        </div>
                    )}
                </>
            )}
        </Card>
    );
}

/** One mod with its versions. */
function One({ name, data, may, close, want }: { name: string; data: Data; may: boolean; close: () => void; want: (wish: Wish) => void }) {
    const { t, locale, problem } = useWords();
    const query = useRead<{ name: string; title: string; owner: string; releases: Release[] }>(`mod:${name}`, 'mods/one', { params: { name } });
    const mod = query.data;
    const there = data.list.find((one) => one.name === name);
    const fits = (mod?.releases ?? []).filter((one) => !data.line || one.line === data.line);
    const newest = fits[0];
    const needs = (one: Release) => listed(one.needs.filter((each) => each.kind === 'need' && each.name !== 'base').map((each) => `\u2068${OWN[each.name] ?? each.name}${each.version ? ` ${each.op} ${each.version}` : ''}\u2069`), locale);
    return (
        <Ask open title={mod?.title ?? name} go={t(newest && there?.version === newest.version ? 'mods.has_newest' : 'mods.get')} disabled={!may || !newest || there?.version === newest.version || data.state !== 'offline' || data.busy} onClose={close} onGo={() => want({ how: 'one', name })}>
            {!mod ? (query.error ? <p role='alert' className='factx-wrong'>{problem(query.error)}</p> : <Pending error={null} again={() => undefined} />) : (
                <>
                    <Quiet>{t('mods.by', { name: mod.owner })} <Portal name={name} /></Quiet>
                    {fits.length === 0 ? <Alert type='warning'>{t('mods.no_version', { line: data.line ?? '' })}</Alert> : (
                        <ul className='factx-rows factx-scroll'>
                            {fits.map((one) => (
                                <Row key={one.version} title={<><bdi dir='ltr'>{one.version}</bdi><span className='factx-tag'>{day(one.at, locale)}</span></>} about={needs(one) ? t('mods.own_needs', { names: needs(one) }) : undefined}>
                                    {may && (there?.version === one.version ? <Quiet>{t('mods.this_one')}</Quiet> : <Small disabled={data.state !== 'offline' || data.busy} onClick={() => want({ how: 'one', name, version: one.version })}>{t('mods.get_this')}</Small>)}
                                </Row>
                            ))}
                        </ul>
                    )}
                    {data.state !== 'offline' && <Quiet>{t('mods.running')}</Quiet>}
                </>
            )}
        </Ask>
    );
}

/** What would come, before it comes. */
function Get({ wish, data, close }: { wish: Wish; data: Data; close: () => void }) {
    const { t, problem } = useWords();
    const plan = useRead<{ files: Fetched[] }>(`mod-plan:${JSON.stringify(wish)}`, 'mods/plan', { params: wish, post: true });
    const get = useChange('mods', (api, _: void) => api.send<Data>('post', 'mods/get', wish), close);
    const files = plan.data?.files ?? [];
    const locked = files.length > 0 && !data.account;
    return (
        <Ask open title={t(wish.how === 'save' ? 'mods.take_save' : wish.how === 'updates' ? 'mods.ask_updates' : 'mods.ask_get')} go={t(files.length ? 'mods.get' : 'mods.go')} pending={get.isPending} error={get.error} disabled={!plan.data || locked || data.state !== 'offline'} onClose={close} onGo={() => get.mutate()}>
            {plan.error ? <p role='alert' className='factx-wrong'>{problem(plan.error)}</p> : !plan.data ? <Pending error={null} again={() => undefined} /> : (
                <>
                    {files.length > 0 ? (
                        <>
                            <p>{t('mods.will_come', { count: files.length })}</p>
                            <ul className='factx-list factx-scroll'>{files.map((one) => <li key={one.name}><span><Name>{one.title}</Name></span><bdi dir='ltr' className='factx-tag'>{one.version}</bdi></li>)}</ul>
                        </>
                    ) : <p>{t('mods.only_switch')}</p>}
                    {wish.how === 'save' && <Quiet>{t('mods.save_about')}</Quiet>}
                    {locked && <Alert type='info' title={t('stops.no_key')}>{t('mods.key_where')}</Alert>}
                    {data.state !== 'offline' && <Quiet>{t('mods.running')}</Quiet>}
                </>
            )}
        </Ask>
    );
}

/** The portal gives files only to people with an account. Its key is kept encrypted and never shown again. */
function Account({ data }: { data: Data }) {
    const { t, problem } = useWords();
    const [name, setName] = useState('');
    const [token, setToken] = useState('');
    const [gone, setGone] = useState(false);
    const keep = useChange('mods', (api, _: void) => api.send<Data>('post', 'mods/key', { name: name.trim(), token: token.trim() }), () => { setName(''); setToken(''); toast.success(t('mods.key_kept')); });
    const drop = useChange('mods', (api, _: void) => api.send<Data>('delete', 'mods/key'), () => setGone(false));
    const { account } = data;
    return (
        <Card title={t('mods.account')}>
            <Quiet>{t('mods.account_about')}</Quiet>
            {account ? (
                <ul className='factx-rows'>
                    <Row tone={account.good ? 'good' : 'bad'} title={<Name>{account.name}</Name>} about={t(account.good ? 'mods.key_there' : 'stops.key_lost')}>
                        <Small onClick={() => { drop.reset(); setGone(true); }}>{t('mods.key_drop')}</Small>
                    </Row>
                </ul>
            ) : (
                <form className='factx-ask' onSubmit={(event) => { event.preventDefault(); keep.mutate(); }}>
                    <Line id='factx-user' label={t('mods.user')}><Input id='factx-user' dir='ltr' autoComplete='off' maxLength={60} value={name} onChange={(event) => setName(event.target.value)} /></Line>
                    <Line id='factx-token' label={t('mods.token')} help={t('mods.token_about')}><Input id='factx-token' type='password' dir='ltr' autoComplete='new-password' maxLength={100} value={token} onChange={(event) => setToken(event.target.value)} /></Line>
                    <div className='factx-row'><Button type='submit' disabled={!name.trim() || !token.trim()} isLoading={keep.isPending}>{t('save')}</Button></div>
                    {!!keep.error && <p role='alert' className='factx-wrong'>{problem(keep.error)}</p>}
                </form>
            )}
            <Ask open={gone} title={t('mods.key_drop')} go={t('mods.key_drop')} danger pending={drop.isPending} error={drop.error} onClose={() => setGone(false)} onGo={() => drop.mutate()}>
                <p>{t('mods.key_drop_about')}</p>
            </Ask>
        </Card>
    );
}

/** mod-settings.dat: what the mods can be told. The names are the ones the mods gave. */
function Values({ data, writes }: { data: NonNullable<Data['settings']>; writes: boolean }) {
    const { t, locale } = useWords();
    const api = useApi();
    const { data: all } = useRead<Data>('mods', 'mods');
    const [values, setValues] = useState<ModValues>({});
    const [search, setSearch] = useState('');
    const [review, setReview] = useState(false);
    const [back, setBack] = useState(false);
    const took = (next: Data) => { api.client.setQueryData(api.key('mods'), next); setReview(false); setBack(false); toast.success(t('mods.values_saved')); };
    const save = useChange(null, (api, _: void) => api.send<Data>('put', 'mods/settings', { sum: data.sum, values }), took);
    const undo = useChange(null, (api, _: void) => api.send<Data>('post', 'mods/settings/undo'), took);
    const count = Object.values(values).reduce((sum, one) => sum + Object.keys(one).length, 0);
    useNavigationBlocker(count > 0, { confirm: sure(t('settings.leave')) });
    if (!data.readable) return <Card title={t('mods.values')}><Quiet>{t('mods.values_unreadable')}</Quiet></Card>;
    const total = Object.values(data.values).reduce((sum, one) => sum + Object.keys(one).length, 0);
    if (total === 0) return null;
    const off = all?.state === 'offline';
    const set = (group: string, key: string, value: string | number | boolean) => {
        const next = { ...values[group] };
        if (data.values[group]![key] === value) delete next[key];
        else next[key] = value;
        const { [group]: _, ...rest } = values;
        setValues(Object.keys(next).length ? { ...rest, [group]: next } : rest);
    };
    const wanted = search.trim().toLowerCase();
    return (
        <Card title={t('mods.values')}>
            <Quiet>{t('mods.values_about')}</Quiet>
            {!off && <Quiet>{t('mods.values_off')}</Quiet>}
            <div className='factx-bar'>
                {total > 10 && <Input type='search' dir='ltr' aria-label={t('settings.search')} placeholder={t('settings.search')} value={search} onChange={(event) => setSearch(event.target.value)} />}
                {data.back !== null && writes && <Small disabled={!off} onClick={() => { undo.reset(); setBack(true); }}>{t('settings.back')}</Small>}
            </div>
            {Object.entries(data.values).map(([group, inside]) => {
                const shown = Object.entries(inside).filter(([key]) => !wanted || key.toLowerCase().includes(wanted));
                return shown.length === 0 ? null : (
                    <details key={group} className='factx-more' open={total <= 40 || !!wanted}>
                        <summary>{t(`mods.group_${group.replaceAll('-', '_')}`)}</summary>
                        <Quiet>{t(`mods.about_${group.replaceAll('-', '_')}`)}</Quiet>
                        {shown.slice(0, 300).map(([key, was]) => {
                            const value = values[group]?.[key] ?? was;
                            const id = `factx-v-${group}-${key.replace(/\W/g, '_')}`;
                            return (
                                <div key={key} className='factx-field'>
                                    <div className='factx-about'><label htmlFor={typeof was === 'boolean' ? undefined : id}>{value !== was && <Dot tone='warn' />}<bdi dir='ltr'>{key}</bdi></label></div>
                                    <div className='factx-control'>
                                        {typeof was === 'boolean' ? <Switch checked={value === true} disabled={!writes || !off} onChange={(on) => set(group, key, on)} label={t(value ? 'on' : 'off')} aria-label={key} />
                                            : typeof was === 'number' ? <Num id={id} disabled={!writes || !off} value={value as number} onChange={(next) => set(group, key, next)} />
                                            : <Input id={id} dir='ltr' maxLength={10000} disabled={!writes || !off} value={String(value)} onChange={(event) => set(group, key, event.target.value)} />}
                                    </div>
                                </div>
                            );
                        })}
                    </details>
                );
            })}
            {count > 0 && (
                <div className='factx-save'>
                    <span>{t('settings.changed', { count })}</span>
                    <Button isSecondary color='grey' className='factx-text' onClick={() => setValues({})}>{t('discard')}</Button>
                    <Button onClick={() => { save.reset(); setReview(true); }}>{t('review')}</Button>
                </div>
            )}
            <Ask open={review} title={t('settings.ask')} go={t('save')} pending={save.isPending} error={save.error} onClose={() => setReview(false)} onGo={() => save.mutate()}>
                <ul className='factx-list factx-scroll'>
                    {Object.entries(values).flatMap(([group, inside]) => Object.entries(inside).map(([key, value]) => (
                        <li key={`${group}${key}`}><span><bdi dir='ltr'>{key}</bdi></span><span className='factx-was'><Name>{String(data.values[group]![key])}</Name></span><Name>{String(value)}</Name></li>
                    )))}
                </ul>
            </Ask>
            <Ask open={back} title={t('settings.back')} go={t('settings.back')} pending={undo.isPending} error={undo.error} onClose={() => setBack(false)} onGo={() => undo.mutate()}>
                <p>{t('settings.back_about', { time: data.back === null ? '' : exactly(new Date(data.back * 1000).toISOString(), locale) })}</p>
            </Ask>
        </Card>
    );
}
