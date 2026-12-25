import { Alert, Button, Card, http, Input, Select, Switch, useServerPermission } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { useApi, useChange, useRead, type Land, type Picture, type Tree, type Work } from './api';
import { Num } from './Num';
import { Ask, Line, Name, Pending, Picks, Quiet, Small } from './ui';
import { listed, useWords, type Say } from './words';

/** The steps the game itself offers, in percent. */
const STEPS = [17, 25, 33, 50, 75, 100, 133, 150, 200, 300, 400, 600];
const PRESETS = ['default', 'rich-resources', 'marathon', 'death-world', 'death-world-marathon', 'rail-world', 'ribbon-world', 'lakes', 'island'];
const CONTROLS = ['coal', 'stone', 'copper-ore', 'iron-ore', 'uranium-ore', 'crude-oil', 'enemy-base', 'trees', 'rocks', 'starting_area_moisture', 'water', 'nauvis_cliff', 'gleba_stone', 'gleba_plants', 'gleba_enemy_base', 'gleba_water', 'gleba_cliff', 'fulgora_islands', 'fulgora_cliff', 'vulcanus_volcanism', 'vulcanus_coal', 'tungsten_ore', 'calcite', 'sulfuric_acid_geyser', 'scrap', 'fluorine_vent', 'lithium_brine', 'aquilo_crude_oil'];
/** Those that people really change, in this order, with words of ours. Everything else is under "fine tuning" with the names of the game. */
const RULES = [
    ['difficulty', ['difficulty_settings.technology_price_multiplier', 'difficulty_settings.spoil_time_modifier', 'asteroids.spawning_rate']],
    ['pollution', ['pollution.enabled', 'pollution.diffusion_ratio', 'pollution.ageing', 'pollution.enemy_attack_pollution_consumption_modifier']],
    ['enemies', ['enemy_evolution.enabled', 'enemy_evolution.time_factor', 'enemy_evolution.pollution_factor', 'enemy_evolution.destroy_factor', 'enemy_expansion.enabled', 'enemy_expansion.max_expansion_distance', 'enemy_expansion.settler_group_min_size', 'enemy_expansion.settler_group_max_size', 'enemy_expansion.min_expansion_cooldown', 'enemy_expansion.max_expansion_cooldown']],
] as const;

type Leaf = number | string | boolean | number[];
const get = (tree: Tree | undefined, path: string): Leaf | Tree | undefined => path.split('.').reduce<Leaf | Tree | undefined>((from, part) => (from && typeof from === 'object' && !Array.isArray(from) ? from[part] : undefined), tree);
const put = (tree: Tree, [first, ...rest]: string[], value: Leaf): Tree => ({ ...tree, [first!]: rest.length ? put((tree[first!] as Tree | undefined) ?? {}, rest, value) : value });
const leaves = (tree: Tree, before: string[] = []): [string[], Leaf][] => Object.entries(tree).flatMap(([key, value]) => (typeof value === 'object' && !Array.isArray(value) ? leaves(value, [...before, key]) : [[[...before, key], value] as [string[], Leaf]]));
const readable = (key: string) => { const words = key.replace(/[_:]/g, ' '); return words.charAt(0).toUpperCase() + words.slice(1); };
export const controlName = (t: Say, name: string) => (CONTROLS.includes(name) ? t(`control.${name}`) : readable(name));
const presetName = (t: Say, name: string) => (PRESETS.includes(name) ? t(`preset.${name}`) : readable(name));

interface Form {
    gen: Tree;
    map: Tree;
    preset: string | null;
}

