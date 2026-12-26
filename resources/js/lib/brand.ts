export const DEFAULT_BRAND_PRIMARY = '#3F3F46';
export const DEFAULT_BRAND_SECONDARY = '#A1A1AA';

const LIGHT_TEXT = { hex: '#ffffff', rgb: '255, 255, 255' };
const DARK_TEXT = { hex: '#0a0a0a', rgb: '10, 10, 10' };

export interface ReadableTextColor {
    hex: string;
    rgb: string;
}

function channelToLinear(value: number): number {
    const srgb = value / 255;
    return srgb <= 0.03928 ? srgb / 12.92 : Math.pow((srgb + 0.055) / 1.055, 2.4);
}

/** The three 0-255 channels of a #rrggbb color, or null when it is not one. */
function parseHex(hex: string | null | undefined): number[] | null {
    const match = /^#?([0-9a-f]{6})$/i.exec((hex ?? '').trim());

    return match ? [0, 2, 4].map((start) => parseInt(match[1].slice(start, start + 2), 16)) : null;
}

function luminance([r, g, b]: number[]): number {
    return 0.2126 * channelToLinear(r) + 0.7152 * channelToLinear(g) + 0.0722 * channelToLinear(b);
}

function contrast(a: number[], b: number[]): number {
    const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);

    return (light + 0.05) / (dark + 0.05);
}

const mix = (over: number[], under: number[], alpha: number): number[] => over.map((channel, i) => channel * alpha + under[i] * (1 - alpha));

/** WCAG contrast ratio between two #rrggbb colors (1 when either is malformed). */
export function contrastRatio(a: string, b: string): number {
    const [first, second] = [parseHex(a), parseHex(b)];

    return first && second ? contrast(first, second) : 1;
}

const MIN_CONTRAST_FOR_WHITE_TEXT = 3;

/**
 * Picks the text color to put over a #rrggbb brand color. White is the default
 * so mid-tone brand colors keep a clean look; near-black is only used when the
 * color is so light that white drops below a 3:1 contrast. Falls back to white
 * for malformed input.
 */
export function getReadableTextColor(hex: string | null | undefined): ReadableTextColor {
    const color = parseHex(hex);
    if (!color) {
        return LIGHT_TEXT;
    }

    const contrastWithWhite = 1.05 / (luminance(color) + 0.05);

    return contrastWithWhite >= MIN_CONTRAST_FOR_WHITE_TEXT ? LIGHT_TEXT : DARK_TEXT;
}

const WHITE = [255, 255, 255];
/** The lightest surface the brand color is written on in the dark theme (bg-muted). */
const DARK_SURFACE = [38, 38, 38];
const SOFT_TINT = 0.08;
const MIN_TEXT_CONTRAST = 4.5;

/**
 * The brand color as text on the dark theme: lightened only as much as it takes to read (4.5:1), also over its own soft
 * tint, so a dark brand color does not vanish exactly on the selected item.
 */
export function getBrandTextOnDark(hex: string | null | undefined): string {
    const color = parseHex(hex);
    if (!color) {
        return LIGHT_TEXT.hex;
    }

    const surface = mix(color, DARK_SURFACE, SOFT_TINT);
    let text = color;
    for (let white = 0.05; white <= 1 && Math.min(contrast(text, surface), contrast(text, DARK_SURFACE)) < MIN_TEXT_CONTRAST; white += 0.05) {
        text = mix(WHITE, color, white).map(Math.round);
    }

    return `#${text.map((channel) => channel.toString(16).padStart(2, '0')).join('')}`;
}
