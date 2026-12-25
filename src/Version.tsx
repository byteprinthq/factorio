import { Alert, Button, Card, Select, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useApi, useChange, useRead, type Versions as Data } from './api';
import { Ask, Line, Pending, Quiet } from './ui';
import { exactly, listed, useWords } from './words';

const newer = (a: string, b: string) => a.localeCompare(b, 'en', { numeric: true }) > 0;
const line = (version: string) => version.split('.').slice(0, 2).join('.');

export function Version() {
    const { t, locale } = useWords();
    const api = useApi();
    const create = useServerPermission('file.create');
    const update = useServerPermission('file.update');
    const remove = useServerPermission('file.delete');
    const writes = create && update && remove;
    const query = useRead<Data>('version', 'version', { every: 60_000 });
    const [chosen, setChosen] = useState<string | null>(null);
    const [asks, setAsks] = useState<'change' | 'back' | null>(null);
    const act = useChange('version', (api, what: 'change' | 'back') => (what === 'back' ? api.send<Data>('post', 'version/back') : api.send<Data>('post', 'version', { version })), () => { setAsks(null); void api.client.invalidateQueries({ queryKey: api.key('now') }); });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    const off = data.state === 'offline';
    const all = data.all ?? [];
    const version = chosen ?? data.stable ?? all[0] ?? '';
    const same = version === data.now;
    const target = asks === 'back' ? data.change?.was ?? '' : version;
    const older = !!data.now && !!target && newer(data.now, target);
    const lost = !!data.save?.version && !!target && newer(data.save.version, target);
    const strange = target ? data.mods.filter((one) => one.line && one.line !== line(target)) : [];
    const label = (one: string) => (one === data.stable ? t(one === data.experimental ? 'version.is_both' : 'version.is_stable', { version: one }) : data.stable && newer(one, data.stable) ? t('version.is_experimental', { version: one }) : one);

    return (
        <div className='factx-stack'>
            <Card title={t('version.title')}>
                <dl className='factx-facts'>
                    <div><dt>{t('version.now')}</dt><dd><bdi dir='ltr'>{data.now ?? t('overview.unknown')}</bdi></dd></div>
                    <div><dt>{t('version.stable')}</dt><dd><bdi dir='ltr'>{data.stable ?? t('overview.unknown')}</bdi></dd></div>
                    <div><dt>{t('version.experimental')}</dt><dd><bdi dir='ltr'>{data.experimental ?? t('overview.unknown')}</bdi></dd></div>
                </dl>
                {data.all === null ? (
                    <Quiet>{t('version.away')}</Quiet>
                ) : !data.open ? (
                    <Quiet>{t('stops.plan')}</Quiet>
                ) : writes ? (
                    <>
                        <Line id='factx-version' label={t('version.which')} help={t('version.about')}>
                            <Select id='factx-version' value={version} onChange={(value) => setChosen(String(value))} options={all.map((one) => ({ value: one, label: label(one) }))} />
                        </Line>
                        <Button disabled={!off || same || data.busy} onClick={() => { act.reset(); setAsks('change'); }}>{t(same ? 'version.same' : 'version.change')}</Button>
                        {!off && !same && <Quiet>{t('version.off_first')}</Quiet>}
                    </>
                ) : null}
                {data.pinned && <Quiet>{t('version.pinned', { value: data.pinned })}</Quiet>}
            </Card>
            {data.back && data.change && writes && (
                <Card title={t('version.back')}>
                    <Quiet>{t('version.back_about', { version: data.change.was ?? t('overview.unknown'), time: exactly(new Date(data.change.at * 1000).toISOString(), locale) })}</Quiet>
                    <Button isSecondary color='grey' className='factx-text' disabled={!off || data.busy} onClick={() => { act.reset(); setAsks('back'); }}>{t('version.back')}</Button>
                </Card>
            )}
            <Ask open={asks !== null} title={t(asks === 'back' ? 'version.ask_back' : 'version.ask', { version: target })} go={t(asks === 'back' ? 'version.back' : 'version.change')} pending={act.isPending} error={act.error} onClose={() => setAsks(null)} onGo={() => act.mutate(asks!)}>
                <p>{t(asks === 'back' ? 'version.back_ask' : 'version.ask_about')}</p>
                {lost ? <Alert type='warning'>{t('version.lost', { name: data.save!.name, version: data.save!.version })}</Alert> : older && <p>{t('version.older')}</p>}
                {strange.length > 0 && <Alert type='warning'>{t('version.strange', { names: listed(strange.slice(0, 8).map((one) => one.title), locale) })}</Alert>}
            </Ask>
        </div>
    );
}
