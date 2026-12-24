import { http, httpErrorToHuman, useExtensionTranslation } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';

type Texts = { [key: string]: string | Texts };
type Values = Record<string, string | number>;

const NAME = 'ext-scanner::ui';

const ask = async (language: string): Promise<Texts> =>
    (await http.get<Record<string, Record<string, Texts>>>('/locales/locale.json', { params: { locale: language, namespace: NAME } })).data[language]?.[NAME] ?? {};

/** One request that fails is asked again. */
const load = (language: string): Promise<Texts> => ask(language).catch(() => ask(language));

const find = (texts: Texts | undefined, key: string) => {
    const found = key.split('.').reduce<string | Texts | undefined>((at, part) => (typeof at === 'object' ? at[part] : undefined), texts);
    return typeof found === 'string' ? found : undefined;
};

/**
 * The words of resources/lang/<language>/ui.php. Text for people never stands in the code.
 *
 * With any language but English the panel asks for two languages in one request ("de+en"), and its own route refuses that. Then they are asked for
 * one at a time. That route knows two letters only: "zh-Hans" is asked for as "zh".
 *
 * While the words are on their way nothing is said, rather than their names. Without the language of the reader it is English.
 */
export function useWords() {
    const { t: own, locale, ready } = useExtensionTranslation('ui');
    const missing = own('title') === 'title';
    const language = locale.toLowerCase().slice(0, 2);
    const { data, isError, refetch } = useQuery({
        queryKey: ['scanner', 'words', language],
        queryFn: async () => {
            const english = load('en');
            return Promise.all([language === 'en' ? english : load(language).catch(() => ({})), english]);
        },
        // Not before the panel has tried.
        enabled: missing && ready,
        retry: false,
        staleTime: Infinity,
        gcTime: Infinity,
    });
    const t = (key: string, values?: Values): string =>
        missing ? (data ? (find(data[0], key) ?? find(data[1], key) ?? key).replace(/\{\{([\w.-]+)\}\}/g, (all, name: string) => String(values?.[name] ?? all)) : '') : own(key, values);
    /** The form of a word that fits the number: Arabic has six, Russian four. */
    const many = (key: string, count: number): string => {
        const form = `${key}_${new Intl.PluralRules(locale).select(count)}`;
        const text = t(form, { count });
        return text === form ? t(`${key}_other`, { count }) : text;
    };
    /** What went wrong, for people. Without an answer nobody knows whether it was done. */
    const problem = (failure: unknown): string => {
        const { response } = (failure ?? {}) as { response?: { status: number } };
        return !response ? t('no_answer') : response.status >= 500 && response.status !== 502 && response.status !== 504 ? t('broke') : httpErrorToHuman(failure);
    };
    // The panel itself stays left to right in every language; an extension for languages may turn it, and then this changes nothing.
    const dir = /^(ar|fa|he|ur)/.test(locale) ? ('rtl' as const) : undefined;
    return { t, many, locale, dir, problem, speaks: !missing || !!data, dead: missing && isError && !data, again: () => void refetch() };
}

export type Say = ReturnType<typeof useWords>['t'];

const steps: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['day', 86_400],
    ['hour', 3600],
    ['minute', 60],
];

/** "3 hours ago", in the language of the reader. */
export const ago = (date: string, locale: string): string => {
    const seconds = (new Date(date).getTime() - Date.now()) / 1000;
    const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
    const [unit, size] = steps.find(([, size]) => Math.abs(seconds) >= size) ?? ['second', 1];
    return format.format(Math.round(seconds / size), unit);
};

export const exactly = (date: string, locale: string) => new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(new Date(date));

export const hour = (hour: number, locale: string) => new Intl.DateTimeFormat(locale, { timeStyle: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 0, 4, hour)));

export const number = (count: number, locale: string) => new Intl.NumberFormat(locale).format(count);

/** What the server says about each field of a form. */
export const wrongFields = (failure: unknown): Record<string, string> => {
    const errors = (failure as { response?: { data?: { errors?: { detail?: string; meta?: { source_field?: string } }[] } } } | null)?.response?.data?.errors ?? [];
    const all: Record<string, string> = {};
    for (const { detail, meta } of Array.isArray(errors) ? errors : []) {
        const field = meta?.source_field?.split('.')[0];
        if (field && detail) all[field] ??= detail;
    }
    return all;
};
