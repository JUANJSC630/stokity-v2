import { router } from '@inertiajs/react';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import toast from 'react-hot-toast';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import PosIndex from '../index';

const page = vi.hoisted(() => ({
    flash: {} as Record<string, unknown>,
    moduleConfig: {} as Record<string, boolean>,
    permissions: ['credits.create', 'sales.manage_pending', 'cash_sessions.open', 'cash_sessions.movements', 'cash_sessions.close'] as string[],
    play: vi.fn(),
    printer: {} as Record<string, unknown>,
    userId: 7,
    branchId: 1,
    features: ['drug_info'] as string[],
}));

vi.mock('@inertiajs/react', () => ({
    router: { post: vi.fn(), patch: vi.fn(), delete: vi.fn(), visit: vi.fn() },
    Head: () => null,
    usePage: vi.fn(() => ({
        props: {
            auth: { user: { id: page.userId, branch_id: page.branchId }, permissions: page.permissions },
            flash: page.flash,
            features: page.features,
            business: { module_config: page.moduleConfig, brand_color: '#C4686F' },
        },
    })),
}));
vi.mock('@/layouts/app-layout', () => ({
    default: ({ children, headerActions }: { children: ReactNode; headerActions?: ReactNode }) => (
        <div>
            <div data-testid="header-actions">{headerActions}</div>
            {children}
        </div>
    ),
}));
vi.mock('react-hot-toast', () => ({ default: Object.assign(vi.fn(), { error: vi.fn(), success: vi.fn(), dismiss: vi.fn() }) }));
vi.mock('@/hooks/use-polling', () => ({ usePolling: vi.fn() }));
vi.mock('@/hooks/use-sound', () => ({ useSound: () => ({ play: page.play }) }));
vi.mock('@/hooks/use-printer', () => ({
    usePrinter: () => ({
        status: 'unavailable',
        printers: [],
        selectedPrinter: '',
        autoPrint: false,
        connect: vi.fn(),
        setSelectedPrinter: vi.fn(),
        printReceipt: vi.fn().mockResolvedValue(undefined),
        ...page.printer,
    }),
}));
vi.mock('@/components/pos/client-picker', () => ({
    ClientPicker: ({
        clients,
        value,
        onChange,
        disabled,
    }: {
        clients: { id: number; name: string }[];
        value: string;
        onChange: (id: string) => void;
        disabled?: boolean;
    }) => (
        <select aria-label="Cliente" value={value} disabled={disabled} onChange={(event) => onChange(event.target.value)}>
            {clients.map((client) => (
                <option key={client.id} value={client.id}>
                    {client.name}
                </option>
            ))}
        </select>
    ),
}));
vi.mock('@/components/ui/select', () => ({
    Select: ({
        value,
        onValueChange,
        disabled,
        children,
    }: {
        value?: string;
        onValueChange?: (v: string) => void;
        disabled?: boolean;
        children: ReactNode;
    }) => (
        <select value={value} disabled={disabled} onChange={(e) => onValueChange?.(e.target.value)}>
            {children}
        </select>
    ),
    SelectTrigger: () => null,
    SelectValue: () => null,
    SelectContent: ({ children }: { children: ReactNode }) => <>{children}</>,
    SelectItem: ({ value, children }: { value: string; children: ReactNode }) => <option value={value}>{children}</option>,
}));

const methods = [{ id: 1, name: 'Efectivo', code: 'cash', description: null, is_active: true, sort_order: 1 }];
const base = { sale_price: 1500, tax: 0, stock: 10, type: 'producto', variable_price: false, image_url: '' };
const advil = { ...base, id: 400, name: 'Advil 400', code: 'ADV-1', drug_info: { active_ingredients: 'Ibuprofeno', concentration: '400 mg' } };
const plain = { ...base, id: 401, name: 'Crema dental', code: 'CRE-1' };
const sheet = {
    product: { id: 400, name: 'Advil 400', code: 'ADV-1' },
    sheet: {
        active_ingredients: 'Ibuprofeno',
        concentration: '400 mg',
        dosage_form: 'Tableta',
        laboratory: 'Pfizer',
        sanitary_registration: '2020M-0014586-R1',
    },
    same_ingredient: [
        { id: 402, name: 'Ibuprofeno MK 400', code: 'MK-1', sale_price: 900, active_ingredients: 'Ibuprofeno', concentration: '400 mg' },
    ],
};
const clients = [{ id: 1, name: 'Consumidor Final', document: '222222222', is_wholesale: false, wholesale_discount_pct: null }];
const session = {
    id: 5,
    branch_id: 1,
    opened_by_user_id: 7,
    closed_by_user_id: null,
    status: 'open',
    opening_amount: 1,
    opening_notes: null,
    opened_at: new Date().toISOString(),
    closing_amount_declared: null,
    closing_notes: null,
    closed_at: null,
    total_sales_cash: 0,
};

