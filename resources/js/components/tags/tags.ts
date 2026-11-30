import { trans } from 'laravel-vue-i18n';

export const tagColors = [
    'gray',
    'red',
    'orange',
    'amber',
    'green',
    'teal',
    'blue',
    'indigo',
    'purple',
    'pink',
] as const;

export type TagColor = (typeof tagColors)[number];

/** A workspace tag, as the panel sends it (Tag::toPageProps). */
export type Tag = {
    id: number;
    name: string;
    color: string;
    description: string | null;
    /** "team" for "team:infra"; null for a plain tag. */
    scope: string | null;
};

export type TagMatch = 'any' | 'all';

export function tagColorVar(color: string): string {
    return `var(--tag-${(tagColors as readonly string[]).includes(color) ? color : 'gray'})`;
}

export function colorLabel(color: TagColor): string {
    return {
        gray: trans('Gray'),
        red: trans('Red'),
        orange: trans('Orange'),
        amber: trans('Amber'),
        green: trans('Green'),
        teal: trans('Teal'),
        blue: trans('Blue'),
        indigo: trans('Indigo'),
        purple: trans('Purple'),
        pink: trans('Pink'),
    }[color];
}

/** The scope of a name like "team:infra", or null; as Tags::scopeOf. */
export function scopeOf(name: string): string | null {
    const at = name.indexOf(':');
    if (at < 0) return null;
    const scope = name.slice(0, at).trim();
    const value = name.slice(at + 1).trim();

    return scope && value ? scope : null;
}

export function sameTag(a: string, b: string): boolean {
    return (
        a.trim().replace(/\s+/g, ' ').toLowerCase() ===
        b.trim().replace(/\s+/g, ' ').toLowerCase()
    );
}

/**
 * Adds a tag name to a list the way the server does: a scoped tag takes the
 * place of one in the same scope.
 */
export function withTag(names: string[], name: string): string[] {
    const scope = scopeOf(name)?.toLowerCase();
    const kept = names.filter(
        (other) =>
            !sameTag(other, name) &&
            (scope === undefined || scopeOf(other)?.toLowerCase() !== scope),
    );

    return [...kept, name.trim().replace(/\s+/g, ' ')];
}

/** Whether something with these tag ids passes a tag filter. */
export function matchesTags(
    ids: number[],
    wanted: number[],
    match: TagMatch,
): boolean {
    if (wanted.length === 0) return true;

    return match === 'all'
        ? wanted.every((id) => ids.includes(id))
        : wanted.some((id) => ids.includes(id));
}

/** Reads ?tags=1,2&match=all; tags that no longer exist are dropped. */
export function tagFilterFromUrl(known: Tag[]): {
    tags: number[];
    match: TagMatch;
} {
    if (typeof window === 'undefined') return { tags: [], match: 'any' };
    const params = new URLSearchParams(window.location.search);
    const ids = (params.get('tags') ?? '')
        .split(',')
        .map((id) => Number(id))
        .filter((id) => known.some((tag) => tag.id === id));

    return { tags: ids, match: params.get('match') === 'all' ? 'all' : 'any' };
}

/** Keeps ?tags= and ?match= in the address, without a visit. */
export function tagFilterToUrl(tags: number[], match: TagMatch): void {
    if (typeof window === 'undefined') return;
    const url = new URL(window.location.href);
    if (tags.length) url.searchParams.set('tags', tags.join(','));
    else url.searchParams.delete('tags');
    if (tags.length > 1 && match === 'all')
        url.searchParams.set('match', 'all');
    else url.searchParams.delete('match');
    window.history.replaceState(window.history.state, '', url);
}
