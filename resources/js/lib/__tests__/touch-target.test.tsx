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
    it.each(['touch-target', 'touch-link', 'touch-check'])('defines %s only for a coarse pointer or a screen under 1024 px', (name) => {
        const start = css.indexOf(`@utility ${name} {`);
        const rule = css.slice(start, css.indexOf('\n}\n', start));

        expect(start).toBeGreaterThan(-1);
        expect(rule).toContain('@media (pointer: coarse), (max-width: 1023.98px)');
    });

    it('asks 44 px (2.75rem) of a control and of a link', () => {
        const target = css.slice(css.indexOf('@utility touch-target {'), css.indexOf('@utility touch-check {'));
        const link = css.slice(css.indexOf('@utility touch-link {'));

        expect(target).toContain('min-height: 2.75rem');
        expect(target).toContain('min-width: 2.75rem');
        expect(link).toContain('min-height: 2.75rem');
        expect(link).toContain('line-height: 2.75rem');
    });
});

describe('the controls every screen shares ask for it', () => {
    it('main buttons and text boxes, but not the small, icon or link buttons that live inside rows and text', () => {
        render(
            <>
                <Button>Guardar</Button>
                <Button variant="outline" size="lg">
                    Grande
                </Button>
                <Button size="sm">Pequeño</Button>
                <Button size="icon" aria-label="Icono" />
                <Button variant="link">Enlace</Button>
                <Input aria-label="Nombre" />
            </>,
        );

        expect(screen.getByRole('button', { name: 'Guardar' })).toHaveClass('touch-target');
        expect(screen.getByRole('button', { name: 'Grande' })).toHaveClass('touch-target');
        expect(screen.getByRole('button', { name: 'Pequeño' })).not.toHaveClass('touch-target');
        expect(screen.getByRole('button', { name: 'Icono' })).not.toHaveClass('touch-target');
        expect(screen.getByRole('button', { name: 'Enlace' })).not.toHaveClass('touch-target');
        expect(screen.getByRole('textbox', { name: 'Nombre' })).toHaveClass('touch-target');
    });

    it('checkboxes grow to 24 px, with no overlay that could reach a neighbour', () => {
        render(<Checkbox aria-label="Seleccionar" />);

        const box = screen.getByRole('checkbox', { name: 'Seleccionar' });
        expect(box).toHaveClass('touch-check');
        expect(box).not.toHaveClass('touch-target');
        expect(css).not.toContain('@utility touch-hit');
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

describe('the side menu keeps its own sizes', () => {
    it('does not use the rule, so the icon rail and the sub-items keep their boxes', () => {
        const sidebar = readFileSync(resolve(__dirname, '../../components/ui/sidebar.tsx'), 'utf8');
        const menuButton = sidebar.slice(sidebar.indexOf('const sidebarMenuButtonVariants'), sidebar.indexOf('function SidebarMenuButton'));
        const subButton = sidebar.slice(sidebar.indexOf('function SidebarMenuSubButton'), sidebar.indexOf('export {'));

        expect(menuButton).not.toContain('touch-target');
        expect(subButton).not.toContain('touch-target');
    });
});