function renderPos() {
    return render(
        <PosIndex
            branches={[{ id: 1, name: 'Centro' } as never]}
            clients={clients as never}
            categories={[]}
            pendingSalesCount={0}
            currentSession={session as never}
            requireCashSession={false}
            discountCap={100}
        />,
    );
}

const answer = (body: unknown, status = 200) => ({ ok: status < 400, status, json: async () => body }) as unknown as Response;

beforeAll(() => {
    class Noop {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', Noop);
    vi.stubGlobal('IntersectionObserver', Noop);
    vi.stubGlobal('route', (name: string, id?: number) => `/${name}${id === undefined ? '' : `/${id}`}`);
    vi.stubGlobal(
        'matchMedia',
        vi.fn().mockImplementation((q: string) => ({
            matches: false,
            media: q,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            addListener: vi.fn(),
            removeListener: vi.fn(),
        })),
    );
    Element.prototype.scrollIntoView = vi.fn();
    Element.prototype.hasPointerCapture = vi.fn(() => false);
});

beforeEach(() => {
    vi.clearAllMocks();
    sessionStorage.clear();
    localStorage.clear();
    page.flash = {};
    page.moduleConfig = {};
    page.permissions = ['cash_sessions.open'];
    page.features = ['drug_info'];
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            const u = String(url);
            if (u.includes('payment-methods')) return answer(methods);
            if (u.includes('drug-sheet')) return answer(sheet);
            return answer([advil, plain]);
        }),
    );
});

const search = (value: string) => fireEvent.change(screen.getByLabelText('Buscar producto'), { target: { value } });
const sheetCalls = () => vi.mocked(fetch).mock.calls.filter(([url]) => String(url).includes('drug-sheet'));

async function results() {
    renderPos();
    search('ibu');
    await screen.findByRole('option', { name: /Agregar Advil 400/ }, { timeout: 2000 });
}

