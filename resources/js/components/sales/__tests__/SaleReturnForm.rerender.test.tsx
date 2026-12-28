import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import SaleReturnForm from '../SaleReturnForm';

vi.mock('@inertiajs/react', () => ({ router: { post: vi.fn() } }));
vi.mock('react-hot-toast', () => ({ default: { success: vi.fn(), error: vi.fn() } }));

const DUPLICATE = 'Esta devolución ya quedó registrada hace unos segundos. Si es otra unidad, espera medio minuto e inténtalo de nuevo.';

/** Like pages/sales/show.tsx: the array of products is rebuilt on every render of the page, and the page renders again whenever Inertia answers. */
function Page({ onReady, remaining = 3 }: { onReady: (controls: { rerender: () => void; toggle: () => void }) => void; remaining?: number }) {
    const [, setTick] = useState(0);
    const [open, setOpen] = useState(true);
    onReady({ rerender: () => setTick((t) => t + 1), toggle: () => setOpen((o) => !o) });

    return (
        <SaleReturnForm
            saleId={581}
            open={open}
            onClose={vi.fn()}
            products={[{ id: 1, name: 'Producto A', quantity: remaining, alreadyReturned: 0 }].map((p) => ({ ...p }))}
        />
    );
}

const controls = { rerender: () => {}, toggle: () => {} };
const ready = (next: typeof controls) => Object.assign(controls, next);

const rejectWith = (errors: Record<string, string>) =>
    vi.mocked(router.post).mockImplementation(((_url: string, _data: unknown, options: { onError?: (e: Record<string, string>) => void }) => {
        options.onError?.(errors);
    }) as never);

const submitTwo = () => {
    fireEvent.change(screen.getAllByRole('spinbutton')[0], { target: { value: '2' } });
    fireEvent.click(screen.getByRole('button', { name: 'Registrar devolución' }));
};

beforeEach(() => vi.clearAllMocks());

describe('SaleReturnForm when the page renders again', () => {
    it('keeps the message of the server after Inertia re-renders the page with the error', () => {
        rejectWith({ products: DUPLICATE });
        render(<Page onReady={ready} />);

        submitTwo();
        expect(screen.getByRole('alert')).toHaveTextContent(DUPLICATE);
        act(() => controls.rerender());

        expect(screen.getByRole('alert')).toHaveTextContent(DUPLICATE);
    });

    it('keeps what was typed while the page renders again', () => {
        render(<Page onReady={ready} />);

        fireEvent.change(screen.getAllByRole('spinbutton')[0], { target: { value: '2' } });
        act(() => controls.rerender());

        expect(screen.getAllByRole('spinbutton')[0]).toHaveValue(2);
    });

    it('starts clean again when it is closed and opened', () => {
        rejectWith({ products: DUPLICATE });
        render(<Page onReady={ready} />);
        submitTwo();

        act(() => controls.toggle());
        act(() => controls.toggle());

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(screen.getAllByRole('spinbutton')[0]).toHaveValue(0);
    });

    it('shows a failure of the server that is not a duplicate too', () => {
        rejectWith({ products: 'No se puede devolver más de lo vendido.' });
        render(<Page onReady={ready} />);

        submitTwo();
        act(() => controls.rerender());

        expect(screen.getByRole('alert')).toHaveTextContent('No se puede devolver más de lo vendido.');
    });
});
