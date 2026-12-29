import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

const css = readFileSync(resolve(__dirname, '../../../css/app.css'), 'utf8');

function block(selector: string): string {
    const start = css.indexOf(`${selector} {`);
    return css.slice(start, css.indexOf('}', start));
}

/** Relative luminance of an achromatic oklch(L 0 0) colour: Y = L³. */
function grayLuminance(token: string, scope: string): number {
    const match = new RegExp(`--${token}:\\s*oklch\\(([\\d.]+) 0 0\\)`).exec(block(scope));
    if (!match) throw new Error(`--${token} is not an achromatic oklch colour in ${scope}`);

    return Number(match[1]) ** 3;
}

const ratio = (a: number, b: number): number => (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);

describe('theme tokens keep the secondary text readable (WCAG AA, 4.5:1)', () => {
    it.each([
        [':root', 'background'],
        [':root', 'muted'],
        [':root', 'card'],
        ['.dark', 'background'],
        ['.dark', 'muted'],
        ['.dark', 'card'],
    ])('muted-foreground over %s %s', (scope, surface) => {
        expect(ratio(grayLuminance('muted-foreground', scope), grayLuminance(surface, scope))).toBeGreaterThanOrEqual(4.5);
    });
});
