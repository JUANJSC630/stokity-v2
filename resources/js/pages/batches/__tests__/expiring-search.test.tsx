import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import Expiring from '../expiring';

const shared = vi.hoisted(() => ({ props: { auth: { permissions: [] as string[] }, features: [] as string[] } }));

vi.mock('@/components/scanner/scan-button', async () => ({ ScanButton: (await import('@/tests/scan-button-mock')).ScanButton }));
vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn() },
    usePage: () => shared,
    useForm: () => ({
        data: {},
        errors: {},
        processing: false,
        setData: vi.fn(),
        post: vi.fn(),
        reset: vi.fn(),
        clearErrors: vi.fn(),
        transform: vi.fn(),
    }),
    Head: () => null,
    Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));

const band = { lots: 0, units: 0, value: 0, returns_due: 0, will_not_sell: 0 };
const baseProps = {
    rows: [],
    truncated: false,
    summary: { expired: band, red: band, yellow: band, green: band, returns_due: 0, will_not_sell: 0, total: 0 },
    months: [],
    thresholds: { red: 60, yellow: 120 },
    suppliers: [],
    filters: { band: null, supplier: null, search: null as string | null },
    today: '2026-12-11',
};

const Page = Expiring as unknown as (props: typeof baseProps) => ReactNode;

const type = (value: string) => fireEvent.change(screen.getByLabelText('Buscar producto o lote'), { target: { value } });

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
});

afterEach(() => {
    vi.useRealTimers();
});

describe('Vencimientos search', () => {
    it('filters while typing, once the typing pauses', () => {
        render(<Page {...baseProps} />);

        type('A4B');
        act(() => void vi.advanceTimersByTime(299));
        expect(router.get).not.toHaveBeenCalled();

        act(() => void vi.advanceTimersByTime(1));
        expect(router.get).toHaveBeenCalledTimes(1);
        expect(router.get).toHaveBeenCalledWith('/batches/expiring', expect.objectContaining({ search: 'A4B' }), expect.anything());
    });

    it('sends only the last text of a burst of keystrokes', () => {
        render(<Page {...baseProps} />);

        type('A');
        act(() => void vi.advanceTimersByTime(100));
        type('A4');
        act(() => void vi.advanceTimersByTime(100));
        type('A4B');
        act(() => void vi.advanceTimersByTime(300));

        expect(router.get).toHaveBeenCalledTimes(1);
        expect(router.get).toHaveBeenCalledWith('/batches/expiring', expect.objectContaining({ search: 'A4B' }), expect.anything());
    });

    it('searches at once when Enter is pressed', () => {
        render(<Page {...baseProps} />);

        type('A4B');
        fireEvent.submit(screen.getByRole('search'));

        expect(router.get).toHaveBeenCalledWith('/batches/expiring', expect.objectContaining({ search: 'A4B' }), expect.anything());
    });

    it('sends a single request when Enter is pressed while the pause is still running', () => {
        render(<Page {...baseProps} />);

        type('A4B');
        act(() => void vi.advanceTimersByTime(100));
        fireEvent.submit(screen.getByRole('search'));
        act(() => void vi.advanceTimersByTime(1000));

        expect(router.get).toHaveBeenCalledTimes(1);
    });

    it('keeps what was typed and does not undo the band chosen during the pause', () => {
        render(<Page {...baseProps} />);

        type('A4B');
        act(() => void vi.advanceTimersByTime(100));
        fireEvent.click(screen.getAllByRole('button', { name: /^Vencidos/ })[0]);
        act(() => void vi.advanceTimersByTime(1000));

        expect(router.get).toHaveBeenCalledTimes(1);
        expect(router.get).toHaveBeenCalledWith('/batches/expiring', { band: 'expired', search: 'A4B' }, expect.anything());
    });

    it('does not search for text made only of spaces, and trims what it sends', () => {
        render(<Page {...baseProps} />);

        type('   ');
        act(() => void vi.advanceTimersByTime(1000));
        expect(router.get).not.toHaveBeenCalled();

        type('  A4B ');
        act(() => void vi.advanceTimersByTime(300));
        expect(router.get).toHaveBeenCalledWith('/batches/expiring', expect.objectContaining({ search: 'A4B' }), expect.anything());
    });

    it('shows the filters the server sends back when they change without typing', () => {
        const { rerender } = render(<Page {...baseProps} filters={{ ...baseProps.filters, search: 'A4B' }} />);
        expect(screen.getByLabelText('Buscar producto o lote')).toHaveValue('A4B');

        rerender(<Page {...baseProps} filters={{ ...baseProps.filters, search: null }} />);
        act(() => void vi.advanceTimersByTime(1000));

        expect(screen.getByLabelText('Buscar producto o lote')).toHaveValue('');
        expect(router.get).not.toHaveBeenCalled();
    });

    it('keeps what is being typed when a late answer to an earlier request arrives', () => {
        const withSearch = (value: string | null) => ({ ...baseProps.filters, search: value });
        const { rerender } = render(<Page {...baseProps} />);

        type('A');
        act(() => void vi.advanceTimersByTime(300));
        type('AB');
        act(() => void vi.advanceTimersByTime(300));
        type('ABC');

        rerender(<Page {...baseProps} filters={withSearch('A')} />);
        expect(screen.getByLabelText('Buscar producto o lote')).toHaveValue('ABC');
        rerender(<Page {...baseProps} filters={withSearch('AB')} />);
        expect(screen.getByLabelText('Buscar producto o lote')).toHaveValue('ABC');

        act(() => void vi.advanceTimersByTime(300));
        expect(router.get).toHaveBeenCalledTimes(3);
    });

    it('does not search again for the text that is already applied', () => {
        render(<Page {...baseProps} filters={{ ...baseProps.filters, search: 'A4B' }} />);

        act(() => void vi.advanceTimersByTime(1000));

        expect(router.get).not.toHaveBeenCalled();
    });

    it('drops the search when the box is emptied', () => {
        render(<Page {...baseProps} filters={{ ...baseProps.filters, search: 'A4B' }} />);

        type('');
        act(() => void vi.advanceTimersByTime(300));

        expect(router.get).toHaveBeenCalledWith('/batches/expiring', expect.not.objectContaining({ search: expect.anything() }), expect.anything());
    });
});
