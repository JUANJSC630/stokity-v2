import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { RoleBadge } from '../user-meta';

describe('RoleBadge', () => {
    it('shows the name of a custom role instead of the legacy column', () => {
        render(<RoleBadge role="encargado" roleNames={['Auditor de ventas']} />);

        expect(screen.getByText('Auditor de ventas')).toBeInTheDocument();
        expect(screen.queryByText('Encargado')).not.toBeInTheDocument();
    });

    it('keeps the neutral tone for a custom role', () => {
        render(<RoleBadge role="encargado" roleNames={['Auditor de ventas']} />);

        expect(screen.getByText('Auditor de ventas').className).toContain('bg-muted');
    });

    it('keeps the colour of a system role', () => {
        render(<RoleBadge role="vendedor" roleNames={['Vendedor']} />);

        expect(screen.getByText('Vendedor').className).toContain('bg-amber-50');
    });

    it('falls back to the legacy label when the user has no role row', () => {
        render(<RoleBadge role="vendedor" roleNames={[]} />);

        expect(screen.getByText('Vendedor')).toBeInTheDocument();
    });

    it('shows every role of a user with two roles', () => {
        render(<RoleBadge role="encargado" roleNames={['Vendedor', 'Auditor de ventas']} />);

        expect(screen.getByText('Vendedor').className).toContain('bg-amber-50');
        expect(screen.getByText('Auditor de ventas').className).toContain('bg-muted');
    });

    it('falls back to the legacy label when the roles are not sent', () => {
        render(<RoleBadge role="administrador" />);

        expect(screen.getByText('Administrador')).toBeInTheDocument();
    });
});
