import { CartLine, cleanQuantityDraft } from '@/components/pos/cart-line';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { describe, expect, it } from 'vitest';

const product = { id: 1, name: 'Ibuprofeno 400', sale_price: 1300, stock: 56, tax: 0, type: 'producto' } as never;

function Line() {
    const [quantity, setQuantity] = useState(1);

    return (
        <CartLine
            item={{ product, quantity, subtotal: quantity * 1300 }}
            onDecrease={() => {}}
            onIncrease={() => {}}
            onTypeQuantity={setQuantity}
            onRemove={() => {}}
        />
    );
}

describe('quantity box: decimals', () => {
    it('does not turn 2.5 into 25 without saying anything', async () => {
        const user = userEvent.setup();
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        await user.clear(box);
        await user.type(box, '2.5');
        await user.tab();

        expect(box.value).toBe('2.5');
        expect(screen.getByRole('alert')).toHaveTextContent('La cantidad debe ser un número entero, sin decimales');
        expect(box).toHaveAttribute('aria-invalid', 'true');
    });

    it.each(['2,5', '.5', '3.', '1.0'])('also refuses %s and keeps the quantity of the cart', (typed) => {
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: typed } });

        expect(box.value).toBe(typed);
        expect(screen.getByRole('alert')).toHaveTextContent('sin decimales');
        expect(screen.getByRole('alert')).toHaveTextContent('para dejar 1');
    });

    it('goes back to the cart quantity with Escape', () => {
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '2.5' } });
        fireEvent.keyDown(box, { key: 'Escape' });

        expect(box.value).toBe('1');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('accepts the whole number once the decimal part is erased', () => {
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '2.5' } });
        fireEvent.change(box, { target: { value: '2' } });

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        fireEvent.blur(box);
        expect(box.value).toBe('2');
    });

    it('says a minus sign is not allowed instead of dropping it', () => {
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '-3' } });

        expect(box.value).toBe('-3');
        expect(screen.getByRole('alert')).toHaveTextContent('La cantidad no puede ser negativa');
    });

    it('still leaves letters out', () => {
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '1a2' } });

        expect(box.value).toBe('12');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('stops at six digits, as before', () => {
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '12345678' } });

        expect(box.value).toBe('123456');
    });

    it('counts only the digits toward the limit, so a decimal point still gets its warning', () => {
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '1234567.5' } });

        expect(box.value).toBe('123456.');
        expect(screen.getByRole('alert')).toHaveTextContent('sin decimales');
    });
});

describe('cleanQuantityDraft', () => {
    it.each([
        ['1,000', '1000'],
        ['1.000', '1000'],
        ['12.345', '12345'],
        ['1.000.000', '100000'],
        ['5-', '5'],
        ['5-6', '56'],
        ['-3', '-3'],
        ['--3', '-3'],
        ['1.,2', '1.2'],
        ['1,,5', '1,5'],
        ['12 uds', '12'],
        ['2.5', '2.5'],
        ['2,5', '2,5'],
        ['12,34', '12,34'],
        ['', ''],
    ])('turns %j into %j', (typed, kept) => {
        expect(cleanQuantityDraft(typed)).toBe(kept);
    });

    it('takes a pasted 1,000 as one thousand instead of blocking the sale with a decimals message', () => {
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '1,000' } });

        expect(screen.getByRole('alert')).toHaveTextContent('Solo hay 56 disponibles');
        expect(screen.getByRole('alert')).not.toHaveTextContent('decimales');
    });

    it('drops a scanner suffix such as a trailing minus', () => {
        render(<Line />);
        const box = screen.getByLabelText('Cantidad de Ibuprofeno 400') as HTMLInputElement;

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '5-' } });

        expect(box.value).toBe('5');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
});
