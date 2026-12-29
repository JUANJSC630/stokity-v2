/** The detail and edit pages of a category, and the links that lead to them. */
import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import EditCategory from '../edit';
import Categories from '../index';
import ShowCategory from '../show';
import TrashedCategories from '../trashed';

const env = vi.hoisted(() => ({
    wide: true,
    granted: [] as string[],
    put: vi.fn(),
    errors: {} as Record<string, string>,
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');
    return {
        router: { visit: vi.fn(), delete: vi.fn(), reload: vi.fn() },
        Head: ({ title }: { title: string }) => {
            document.title = title;
            return null;
        },
        Link: 'a',
        usePage: () => ({ props: { business: { brand_color: '#C4686F' } } }),
        useForm: (initial: Record<string, unknown>) => {
            const [data, setAll] = React.useState(initial);
            const snapshot = React.useRef(data);
            snapshot.current = data;
            return {
                data,
                errors: env.errors,
                processing: false,
                setData: (key: string, value: unknown) => setAll((previous) => ({ ...previous, [key]: value })),
                reset: () => setAll(initial),
                post: vi.fn(),
                put: (url: string, options: unknown) => env.put(url, options, snapshot.current),
            };
        },
    };
});
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-permissions', () => ({ usePermissions: () => ({ can: (permission: string) => env.granted.includes(permission) }) }));
vi.mock('@/hooks/use-polling', () => ({ usePolling: vi.fn() }));

const category = (overrides: Record<string, unknown> = {}) => ({
    id: 7,
    name: 'Bebidas',
    description: 'Todo lo que se toma',
    status: true,
    created_at: '2026-09-01T10:00:00Z',
    updated_at: '2026-09-02T10:00:00Z',
    deleted_at: null,
    ...overrides,
});

const product = (id: number, overrides: Record<string, unknown> = {}) => ({
    id,
    name: `Producto ${id}`,
    code: `P-${id}`,
    stock: 1200,
    status: true,
    type: 'producto',
    ...overrides,
});

const paginated = (data: unknown[]) => ({ data, links: [], current_page: 1, from: 1, to: data.length, total: data.length, last_page: 1 });

const text = (node: HTMLElement) => (node.textContent ?? '').replace(/\s/g, ' ');

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
    vi.stubGlobal(
        'matchMedia',
        vi.fn().mockImplementation((query: string) => ({
            matches: env.wide,
            media: query,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            addListener: vi.fn(),
            removeListener: vi.fn(),
        })),
    );
});

beforeEach(() => {
    vi.clearAllMocks();
    env.wide = true;
    env.granted = [];
    env.errors = {};
});

