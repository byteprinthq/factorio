import { Alert, Button, Card, Input, Switch, toast, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useApi, useChange, useRead, type ListId, type Players as Data } from './api';
import { useNow, useOnline } from './Overview';
import { Ask, Line, Name, Pending, Quiet, Row, Small } from './ui';
import { useWords } from './words';

type Doing = { what: 'kick' | 'ban'; name: string | null } | { what: 'admin' | 'unban' | 'unadmin' | 'unwhite'; name: string };

export function Players() {
    const { t, problem } = useWords();
    const api = useApi();
    const speaks = useServerPermission('control.console');
    const create = useServerPermission('file.create');
    const update = useServerPermission('file.update');
    const writes = create && update;
    const query = useRead<Data>('players', 'players');
    const now = useNow().data;
    const state = now?.state ?? query.data?.state;
    const running = state === 'running';
    const online = useOnline(speaks && running);
    const [doing, setDoing] = useState<Doing | null>(null);
    const [name, setName] = useState('');
    const [reason, setReason] = useState('');
    const [text, setText] = useState('');
    const [show, setShow] = useState<Record<ListId, string>>({ admin: '', ban: '', white: '' });
    const [fresh, setFresh] = useState<Record<ListId, string>>({ admin: '', ban: '', white: '' });
    const shut = () => { setDoing(null); setReason(''); setName(''); };
    const act = useChange<Data | null>(null, (api) => {
        const { what } = doing!;
        const who = doing!.name ?? name;
        if (what === 'kick') return api.send<null>('post', 'players/kick', { name: who, reason });
        const [list, there] = ({ ban: ['ban', true], unban: ['ban', false], admin: ['admin', true], unadmin: ['admin', false], unwhite: ['white', false] } as const)[what];
        return api.send<Data>('post', 'players', { list, name: who, in: there, reason: what === 'ban' ? reason : '' });
    }, (data) => {
        if (data) api.client.setQueryData(api.key('players'), data);
        void api.client.invalidateQueries({ queryKey: api.key('online') });
        toast.success(t(`players.done_${doing!.what}`));
        shut();
    });
    const add = useChange('players', (api, list: 'admin' | 'white') => api.send<Data>('post', 'players', { list, name: fresh[list].trim(), in: true }), (_, list) => { setFresh({ ...fresh, [list]: '' }); toast.success(t('players.added')); });
    const turn = useChange('players', (api, on: boolean) => api.send<Data>('post', 'players/whitelist', { on }), (_, on) => toast.success(t(on ? 'players.white_is_on' : 'players.white_is_off')));
    const say = useChange<unknown>(null, (api) => api.send('post', 'say', { text }), () => { setText(''); toast.success(t('players.said')); });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    const can = running ? speaks : state === 'offline' && writes;
    const ask = (next: Doing) => { act.reset(); setDoing(next); };
    const admins = new Set(data.admin.list.map((one) => one.name.toLowerCase()));

    const list = (id: ListId, off: 'unban' | 'unadmin' | 'unwhite') => {
        const wanted = show[id].trim().toLowerCase();
        const all = data[id].list.filter((one) => !wanted || one.name.toLowerCase().includes(wanted));
        const may = can && (id !== 'white' || writes);
        return (
            <Card key={id} title={t(`players.${id}`)}>
                <Quiet>{t(`players.${id}_about`)}</Quiet>
                {!data[id].readable && <Alert type='warning'>{t('stops.list_unreadable')}</Alert>}
                {id === 'white' && <Switch checked={data.whitelisted} disabled={turn.isPending || !data.startup} onChange={(on) => turn.mutate(on)} label={t(data.whitelisted ? 'players.white_on' : 'players.white_off')} />}
                {id === 'white' && !data.startup && <Quiet>{t('stops.startup')}</Quiet>}
                {id === 'white' && !!turn.error && <p role='alert' className='factx-wrong'>{problem(turn.error)}</p>}
                {data[id].list.length > 15 && <Input type='search' aria-label={t('players.search')} placeholder={t('players.search')} value={show[id]} onChange={(event) => setShow({ ...show, [id]: event.target.value })} />}
                {data[id].count === 0 ? <Quiet>{t(`players.no_${id}`)}</Quiet> : (
                    <ul className='factx-rows'>
                        {all.slice(0, 100).map((one) => (
                            <Row key={one.name} title={<Name>{one.name}</Name>} about={one.reason && <Name>{one.reason}</Name>}>
                                {may && <Small onClick={() => ask({ what: off, name: one.name })}>{t(`players.${off}`)}</Small>}
                            </Row>
                        ))}
                    </ul>
                )}
                {all.length > 100 && <Quiet>{t('players.rest', { count: all.length - 100 })}</Quiet>}
                {may && data[id].readable && (id === 'ban' ? (
                    <Button isSecondary color='grey' className='factx-text' onClick={() => ask({ what: 'ban', name: null })}>{t('players.ban_name')}</Button>
                ) : (
                    <form className='factx-bar factx-short' onSubmit={(event) => { event.preventDefault(); if (fresh[id].trim()) add.mutate(id); }}>
                        <Input dir='ltr' maxLength={60} aria-label={t('players.name')} placeholder={t('players.name')} value={fresh[id]} onChange={(event) => setFresh({ ...fresh, [id]: event.target.value })} />
                        <Button type='submit' disabled={!fresh[id].trim()} isLoading={add.isPending && add.variables === id}>{t('players.add')}</Button>
                    </form>
                ))}
                {!!add.error && add.variables === id && <p role='alert' className='factx-wrong'>{problem(add.error)}</p>}
            </Card>
        );
    };

    return (
        <div className='factx-stack'>
            <Card title={t('players.online')}>
                {!speaks ? <Quiet>{t('overview.no_console')}</Quiet> : !running ? <Quiet>{t('overview.off')}</Quiet> : !online.data ? <Pending error={online.error} again={() => online.refetch()} /> : !online.data.online ? <Quiet>{t('stops.no_answer')}</Quiet> : online.data.online.players.length === 0 ? <Quiet>{t('overview.nobody')}</Quiet> : (
                    <ul className='factx-rows'>
                        {online.data.online.players.map((one) => (
                            <Row key={one} tone='good' title={<><Name>{one}</Name>{admins.has(one.toLowerCase()) && <span className='factx-tag'>{t('players.is_admin')}</span>}</>}>
                                {!admins.has(one.toLowerCase()) && <Small onClick={() => ask({ what: 'admin', name: one })}>{t('players.make_admin')}</Small>}
                                <Small onClick={() => ask({ what: 'kick', name: one })}>{t('players.kick')}</Small>
                                <Small onClick={() => ask({ what: 'ban', name: one })}>{t('players.ban_one')}</Small>
                            </Row>
                        ))}
                    </ul>
                )}
            </Card>
            {speaks && (
                <Card title={t('players.say')}>
                    <form className='factx-bar' onSubmit={(event) => { event.preventDefault(); if (text.trim()) say.mutate(); }}>
                        <Input dir='auto' aria-label={t('players.say')} placeholder={t('players.say_hint')} maxLength={200} value={text} onChange={(event) => setText(event.target.value)} />
                        <Button type='submit' disabled={!running || !text.trim()} isLoading={say.isPending}>{t('players.send')}</Button>
                    </form>
                    {!!say.error && <p role='alert' className='factx-wrong'>{problem(say.error)}</p>}
                </Card>
            )}
            {list('admin', 'unadmin')}
            {list('white', 'unwhite')}
            {list('ban', 'unban')}
            <Ask open={doing !== null} title={doing ? (doing.name === null ? t('players.ban_name') : t(`players.ask_${doing.what}`, { name: doing.name })) : ''} go={doing ? t(doing.what === 'admin' ? 'players.make_admin' : doing.what === 'ban' ? 'players.ban_one' : `players.${doing.what}`) : ''} danger={doing?.what === 'kick' || doing?.what === 'ban'} pending={act.isPending} error={act.error} disabled={doing?.name === null && !name.trim()} onClose={shut} onGo={() => act.mutate()}>
                {doing && <p>{t(`players.${doing.what}_ask`)}</p>}
                {doing?.name === null && <Line id='factx-who' label={t('players.name')}><Input id='factx-who' dir='ltr' maxLength={60} value={name} onChange={(event) => setName(event.target.value)} /></Line>}
                {(doing?.what === 'kick' || doing?.what === 'ban') && <Line id='factx-reason' label={t('players.reason')} help={t('players.reason_about')}><Input id='factx-reason' dir='auto' maxLength={200} value={reason} onChange={(event) => setReason(event.target.value)} /></Line>}
            </Ask>
        </div>
    );
}
