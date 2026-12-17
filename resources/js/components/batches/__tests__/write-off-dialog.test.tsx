import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { WriteOffDialog } from '../write-off-dialog';

const form = vi.hoisted(() => ({
    data: { quantity: '', reason: '', destination: '', notes: '' } as Record<string, string>,
    errors: {} as Record<string, string>,
    processing: false,
    setData: vi.fn(),
    post: vi.fn(),
    reset: vi.fn(),
    clearErrors: vi.fn(),
    transform: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({ useForm: () => form }));

const lot = { id: 7, batch_number: 'A45', remaining: 12, expired: true };

beforeEach(() => {
    vi.clearAllMocks();
    form.data = { quantity: '', reason: '', destination: '', notes: '' };
    form.errors = {};
    form.processing = false;
});

describe('WriteOffDialog', () => {
    it('is closed without a lot', () => {
        render(<WriteOffDialog lot={null} onClose={vi.fn()} />);

        expect(screen.queryByText(/Dar de baja · lote/)).not.toBeInTheDocument();
    });

    it('pre-selects "Vencido" for an expired lot and sends it unless another reason is picked', () => {
        render(<WriteOffDialog lot={lot} onClose={vi.fn()} />);

        expect(screen.getByRole('radio', { name: 'Vencido' })).toHaveAttribute('aria-checked', 'true');
        fireEvent.click(screen.getByRole('button', { name: 'Dar de baja' }));

        const transform = form.transform.mock.calls[0][0] as (data: Record<string, string>) => Record<string, string>;
        expect(transform({ quantity: '3', reason: '', destination: 'write_off', notes: '' }).reason).toBe('expired');
        expect(transform({ quantity: '3', reason: 'damaged', destination: 'write_off', notes: '' }).reason).toBe('damaged');
        expect(form.post).toHaveBeenCalledWith('/batches/7/write-off', expect.objectContaining({ preserveScroll: true }));
    });

    it('fills the whole lot with one tap and picks reason and destination', () => {
        render(<WriteOffDialog lot={{ ...lot, expired: false }} onClose={vi.fn()} />);

        expect(screen.getByRole('radio', { name: 'Vencido' })).toHaveAttribute('aria-checked', 'false');
        fireEvent.click(screen.getByRole('button', { name: 'Todo el lote (12)' }));
        fireEvent.click(screen.getByRole('radio', { name: 'Dañado' }));
        fireEvent.click(screen.getByRole('radio', { name: 'Devolución al proveedor' }));

        expect(form.setData).toHaveBeenCalledWith('quantity', '12');
        expect(form.setData).toHaveBeenCalledWith('reason', 'damaged');
        expect(form.setData).toHaveBeenCalledWith('destination', 'supplier_return');
    });

    it('shows the server errors next to each field', () => {
        form.errors = { quantity: 'El lote A45 tiene 12 unidades.', destination: 'Elige a dónde van las unidades.' };
        render(<WriteOffDialog lot={lot} onClose={vi.fn()} />);

        expect(screen.getByText('El lote A45 tiene 12 unidades.')).toBeInTheDocument();
        expect(screen.getByText('Elige a dónde van las unidades.')).toBeInTheDocument();
    });

    it('clears the fields to empty values on close, not to the last submitted ones', () => {
        const onClose = vi.fn();
        render(<WriteOffDialog lot={lot} onClose={onClose} />);

        fireEvent.click(screen.getByRole('button', { name: 'Cancelar' }));

        expect(form.setData).toHaveBeenCalledWith({ quantity: '', reason: '', destination: '', notes: '' });
        expect(onClose).toHaveBeenCalled();
    });

    it('cannot be dismissed with Escape while the write-off is being saved', () => {
        form.processing = true;
        const onClose = vi.fn();
        render(<WriteOffDialog lot={lot} onClose={onClose} />);

        fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });

        expect(onClose).not.toHaveBeenCalled();
        form.processing = false;
    });
});
