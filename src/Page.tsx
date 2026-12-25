import { PageHeading, ServerContentBlock, Spinner, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, type ComponentType } from 'react';
import { useAddress } from './address';
import { Mods } from './Mods';
import { NewMap } from './NewMap';
import { Overview } from './Overview';
import { Plans } from './Planned';
import { Players } from './Players';
import { Saves } from './Saves';
import { Settings } from './Settings';
import { Version } from './Version';
import { useWords } from './words';
import { Works } from './Works';

export type Go = (part: string) => void;

const parts: Record<string, ComponentType<{ go: Go }>> = { overview: Overview, settings: Settings, map: NewMap, saves: Saves, players: Players, mods: Mods, version: Version, plans: Plans };

export default function Page() {
    const { t, silent, dir } = useWords();
    const list = useServerPermission('file.read');
    const content = useServerPermission('file.read-content');
    const reads = list && content;
    const settings = useServerPermission('ext.factorio.settings');
    const map = useServerPermission('ext.factorio.map');
    const saves = useServerPermission('ext.factorio.saves');
    const players = useServerPermission('ext.factorio.players');
    const mods = useServerPermission('ext.factorio.mods');
    const version = useServerPermission('ext.factorio.version');
    const restart = useServerPermission('ext.factorio.restart');
    const open = ['overview', reads && settings && 'settings', reads && map && 'map', reads && saves && 'saves', reads && players && 'players', reads && mods && 'mods', reads && version && 'version', restart && 'plans'].filter((one) => typeof one === 'string');
    const [asked, go] = useAddress();
    const part = open.includes(asked) ? asked : 'overview';
    const Part = parts[part]!;
    // On a phone the tabs scroll sideways.
    useEffect(() => {
        document.getElementById(`factx-tab-${part}`)?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [part, silent]);

    // On a slow panel the words take a while. The sign says that something comes.
    if (silent) return <div className='factx-waiting'><Spinner /></div>;

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='factx-page'>
                <PageHeading title={t('title')} description={t('about')} />
                <div role='tablist' data-game-parts aria-label={t('title')} className='factx-tabs'>
                    {open.map((one, n) => (
                        <button
                            key={one}
                            type='button'
                            role='tab'
                            id={`factx-tab-${one}`}
                            aria-selected={part === one}
                            aria-controls='factx-part'
                            tabIndex={part === one ? 0 : -1}
                            className='factx-tab'
                            onClick={() => go(one)}
                            onKeyDown={(event) => {
                                const right = getComputedStyle(event.currentTarget).direction === 'rtl' ? -1 : 1;
                                const step = event.key === 'ArrowRight' ? right : event.key === 'ArrowLeft' ? -right : 0;
                                if (!step) return;
                                const next = open[(n + step + open.length) % open.length]!;
                                go(next, true);
                                document.getElementById(`factx-tab-${next}`)?.focus();
                            }}
                        >
                            {t(`tabs.${one}`)}
                        </button>
                    ))}
                </div>
                <Works />
                <div role='tabpanel' id='factx-part' aria-labelledby={`factx-tab-${part}`} key={part} className='factx-part'>
                    <Part go={go} />
                </div>
            </div>
        </ServerContentBlock>
    );
}