describe('Category detail', () => {
    const renderShow = (products: unknown, count = 2, overrides: Record<string, unknown> = {}) =>
        render(<ShowCategory category={category(overrides)} productsCount={count} products={products as never} />);

    it('has one h1 with the name and the title of the tab', () => {
        renderShow(paginated([product(1)]), 1);

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Bebidas');
        expect(document.title).toBe('Categoría: Bebidas');
    });

    it('shows the state, the description and links every product to its page', () => {
        renderShow(paginated([product(1), product(2, { stock: 0, status: false })]));

        expect(screen.getByText('Activa')).toBeInTheDocument();
        expect(screen.getByText('Todo lo que se toma')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Producto 1' })).toHaveAttribute('href', '/products/1');
        expect(screen.getByRole('link', { name: 'Producto 2' })).toHaveAttribute('href', '/products/2');
        const table = screen.getByRole('table', { name: 'Productos de la categoría' });
        expect(text(table)).toContain('1.200');
        expect(text(table)).toContain('Inactivo');
        expect(screen.getByText('2 productos')).toBeInTheDocument();
    });

    it('marks an inactive category and one without description', () => {
        renderShow(paginated([]), 0, { status: false, description: null });

        expect(screen.getByText('Inactiva')).toBeInTheDocument();
        expect(screen.getByText('Esta categoría no tiene descripción.')).toBeInTheDocument();
    });

    it('says so when it has no products', () => {
        renderShow(paginated([]), 0);

        expect(screen.getByText('Esta categoría aún no tiene productos')).toBeInTheDocument();
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
    });

    it('neither names nor counts the products for someone who cannot see the catalog', () => {
        render(<ShowCategory category={category()} productsCount={null} products={null} />);

        expect(screen.getByText('No tienes permiso para ver los productos del catálogo.')).toBeInTheDocument();
        expect(screen.queryByText(/\d+ productos?$/)).not.toBeInTheDocument();
    });

    it('writes the singular for one product and shows a service as such', () => {
        renderShow(paginated([product(1, { type: 'servicio', stock: 0 })]), 1);

        expect(screen.getByText('1 producto')).toBeInTheDocument();
        expect(text(screen.getByRole('table'))).toContain('Servicio');
    });

    it('lists the products as a list on phones', () => {
        env.wide = false;
        renderShow(paginated([product(1)]), 1);

        expect(screen.queryByRole('table')).not.toBeInTheDocument();
        const list = screen.getByRole('list', { name: 'Productos de la categoría' });
        expect(within(list).getByRole('link', { name: 'Producto 1' })).toHaveAttribute('href', '/products/1');
    });

    it('offers edit and delete only with their permissions', () => {
        const { unmount } = renderShow(paginated([]), 0);
        expect(screen.queryByRole('link', { name: /Editar/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Eliminar/ })).not.toBeInTheDocument();
        unmount();

        env.granted = ['categories.update', 'categories.delete'];
        renderShow(paginated([]), 0);
        expect(screen.getByRole('link', { name: /Editar/ })).toHaveAttribute('href', '/categories/7/edit');
        expect(screen.getByRole('button', { name: /Eliminar/ })).toBeInTheDocument();
    });

    it('asks in a dialog before deleting, and deletes only when confirmed', async () => {
        env.granted = ['categories.delete'];
        renderShow(paginated([]), 0);

        fireEvent.click(screen.getByRole('button', { name: /Eliminar/ }));
        const dialog = await screen.findByRole('alertdialog').catch(() => screen.findByRole('dialog'));
        expect(text(dialog)).toContain('¿Eliminar la categoría "Bebidas"?');
        expect(router.delete).not.toHaveBeenCalled();

        await act(async () => {
            fireEvent.click(within(dialog).getByRole('button', { name: 'Eliminar' }));
        });
        expect(router.delete).toHaveBeenCalledWith('/categories/7');
    });

    it('does not delete when the dialog is cancelled', async () => {
        env.granted = ['categories.delete'];
        renderShow(paginated([]), 0);

        fireEvent.click(screen.getByRole('button', { name: /Eliminar/ }));
        const dialog = await screen.findByRole('alertdialog').catch(() => screen.findByRole('dialog'));
        await act(async () => {
            fireEvent.click(within(dialog).getByRole('button', { name: 'Cancelar' }));
        });

        expect(router.delete).not.toHaveBeenCalled();
    });
});

describe('Category edit', () => {
    const renderEdit = (overrides: Record<string, unknown> = {}) => render(<EditCategory category={category(overrides)} />);

    it('has one h1, the title of the tab and the stored values', () => {
        renderEdit();

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Editar Categoría');
        expect(document.title).toBe('Editar Categoría: Bebidas');
        expect(screen.getByLabelText(/Nombre/)).toHaveValue('Bebidas');
        expect(screen.getByLabelText('Descripción')).toHaveValue('Todo lo que se toma');
        expect(screen.getByRole('switch')).toBeChecked();
        expect(screen.getByRole('link', { name: 'Volver' })).toHaveAttribute('href', '/categories/7');
    });

    it('starts with an empty description when there is none', () => {
        renderEdit({ description: null });

        expect(screen.getByLabelText('Descripción')).toHaveValue('');
    });

    it('sends the three fields with PUT', () => {
        renderEdit();

        fireEvent.change(screen.getByLabelText(/Nombre/), { target: { value: 'Gaseosas' } });
        fireEvent.change(screen.getByLabelText('Descripción'), { target: { value: 'Con gas' } });
        fireEvent.click(screen.getByRole('switch'));
        fireEvent.click(screen.getByRole('button', { name: 'Guardar Cambios' }));

        expect(env.put).toHaveBeenCalledWith('/categories/7?return_to=show', undefined, { name: 'Gaseosas', description: 'Con gas', status: false });
    });

    it('shows the server errors next to their fields, tied to them for assistive technology', () => {
        env.errors = { name: 'El nombre de la categoría ya está en uso.', description: 'La descripción no puede exceder los 500 caracteres.' };
        renderEdit();

        const name = screen.getByLabelText(/Nombre/);
        expect(name).toHaveAttribute('aria-invalid', 'true');
        expect(name).toHaveAttribute('aria-describedby', 'name-error');
        expect(screen.getByText('El nombre de la categoría ya está en uso.')).toHaveAttribute('id', 'name-error');
        expect(screen.getByText('La descripción no puede exceder los 500 caracteres.')).toBeInTheDocument();
    });

    it('limits the fields to what the server accepts', () => {
        renderEdit();

        expect(screen.getByLabelText(/Nombre/)).toHaveAttribute('maxlength', '100');
        expect(screen.getByLabelText('Descripción')).toHaveAttribute('maxlength', '500');
    });
});

describe('Links to the detail', () => {
    const renderIndex = () => render(<Categories categories={paginated([category()]) as never} filters={{}} />);

    it('makes the name in the list a link to the detail, on desktop and on phones', () => {
        renderIndex();
        expect(screen.getByRole('link', { name: 'Bebidas' })).toHaveAttribute('href', '/categories/7');
    });

    it('does the same in the cards of a phone', () => {
        env.wide = false;
        renderIndex();
        expect(screen.getByRole('link', { name: 'Bebidas' })).toHaveAttribute('href', '/categories/7');
    });

    it('leaves the name of a deleted category as plain text, because it has no page', () => {
        render(
            <TrashedCategories categories={paginated([category({ deleted_at: '2026-10-01T00:00:00Z', products_count: 0 })]) as never} filters={{}} />,
        );

        expect(screen.queryByRole('link', { name: 'Bebidas' })).not.toBeInTheDocument();
        expect(screen.getAllByText('Bebidas').length).toBeGreaterThan(0);
    });
});
