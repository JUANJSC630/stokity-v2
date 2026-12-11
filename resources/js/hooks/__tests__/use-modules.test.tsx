import { usePage } from '@inertiajs/react';
import { renderHook } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { useModules } from '../use-modules';

function mockProps(props: Record<string, unknown>) {
    vi.mocked(usePage).mockReturnValue({ props } as unknown as ReturnType<typeof usePage>);
}

describe('useModules', () => {
    it('keeps legacy modules failing open', () => {
        mockProps({ business: { module_config: { credits: false } } });
        const { result } = renderHook(() => useModules());

        expect(result.current.moduleEnabled('credits')).toBe(false);
        expect(result.current.moduleEnabled('suppliers')).toBe(true);
        expect(result.current.moduleEnabled('anything_else')).toBe(true);
    });

    it('treats catalog modules as off when the features prop is absent', () => {
        mockProps({ business: { module_config: { batches: true } } });
        const { result } = renderHook(() => useModules());

        expect(result.current.moduleEnabled('batches')).toBe(false);
        expect(result.current.moduleEnabled('batches.fefo')).toBe(false);
        expect(result.current.moduleEnabled('cold_chain')).toBe(false);
    });

    it('turns on only the catalog keys listed in features', () => {
        mockProps({ business: {}, features: ['batches', 'batches.fefo'] });
        const { result } = renderHook(() => useModules());

        expect(result.current.moduleEnabled('batches')).toBe(true);
        expect(result.current.moduleEnabled('batches.fefo')).toBe(true);
        expect(result.current.moduleEnabled('batches.block_expired')).toBe(false);
        expect(result.current.moduleEnabled('drug_info')).toBe(false);
    });
});
