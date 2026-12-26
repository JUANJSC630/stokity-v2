import { fireEvent, render, screen, within } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { PermissionMatrix, type PermissionsByModule } from '../permission-matrix';

const catalog: PermissionsByModule = {
    sales: {
        'sales.view': { module: 'sales', label: 'Ver ventas' },
        'sales.delete': { module: 'sales', label: 'Eliminar ventas', requires: ['sales.view'] },
        'sales.export': { module: 'sales', label: 'Exportar ventas', requires: ['sales.view', 'reports.view'] },
    },
    reports: {
        'reports.view': { module: 'reports', label: 'Ver reportes' },
        'reports.cost': { module: 'reports', label: 'Ver costos', type: 'field', requires: ['reports.view'] },
    },
};

function Harness({ initial = [], disabled = false }: { initial?: string[]; disabled?: boolean }) {
    const [selected, setSelected] = useState(new Set(initial));

    return (
        <>
            <PermissionMatrix permissionsByModule={catalog} selected={selected} onChange={setSelected} disabled={disabled} />
            <div data-testid="selected">{[...selected].sort().join(',')}</div>
        </>
    );
}

const header = (label: string) => within(screen.getByRole('heading', { name: new RegExp(label) })).getByRole('button');
const selected = () => screen.getByTestId('selected').textContent;
const phone = (width: number) => Object.defineProperty(window, 'innerWidth', { configurable: true, value: width });

beforeEach(() => phone(1024));
afterEach(() => phone(1024));

describe('PermissionMatrix', () => {
    it('groups permissions by module with a selected counter', () => {
        render(<Harness initial={['sales.view']} />);

        expect(header('Ventas')).toHaveTextContent('1/3');
        expect(header('Reportes')).toHaveTextContent('0/2');
    });

    it('shows every module open on large screens', () => {
        render(<Harness />);

        expect(header('Ventas')).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByLabelText('Ver ventas')).toBeInTheDocument();
    });

    it('starts with empty modules collapsed on phones and opens the ones that already hold a permission', () => {
        phone(390);
        render(<Harness initial={['reports.view']} />);

        expect(header('Ventas')).toHaveAttribute('aria-expanded', 'false');
        expect(screen.queryByLabelText('Ver ventas')).not.toBeInTheDocument();
        expect(header('Reportes')).toHaveAttribute('aria-expanded', 'true');
    });

    it('expands and collapses a module', () => {
        phone(390);
        render(<Harness />);

        fireEvent.click(header('Ventas'));
        expect(screen.getByLabelText('Ver ventas')).toBeInTheDocument();

        fireEvent.click(header('Ventas'));
        expect(screen.queryByLabelText('Ver ventas')).not.toBeInTheDocument();
    });

    it('checks the prerequisites of a permission', () => {
        render(<Harness />);

        fireEvent.click(screen.getByLabelText(/Eliminar ventas/));

        expect(selected()).toBe('sales.delete,sales.view');
    });

    it('says which prerequisites it checked along', () => {
        render(<Harness />);

        fireEvent.click(screen.getByLabelText('Exportar ventas'));

        expect(screen.getByRole('status')).toHaveTextContent('También se marcaron: Ver ventas, Ver reportes.');
        expect(screen.getByText('Lo necesita: Exportar ventas', { selector: '#permission-reports\\.view-hint' })).toBeInTheDocument();
    });

    it('keeps a prerequisite checked while something needs it, and says what to remove first', () => {
        render(<Harness initial={['sales.view', 'sales.delete']} />);

        fireEvent.click(screen.getByLabelText('Ver ventas'));

        expect(selected()).toBe('sales.delete,sales.view');
        expect(screen.getByLabelText('Ver ventas')).toBeChecked();
        expect(screen.getByRole('status')).toHaveTextContent('Sigue marcado porque lo necesita: Eliminar ventas. Quita eso primero.');
    });

    it('lets a prerequisite go once nothing needs it', () => {
        render(<Harness initial={['sales.view', 'sales.delete']} />);

        fireEvent.click(screen.getByLabelText('Eliminar ventas'));
        fireEvent.click(screen.getByLabelText('Ver ventas'));

        expect(selected()).toBe('');
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });

    it('does not lose a permission when its prerequisites are clicked one by one afterwards', () => {
        render(<Harness />);

        for (const label of ['Exportar ventas', 'Ver ventas', 'Ver reportes']) {
            fireEvent.click(screen.getByLabelText(label));
        }

        expect(selected()).toBe('reports.view,sales.export,sales.view');
    });

    it('selects a whole module together with prerequisites from other modules', () => {
        render(<Harness />);

        fireEvent.click(screen.getByRole('button', { name: 'Seleccionar todos los permisos de Ventas' }));

        expect(selected()).toBe('reports.view,sales.delete,sales.export,sales.view');
    });

    it('clears a whole module, except what another module still needs', () => {
        render(<Harness initial={['reports.view', 'reports.cost', 'sales.view', 'sales.export']} />);

        fireEvent.click(screen.getByRole('button', { name: 'Quitar todos los permisos de Reportes' }));

        expect(selected()).toBe('reports.view,sales.export,sales.view');
        expect(screen.getByRole('status')).toHaveTextContent('Siguen marcados porque otros permisos los necesitan: Ver reportes.');
    });

    it('clears a module nothing else depends on', () => {
        render(<Harness initial={['sales.view', 'sales.delete', 'sales.export', 'reports.view']} />);

        fireEvent.click(screen.getByRole('button', { name: 'Quitar todos los permisos de Ventas' }));

        expect(selected()).toBe('reports.view');
    });

    it('explains a missing prerequisite of a loaded role by its name', () => {
        render(<Harness initial={['sales.export']} />);

        expect(screen.getByText('Falta: Ver ventas, Ver reportes. Se agrega al guardar.')).toBeInTheDocument();
    });

    it('does not change anything when disabled', () => {
        render(<Harness disabled />);

        expect(screen.getByLabelText('Ver ventas')).toBeDisabled();
        expect(
            within(header('Ventas').closest('section') as HTMLElement).getByRole('button', {
                name: /Seleccionar todos/,
            }),
        ).toBeDisabled();
    });
});
