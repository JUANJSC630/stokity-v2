/** Lower case and without accents, so "gomez" finds "Gómez". */
export function foldText(text: string): string {
    return text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

/** Whether every word of the query appears in some of the fields, in any order. Numbers also match without their spaces, dots and dashes. */
export function matchesWords(query: string, fields: (string | null | undefined)[]): boolean {
    const present = fields.filter((field): field is string => Boolean(field));
    const text = foldText(present.join(' '));
    if (
        foldText(query)
            .split(/\s+/)
            .every((word) => text.includes(word))
    )
        return true;

    const digits = query.replace(/[\s.-]/g, '');
    return /^\+?\d{3,}$/.test(digits) && present.some((field) => field.replace(/[\s.-]/g, '').includes(digits));
}
