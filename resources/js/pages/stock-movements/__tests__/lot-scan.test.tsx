/** Reading the lot number of incoming goods with the camera. */
import { scan } from '@/tests/scan-button-mock';
import { act, fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import StockMovementCreate from '../create';

const env = vi.hoisted(() => ({
    batches: true,
    post: vi.fn(),
    transform: (data: Record<string, unknown>): Record<string, unknown> => data,
}));

vi.mock('@/components/scanner/scan-button', async () => ({ ScanButton: (await import('@/tests/scan-button-mock')).ScanButton }));
vi.mock('@inertiajs/react', async () => {
    const React = await import('react');
    return {
        router: { get: vi.fn(), visit: vi.fn(), reload: vi.fn() },
        Head: () => null,
        Link: 'a',
        usePage: () => ({ props: { business: { brand_color: '#C4686F' } } }),
        useForm: (initial: Record<string, unknown>) => {
            const [data, setAll] = React.useState(initial);
            return {
                data,
                errors: {},
                processing: false,
                setData: (key: string, value: unknown) => setAll((previous) => ({ ...previous, [key]: value })),
                transform: (callback: typeof env.transform) => {
                    env.transform = callback;
                },
                post: (url: string, options: unknown) => env.post(url, options, env.transform(data)),
            };
        },
    };
});
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-polling', () => ({ usePolling: vi.fn() }));
vi.mock('@/hooks/use-scroll-to-error', () => ({ useScrollToError: vi.fn() }));
vi.mock('@/hooks/use-modules', () => ({ useModules: () => ({ moduleEnabled: (name: string) => name === 'batches' && env.batches }) }));
vi.mock('@/hooks/use-permissions', () => ({ usePermissions: () => ({ can: () => true }) }));
vi.mock('axios', () => ({ default: { get: vi.fn() } }));

const product = { id: 4, name: 'Collar Luna', code: 'COL-001', stock: 12, category: { id: 1, name: 'Collares' }, branch: { id: 1, name: 'Centro' } };

const renderCreate = () =>
    render(
        <StockMovementCreate
            branches={[]}
            suppliers={[] as never}
            userBranchId={1}
            now="2026-10-10T09:15"
            selectedType="ingreso"
            selectedProduct={product as never}
        />,
    );

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
    vi.stubGlobal('route', (name: string) => `/${name}`);
    vi.stubGlobal(
        'matchMedia',
        vi.fn().mockImplementation((query: string) => ({
            matches: true,
            media: query,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            addListener: vi.fn(),
            removeListener: vi.fn(),
        })),
    );
});

beforeEach(() => {
    vi.clearAllMocks();
    env.batches = true;
});

describe('New stock entry: lot number with the camera', () => {
    it('puts the code read in the Lote field', () => {
        renderCreate();

        const answer = scan('Leer el número de lote con la cámara', 'A45');

        expect(answer).toEqual({ kind: 'ok', text: 'A45' });
        expect((document.getElementById('batch_number') as HTMLInputElement).value).toBe('A45');
    });

    it('keeps the lot within the 64 characters the field accepts', () => {
        renderCreate();

        act(() => {
            scan('Leer el número de lote con la cámara', 'L'.repeat(100));
        });

        expect((document.getElementById('batch_number') as HTMLInputElement).value).toHaveLength(64);
    });

    it('is not offered without the lots module', () => {
        env.batches = false;
        renderCreate();

        expect(screen.queryByRole('button', { name: 'Leer el número de lote con la cámara' })).not.toBeInTheDocument();
    });
});

describe('A lot the server found odd', () => {
    const warn = () => {
        renderCreate();
        fireEvent.submit(screen.getByRole('button', { name: /Guardar Movimiento/ }).closest('form') as HTMLFormElement);
        act(() => env.post.mock.calls[0][1].onError({ lot_warning: 'El lote V1 ya venció el 01/12/2026.' }));
    };

    it('is sent again with the confirmation when the user insists', () => {
        warn();
        expect(env.post.mock.calls[0][2]).not.toHaveProperty('confirm_lot');
        expect(screen.getByRole('dialog')).toHaveTextContent('El lote V1 ya venció el 01/12/2026.');

        fireEvent.click(screen.getByRole('button', { name: 'Ingresar de todas formas' }));

        expect(env.post).toHaveBeenCalledTimes(2);
        expect(env.post.mock.calls[1][2]).toMatchObject({ confirm_lot: true });
    });

    it('is not sent when the user goes back to fix it', () => {
        warn();

        fireEvent.click(screen.getByRole('button', { name: 'Corregir' }));

        expect(env.post).toHaveBeenCalledTimes(1);
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    });
});
