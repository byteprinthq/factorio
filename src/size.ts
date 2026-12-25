export const bytes = (size: number, locale: string) => {
    const [unit, by] = size >= 1_048_576 ? (['megabyte', 1_048_576] as const) : (['kilobyte', 1024] as const);
    return new Intl.NumberFormat(locale, { style: 'unit', unit, maximumFractionDigits: 1 }).format(size / by);
};

/** "3 days 4 hours", the two largest parts. */
export const lasting = (seconds: number, locale: string) => {
    const parts = ([['day', 86_400], ['hour', 3600], ['minute', 60], ['second', 1]] as const).map(([unit, size], n, all) => [unit, Math.floor((n ? seconds % all[n - 1]![1] : seconds) / size)] as const);
    const from = Math.max(0, parts.findIndex(([, count]) => count > 0));
    return parts.slice(from, from + 2).filter(([, count], n) => count > 0 || n === 0).map(([unit, count]) => new Intl.NumberFormat(locale, { style: 'unit', unit, unitDisplay: 'long' }).format(count)).join(' ');
};
