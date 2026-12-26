import { HoldToConfirm } from '@/components/ui/arc/hold-to-confirm';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { render, screen } from '@testing-library/react';
import { beforeAll, describe, expect, it, vi } from 'vitest';

beforeAll(() => {
    vi.stubGlobal(
        'matchMedia',
        vi.fn(() => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn() })),
    );
});

describe('texts only a screen reader says', () => {
    it('names the close button of a dialog', () => {
        render(
            <Dialog open>
                <DialogContent>
                    <DialogTitle>Título</DialogTitle>
                    <DialogDescription>Texto</DialogDescription>
                </DialogContent>
            </Dialog>,
        );
        expect(screen.getByRole('button', { name: 'Cerrar ventana' })).toBeInTheDocument();
    });

    it('names the close button of a sheet', () => {
        render(
            <Sheet open>
                <SheetContent>
                    <SheetTitle>Título</SheetTitle>
                    <SheetDescription>Texto</SheetDescription>
                </SheetContent>
            </Sheet>,
        );
        expect(screen.getByRole('button', { name: 'Cerrar ventana' })).toBeInTheDocument();
    });

    it('explains how to hold to confirm', () => {
        render(<HoldToConfirm label="Eliminar" confirmedLabel="Eliminado" onConfirm={vi.fn()} />);
        expect(screen.getByRole('button')).toHaveAccessibleDescription(/^Mantén pulsado 1,2 segundos para confirmar/);
    });
});
