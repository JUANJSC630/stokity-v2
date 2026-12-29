import { useState } from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { CurrencyInput } from '../currency-input';

describe('CurrencyInput', () => {
    it('renders with placeholder "0" by default', () => {
        render(<CurrencyInput />);
        const input = screen.getByPlaceholderText('0');
        expect(input).toBeInTheDocument();
    });

    it('displays formatted value (123000 → "123.000")', () => {
        render(<CurrencyInput value={123000} />);
        const input = screen.getByDisplayValue('123.000');
        expect(input).toBeInTheDocument();
    });

    it('displays empty string for value 0', () => {
        render(<CurrencyInput value={0} />);
        const input = screen.getByPlaceholderText('0');
        expect(input).toHaveValue('');
    });

    it('calls onChange with parsed integer', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();

        render(<CurrencyInput value={0} onChange={onChange} />);
        const input = screen.getByPlaceholderText('0');

        await user.click(input);
        await user.type(input, '5000');

        // onChange should have been called with numeric values
        expect(onChange).toHaveBeenCalled();
        const lastCall = onChange.mock.calls[onChange.mock.calls.length - 1];
        expect(typeof lastCall[0]).toBe('number');
    });

    it('renders as type="text" with inputMode="numeric"', () => {
        render(<CurrencyInput />);
        const input = screen.getByPlaceholderText('0');
        expect(input).toHaveAttribute('type', 'text');
        expect(input).toHaveAttribute('inputMode', 'numeric');
    });

    it('accepts a custom placeholder', () => {
        render(<CurrencyInput placeholder="Monto" />);
        const input = screen.getByPlaceholderText('Monto');
        expect(input).toBeInTheDocument();
    });

    it('applies custom className', () => {
        render(<CurrencyInput className="custom-class" />);
        const input = screen.getByPlaceholderText('0');
        expect(input.className).toContain('custom-class');
    });

    it('handles string value prop', () => {
        render(<CurrencyInput value="50000" />);
        const input = screen.getByDisplayValue('50.000');
        expect(input).toBeInTheDocument();
    });

    it('handles null value prop', () => {
        render(<CurrencyInput value={null} />);
        const input = screen.getByPlaceholderText('0');
        expect(input).toHaveValue('');
    });

    it('refuses a minus sign with a visible notice instead of turning -5 into 5', () => {
        const onChange = vi.fn();

        render(<CurrencyInput value={0} onChange={onChange} />);
        const input = screen.getByPlaceholderText('0');

        fireEvent.change(input, { target: { value: '-5' } });

        expect(screen.getByRole('status')).toHaveTextContent('No se permiten valores negativos.');
        expect(input).toHaveAttribute('aria-invalid', 'true');
        expect(input).toHaveValue('');
        expect(onChange).not.toHaveBeenCalled();
    });

    it('keeps the notice while valid digits follow the refused minus, and clears it on blur', async () => {
        const user = userEvent.setup();
        const onChange = vi.fn();

        render(<CurrencyInput value={0} onChange={onChange} />);
        const input = screen.getByPlaceholderText('0');

        await user.click(input);
        await user.type(input, '-5');

        expect(onChange).toHaveBeenLastCalledWith(5);
        expect(screen.getByRole('status')).toHaveTextContent('No se permiten valores negativos.');
        expect(input).toHaveAttribute('aria-invalid', 'true');

        await user.type(input, '00');
        expect(screen.getByRole('status')).toBeInTheDocument();
        expect(input).toHaveAttribute('aria-invalid', 'true');

        await user.tab();
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
        expect(input).not.toHaveAttribute('aria-invalid', 'true');
    });

    it('does not select the text on focus when something was already typed (the next key would overwrite it)', () => {
        const frames: FrameRequestCallback[] = [];
        vi.stubGlobal('requestAnimationFrame', (callback: FrameRequestCallback) => frames.push(callback));
        const Harness = () => {
            const [value, setValue] = useState(0);

            return <CurrencyInput value={value} onChange={setValue} />;
        };

        render(<Harness />);
        const input = screen.getByPlaceholderText('0') as HTMLInputElement;

        fireEvent.focus(input);
        fireEvent.change(input, { target: { value: '1' } });
        frames.forEach((callback) => callback(0));

        expect(input.selectionStart).toBe(input.selectionEnd);
        vi.unstubAllGlobals();
    });

    it('still selects the whole amount on focus when nothing was typed', () => {
        const frames: FrameRequestCallback[] = [];
        vi.stubGlobal('requestAnimationFrame', (callback: FrameRequestCallback) => frames.push(callback));

        render(<CurrencyInput value={5000} />);
        const input = screen.getByDisplayValue('5.000') as HTMLInputElement;

        fireEvent.focus(input);
        frames.forEach((callback) => callback(0));

        expect(input.selectionStart).toBe(0);
        expect(input.selectionEnd).toBe(input.value.length);
        vi.unstubAllGlobals();
    });
});
