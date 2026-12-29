import { Breadcrumb, BreadcrumbLink } from '@/components/ui/breadcrumb';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { render, screen } from '@testing-library/react';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

const css = readFileSync(resolve(__dirname, '../../../css/app.css'), 'utf8');

describe('the shared touch rule', () => {
    it.each(['touch-target', 'touch-link', 'touch-hit'])('defines %s only for a coarse pointer or a screen under 1024 px', (name) => {
        const start = css.indexOf(`@utility ${name} {`);
        const rule = css.slice(start, css.indexOf('\n}\n', start));

        expect(start).toBeGreaterThan(-1);
        expect(rule).toContain('@media (pointer: coarse), (max-width: 1023.98px)');
    });

    it('asks 44 px (2.75rem) of a control and of a link', () => {
        const target = css.slice(css.indexOf('@utility touch-target {'), css.indexOf('@utility touch-hit {'));
        const link = css.slice(css.indexOf('@utility touch-link {'));

        expect(target).toContain('min-height: 2.75rem');
        expect(target).toContain('min-width: 2.75rem');
        expect(link).toContain('min-height: 2.75rem');
        expect(link).toContain('line-height: 2.75rem');
    });
});

describe('the controls every screen shares ask for it', () => {
    it('buttons and text boxes', () => {
        render(
            <>
                <Button>Guardar</Button>
                <Input aria-label="Nombre" />
            </>,
        );

        expect(screen.getByRole('button', { name: 'Guardar' })).toHaveClass('touch-target');
        expect(screen.getByRole('textbox', { name: 'Nombre' })).toHaveClass('touch-target');
    });

    it('checkboxes widen their hit area without growing the box', () => {
        render(<Checkbox aria-label="Seleccionar" />);

        const box = screen.getByRole('checkbox', { name: 'Seleccionar' });
        expect(box).toHaveClass('touch-hit');
        expect(box).not.toHaveClass('touch-target');
    });

    it('the links of the breadcrumb', () => {
        render(
            <Breadcrumb>
                <BreadcrumbLink href="/">Inicio</BreadcrumbLink>
            </Breadcrumb>,
        );

        expect(screen.getByRole('link', { name: 'Inicio' })).toHaveClass('touch-target');
    });
});
