import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { CartLine, quantityError } from '../cart-line';
import { CashTender } from '../cash-tender';

const product = (overrides: Record<string, unknown> = {}) => ({
    id: 1,
    name: 'Collar Luna',
    code: 'COL-1',
    sale_price: 45000,
    tax: 0,
    stock: 5,
    type: 'producto',
    ...overrides,
});

function line(overrides: Record<string, unknown> = {}, quantity = 2) {
    const handlers = { onDecrease: vi.fn(), onIncrease: vi.fn(), onTypeQuantity: vi.fn(), onRemove: vi.fn(), onValidityChange: vi.fn() };
    render(
        <ul>
            <CartLine item={{ product: product(overrides) as never, quantity, subtotal: quantity * 45000 }} {...handlers} />
        </ul>,
    );
    return handlers;
}

describe('CartLine', () => {
    it('shows the list price struck out and the percentage when the product has a promotion', () => {
        line({ sale_price: 40500, list_price: 45000, discount_percent: 10 });

        expect(screen.getByText(/45\.000/, { selector: 's' })).toBeInTheDocument();
        expect(screen.getByText('−10 %')).toBeInTheDocument();
        expect(screen.getByText(/40\.500 c\/u/)).toBeInTheDocument();
    });

    it('shows no promotion marks without one', () => {
        line();

        expect(screen.queryByText(/%/)).not.toBeInTheDocument();
    });

    it('says why a box cannot be sold instead of only disabling it', () => {
        const box = { id: 4, name: 'Caja x 28', units: 28 };
        render(
            <ul>
                <CartLine
                    item={{
                        product: product({ stock: 12, presentations: [box, { id: 5, name: 'Blíster x 10', units: 10 }] }) as never,
                        quantity: 1,
                        subtotal: 45000,
                    }}
                    onDecrease={vi.fn()}
                    onIncrease={vi.fn()}
                    onTypeQuantity={vi.fn()}
                    onRemove={vi.fn()}
                    onSellBox={vi.fn()}
                />
            </ul>,
        );

        expect(screen.getByRole('button', { name: /Vender Caja x 28/ })).toBeDisabled();
        expect(screen.getByRole('button', { name: /Vender Caja x 28/ })).toHaveAccessibleDescription(
            'Solo hay 12 unidades: no alcanza para Caja x 28.',
        );
        expect(screen.getByRole('button', { name: /Vender Blíster x 10/ })).toBeEnabled();
    });

    it('shows the name, the unit price and the subtotal', () => {
        line();

        expect(screen.getByText('Collar Luna')).toBeInTheDocument();
        expect(screen.getByText(/\$\s45\.000 c\/u/)).toBeInTheDocument();
        expect(screen.getByText(/^\$\s90\.000$/)).toBeInTheDocument();
    });

    it('reports each action', () => {
        const handlers = line();

        fireEvent.click(screen.getByLabelText('Disminuir cantidad de Collar Luna'));
        fireEvent.click(screen.getByLabelText('Aumentar cantidad de Collar Luna'));
        fireEvent.click(screen.getByLabelText('Eliminar Collar Luna del carrito'));

        expect(handlers.onDecrease).toHaveBeenCalledTimes(1);
        expect(handlers.onIncrease).toHaveBeenCalledTimes(1);
        expect(handlers.onRemove).toHaveBeenCalledTimes(1);
    });

    it('reports a typed quantity only when it is a valid number from 1', () => {
        const handlers = line();
        const box = screen.getByLabelText('Cantidad de Collar Luna');

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '4' } });
        fireEvent.change(box, { target: { value: '0' } });
        fireEvent.change(box, { target: { value: '' } });

        expect(handlers.onTypeQuantity).toHaveBeenCalledTimes(1);
        expect(handlers.onTypeQuantity).toHaveBeenCalledWith(4);
    });

    it('disables "more" at the stock of a product but never for a service', () => {
        line({}, 5);
        expect(screen.getByLabelText('Aumentar cantidad de Collar Luna')).toBeDisabled();
    });

    it('lets a service grow past any stock', () => {
        line({ type: 'servicio', stock: 0 }, 9);
        expect(screen.getByLabelText('Aumentar cantidad de Collar Luna')).toBeEnabled();
    });
});

