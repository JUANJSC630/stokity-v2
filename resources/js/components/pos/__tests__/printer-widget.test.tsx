import type { PrinterState } from '@/hooks/use-printer';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { PrinterWidget } from '../printer-widget';

const printer = (state: Partial<PrinterState>) =>
    ({
        status: 'connected',
        printers: ['POS-58', 'PDF'],
        selectedPrinter: '',
        connect: vi.fn(),
        setSelectedPrinter: vi.fn(),
        ...state,
    }) as PrinterState;

describe('PrinterWidget', () => {
    it('asks to choose a printer while none is chosen, since nothing prints until then', () => {
        render(<PrinterWidget printer={printer({})} />);

        expect(screen.getByRole('button', { name: 'Configurar impresora' })).toHaveTextContent('Elige impresora');
    });

    it('names the chosen printer', () => {
        render(<PrinterWidget printer={printer({ selectedPrinter: 'POS-58' })} />);

        expect(screen.getByRole('button', { name: 'Configurar impresora' })).toHaveTextContent('POS-58');
    });
});