describe('the medicine sheet from the POS search', () => {
    it('offers a sheet button only on the results that have one', async () => {
        await results();

        expect(screen.getByRole('button', { name: 'Ver ficha de Advil 400' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Ver ficha de Crema dental' })).toBeNull();
        expect(screen.getAllByRole('button', { name: /^Ver ficha/ })).toHaveLength(1);
    });

    it('offers none while the module is off, though the search still carries the data', async () => {
        page.features = [];
        await results();

        expect(screen.getByText('Ibuprofeno · 400 mg')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /^Ver ficha/ })).toBeNull();
    });

    it('opens the sheet in a panel without adding the product or leaving the sale', async () => {
        await results();
        fireEvent.click(screen.getByRole('option', { name: /^Agregar Advil 400 al carrito/ }));
        await waitFor(() => expect(screen.getByLabelText('Cantidad de Advil 400')).toBeInTheDocument());
        search('ibu');
        fireEvent.click(await screen.findByRole('button', { name: 'Ver ficha de Advil 400' }, { timeout: 2000 }));

        const dialog = await screen.findByRole('dialog', { name: 'Ficha del medicamento' });
        expect(await within(dialog).findByText('2020M-0014586-R1')).toBeInTheDocument();
        expect(within(dialog).getByText('Pfizer')).toBeInTheDocument();
        expect(sheetCalls()).toHaveLength(1);
        expect(sheetCalls()[0][0]).toBe('/pos.drug-sheet/400');
        expect(screen.getByLabelText('Cantidad de Advil 400')).toHaveValue('1');
        expect(router.visit).not.toHaveBeenCalled();
    });

    it('does not add the product when its sheet button is pressed', async () => {
        await results();

        fireEvent.click(screen.getByRole('button', { name: 'Ver ficha de Advil 400' }));
        await screen.findByRole('dialog');

        expect(screen.queryByLabelText('Cantidad de Advil 400')).toBeNull();
    });

    it('closes with Escape, keeps the cart and does not clear the search', async () => {
        await results();
        fireEvent.click(screen.getByRole('button', { name: 'Ver ficha de Advil 400' }));
        const dialog = await screen.findByRole('dialog');

        fireEvent.keyDown(dialog, { key: 'Escape' });

        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(screen.getByLabelText('Buscar producto')).toHaveValue('ibu');
        expect(screen.getByRole('option', { name: /Agregar Advil 400/ })).toBeInTheDocument();
    });

    it('does not charge the sale with F9 while the panel is open', async () => {
        await results();
        fireEvent.click(screen.getByRole('button', { name: 'Ver ficha de Advil 400' }));
        await screen.findByRole('dialog');

        fireEvent.keyDown(window, { key: 'F9' });

        expect(router.post).not.toHaveBeenCalled();
    });

    it('looks up an alternative in the search box and puts the cursor there', async () => {
        const generic = { ...base, id: 402, name: 'Ibuprofeno MK 400', code: 'MK-1', sale_price: 900 };
        vi.mocked(fetch).mockImplementation((async (url: string) => {
            const u = String(url);
            if (u.includes('payment-methods')) return answer(methods);
            if (u.includes('drug-sheet')) return answer(sheet);
            return answer(new URL(u, 'http://localhost').searchParams.get('q') === 'Ibuprofeno MK 400' ? [generic] : [advil, plain]);
        }) as never);
        await results();
        fireEvent.click(screen.getByRole('button', { name: 'Ver ficha de Advil 400' }));

        fireEvent.click(await screen.findByRole('button', { name: 'Buscar Ibuprofeno MK 400 en el POS' }));

        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(screen.getByLabelText('Buscar producto')).toHaveValue('Ibuprofeno MK 400');
        await waitFor(() => expect(screen.getByLabelText('Buscar producto')).toHaveFocus());
        const option = await screen.findByRole('option', { name: /^Agregar Ibuprofeno MK 400/ }, { timeout: 2000 });
        expect(option).toHaveAttribute('aria-selected', 'true');
        expect(screen.getByLabelText('Buscar producto')).toHaveAttribute('aria-activedescendant', option.id);
        expect(screen.queryByLabelText('Cantidad de Ibuprofeno MK 400')).toBeNull();
        expect(toast.error).not.toHaveBeenCalled();

        fireEvent.click(option);

        expect(await screen.findByLabelText('Cantidad de Ibuprofeno MK 400')).toBeInTheDocument();
    });

    it('gives the focus back to the sheet button when the panel closes', async () => {
        await results();
        const opener = screen.getByRole('button', { name: 'Ver ficha de Advil 400' });
        fireEvent.click(opener);
        const dialog = await screen.findByRole('dialog');

        fireEvent.keyDown(dialog, { key: 'Escape' });

        await waitFor(() => expect(opener).toHaveFocus());
    });

    it('tells the cashier when the sheet cannot be read, and the sale goes on', async () => {
        vi.mocked(fetch).mockImplementation((async (url: string) => {
            if (String(url).includes('drug-sheet')) return answer({ message: 'x' }, 404);
            if (String(url).includes('payment-methods')) return answer(methods);
            return answer([advil, plain]);
        }) as never);
        await results();

        fireEvent.click(screen.getByRole('button', { name: 'Ver ficha de Advil 400' }));

        expect(await screen.findByText('Este producto no tiene ficha del medicamento.')).toBeInTheDocument();
        fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
        fireEvent.click(await screen.findByRole('option', { name: /Agregar Advil 400/ }));
        await waitFor(() => expect(screen.getByLabelText('Cantidad de Advil 400')).toBeInTheDocument());
    });

    it('opens the sheet of the highlighted result with Alt + I from the search box, and gives the focus back to it', async () => {
        await results();
        const box = screen.getByLabelText('Buscar producto');
        box.focus();

        fireEvent.keyDown(window, { key: 'i', code: 'KeyI', altKey: true });
        const dialog = await screen.findByRole('dialog', { name: 'Ficha del medicamento' });
        expect(await within(dialog).findByText('Pfizer')).toBeInTheDocument();
        fireEvent.keyDown(dialog, { key: 'Escape' });

        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        await waitFor(() => expect(box).toHaveFocus());
    });

    it('does nothing with Alt + I when the highlighted result has no sheet, or the module is off', async () => {
        renderPos();
        search('crema');
        vi.mocked(fetch).mockImplementation((async (url: string) =>
            String(url).includes('payment-methods') ? answer(methods) : answer([plain])) as never);
        search('cre');
        await screen.findByRole('option', { name: /Agregar Crema dental/ }, { timeout: 2000 });

        fireEvent.keyDown(window, { key: 'i', code: 'KeyI', altKey: true });

        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('keeps the sheet button next to its product, outside the option, with the shortcut told and a visible focus ring', async () => {
        await results();
        const add = screen.getByRole('option', { name: /^Agregar Advil 400/ });
        const sheetButton = screen.getByRole('button', { name: 'Ver ficha de Advil 400' });

        expect(add.compareDocumentPosition(sheetButton) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(sheetButton).toHaveAttribute('aria-keyshortcuts', 'Alt+I');
        expect(sheetButton.className).toContain('focus-visible:ring-2');
        expect(add).toHaveAttribute('aria-selected', 'true');
        expect(sheetButton).not.toHaveAttribute('aria-selected', 'true');
    });

    it('lists the shortcut in the help only while the module is on', async () => {
        await results();
        fireEvent.keyDown(window, { key: '?' });

        expect(screen.getByText('Alt + I')).toBeInTheDocument();
    });

    it('opens the sheet of the row the arrows highlighted, and of the new row after the list changed', async () => {
        const second = {
            ...base,
            id: 403,
            name: 'Aspirina 100',
            code: 'ASP-1',
            drug_info: { active_ingredients: 'Ácido acetilsalicílico', concentration: '100 mg' },
        };
        const third = {
            ...base,
            id: 404,
            name: 'Loratadina 10',
            code: 'LOR-1',
            drug_info: { active_ingredients: 'Loratadina', concentration: '10 mg' },
        };
        vi.mocked(fetch).mockImplementation((async (url: string) => {
            const u = String(url);
            if (u.includes('payment-methods')) return answer(methods);
            if (u.includes('drug-sheet')) return answer(sheet);
            const q = new URL(u, 'http://localhost').searchParams.get('q');
            return answer(q === 'lor' ? [third] : [advil, second]);
        }) as never);
        renderPos();
        search('ibu');
        await screen.findByRole('option', { name: /Agregar Aspirina 100/ }, { timeout: 2000 });
        const box = screen.getByLabelText('Buscar producto');
        box.focus();

        fireEvent.keyDown(box, { key: 'ArrowDown' });
        fireEvent.keyDown(window, { key: 'i', code: 'KeyI', altKey: true });
        await screen.findByRole('dialog');
        expect(
            vi
                .mocked(fetch)
                .mock.calls.filter(([url]) => String(url).includes('drug-sheet'))
                .map(([url]) => url),
        ).toEqual(['/pos.drug-sheet/403']);
        fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

        search('lor');
        await screen.findByRole('option', { name: /Agregar Loratadina 10/ }, { timeout: 2000 });
        await waitFor(() => expect(screen.queryByRole('option', { name: /Agregar Aspirina 100/ })).toBeNull());
        box.focus();
        fireEvent.keyDown(window, { key: 'i', code: 'KeyI', altKey: true });

        await waitFor(() =>
            expect(
                vi
                    .mocked(fetch)
                    .mock.calls.filter(([url]) => String(url).includes('drug-sheet'))
                    .map(([url]) => url),
            ).toEqual(['/pos.drug-sheet/403', '/pos.drug-sheet/404']),
        );
    });
});
