import { describe, expect, it } from 'vitest';
import { contrastRatio, DEFAULT_BRAND_PRIMARY, getBrandTextOnDark, getReadableTextColor } from '../brand';

describe('getReadableTextColor', () => {
    it('uses white text on the default graphite brand color', () => {
        expect(getReadableTextColor(DEFAULT_BRAND_PRIMARY).hex).toBe('#ffffff');
    });

    it('uses white text on a dark teal', () => {
        expect(getReadableTextColor('#0F766E').hex).toBe('#ffffff');
    });

    it('keeps white text on mid-tone brand colors such as a dusty rose', () => {
        expect(getReadableTextColor('#C4686F').hex).toBe('#ffffff');
    });

    it('uses dark text on a light amber', () => {
        expect(getReadableTextColor('#F59E0B').hex).toBe('#0a0a0a');
    });

    it('uses dark text on white and white text on black', () => {
        expect(getReadableTextColor('#FFFFFF').hex).toBe('#0a0a0a');
        expect(getReadableTextColor('#000000').hex).toBe('#ffffff');
    });

    it('accepts a hex without the leading hash', () => {
        expect(getReadableTextColor('FFFF00').hex).toBe('#0a0a0a');
    });

    it('returns the matching rgb triplet', () => {
        expect(getReadableTextColor('#000000').rgb).toBe('255, 255, 255');
        expect(getReadableTextColor('#ffffff').rgb).toBe('10, 10, 10');
    });

    it.each([null, undefined, '', 'red', '#12345', '#GGGGGG'])('falls back to white text for malformed input %p', (input) => {
        expect(getReadableTextColor(input).hex).toBe('#ffffff');
    });
});

describe('getBrandTextOnDark', () => {
    const MUTED_DARK = '#262626';

    it('lightens a dark brand color until it reads on the dark theme', () => {
        expect(contrastRatio(DEFAULT_BRAND_PRIMARY, MUTED_DARK)).toBeLessThan(1.5);

        for (const color of [DEFAULT_BRAND_PRIMARY, '#000000', '#1E3A8A', '#7F1D1D', '#0F766E']) {
            expect(contrastRatio(getBrandTextOnDark(color), MUTED_DARK)).toBeGreaterThanOrEqual(4.5);
        }
    });

    it('leaves a color that already reads as it is', () => {
        expect(getBrandTextOnDark('#F59E0B')).toBe('#f59e0b');
    });

    it('survives a malformed color', () => {
        expect(getBrandTextOnDark('nope')).toBe('#ffffff');
    });
});
