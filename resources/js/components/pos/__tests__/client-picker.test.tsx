import { fireEvent, render, screen } from '@testing-library/react';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import { ClientPicker } from '../client-picker';

const clients = [
    { id: 1, name: 'Consumidor Final', document: '222222222' },
    { id: 2, name: 'Ana María Gómez', document: '1000200300', phone: '300 123 4567' },
    { id: 3, name: 'Droguería Ñame', document: '900.100.200-1' },
];

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
});

function open(onChange = vi.fn(), list = clients) {
    render(<ClientPicker clients={list} value="1" onChange={onChange} />);
    const input = screen.getByRole('combobox', { name: 'Cliente' });
    fireEvent.focus(input);
    return { input, onChange };
}

describe('ClientPicker', () => {
    it('shows the current client and has an accessible name', () => {
        expect(open().input).toHaveValue('Consumidor Final');
    });

    it.each([
        ['the last name', 'gomez'],
        ['words in any order', 'gomez ana'],
        ['the document', '1000200'],
        ['the phone, without its spaces', '3001234'],
    ])('finds a client by %s', (_, query) => {
        const { input } = open();

        fireEvent.change(input, { target: { value: query } });

        expect(screen.getAllByRole('option').map((option) => option.textContent)).toEqual(['Ana María Gómez1000200300']);
    });

    it('chooses the highlighted client with Enter', () => {
        const { input, onChange } = open();
        fireEvent.change(input, { target: { value: '900100200' } });

        fireEvent.keyDown(input, { key: 'ArrowDown' });
        fireEvent.keyDown(input, { key: 'Enter' });

        expect(onChange).toHaveBeenCalledWith('3');
    });

    it('says when nobody matches', () => {
        const { input } = open();

        fireEvent.change(input, { target: { value: 'zzz' } });

        expect(screen.getByText('Ningún cliente coincide')).toBeInTheDocument();
    });

    it('draws only the first clients of a long list and says there are more', async () => {
        open(
            vi.fn(),
            Array.from({ length: 60 }, (_, index) => ({ id: index + 1, name: `Cliente ${index + 1}`, document: '' })),
        );

        expect(await screen.findAllByRole('option')).toHaveLength(50);
        expect(screen.getByText('Hay 10 más: escribe para encontrarlos')).toBeInTheDocument();
    });
});
