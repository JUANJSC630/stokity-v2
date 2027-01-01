import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { CategoryChips } from '../category-chips';

const chips = ['Todas', 'Servicios', 'Antibióticos', 'Bebé'].map((label, index) => ({
    key: String(index),
    label,
    selected: index === 0,
    onSelect: vi.fn(),
}));

describe('CategoryChips', () => {
    it('is one scrollable row below 1536 px, so the results keep their width', () => {
        render(<CategoryChips chips={chips} />);

        const toolbar = screen.getByRole('toolbar', { name: 'Filtrar por categoría' });

        expect(toolbar.className).toContain('overflow-x-auto');
        expect(toolbar.className).not.toMatch(/(^|\s)(md|lg|xl):flex-wrap/);
        expect(toolbar.className).toContain('2xl:flex-wrap');
    });

    it('stays a single Tab stop moved with the arrows', () => {
        render(<CategoryChips chips={chips} />);

        const buttons = screen.getAllByRole('button');
        expect(buttons.filter((button) => button.tabIndex === 0)).toHaveLength(1);

        buttons[0].focus();
        fireEvent.keyDown(buttons[0], { key: 'ArrowRight' });
        expect(buttons[1]).toHaveFocus();
        fireEvent.keyDown(buttons[1], { key: 'End' });
        expect(buttons[3]).toHaveFocus();
    });
});
