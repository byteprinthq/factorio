import { Alert, Button, Card, Input, Select, toast, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useApi, useChange, useRead, type Planned, type What } from './api';
import { Ask, Line, Pending, Picks, Quiet, Row, Small } from './ui';
import { exactly, listed, useWords } from './words';

interface Data {
    plans: Planned[];
    can: What[];
    most: number;
    state: string;
}
const DAYS = ['1', '2', '3', '4', '5', '6', '7'];

/** "Restart on Friday, 26 Dec 2026, 04:00". */
export function useNext() {
    const { t, locale } = useWords();
    return (one: Planned) => t(`plan.next_${one.what}`, { time: one.at === null ? '' : exactly(new Date(one.at * 1000).toISOString(), locale) });
}

export function Plans() {
    const { t, locale, problem } = useWords();
    const api = useApi();
    const next = useNext();
    const speaks = useServerPermission('control.console');
    const query = useRead<Data>('plans', 'plans', { every: 15_000 });
    const [open, setOpen] = useState<Planned | 'new' | null>(null);
    const calm = useChange('plans', (api, id: number) => api.send<Data>('delete', `plans/${id}`), () => toast.success(t('plan.called_off')));
    const data = query.data;
    if (!data) return <Pending error={query.error} again={() => query.refetch()} />;
    // The first of January 2024 was a Monday.
    const day = (one: string, form: 'long' | 'short') => new Intl.DateTimeFormat(locale, { weekday: form, timeZone: 'UTC' }).format(new Date(Date.UTC(2024, 0, Number(one))));
    return (
        <div className='factx-stack'>
            <Card title={t('plan.title')}>
                <Quiet>{t('plan.about')}</Quiet>
                {data.plans.length === 0 ? <Quiet>{t('plan.none')}</Quiet> : (
                    <ul className='factx-rows'>
                        {data.plans.map((one) => (
                            <Row
                                key={one.id}
                                tone={one.note ? 'warn' : one.at === null ? 'off' : 'good'}
                                title={one.at === null ? t(`plan.what_${one.what}`) : next(one)}
                                about={[one.clock && t('plan.every', { days: one.days === '1234567' ? t('plan.daily') : listed([...(one.days ?? '')].map((each) => day(each, 'long')), locale), time: one.clock, zone: one.zone ?? '' }), one.message && `\u2068${one.message}\u2069`, one.note && t(`plan.note_${one.note}`)].filter(Boolean).join(' ')}
                            >
                                {one.clock && data.can.includes(one.what) && <Small onClick={() => setOpen(one)}>{t('plan.change')}</Small>}
                                {speaks && <Small disabled={calm.isPending} onClick={() => calm.mutate(one.id)}>{t(one.at === null ? 'delete' : 'plan.call_off')}</Small>}
                            </Row>
                        ))}
                    </ul>
                )}
                {data.can.length === 0 ? <Quiet>{t('plan.no_right')}</Quiet> : <Button disabled={data.plans.length >= data.most} onClick={() => setOpen('new')}>{t('plan.new')}</Button>}
                {data.plans.length >= data.most && <Quiet>{t('stops.plans_full', { most: data.most })}</Quiet>}
                {!!calm.error && <p role='alert' className='factx-wrong'>{problem(calm.error)}</p>}
            </Card>
            {open && <Edit key={open === 'new' ? 'new' : open.id} one={open === 'new' ? null : open} data={data} day={day} close={() => setOpen(null)} done={(next) => { api.client.setQueryData(api.key('plans'), next); setOpen(null); toast.success(t('plan.made')); }} />}
        </div>
    );
}

function Edit({ one, data, day, close, done }: { one: Planned | null; data: Data; day: (one: string, form: 'long' | 'short') => string; close: () => void; done: (data: Data) => void }) {
    const { t } = useWords();
    const zone = one?.zone ?? Intl.DateTimeFormat().resolvedOptions().timeZone ?? 'UTC';
    const [what, setWhat] = useState<What>(one?.what ?? data.can[0]!);
    const [when, setWhen] = useState<'once' | 'again'>(one ? 'again' : 'once');
    const [minutes, setMinutes] = useState(5);
    const [clock, setClock] = useState(one?.clock ?? '04:00');
    const [days, setDays] = useState(one?.days ?? '1234567');
    const [message, setMessage] = useState(one?.message ?? '');
    const make = useChange(null, (api, _: void) => api.send<Data>('post', 'plans', { id: one?.id, what, message: ['restart', 'message'].includes(what) ? message : '', ...(when === 'once' ? { minutes } : { clock, days, zone }) }), done);
    const off = when === 'once' && what !== 'copy' && data.state !== 'running';
    return (
        <Ask open title={t(one ? 'plan.change' : 'plan.new')} go={t('plan.make')} pending={make.isPending} error={make.error} disabled={off || (when === 'again' && (!clock || !days)) || (what === 'message' && !message.trim())} onClose={close} onGo={() => make.mutate()}>
            <Picks label={t('plan.what')} value={what} onChange={setWhat} options={data.can.map((each) => ({ value: each, label: t(`plan.what_${each}`) }))} />
            <Quiet>{t(`plan.about_${what}`)}</Quiet>
            {!one && <Picks label={t('plan.when')} value={when} onChange={setWhen} options={[{ value: 'once', label: t('plan.once') }, { value: 'again', label: t('plan.again') }]} />}
            {when === 'once' ? (
                <Line id='factx-minutes' label={t('plan.in')}>
                    <Select id='factx-minutes' value={String(minutes)} onChange={(value) => setMinutes(Number(value))} options={[0, 1, 5, 10, 15, 30, 60, 120, 240].map((each) => ({ value: String(each), label: each ? t('plan.minutes', { count: each }) : t('plan.at_once') }))} />
                </Line>
            ) : (
                <>
                    <Line id='factx-clock' label={t('plan.at')} help={t('plan.zone', { zone })}>
                        <Input id='factx-clock' type='time' dir='ltr' value={clock} onChange={(event) => setClock(event.target.value)} />
                    </Line>
                    <div className='factx-picks' role='group' aria-label={t('plan.days')}>
                        {DAYS.map((each) => <button key={each} type='button' aria-pressed={days.includes(each)} aria-label={day(each, 'long')} onClick={() => setDays(DAYS.filter((old) => (old === each ? !days.includes(old) : days.includes(old))).join(''))}>{day(each, 'short')}</button>)}
                    </div>
                </>
            )}
            {(what === 'restart' || what === 'message') && (
                <Line id='factx-message' label={t(what === 'message' ? 'plan.text' : 'plan.message')} help={t(what === 'message' ? 'plan.text_about' : 'plan.message_about')}>
                    <Input id='factx-message' dir='auto' maxLength={200} value={message} onChange={(event) => setMessage(event.target.value)} />
                </Line>
            )}
            {off && <Alert type='info'>{t('plan.off')}</Alert>}
        </Ask>
    );
}
