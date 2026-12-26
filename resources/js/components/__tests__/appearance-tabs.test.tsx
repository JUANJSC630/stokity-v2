import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import AppearanceToggleTab from '../appearance-tabs';

vi.mock('@/hooks/use-appearance', () => ({ useAppearance: () => ({ appearance: 'system', updateAppearance: vi.fn() }) }));

describe('AppearanceToggleTab', () => {
    it('names the themes in Spanish', () => {
        render(<AppearanceToggleTab />);

        expect(screen.getAllByRole('button').map((button) => button.textContent)).toEqual(['Claro', 'Oscuro', 'Sistema']);
    });
});
