import { http, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

export interface Changing {
    id: number;
    kind: 'version' | 'mods' | 'map' | 'preview';
    was: string | null;
    version: string;
    step: string;
    state: 'running' | 'done' | 'failed' | 'undone' | 'halted';
    why: string | null;
    about: Record<string, string | number>;
    at: number;
    got: number;
    size: number;
    files: number;
    done: number;
    said: string | null;
}
export interface Problem {
    id: string;
    bad: boolean;
    part: string | null;
    about: Record<string, string | number>;
}
export type What = 'restart' | 'save' | 'copy' | 'message';
export interface Planned {
    id: number;
    what: What;
    at: number | null;
    clock: string | null;
    days: string | null;
    zone: string | null;
    message: string;
    note: string | null;
}
export interface Overview {
    state: string;
    reads: boolean;
    asks: boolean;
    most: number;
    save: { name: string; size?: number; changed?: string; version?: string | null; mods?: number | null } | null;
    version: string | null;
    problems: Problem[];
    plans: Planned[];
    change: Changing | null;
}
export interface Online {
    running: boolean;
    online: { count: number; players: string[] } | null;
}
export interface Living {
    running: boolean;
    time: number | null;
    evolution: { place: string; factor: number; time: number; pollution: number; kills: number }[] | null;
}

export type Value = string | number | boolean | string[] | null;
export interface Field {
    key: string;
    group: string;
    kind: 'secret' | 'switch' | 'number' | 'choice' | 'text' | 'list';
    value: Value;
    set: boolean | null;
    min: number | null;
    max: number | null;
    choices: string[] | null;
    live: boolean;
    from: 'file' | 'variable';
    open: boolean;
    why: 'fixed' | 'startup' | null;
}
export interface Sheet {
    path: string;
    made: boolean;
    readable: boolean;
    sum: string;
    fields: Field[];
    others: string[];
    back: number | null;
}

export type Tree = { [key: string]: number | string | boolean | number[] | Tree };
export interface Picture {
    id: number;
    at: number;
    seed: number | null;
    planet: string;
    wide: number;
    preset: string | null;
    exchange: boolean;
    amounts: Record<string, number>;
}
export interface Work {
    change: Changing | null;
    busy: boolean;
    pictures: Picture[];
}
export interface Land extends Work {
    state: string;
    version: string | null;
    mine: { gen: Tree; map: Tree };
    readable: boolean;
    presets: { name: string; gen: Tree; map: Tree }[];
    controls: Record<string, { richness: boolean; kind: 'resource' | 'terrain' | 'enemy' | 'cliff'; planet: string }>;
    planets: string[];
    exchange: boolean;
    run: boolean;
    load: { open: boolean; now: string | null };
}

export interface Save {
    file: string;
    name: string;
    size: number;
    changed: string;
    active: boolean;
    auto: boolean;
    looked: boolean;
    version: string | null;
    mods: number | null;
    newer: boolean;
}
export interface Copy {
    id: string;
    save: string;
    at: number;
    why: string;
    by: string;
    size: number;
    good: boolean;
    version: string | null;
}
export interface Saves {
    state: string;
    saves: Save[];
    copies: Copy[];
    next: string | null;
    most: number;
    upload: number;
    /** Why what is loaded cannot be changed: the owner of the panel keeps it, or a right of the panel is missing. */
    why: 'fixed' | 'startup' | null;
    version: string | null;
}

export type ListId = 'admin' | 'ban' | 'white';
export interface People {
    count: number;
    list: { name: string; reason: string }[];
    readable: boolean;
}
export interface Players extends Record<ListId, People> {
    state: string;
    whitelisted: boolean;
    startup: boolean;
}

export interface Mod {
    name: string;
    title: string;
    version: string;
    versions: string[];
    line: string | null;
    author: string;
    size: number;
    good: boolean;
    on: boolean;
    fits: boolean;
    missing: string[];
    against: string[];
    users: string[];
}
export type ModValues = Record<string, Record<string, string | number | boolean>>;
export interface Mods {
    state: string;
    readable: boolean;
    open: boolean;
    line: string | null;
    upload: number;
    list: Mod[];
    own: { name: string; version: string; on: boolean; needs: string[]; users: string[] }[];
    needs: { save: string; mods: { name: string; version: string }[]; own: string[] } | null;
    account: { name: string; good: boolean } | null;
    busy: boolean;
    back: boolean;
    settings: { readable: boolean; back: number | null; sum: string; values: ModValues } | null;
}
export interface Hit {
    name: string;
    title: string;
    owner: string;
    summary: string;
    downloads: number;
    line: string;
}
export interface Hits {
    list: Hit[];
    more: boolean;
    state: 'ready' | 'coming' | 'away';
}
export interface Release {
    version: string;
    line: string;
    at: string;
    needs: { kind: string; name: string; op: string | null; version: string | null }[];
}
export type Wish = { how: 'updates' | 'save' } | { how: 'one'; name: string; version?: string };
export interface Fetched {
    name: string;
    title: string;
    version: string;
}

export interface Versions {
    state: string;
    now: string | null;
    stable: string | null;
    experimental: string | null;
    all: string[] | null;
    open: boolean;
    pinned: string | null;
    save: { name: string; version: string } | null;
    mods: { title: string; line: string | null }[];
    change: Changing | null;
    busy: boolean;
    back: boolean;
}

/** The word a refusal of ours carries. */
export const stopOf = (error: unknown) => (error as { response?: { data?: { stop?: string } } } | null)?.response?.data?.stop;
export const aboutOf = (error: unknown) => (error as { response?: { data?: { about?: Record<string, string | number> } } } | null)?.response?.data?.about ?? {};

export function useApi() {
    const server = useCurrentServerRequired();
    const uuid = server.attributes.uuid;
    const base = `/api/client/servers/${uuid}/extensions/factorio`;
    const client = useQueryClient();
    const key = (name: string) => ['factorio', uuid, name];
    return {
        uuid,
        key,
        client,
        // Copying a large world on the node takes longer than the panel usually waits.
        get: async <T>(path: string, params?: object) => (await http.get<T>(`${base}/${path}`, { params, timeout: 60_000 })).data,
        send: async <T>(method: 'post' | 'put' | 'delete', path: string, data?: unknown) => (await http.request<T>({ method, url: `${base}/${path}`, data, timeout: 120_000 })).data,
        power: (signal: 'start' | 'stop' | 'restart' | 'kill') => http.post(`/api/client/servers/${uuid}/power`, { signal }),
    };
}

/** A part of the page: asked once, again after a while or on request. */
export function useRead<T>(name: string, path: string, options: { every?: number | false | ((data: T | undefined) => number | false); enabled?: boolean; params?: object; post?: boolean } = {}) {
    const api = useApi();
    return useQuery({ queryKey: api.key(name), queryFn: () => (options.post ? api.send<T>('post', path, options.params) : api.get<T>(path, options.params)), staleTime: 10_000, retry: false, refetchInterval: typeof options.every === 'function' ? (query) => (options.every as (data: T | undefined) => number | false)(query.state.data as T | undefined) : options.every ?? false, enabled: options.enabled ?? true });
}

/** A change whose answer is the new state of the part. What the overview says may be old after it. */
export function useChange<T, V = void>(name: string | null, run: (api: ReturnType<typeof useApi>, value: V) => Promise<T>, done?: (data: T, value: V) => void) {
    const api = useApi();
    return useMutation({
        mutationFn: (value: V) => run(api, value),
        onSuccess: (data, value) => {
            if (name) api.client.setQueryData(api.key(name), data);
            if (name !== 'overview') void api.client.invalidateQueries({ queryKey: api.key('overview') });
            void api.client.invalidateQueries({ queryKey: api.key('now') });
            done?.(data, value);
        },
    });
}

/** Sends a file straight to the node, as the file manager of the panel does. */
export async function upload(api: ReturnType<typeof useApi>, path: string, files: File[], onPercent: (percent: number) => void) {
    const to = await api.send<{ url: string; folder: string }>('post', path);
    const body = new FormData();
    for (const file of files) body.append('files', file, file.name);
    await new Promise<void>((resolve, reject) => {
        const request = new XMLHttpRequest();
        request.upload.onprogress = (event) => event.lengthComputable && onPercent(Math.round((100 * event.loaded) / event.total));
        request.onload = () => (request.status < 300 ? resolve() : reject(new Error('upload')));
        request.onerror = () => reject(new Error('upload'));
        request.open('POST', `${to.url}&directory=${encodeURIComponent(to.folder)}`);
        request.send(body);
    });
}