export function NewMap() {
    const { t, locale, problem } = useWords();
    const api = useApi();
    const create = useServerPermission('file.create');
    const update = useServerPermission('file.update');
    const query = useRead<Land>('map', 'map');
    const [form, setForm] = useState<Form | null>(null);
    const [way, setWay] = useState<'form' | 'exchange'>('form');
    const [exchange, setExchange] = useState('');
    const [seed, setSeed] = useState('');
    const [wide, setWide] = useState(1024);
    const [planet, setPlanet] = useState('nauvis');
    const [chosen, setChosen] = useState<number | null>(null);
    const [making, setMaking] = useState(false);
    const [name, setName] = useState('');
    const [load, setLoad] = useState(true);
    const data = query.data;
    const now: Form | null = form ?? (data ? { gen: data.mine.gen, map: data.mine.map, preset: null } : null);
    const body = () => ({ seed: seed === '' ? null : Number(seed), ...(way === 'exchange' ? { exchange } : { gen: now!.gen, map: now!.map, preset: now!.preset }) });
    const took = (next: Work) => { api.client.setQueryData<Land>(api.key('map'), (old) => (old ? { ...old, ...next } : old)); setChosen(null); };
    const preview = useChange<Work>(null, (api) => api.send('post', 'map/preview', { ...body(), wide, planet }), took);
    const make = useChange<Work>(null, (api) => api.send('post', 'map', { ...body(), name: name.trim(), load: load && data!.load.open }), (next) => { took(next); setMaking(false); });
    if (!data || !now) return <Pending error={query.error} again={() => query.refetch()} />;

    const off = data.state === 'offline';
    const writes = create && update && data.run;
    const picture = data.pictures.find((one) => one.id === chosen) ?? data.pictures[0];
    const goodSeed = seed === '' || (/^\d{1,10}$/.test(seed) && Number(seed) <= 4_294_967_295);
    const ready = goodSeed && (way === 'form' || />>>[\s\S]{20,}<<</.test(exchange));
    const set = (part: 'gen' | 'map') => (path: string[], value: Leaf) => setForm({ ...now, [part]: put(now[part], path, value) });
    const waits = !off || data.busy || !ready;

    return (
        <div className='factx-stack'>
            {!off && <Alert type='info'>{t('map.off_first')}</Alert>}
            {!writes && <Quiet>{t('map.no_right')}</Quiet>}
            {!data.readable && <Alert type='warning'>{t('map.unreadable')}</Alert>}
            <div className='factx-two factx-wide'>
                <div className='factx-stack'>
                    <Card title={t('map.kind')}>
                        <Quiet>{t('map.about')}</Quiet>
                        {data.exchange && <Picks label={t('map.from')} value={way} onChange={setWay} options={[{ value: 'form', label: t('map.from_form') }, { value: 'exchange', label: t('map.from_exchange') }]} />}
                        {way === 'exchange' ? (
                            <Line id='factx-exchange' label={t('map.exchange')} help={t('map.exchange_about')}>
                                <textarea id='factx-exchange' dir='ltr' rows={5} spellCheck={false} maxLength={60000} className='factx-area' placeholder='>>>...<<<' value={exchange} onChange={(event) => setExchange(event.target.value)} />
                            </Line>
                        ) : (
                            <div className='factx-presets' role='group' aria-label={t('map.presets')}>
                                <button type='button' aria-pressed={form === null} onClick={() => setForm(null)}><strong>{t('map.mine')}</strong><span className='factx-quiet'>{t('map.mine_about')}</span></button>
                                {data.presets.map((one) => (
                                    <button key={one.name} type='button' aria-pressed={now.preset === one.name} onClick={() => setForm({ gen: one.gen, map: one.map, preset: one.name })}>
                                        <strong>{presetName(t, one.name)}</strong>
                                        {PRESETS.includes(one.name) && <span className='factx-quiet'>{t(`preset_about.${one.name}`)}</span>}
                                    </button>
                                ))}
                            </div>
                        )}
                        <Line id='factx-seed' label={t('map.seed')} help={t(way === 'exchange' ? 'map.seed_exchange' : 'map.seed_about')}>
                            <Input id='factx-seed' dir='ltr' inputMode='numeric' maxLength={10} aria-invalid={!goodSeed} value={seed} onChange={(event) => setSeed(event.target.value.replace(/\D/g, ''))} />
                        </Line>
                    </Card>
                    {way === 'form' && <Fields data={data} form={now} set={set} />}
                </div>
                <div className='factx-stack factx-side'>
                    <Card title={t('map.preview')}>
                        {/* The buttons first: the picture may be taller than the window, and this column stays where it is. */}
                        <div className='factx-draw'>
                            {writes && (
                                <>
                                    <Picks label={t('map.wide')} value={wide} onChange={setWide} options={[512, 1024, 2048].map((one) => ({ value: one, label: t('map.tiles', { count: new Intl.NumberFormat(locale).format(one) }) }))} />
                                    {data.planets.length > 1 && <Line id='factx-planet' label={t('map.planet')}><Select id='factx-planet' value={planet} onChange={(value) => setPlanet(String(value))} options={data.planets.map((one) => ({ value: one, label: t(`planet.${one}`) }))} /></Line>}
                                    <div className='factx-row'>
                                        <Button isSecondary color='grey' className='factx-text' disabled={waits} isLoading={preview.isPending} onClick={() => preview.mutate()}>{t('map.draw')}</Button>
                                        <Button disabled={waits} onClick={() => { make.reset(); setMaking(true); }}>{t('map.make')}</Button>
                                    </div>
                                    {!!preview.error && <p role='alert' className='factx-wrong'>{problem(preview.error)}</p>}
                                    <Quiet>{t('map.draw_about')}</Quiet>
                                </>
                            )}
                            {picture ? <Shown one={picture} use={(next) => setSeed(String(next))} /> : <Quiet>{t('map.no_picture')}</Quiet>}
                            {data.pictures.length > 1 && (
                                <div className='factx-picks' role='group' aria-label={t('map.earlier')}>
                                    {data.pictures.map((one) => <button key={one.id} type='button' aria-pressed={one.id === picture?.id} onClick={() => setChosen(one.id)}><bdi dir='ltr'>{one.seed ?? `#${one.id}`}</bdi>{one.preset && <span>{presetName(t, one.preset)}</span>}</button>)}
                                </div>
                            )}
                        </div>
                    </Card>
                </div>
            </div>
            <Ask open={making} title={t('map.make')} go={t('map.make')} pending={make.isPending} error={make.error} disabled={!name.trim()} onClose={() => setMaking(false)} onGo={() => make.mutate()}>
                <p>{t('map.make_about')}</p>
                <Line id='factx-map-name' label={t('saves.name')} help={t('saves.name_about')}><Input id='factx-map-name' dir='ltr' maxLength={60} value={name} onChange={(event) => setName(event.target.value)} /></Line>
                {seed === '' && way === 'form' && <Quiet>{t('map.any_seed')}</Quiet>}
                {data.load.open ? <Switch checked={load} onChange={setLoad} label={t('map.load')} description={t('map.load_about', { name: data.load.now ?? '' })} controlPosition='end' /> : <Quiet>{t('map.load_fixed')}</Quiet>}
            </Ask>
        </div>
    );
}

