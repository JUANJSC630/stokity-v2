import { scan } from '@/tests/scan-button-mock';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { SearchField } from '../search-field';

vi.mock('@/components/scanner/scan-button', async () => ({ ScanButton: (await import('@/tests/scan-button-mock')).ScanButton }));

const setup = (overrides: Partial<React.ComponentProps<typeof SearchField>> = {}) => {
    const props: React.ComponentProps<typeof SearchField> = {
        id: 'q',
        label: 'Buscar cosas',
        placeholder: 'Buscar...',
        value: '',
        onChange: vi.fn(),
        onSubmit: vi.fn(),
        ...overrides,
    };
    render(<SearchField {...props} />);
    return props;
};

beforeEach(() => vi.clearAllMocks());

describe('SearchField', () => {
    it('has no camera button unless the screen asks for one', () => {
        setup();

        expect(screen.queryByRole('button', { name: /cámara/ })).not.toBeInTheDocument();
        expect(screen.getByRole('search')).toBeInTheDocument();
    });

    it('types, clears and submits as before', () => {
        const props = setup({ value: 'abc' });

        fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'abcd' } });
        fireEvent.click(screen.getByRole('button', { name: 'Borrar búsqueda' }));
        fireEvent.submit(screen.getByRole('search'));

        expect(props.onChange).toHaveBeenNthCalledWith(1, 'abcd');
        expect(props.onChange).toHaveBeenNthCalledWith(2, '');
        expect(props.onSubmit).toHaveBeenCalledTimes(1);
    });

    it('draws the camera button beside the box and hands over the code read', () => {
        const onScan = vi.fn();
        setup({ onScan, scanLabel: 'Buscar una cosa con la cámara' });

        const answer = scan('Buscar una cosa con la cámara', '7701234567890');

        expect(screen.getByRole('search')).toBeInTheDocument();
        expect(onScan).toHaveBeenCalledWith('7701234567890');
        expect(answer).toEqual({ kind: 'ok', text: '7701234567890' });
    });

    it('has a default name for the camera button', () => {
        setup({ onScan: vi.fn() });

        expect(screen.getByRole('button', { name: 'Buscar con la cámara' })).toBeInTheDocument();
    });
});
