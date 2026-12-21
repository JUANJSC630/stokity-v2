/** Cut of a ticket: the printer feeds to the blade and cuts, cuts where the paper stands, or leaves it to tear. */
export type CutMode = 'to_blade' | 'in_place' | 'none';

/**
 * How a printer wants the paper moved around each ticket. It is kept per computer (the printer is
 * the computer's) and sent with every print request; the server turns it into the feed and cut bytes.
 */
export interface PrintProfile {
    /** Blank paper before the first line, in feeds of about 3 mm. */
    top: number;
    /** Paper fed after the last line, in feeds of about 3 mm. */
    feed: number;
    cut: CutMode;
    /** Blank (NUL) bytes sent before the ticket, for printers that throw away the first packet of every job. */
    pad: number;
}

export const MAX_PROFILE_UNITS = 16;
export const MAX_PAD_BYTES = 256;

const CUT_MODES: readonly CutMode[] = ['to_blade', 'in_place', 'none'];

export const DEFAULT_PAD_BYTES = 64;

/**
 * What a computer prints with until it is calibrated: 12 mm on top, 24 mm after, the printer's own feed to
 * the blade and 64 blank bytes first, because the printers seen so far throw away the first packet of every job.
 */
export const DEFAULT_PRINT_PROFILE: PrintProfile = { top: 4, feed: 8, cut: 'to_blade', pad: DEFAULT_PAD_BYTES };

export interface CalibrationVariant {
    id: 'A' | 'B' | 'C' | 'D' | 'E' | 'F' | 'G';
    title: string;
    description: string;
    profile: PrintProfile;
}

/** The ways to try when the second ticket in a row loses its first lines: each one moves or cuts the paper differently. */
export const CALIBRATION_VARIANTS: readonly CalibrationVariant[] = [
    {
        id: 'A',
        title: 'Sin relleno',
        description: 'Como se imprimía antes: sin bytes en blanco al inicio, avanza 24 mm y la impresora avanza hasta la cuchilla antes de cortar.',
        profile: { top: 4, feed: 8, cut: 'to_blade', pad: 0 },
    },
    {
        id: 'B',
        title: 'Cortar sin avanzar más',
        description: 'Avanza 24 mm y corta ahí mismo, sin que la impresora avance otra vez.',
        profile: { top: 4, feed: 8, cut: 'in_place', pad: 0 },
    },
    {
        id: 'C',
        title: 'Solo el avance de la impresora',
        description: 'No avanza por su cuenta: deja que la impresora avance hasta la cuchilla y corte.',
        profile: { top: 4, feed: 0, cut: 'to_blade', pad: 0 },
    },
    {
        id: 'D',
        title: 'Más margen arriba',
        description: 'Deja 24 mm en blanco antes de la primera línea, por si la impresora retrocede el papel.',
        profile: { top: 8, feed: 8, cut: 'to_blade', pad: 0 },
    },
    {
        id: 'E',
        title: 'Sin corte automático',
        description: 'No corta: avanza el papel y lo rompes a mano. Sirve para saber si el corte es la causa.',
        profile: { top: 4, feed: 10, cut: 'none', pad: 0 },
    },
    {
        id: 'F',
        title: 'Relleno de 64 bytes',
        description: 'Lo normal: envía 64 bytes en blanco antes del ticket, porque la impresora descarta el primer paquete de cada impresión.',
        profile: DEFAULT_PRINT_PROFILE,
    },
    {
        id: 'G',
        title: 'Relleno de 128 bytes',
        description: 'Igual que la F con 128 bytes en blanco, por si la impresora descarta más de un paquete.',
        profile: { top: 4, feed: 8, cut: 'to_blade', pad: 128 },
    },
];

export function printProfileQuery(profile: PrintProfile): string {
    return `top=${profile.top}&feed=${profile.feed}&cut=${profile.cut}&pad=${profile.pad}`;
}

export function sameProfile(a: PrintProfile, b: PrintProfile): boolean {
    return a.top === b.top && a.feed === b.feed && a.cut === b.cut && a.pad === b.pad;
}

function isUnits(value: unknown, max = MAX_PROFILE_UNITS): value is number {
    return typeof value === 'number' && Number.isInteger(value) && value >= 0 && value <= max;
}

/** Reads a saved profile; anything missing, damaged or out of range gives the default instead of a broken ticket. */
export function parsePrintProfile(raw: string | null): PrintProfile {
    if (!raw) return DEFAULT_PRINT_PROFILE;
    try {
        const value = JSON.parse(raw) as Partial<PrintProfile> | null;
        // A profile saved before `pad` existed has none: it keeps its margins and gets the default padding.
        const pad = value?.pad === undefined ? DEFAULT_PAD_BYTES : value.pad;
        if (value && isUnits(value.top) && isUnits(value.feed) && CUT_MODES.includes(value.cut as CutMode) && isUnits(pad, MAX_PAD_BYTES)) {
            return { top: value.top, feed: value.feed, cut: value.cut as CutMode, pad };
        }
    } catch {
        // damaged value: fall through to the default
    }
    return DEFAULT_PRINT_PROFILE;
}