/** The picture the program of the game drew, with what it counted. */
function Shown({ one, use }: { one: Picture; use: (seed: number) => void }) {
    const { t, locale } = useWords();
    const { uuid } = useApi();
    const { data, error, refetch } = useQuery({
        queryKey: ['factorio', uuid, 'picture', one.id],
        queryFn: async () => (await http.get<Blob>(`/api/client/servers/${uuid}/extensions/factorio/map/pictures/${one.id}`, { responseType: 'blob', timeout: 60_000 })).data,
        staleTime: Infinity,
        retry: false,
    });
    const [url, setUrl] = useState<string | null>(null);
    useEffect(() => {
        if (!data) return;
        const next = URL.createObjectURL(data);
        setUrl(next);
        return () => URL.revokeObjectURL(next);
    }, [data]);
    const number = new Intl.NumberFormat(locale, { notation: 'compact', maximumFractionDigits: 1 });
    const amounts = Object.entries(one.amounts);
    const facts = listed([...(one.seed === null ? [] : [t('map.seed_is', { seed: String(one.seed) })]), t(`planet.${one.planet}`), ...(one.preset ? [presetName(t, one.preset)] : []), t('map.tiles', { count: new Intl.NumberFormat(locale).format(one.wide) })], locale);
    return (
        <figure className='factx-figure'>
            {url ? <a href={url} target='_blank' rel='noreferrer' aria-label={t('map.large')}><img src={url} alt={t('map.picture', { about: facts })} width={one.wide} height={one.wide} /></a> : <Pending error={error} again={() => void refetch()} />}
            <figcaption>
                <Quiet>{facts}</Quiet>
                {amounts.length > 0 && <Quiet>{t('map.amounts')} {listed(amounts.map(([name, amount]) => `${controlName(t, name)} ${amount ? number.format(amount) : t('map.nothing')}`), locale)}</Quiet>}
                {one.seed !== null && <Small onClick={() => use(one.seed!)}>{t('map.use_seed')}</Small>}
            </figcaption>
        </figure>
    );
}

