import { Alert, Button, Card, toast, useServerPermission } from '@pterodactyl/sdk';
import { useApi, useChange, useRead, type Living, type Online, type Overview as Data } from './api';
import type { Go } from './Page';
import { useNext } from './Planned';
import { bytes, lasting } from './size';
import { Dot, Name, Pending, Quiet } from './ui';
import { ago, listed, useWords } from './words';

export const useNow = () => useRead<Data>('overview', 'overview', { every: 15_000 });
export const useOnline = (enabled: boolean) => useRead<Online>('online', 'online', { every: enabled ? 30_000 : false, enabled });

export function Overview({ go }: { go: Go }) {
    const { t, locale, problem } = useWords();
    const api = useApi();
    const next = useNext();
    const start = useServerPermission('control.start');
    const stop = useServerPermission('control.stop');
    const again = useServerPermission('control.restart');
    const restart = useServerPermission('ext.factorio.restart');
    const mayVersion = useServerPermission('ext.factorio.version');
    const query = useNow();
    const data = query.data;
    const running = data?.state === 'running';
    const asks = !!data?.asks && running;
    const online = useOnline(asks);
    // Each question is a line in the console, so this one is asked rarely.
    const living = useRead<Living>('world', 'world', { every: asks ? 300_000 : false, enabled: asks });
    const newest = useRead<{ stable: string | null; experimental: string | null }>('newest', 'newest').data;
    const power = useChange<unknown, 'start' | 'stop' | 'restart'>(null, (api, signal) => api.power(signal), () => setTimeout(() => query.refetch(), 1500));
    const save = useChange<unknown>(null, (api) => api.send('post', 'save'), () => toast.success(t('overview.saved')));

    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    const { version } = data;
    const count = online.data?.online?.count;
    const plan = data.plans.find((one) => one.at !== null);
    const newer = version && newest?.stable && newest.stable.localeCompare(version, 'en', { numeric: true }) > 0 ? newest.stable : null;
    const evolution = living.data?.evolution ?? [];
    const works = data.change?.state === 'running';
    const save_ = data.save;

    return (
        <div className='factx-stack'>
            {plan && (
                <Alert type='info' title={next(plan)}>
                    {restart && <Button isSecondary color='grey' className='factx-text' onClick={() => go('plans')}>{t('overview.look')}</Button>}
                </Alert>
            )}
            <dl className='factx-facts'>
                <div>
                    <dt>{t('overview.server')}</dt>
                    <dd>
                        <Dot tone={running ? 'good' : data.state === 'offline' ? 'off' : 'warn'} />
                        {t(`state.${data.state}`)}
                    </dd>
                    <Quiet>{version ? t('overview.version_is', { version }) : t('overview.version_unknown')}</Quiet>
                </div>
                <div>
                    <dt>{t('overview.players')}</dt>
                    <dd>{!running ? '0' : count === undefined ? t(online.isFetching ? 'overview.asking' : 'overview.unknown') : data.most ? t('overview.of', { count, most: data.most }) : count}</dd>
                    <Quiet>{!data.asks ? t('overview.no_console') : online.data?.online?.players.length ? <Name>{listed(online.data.online.players.slice(0, 8), locale)}</Name> : t(running ? 'overview.nobody' : 'overview.off')}</Quiet>
                </div>
                <div>
                    <dt>{t('overview.map')}</dt>
                    <dd><Name>{save_?.name ?? t('overview.unknown')}</Name></dd>
                    {save_?.size !== undefined && <Quiet>{listed([bytes(save_.size, locale), t('overview.written', { when: ago(save_.changed!, locale) }), ...(save_.mods ? [t('saves.mods', { count: save_.mods })] : [])], locale)}</Quiet>}
                </div>
                <div>
                    <dt>{t('overview.played')}</dt>
                    <dd>{living.data?.time ? lasting(living.data.time, locale) : t('overview.unknown')}</dd>
                    <Quiet>{running ? t('overview.played_about') : t('overview.off')}</Quiet>
                </div>
            </dl>

            <Card title={t('overview.now')}>
                {!data.reads ? (
                    <Quiet>{t('overview.no_files')}</Quiet>
                ) : works ? (
                    <Quiet>{t('overview.works')}</Quiet>
                ) : data.problems.length === 0 && !newer ? (
                    <p><Dot tone='good' />{t('overview.fine')}</p>
                ) : (
                    <ul className='factx-rows'>
                        {data.problems.map((one, n) => (
                            <li key={`${one.id}${n}`} className='factx-row'>
                                <Dot tone={one.bad ? 'bad' : 'warn'} />
                                <div className='factx-grow'>{t(`problem.${one.id}`, one.about)}</div>
                                {one.part && <Button isSecondary color='grey' className='factx-text' onClick={() => go(one.part!)}>{t('overview.look')}</Button>}
                            </li>
                        ))}
                        {newer && (
                            <li className='factx-row'>
                                <Dot tone='off' />
                                <div className='factx-grow'>{t('overview.newer', { version: newer })}</div>
                                {mayVersion && <Button isSecondary color='grey' className='factx-text' onClick={() => go('version')}>{t('overview.look')}</Button>}
                            </li>
                        )}
                    </ul>
                )}
            </Card>

            {evolution.length > 0 && (
                <Card title={t('overview.evolution')}>
                    <Quiet>{t('overview.evolution_about')}</Quiet>
                    <ul className='factx-rows'>
                        {evolution.map((one) => (
                            <li key={one.place} className='factx-row'>
                                <div className='factx-grow'>
                                    <div className='factx-title'>{one.place ? <Name>{one.place}</Name> : t('overview.enemies')}<span className='factx-tag'>{new Intl.NumberFormat(locale, { style: 'percent', maximumFractionDigits: 1 }).format(one.factor)}</span></div>
                                    <progress className='factx-meter' max={1} value={one.factor} aria-label={one.place || t('overview.enemies')} />
                                    {one.factor > 0 && <Quiet>{t('overview.from', { time: one.time, pollution: one.pollution, kills: one.kills })}</Quiet>}
                                </div>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}

            <Card title={t('overview.quick')}>
                <div className='factx-row'>
                    {data.state === 'offline' && start && <Button isLoading={power.isPending} disabled={works} onClick={() => power.mutate('start')}>{t('overview.start')}</Button>}
                    {running && again && <Button isSecondary color='grey' className='factx-text' isLoading={power.isPending} onClick={() => power.mutate('restart')}>{t('overview.restart')}</Button>}
                    {data.state !== 'offline' && stop && <Button isSecondary color='grey' className='factx-text' isLoading={power.isPending} onClick={() => power.mutate('stop')}>{t('overview.stop')}</Button>}
                    {asks && restart && <Button isSecondary color='grey' className='factx-text' isLoading={save.isPending} onClick={() => save.mutate()}>{t('overview.save')}</Button>}
                    {asks && <Button isSecondary color='grey' className='factx-text' isLoading={online.isFetching || living.isFetching} onClick={() => { void api.client.invalidateQueries({ queryKey: api.key('online') }); void api.client.invalidateQueries({ queryKey: api.key('world') }); }}>{t('overview.ask')}</Button>}
                    {restart && <Button isSecondary color='grey' className='factx-text' onClick={() => go('plans')}>{t('overview.plan')}</Button>}
                </div>
                {!!(power.error ?? save.error) && <p role='alert' className='factx-wrong'>{problem(power.error ?? save.error)}</p>}
                {asks && <Quiet>{t('overview.console')}</Quiet>}
            </Card>
        </div>
    );
}
