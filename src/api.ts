import { http } from '@pterodactyl/sdk';

export type Level = 'sure' | 'likely' | 'hint';
export const LEVELS: readonly Level[] = ['sure', 'likely', 'hint'];

export interface Look {
    id: number;
    why: 'button' | 'change' | 'install' | 'night';
    whole: boolean;
    status: 'waiting' | 'running' | 'done' | 'failed';
    step: 'listing' | 'scanning' | 'reading' | 'ending';
    files: number;
    done: number;
    total: number;
    left_out: number;
    fresh: number;
    clamav: boolean;
    early: boolean;
    /** Something was too big, broken or not readable since everything was read. */
    unread: boolean;
    /** The program on the node did not recognise our test archive. */
    blind: boolean;
    problem: string | null;
    by: string | null;
    created: string;
    started: string | null;
    ended: string | null;
}
export interface Find {
    id: number;
    rule: string;
    level: Level;
    state: 'open' | 'away' | 'fine';
    name: string | null;
    /** What the owner wrote for people, for a rule of the owner. */
    text: string | null;
    /** null: not a file. "?": a file whose name the egg hides. */
    path: string | null;
    inside: string | null;
    places: number;
    proof: string | null;
    file: boolean;
    marked: boolean;
    by: string | null;
    first: string;
    last: string;
    done: string | null;
}
export interface Can {
    scan: boolean;
    away: boolean;
    back: boolean;
    fine: boolean;
    sure: boolean;
}
export interface Page {
    why_not: string | null;
    now: Look | null;
    looks: Look[];
    checked: string | null;
    soon: boolean;
    night: { from: number; until: number; zone: string } | null;
    changes: boolean;
    /** Files in which something could not be read, and the first names. */
    part: { count: number; names: string[] };
    finds: Find[];
    can: Can;
}
export type Count = Record<Level, number>;
export interface Hint {
    id: 'offline' | 'proxy' | 'rcon' | 'operators' | 'whitelist';
    weight: 'act' | 'think';
    names: Record<string, string | number>;
    who: string[];
    link: { extension?: string; file?: string } | null;
}
export type Act = 'away' | 'back' | 'delete' | 'fine' | 'fine-everywhere' | 'not-fine';

const base = (server: string) => `/api/client/servers/${server}/extensions/scanner`;

export const api = {
    page: async (server: string) => (await http.get<Page>(base(server))).data,
    count: async (server: string) => (await http.get<Count>(`${base(server)}/count`)).data,
    advice: async (server: string) => (await http.get<{ game: boolean; items: Hint[] }>(`${base(server)}/advice`)).data,
    look: async (server: string, whole: boolean) => (await http.post<Look>(`${base(server)}/look`, { whole })).data,
    act: async (server: string, find: number, what: Act) => (await http.post<Page>(`${base(server)}/finds/${find}/${what}`)).data,
};

export interface OwnerServer {
    id: string;
    name: string;
    owner: string | null;
    node: string;
    sure: number;
    likely: number;
    hint: number;
    fine: number;
    checked: string | null;
    look: Look | null;
    why_not: string | null;
}
export interface Servers {
    servers: OwnerServer[];
    page: number;
    pages: number;
    all: number;
    sum: Record<Level | 'never' | 'waiting', number>;
}
export interface OwnRule {
    id: number;
    name: string;
    on: boolean;
    level: Level;
    files: string[];
    words: string[];
    every: boolean;
    pattern: string | null;
    text: string;
}
export interface List {
    id: number;
    name: string;
    about: string | null;
    host: string | null;
    on: boolean;
    sums: number;
    problem: string | null;
    read: string | null;
}
export interface Rules {
    rules: { id: string; on: boolean }[];
    own: OwnRule[];
    lists: List[];
    ours: { id: string; name: string; source: string; licence: string; sums: number }[];
}
export interface Fine {
    id: number;
    server: string | null;
    path: string | null;
    rule: string;
    by: string | null;
    at: string;
}
export interface Old {
    looks: (Look & { server: string | null; server_id: string | null })[];
    page: number;
    pages: number;
}

export const admin = '/api/admin/extensions/scanner';
export interface Aside {
    files: number;
    servers: number;
}
export const owner = {
    aside: async () => (await http.get<Aside>(`${admin}/aside`)).data,
    asideAll: async (what: 'back' | 'delete') => (await http.post<Aside & { done: number; failed: number; why: string | null }>(`${admin}/aside/${what}`)).data,
    servers: async (params: { page: number; search?: string; only?: string }) => (await http.get<Servers>(`${admin}/servers`, { params })).data,
    all: async () => (await http.post<{ count: number }>(`${admin}/servers/look`)).data,
    look: async (server: string) => (await http.post<Look>(`${admin}/servers/${server}/look`, { whole: false })).data,
    finds: async (server: string) => (await http.get<{ finds: Find[] }>(`${admin}/servers/${server}/finds`)).data.finds,
    act: async (server: string, find: number, what: Act) => (await http.post<{ finds: Find[] }>(`${admin}/servers/${server}/finds/${find}/${what}`)).data.finds,
    rules: async () => (await http.get<Rules>(`${admin}/rules`)).data,
    fine: async () => (await http.get<{ fine: Fine[] }>(`${admin}/fine`)).data.fine,
    history: async (page: number) => (await http.get<Old>(`${admin}/history`, { params: { page } })).data,
};