function tender(overrides: Partial<React.ComponentProps<typeof CashTender>> = {}) {
    const props = {
        total: 45000,
        amountPaid: 0,
        amountDisplay: '',
        onAmountTyped: vi.fn(),
        onExact: vi.fn(),
        onBill: vi.fn(),
        change: 0,
        ...overrides,
    };
    render(<CashTender {...props} />);
    return props;
}

describe('CartLine presentations', () => {
    const boxes = [
        { id: 1, name: 'Caja x3', units: 3, barcode: null },
        { id: 2, name: 'Caja x10', units: 10, barcode: null },
    ];

    function boxLine(overrides: Record<string, unknown>, withHandler = true, quantity = 1) {
        const onSellBox = vi.fn();
        render(
            <ul>
                <CartLine
                    item={{ product: product({ presentations: boxes, ...overrides }) as never, quantity, subtotal: 45000 * quantity }}
                    onDecrease={vi.fn()}
                    onIncrease={vi.fn()}
                    onTypeQuantity={vi.fn()}
                    onRemove={vi.fn()}
                    onSellBox={withHandler ? onSellBox : undefined}
                />
            </ul>,
        );
        return onSellBox;
    }

    it('turns the line into exactly one box and shows what the box costs', () => {
        const onSellBox = boxLine({ stock: 5 });
        const box = screen.getByRole('button', { name: /^Vender Caja x3 \(3 unidades\) de Collar Luna/ });

        expect(box).toHaveTextContent('Caja x3');
        expect(box).toHaveTextContent('$ 135.000');
        fireEvent.click(box);

        expect(onSellBox).toHaveBeenCalledWith(3);
        expect(screen.getByRole('button', { name: /^Vender Caja x10/ })).toBeDisabled();
    });

    it('disables the box the line already holds, but keeps a smaller box available', () => {
        const onSellBox = boxLine({ stock: 20 }, true, 10);

        expect(screen.getByRole('button', { name: /^Vender Caja x10/ })).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: /^Vender Caja x3/ }));
        expect(onSellBox).toHaveBeenCalledWith(3);
    });

    it('shows no box buttons for a service or without the handler', () => {
        boxLine({ type: 'servicio' });
        expect(screen.queryByRole('button', { name: /Vender Caja/ })).not.toBeInTheDocument();
    });
});

describe('CashTender', () => {
    it('reports typing, the exact button and the suggested bills', () => {
        const props = tender();

        fireEvent.change(screen.getByLabelText('Recibido:'), { target: { value: '50000' } });
        fireEvent.click(screen.getByRole('button', { name: /Pago exacto de \$\s45\.000/ }));
        fireEvent.click(screen.getByRole('button', { name: '50.000' }));

        expect(props.onAmountTyped).toHaveBeenCalledWith('50000');
        expect(props.onExact).toHaveBeenCalledTimes(1);
        expect(props.onBill).toHaveBeenCalledWith(50000);
    });

    it('shows nothing about change or shortfall before anything is typed', () => {
        tender();

        expect(screen.queryByText('Cambio:')).not.toBeInTheDocument();
        expect(screen.queryByText('Faltan:')).not.toBeInTheDocument();
    });

    it('shows the change when the cash covers the total', () => {
        tender({ amountPaid: 50000, change: 5000 });

        expect(screen.getByText('Cambio:').parentElement?.textContent?.replace(/\s/g, ' ')).toContain('$ 5.000');
        expect(screen.queryByText('Faltan:')).not.toBeInTheDocument();
    });

    it('shows what is still missing when the cash does not cover the total', () => {
        tender({ amountPaid: 40000 });

        expect(screen.getByText('Faltan:').parentElement?.textContent?.replace(/\s/g, ' ')).toContain('$ 5.000');
        expect(screen.queryByText('Cambio:')).not.toBeInTheDocument();
    });

    it('does not claim change for a zero total', () => {
        tender({ total: 0, amountPaid: 10000 });

        expect(screen.queryByText('Cambio:')).not.toBeInTheDocument();
    });
});

