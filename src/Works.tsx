import { Button, toast, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, useRef, useState } from 'react';
import { useApi, useChange, useRead, type Changing } from './api';
import { Dot, Quiet } from './ui';
import { useWords } from './words';

const STEPS: Record<Changing['kind'], string[]> = {
    version: ['fetch', 'sum', 'unpack', 'look', 'keep', 'swap'],
    mods: ['fetch', 'keep', 'swap'],
    map: ['write', 'start', 'wait', 'stop', 'take'],
    preview: ['write', 'start', 'wait', 'stop', 'take'],
};

/** What is being done on this server, above every tab, and how it ended when that needs somebody. */
export function Works() {
    const { t, problem } = useWords();
    const api = useApi();
    const [away, setAway] = useState<number | null>(null);
    const query = useRead<{ change: Changing | null }>('now', 'now', { every: (data) => (data?.change?.state === 'running' ? 3000 : 30_000) });
    const change = query.data?.change ?? null;
    const stop = useServerPermission('control.stop');
    const go = useChange('now', (api, _: void) => api.send<{ change: Changing }>('post', 'resume'));
    const sign = change && `${change.id}:${change.state}`;
    const before = useRef<string | null>(null);
    useEffect(() => {
        if (before.current && change && sign !== before.current && change.state !== 'running') {
            // What the tabs show is from before.
            void api.client.invalidateQueries({ queryKey: api.key('').slice(0, 2), predicate: (one) => one.queryKey[2] !== 'now' });
            if (change.state === 'done') toast.success(t(`work.done_${change.kind}`, { name: change.version }));
            if (change.state === 'undone') toast.success(t(`work.undone_${change.kind}`, { name: change.was ?? '' }));
        }
        before.current = sign;
    }, [sign, change, api, t]);

    if (!change || change.id === away || change.state === 'done' || change.state === 'undone') return null;
    if (change.state === 'failed' && Date.now() / 1000 - change.at > 3600) return null;
    const steps = STEPS[change.kind];
    const at = steps.indexOf(change.step);
    const inside = change.step === 'fetch' && change.kind === 'version' && change.size ? change.got / change.size : change.step === 'fetch' && change.files ? change.done / change.files : 0;
    const why = change.why ? t(`stops.${change.why}`, change.about) : '';
    const running = change.state === 'running';
    return (
        <div role='status' className='factx-now'>
            <Dot tone={change.state === 'failed' ? 'bad' : 'warn'} />
            <div className='factx-grow'>
                <div className='factx-title'>{t(running ? (change.step === 'back' ? 'work.going_back' : `work.doing_${change.kind}`) : change.state === 'halted' ? 'work.halted' : `work.failed_${change.kind}`, { name: change.version })}</div>
                {running ? (
                    <div className='factx-moving'>
                        <progress max={100} value={at < 0 ? undefined : Math.round((100 * (at + inside)) / steps.length)} aria-label={t(`step.${change.step}`)} />
                        <Quiet>{t(`step.${change.step}`)}</Quiet>
                    </div>
                ) : (
                    <Quiet>{why}</Quiet>
                )}
                {!!go.error && <p role='alert' className='factx-wrong'>{problem(go.error)}</p>}
            </div>
            {change.state === 'halted' && stop && <Button isLoading={go.isPending} onClick={() => go.mutate()}>{t('work.go_on')}</Button>}
            {change.state === 'failed' && <Button isSecondary color='grey' className='factx-text' onClick={() => setAway(change.id)}>{t('work.close')}</Button>}
        </div>
    );
}