function Fields({ data, form, set }: { data: Land; form: Form; set: (part: 'gen' | 'map') => (path: string[], value: Leaf) => void }) {
    const { t, locale } = useWords();
    const gen = set('gen');
    const map = set('map');
    const percent = (value: number) => new Intl.NumberFormat(locale, { style: 'percent', maximumFractionDigits: 0 }).format(value);
    const near = (value: number) => STEPS.find((one) => Math.abs(one / 100 - value) < 0.012);
    const amount = (label: string, value: number, change: (value: number) => void, none: boolean) => {
        const step = value === 0 ? 0 : near(value);
        return (
            <Select
                aria-label={label}
                value={String(step ?? 'own')}
                onChange={(next) => next !== 'own' && change(Number(next) === 17 ? 1 / 6 : Number(next) === 33 ? 1 / 3 : Number(next) === 133 ? 4 / 3 : Number(next) / 100)}
                options={[...(none ? [{ value: '0', label: t('map.none') }] : []), ...STEPS.flatMap((one) => [{ value: String(one), label: percent(one / 100) }]), ...(step === undefined ? [{ value: 'own', label: percent(value) }] : [])]}
            />
        );
    };
    const planets = data.planets.filter((planet) => Object.entries(data.controls).some(([, one]) => one.planet === planet));
    const field = (part: 'gen' | 'map', path: string[], value: Leaf, own: boolean) => {
        const key = path.join('.');
        const id = `factx-m-${part}-${key.replace(/\W/g, '_')}`;
        const change = (next: Leaf) => (part === 'gen' ? gen : map)(path, next);
        const text = key.replace('.', '_');
        return (
            <div key={`${part}${key}`} className='factx-field'>
                <div className='factx-about'>
                    <label htmlFor={typeof value === 'boolean' ? undefined : id}>{own ? t(`rule.${text}`) : <bdi dir='ltr'>{readable(path.at(-1)!)}</bdi>}</label>
                    {own && <Quiet>{t(`rule_about.${text}`)}</Quiet>}
                </div>
                <div className='factx-control'>
                    {typeof value === 'boolean' ? <Switch checked={value} onChange={change} label={t(value ? 'on' : 'off')} aria-label={own ? t(`rule.${text}`) : key} />
                        : typeof value === 'number' ? <Num id={id} value={value} min={0} max={1e9} step={['width', 'height'].includes(key) ? 1 : 'any'} onChange={change} />
                        : <Input id={id} dir='ltr' value={String(value)} readOnly />}
                </div>
            </div>
        );
    };
    const known = RULES.flatMap(([, paths]) => paths as readonly string[]);
    const fine = leaves(form.map).filter(([path, value]) => !known.includes(path.join('.')) && !Array.isArray(value));
    const sections = [...new Set(fine.map(([path]) => (path.length > 1 ? path[0]! : '')))];
    return (
        <>
            <Card title={t('map.land')}>
                {['starting_area', 'peaceful_mode', 'water', 'terrain_segmentation', 'width', 'height'].filter((key) => get(form.gen, key) !== undefined).map((key) => field('gen', [key], get(form.gen, key) as Leaf, true))}
            </Card>
            {planets.map((planet) => (
                <Card key={planet} title={t('map.resources', { planet: t(`planet.${planet}`) })}>
                    {planet === 'nauvis' && <Quiet>{t('map.resources_about')}</Quiet>}
                    <div className='factx-table' role='table' aria-label={t('map.resources', { planet: t(`planet.${planet}`) })}>
                        <div role='row' className='factx-table-head'><span role='columnheader' /><span role='columnheader'>{t('map.frequency')}</span><span role='columnheader'>{t('map.size')}</span><span role='columnheader'>{t('map.richness')}</span></div>
                        {Object.entries(data.controls).filter(([, one]) => one.planet === planet).map(([name, about]) => {
                            const now = (get(form.gen, `autoplace_controls.${name}`) as Record<string, number> | undefined) ?? {};
                            const box = (key: 'frequency' | 'size' | 'richness') => amount(`${controlName(t, name)}, ${t(`map.${key}`)}`, now[key] ?? 1, (value) => gen(['autoplace_controls', name], { frequency: 1, size: 1, ...(about.richness ? { richness: 1 } : {}), ...now, [key]: value } as unknown as Leaf), key === 'size');
                            return (
                                <div key={name} role='row'>
                                    <span role='rowheader'>{controlName(t, name)}</span>
                                    <span role='cell' data-label={t('map.frequency')}>{box('frequency')}</span>
                                    <span role='cell' data-label={t('map.size')}>{box('size')}</span>
                                    <span role='cell' data-label={t('map.richness')}>{about.richness ? box('richness') : null}</span>
                                </div>
                            );
                        })}
                    </div>
                </Card>
            ))}
            {RULES.map(([group, paths]) => {
                const there = paths.filter((path) => get(form.map, path) !== undefined);
                return there.length === 0 ? null : <Card key={group} title={t(`map.${group}`)}>{there.map((path) => field('map', path.split('.'), get(form.map, path) as Leaf, true))}</Card>;
            })}
            <Card title={t('map.fine')}>
                <Quiet>{t('map.fine_about')}</Quiet>
                {sections.map((section) => (
                    <details key={section} className='factx-more'>
                        <summary><Name>{section ? readable(section) : t('map.others')}</Name></summary>
                        {fine.filter(([path]) => (path.length > 1 ? path[0] : '') === section).map(([path, value]) => field('map', path, value, false))}
                    </details>
                ))}
            </Card>
        </>
    );
}
