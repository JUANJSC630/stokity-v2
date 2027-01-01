import { describe, expect, it } from 'vitest';
import source from '../index.tsx?raw';

describe('finances header', () => {
    it('keeps the filters under the title until there is room for both beside the open menu', () => {
        expect(source).toContain('xl:flex-row xl:items-end xl:justify-between');
        expect(source).not.toContain('lg:flex-row lg:items-end lg:justify-between');
    });

    it('lets the filters wrap instead of leaving the screen', () => {
        expect(source).toContain('sm:flex-row sm:flex-wrap sm:items-center');
    });
});
