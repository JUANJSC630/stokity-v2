import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { ControlFlagsFields, ControlPills, emptyControlFlags } from '../control-flags';

describe('ControlPills', () => {
    it('shows one tag per flag', () => {
        render(<ControlPills control={{ requires_prescription: true, is_controlled: true }} />);

        expect(screen.getByText('Fórmula médica')).toBeInTheDocument();
        expect(screen.getByText('Control especial')).toBeInTheDocument();
    });

    it('renders nothing without flags or while the module is off', () => {
        const { container: off } = render(<ControlPills control={undefined} />);
        const { container: none } = render(<ControlPills control={{ requires_prescription: false, is_controlled: false }} />);

        expect(off).toBeEmptyDOMElement();
        expect(none).toBeEmptyDOMElement();
    });
});

describe('ControlFlagsFields', () => {
    it('reports each switch', () => {
        const onChange = vi.fn();
        render(<ControlFlagsFields data={emptyControlFlags()} errors={{}} onChange={onChange} />);

        fireEvent.click(screen.getByRole('switch', { name: 'Este producto es de control especial' }));

        expect(onChange).toHaveBeenCalledWith('is_controlled', true);
    });

    it('starts from the stored flags', () => {
        expect(emptyControlFlags({ requires_prescription: true })).toEqual({ requires_prescription: true, is_controlled: false });
        expect(emptyControlFlags(null)).toEqual({ requires_prescription: false, is_controlled: false });
    });
});
