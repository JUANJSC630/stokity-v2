import { describe, expect, it } from 'vitest';
import {
    CALIBRATION_VARIANTS,
    DEFAULT_PRINT_PROFILE,
    MAX_PAD_BYTES,
    MAX_PROFILE_UNITS,
    parsePrintProfile,
    printProfileQuery,
    sameProfile,
} from '../print-profile';

describe('print profile', () => {
    it('builds the query the server reads', () => {
        expect(printProfileQuery(DEFAULT_PRINT_PROFILE)).toBe('top=4&feed=8&cut=to_blade&pad=64');
        expect(printProfileQuery({ top: 0, feed: 16, cut: 'none', pad: 64 })).toBe('top=0&feed=16&cut=none&pad=64');
    });

    it('compares profiles by their four values', () => {
        expect(sameProfile(DEFAULT_PRINT_PROFILE, { top: 4, feed: 8, cut: 'to_blade', pad: 64 })).toBe(true);
        expect(sameProfile(DEFAULT_PRINT_PROFILE, { top: 4, feed: 8, cut: 'in_place', pad: 0 })).toBe(false);
        expect(sameProfile(DEFAULT_PRINT_PROFILE, { top: 5, feed: 8, cut: 'to_blade', pad: 0 })).toBe(false);
        expect(sameProfile(DEFAULT_PRINT_PROFILE, { top: 4, feed: 8, cut: 'to_blade', pad: 0 })).toBe(false);
    });

    it('reads a saved profile', () => {
        expect(parsePrintProfile(JSON.stringify({ top: 8, feed: 0, cut: 'in_place', pad: 64 }))).toEqual({
            top: 8,
            feed: 0,
            cut: 'in_place',
            pad: 64,
        });
    });

    it('keeps the margins of a profile saved before padding existed and gives it the default padding', () => {
        expect(parsePrintProfile(JSON.stringify({ top: 8, feed: 0, cut: 'in_place' }))).toEqual({
            top: 8,
            feed: 0,
            cut: 'in_place',
            pad: DEFAULT_PRINT_PROFILE.pad,
        });
    });

    it.each([
        ['nothing saved', null],
        ['an empty value', ''],
        ['damaged JSON', '{top:'],
        ['not an object', '42'],
        ['null', 'null'],
        ['a missing field', JSON.stringify({ top: 4, feed: 8 })],
        ['a negative number', JSON.stringify({ top: -1, feed: 8, cut: 'to_blade' })],
        ['a number above the limit', JSON.stringify({ top: MAX_PROFILE_UNITS + 1, feed: 8, cut: 'to_blade' })],
        ['a fraction', JSON.stringify({ top: 1.5, feed: 8, cut: 'to_blade' })],
        ['a number as text', JSON.stringify({ top: '4', feed: 8, cut: 'to_blade' })],
        ['an unknown cut', JSON.stringify({ top: 4, feed: 8, cut: 'laser' })],
        ['padding above the limit', JSON.stringify({ top: 4, feed: 8, cut: 'to_blade', pad: MAX_PAD_BYTES + 1 })],
        ['negative padding', JSON.stringify({ top: 4, feed: 8, cut: 'to_blade', pad: -1 })],
        ['padding as text', JSON.stringify({ top: 4, feed: 8, cut: 'to_blade', pad: '64' })],
    ])('falls back to the default for %s', (_label, raw) => {
        expect(parsePrintProfile(raw)).toEqual(DEFAULT_PRINT_PROFILE);
    });

    it('offers seven different variants, the one that pads 64 bytes being what a computer prints with by default', () => {
        expect(CALIBRATION_VARIANTS.map((variant) => variant.id)).toEqual(['A', 'B', 'C', 'D', 'E', 'F', 'G']);
        expect(CALIBRATION_VARIANTS.find((variant) => sameProfile(variant.profile, DEFAULT_PRINT_PROFILE))?.id).toBe('F');
        for (const variant of CALIBRATION_VARIANTS) {
            expect(parsePrintProfile(JSON.stringify(variant.profile))).toEqual(variant.profile);
            expect(CALIBRATION_VARIANTS.filter((other) => sameProfile(other.profile, variant.profile))).toHaveLength(1);
        }
    });
});
