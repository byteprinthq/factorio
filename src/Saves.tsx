import { Alert, Button, Card, Input, toast, useServerPermission } from '@pterodactyl/sdk';
import { useRef, useState } from 'react';
import { upload, useChange, useRead, type Copy, type Save, type Saves as Data } from './api';
import type { Go } from './Page';
import { bytes } from './size';
import { Ask, Line, Name, Pending, Quiet, Row, Small } from './ui';
import { ago, exactly, listed, useWords } from './words';

type Doing = { what: 'choose' | 'double' | 'rename' | 'away'; save: Save } | { what: 'back' | 'forget'; copy: Copy } | { what: 'take'; file: File };

/** The names the page offers and the panel takes: letters, digits, dashes and underscores. */
const tame = (name: string) => name.normalize('NFKD').replace(/[^A-Za-z0-9_-]+/g, '-').replace(/^[-_]+|[-_]+$/g, '').slice(0, 60);

export function Saves({ go }: { go: Go }) {
    const { t, locale, problem } = useWords();
    const create = useServerPermission('file.create');
    const update = useServerPermission('file.update');
    const remove = useServerPermission('file.delete');
    const maps = useServerPermission('ext.factorio.map');
    const writes = create && update;
    const query = useRead<Data>('saves', 'saves', { every: 60_000 });
    const [doing, setDoing] = useState<Doing | null>(null);
    const [to, setTo] = useState('');
    const [sent, setSent] = useState<number | null>(null);
    const picker = useRef<HTMLInputElement>(null);
    const act = useChange('saves', async (api, _: void) => {
        const now = doing!;
        if ('copy' in now) return api.send<Data>(now.what === 'back' ? 'post' : 'delete', `copies/${now.copy.id}${now.what === 'back' ? '/back' : ''}`);
        if ('save' in now) return api.send<Data>('post', `saves/${now.what}`, { file: now.save.file, to });
        setSent(0);
        try {
            await upload(api, 'saves/upload', [now.file], setSent);
        } finally {
            setSent(null);
        }
        return api.send<Data>('post', 'saves/take', { file: now.file.name, to });
    }, () => { toast.success(t(`saves.done_${doing!.what}`)); setDoing(null); });
    const keep = useChange('saves', (api, file: string) => api.send<Data>('post', 'saves/keep', { file }), () => toast.success(t('saves.done_keep')));
    const link = useChange<{ url: string }, { file?: string; copy?: string }>(null, (api, params) => api.send('post', 'saves/link', params), ({ url }) => { window.location.assign(url); });

    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    const off = data.state === 'offline';
    const waits = act.isPending || keep.isPending;
    const begin = (next: Doing) => {
        act.reset();
        setTo('file' in next ? tame(next.file.name.replace(/\.zip$/i, '')) : 'save' in next ? (next.what === 'rename' ? next.save.name : `${tame(next.save.name).slice(0, 50)}-2`) : '');
        setDoing(next);
    };
    const line = (one: Save) => {
        const broken = one.looked && one.version === null;
        // The running game writes into this one.
        const played = one.active && !off;
        return (
            <Row
                key={one.file}
                tone={broken || (one.newer && one.active) ? 'bad' : one.newer ? 'warn' : one.active ? 'good' : 'off'}
                title={<><Name>{one.name}</Name>{one.active && <span className='factx-tag'>{t('saves.active')}</span>}{one.auto && <span className='factx-tag'>{t('saves.auto')}</span>}</>}
                about={listed([bytes(one.size, locale), ago(one.changed, locale), ...(broken ? [t('saves.broken')] : one.newer ? [t('saves.newer', { version: one.version! })] : one.version ? [t('saves.of', { version: one.version })] : []), ...(one.mods ? [t('saves.mods', { count: one.mods })] : [])], locale)}
            >
                {writes && !one.active && !broken && !one.newer && data.why === null && <Small disabled={waits} onClick={() => begin({ what: 'choose', save: one })}>{t('saves.choose')}</Small>}
                {writes && !broken && <Small disabled={waits} onClick={() => keep.mutate(one.file)}>{t('saves.keep')}</Small>}
                {writes && !broken && <Small disabled={waits} onClick={() => begin({ what: 'double', save: one })}>{t('saves.double')}</Small>}
                {writes && !one.auto && !played && (!one.active || data.why === null) && <Small disabled={waits} onClick={() => begin({ what: 'rename', save: one })}>{t('saves.rename')}</Small>}
                <Small disabled={link.isPending} onClick={() => link.mutate({ file: one.file })}>{t('saves.download')}</Small>
                {writes && remove && !played && <Small disabled={waits} onClick={() => begin({ what: 'away', save: one })}>{t('delete')}</Small>}
            </Row>
        );
    };
    const missing = data.next !== null && !data.saves.some((one) => one.active);
    const mine = data.saves.filter((one) => !one.auto);
    const auto = data.saves.filter((one) => one.auto);
    const named = doing && 'save' in doing ? doing.save.name : doing && 'copy' in doing ? doing.copy.save : doing ? doing.file.name : '';
    const names = doing && ['double', 'rename', 'take'].includes(doing.what);

    return (
        <div className='factx-stack'>
            {missing && <Alert type='info' title={t('saves.missing', { name: data.next! })}>{t('saves.missing_about')}</Alert>}
            <Card title={t('saves.title')}>
                <Quiet>{t(data.why === null ? 'saves.about' : data.why === 'startup' ? 'stops.startup' : 'saves.fixed')}</Quiet>
                {mine.length === 0 ? <Quiet>{t('saves.none')}</Quiet> : <ul className='factx-rows'>{mine.map(line)}</ul>}
                {writes && (
                    <div className='factx-row'>
                        <Button disabled={waits} onClick={() => picker.current?.click()}>{t('saves.upload')}</Button>
                        {maps && <Button isSecondary color='grey' className='factx-text' onClick={() => go('map')}>{t('saves.new')}</Button>}
                        <input ref={picker} hidden type='file' accept='.zip' onChange={(event) => { const file = event.target.files?.[0]; event.target.value = ''; if (file) begin({ what: 'take', file }); }} />
                    </div>
                )}
                {!!(keep.error ?? link.error) && <p role='alert' className='factx-wrong'>{problem(keep.error ?? link.error)}</p>}
            </Card>
            {auto.length > 0 && (
                <Card title={t('saves.autos')}>
                    <Quiet>{t('saves.autos_about')}</Quiet>
                    <ul className='factx-rows'>{auto.map(line)}</ul>
                </Card>
            )}
            <Card title={t('saves.copies')}>
                <Quiet>{t('saves.copies_about')}</Quiet>
                {data.copies.length === 0 ? <Quiet>{t('saves.no_copies')}</Quiet> : (
                    <ul className='factx-rows'>
                        {data.copies.map((one) => (
                            <Row key={one.id} tone={one.good ? 'off' : 'bad'} title={<><Name>{one.save || t('overview.unknown')}</Name><span className='factx-tag'>{exactly(new Date(one.at * 1000).toISOString(), locale)}</span></>} about={listed([t(`why.${one.why}`), ...(one.by ? [`\u2068${one.by}\u2069`] : []), bytes(one.size, locale), ...(one.good ? (one.version ? [t('saves.of', { version: one.version })] : []) : [t('saves.copy_broken')])], locale)}>
                                {writes && remove && one.good && <Small disabled={waits} onClick={() => begin({ what: 'back', copy: one })}>{t('saves.back')}</Small>}
                                {one.save && <Small disabled={link.isPending} onClick={() => link.mutate({ copy: one.id })}>{t('saves.download')}</Small>}
                                {remove && <Small disabled={waits} onClick={() => begin({ what: 'forget', copy: one })}>{t('delete')}</Small>}
                            </Row>
                        ))}
                    </ul>
                )}
            </Card>
            <Ask open={doing !== null} title={doing ? t(`saves.ask_${doing.what}`, { name: named }) : ''} go={doing ? t(['forget', 'away'].includes(doing.what) ? 'delete' : doing.what === 'take' ? 'saves.upload' : `saves.${doing.what}`) : ''} danger={doing?.what === 'forget' || doing?.what === 'away'} disabled={!!names && !to.trim()} pending={act.isPending} error={act.error} onClose={() => setDoing(null)} onGo={() => act.mutate()}>
                {doing && <p>{t(doing.what === 'choose' && 'save' in doing && doing.save.auto ? 'saves.choose_auto' : doing.what === 'back' && !off ? 'saves.back_on' : `saves.${doing.what}_about`)}</p>}
                {doing?.what === 'choose' && !off && <Quiet>{t('saves.choose_on')}</Quiet>}
                {names && <Line id='factx-to' label={t('saves.name')} help={t('saves.name_about')}><Input id='factx-to' dir='ltr' maxLength={60} value={to} onChange={(event) => setTo(event.target.value)} /></Line>}
                {sent !== null && <Quiet>{t('saves.sent', { percent: sent })}</Quiet>}
            </Ask>
        </div>
    );
}