describe('CartLine quantity box', () => {
    const box = () => screen.getByLabelText('Cantidad de Collar Luna');

    it('can be emptied while typing a new number, and only the finished number reaches the cart', () => {
        const handlers = line({ stock: 50 }, 4);

        fireEvent.focus(box());
        fireEvent.change(box(), { target: { value: '' } });
        expect(box()).toHaveValue('');
        expect(box()).toHaveAttribute('aria-invalid', 'true');
        expect(screen.getByRole('alert')).toHaveTextContent('Escribe la cantidad. Corrígela para poder cobrar, o pulsa Esc para dejar 4.');
        expect(handlers.onValidityChange).toHaveBeenLastCalledWith(false);

        fireEvent.change(box(), { target: { value: '1' } });
        fireEvent.change(box(), { target: { value: '12' } });

        expect(box()).toHaveValue('12');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(handlers.onTypeQuantity).toHaveBeenNthCalledWith(1, 1);
        expect(handlers.onTypeQuantity).toHaveBeenNthCalledWith(2, 12);
        expect(handlers.onValidityChange).toHaveBeenLastCalledWith(true);
    });

    it('refuses more than the stock with a message instead of silently cutting it', () => {
        const handlers = line({ stock: 5 }, 4);

        fireEvent.focus(box());
        fireEvent.change(box(), { target: { value: '40' } });

        expect(box()).toHaveValue('40');
        expect(screen.getByRole('alert')).toHaveTextContent('Solo hay 5 disponibles. Corrígela para poder cobrar, o pulsa Esc para dejar 4.');
        expect(handlers.onTypeQuantity).not.toHaveBeenCalled();
        expect(handlers.onValidityChange).toHaveBeenLastCalledWith(false);
    });

    it('keeps an invalid quantity in red after leaving the box, so a click elsewhere never changes it silently', () => {
        const handlers = line({ stock: 5 }, 4);

        fireEvent.focus(box());
        fireEvent.change(box(), { target: { value: '9' } });
        fireEvent.blur(box());
        fireEvent.focus(box());

        expect(box()).toHaveValue('9');
        expect(screen.getByRole('alert')).toHaveTextContent('Solo hay 5 disponibles');
        expect(handlers.onValidityChange).toHaveBeenLastCalledWith(false);
    });

    it('goes back to the quantity in the cart with Escape', () => {
        const handlers = line({ stock: 5 }, 4);

        box().focus();
        fireEvent.focus(box());
        fireEvent.change(box(), { target: { value: '' } });
        fireEvent.keyDown(box(), { key: 'Escape' });

        expect(box()).toHaveValue('4');
        expect(box()).not.toHaveFocus();
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(handlers.onValidityChange).toHaveBeenLastCalledWith(true);
    });

    it('drops what was typed when a button sets the quantity', () => {
        const handlers = line({ stock: 5 }, 4);

        fireEvent.focus(box());
        fireEvent.change(box(), { target: { value: '' } });
        fireEvent.click(screen.getByLabelText('Disminuir cantidad de Collar Luna'));

        expect(handlers.onDecrease).toHaveBeenCalledTimes(1);
        expect(box()).toHaveValue('4');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(handlers.onValidityChange).toHaveBeenLastCalledWith(true);
    });

    it('keeps only digits', () => {
        const handlers = line({ stock: 50 }, 2);

        fireEvent.focus(box());
        fireEvent.change(box(), { target: { value: '1a2-' } });

        expect(box()).toHaveValue('12');
        expect(handlers.onTypeQuantity).toHaveBeenLastCalledWith(12);
    });

    it('lets a service take any quantity', () => {
        const handlers = line({ type: 'servicio', stock: 0 }, 1);

        fireEvent.focus(box());
        fireEvent.change(box(), { target: { value: '250' } });

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(handlers.onTypeQuantity).toHaveBeenLastCalledWith(250);
    });

    it('finishes with Enter only when the quantity is valid', () => {
        line({ stock: 5 }, 3);

        box().focus();
        fireEvent.focus(box());
        fireEvent.change(box(), { target: { value: '' } });
        fireEvent.keyDown(box(), { key: 'Enter' });
        expect(box()).toHaveFocus();

        fireEvent.change(box(), { target: { value: '5' } });
        fireEvent.keyDown(box(), { key: 'Enter' });
        expect(box()).not.toHaveFocus();
    });

    it('explains each invalid quantity', () => {
        expect(quantityError('', 5)).toBe('Escribe la cantidad');
        expect(quantityError('0', 5)).toBe('La cantidad mínima es 1');
        expect(quantityError('6', 5)).toBe('Solo hay 5 disponibles');
        expect(quantityError('2', 1)).toBe('Solo hay 1 disponible');
        expect(quantityError('5', 5)).toBeNull();
        expect(quantityError('999', null)).toBeNull();
    });
});
