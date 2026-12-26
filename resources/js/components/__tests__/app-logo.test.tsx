import { usePage } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import AppLogo from '../app-logo';

vi.mock('@inertiajs/react', () => ({ usePage: vi.fn() }));

function mockAuth(role: string, roleName: string | null) {
    vi.mocked(usePage).mockReturnValue({
        props: { auth: { user: { role }, roleName, permissions: [] }, business: { name: 'Acme', logo_url: '/logo.png' } },
    } as unknown as ReturnType<typeof usePage>);
}

describe('AppLogo', () => {
    it('shows the real name of a custom role, not the legacy one it is stored under', () => {
        mockAuth('encargado', 'Cajero mostrador');
        render(<AppLogo showRole />);

        expect(screen.getByText('Cajero mostrador')).toBeInTheDocument();
        expect(screen.queryByText('Encargado')).not.toBeInTheDocument();
    });

    it('falls back to the legacy role of a user without a role assigned', () => {
        mockAuth('vendedor', null);
        render(<AppLogo showRole />);

        expect(screen.getByText('Vendedor')).toBeInTheDocument();
    });
});
