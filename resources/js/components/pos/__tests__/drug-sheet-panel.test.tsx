import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { DrugSheetPanel } from '../drug-sheet-panel';

const sheet = {
    product: { id: 5, name: 'Advil 400', code: 'ADV400' },
    sheet: {
        active_ingredients: 'Ibuprofeno',
        concentration: '400 mg',
        dosage_form: 'Tableta',
        laboratory: 'Pfizer',
        sanitary_registration: null,
    },
    same_ingredient: [
        { id: 9, name: 'Ibuprofeno MK 400', code: 'MK400', sale_price: 900, active_ingredients: 'Ibuprofeno', concentration: '400 mg' },
    ],
};

const answer = (status: number, body: unknown = {}) => ({ ok: status < 400, status, json: async () => body }) as unknown as Response;

function renderPanel(props: Partial<React.ComponentProps<typeof DrugSheetPanel>> = {}) {
    const onOpenChange = vi.fn();
    const onSearch = vi.fn();
    const view = render(<DrugSheetPanel product={{ id: 5, name: 'Advil 400' }} open onOpenChange={onOpenChange} onSearch={onSearch} {...props} />);

    return { ...view, onOpenChange, onSearch };
}

beforeAll(() => {
    vi.stubGlobal('route', (name: string, id?: number) => (name === 'login' ? '/login' : `/${name}/${id}`));
});

beforeEach(() => {
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => answer(200, sheet)),
    );
});

describe('DrugSheetPanel', () => {
    it('shows an animated skeleton while the sheet loads, then the filled fields only', async () => {
        let resolve: (value: Response) => void = () => {};
        vi.mocked(fetch).mockReturnValueOnce(new Promise((done) => (resolve = done)));
        renderPanel();

        expect(screen.getByRole('status')).toHaveTextContent('Cargando la ficha');
        expect(document.querySelectorAll('[data-slot="skeleton"].animate-pulse').length).toBeGreaterThan(0);

        await act(async () => resolve(answer(200, sheet)));

        expect(screen.queryByRole('status')).toBeNull();
        expect(screen.getByText('Principio activo').nextSibling).toHaveTextContent('Ibuprofeno');
        expect(screen.getByText('Concentración').nextSibling).toHaveTextContent('400 mg');
        expect(screen.getByText('Laboratorio').nextSibling).toHaveTextContent('Pfizer');
        expect(screen.queryByText('Registro sanitario')).toBeNull();
    });

    it('asks the endpoint of the product for JSON', async () => {
        renderPanel();

        await screen.findByText('Principio activo');

        expect(fetch).toHaveBeenCalledWith(
            '/pos.drug-sheet/5',
            expect.objectContaining({ headers: expect.objectContaining({ Accept: 'application/json' }) }),
        );
    });

    it('is a dialog named after the sheet and described by the product, and closes with Escape', async () => {
        const { onOpenChange } = renderPanel();
        await screen.findByText('Principio activo');

        const dialog = screen.getByRole('dialog', { name: 'Ficha del medicamento' });
        expect(dialog).toHaveAccessibleDescription('Advil 400');
        expect(dialog.contains(document.activeElement)).toBe(true);

        fireEvent.keyDown(dialog, { key: 'Escape' });

        expect(onOpenChange).toHaveBeenCalledWith(false);
    });

    it('offers the products with the same ingredient and searches the one chosen', async () => {
        const { onSearch } = renderPanel();

        fireEvent.click(await screen.findByRole('button', { name: 'Buscar Ibuprofeno MK 400 en el POS' }));

        expect(screen.getByText(/900/)).toBeInTheDocument();
        expect(onSearch).toHaveBeenCalledWith('Ibuprofeno MK 400');
    });

    it('shows no list of alternatives when there are none', async () => {
        vi.mocked(fetch).mockResolvedValueOnce(answer(200, { ...sheet, same_ingredient: [] }));
        renderPanel();

        await screen.findByText('Principio activo');

        expect(screen.queryByText('Con el mismo principio activo')).toBeNull();
    });

    it('says so when the stored sheet has no data at all', async () => {
        vi.mocked(fetch).mockResolvedValueOnce(
            answer(200, {
                ...sheet,
                sheet: { active_ingredients: null, concentration: null, dosage_form: null, laboratory: null, sanitary_registration: null },
                same_ingredient: [],
            }),
        );
        renderPanel();

        expect(await screen.findByText('Este producto no tiene datos del medicamento.')).toBeInTheDocument();
    });

    it.each([
        [404, 'Este producto no tiene ficha del medicamento.'],
        [403, 'No tienes acceso a la ficha de este producto.'],
    ])('explains a %i without offering to retry', async (status, message) => {
        vi.mocked(fetch).mockResolvedValueOnce(answer(status));
        renderPanel();

        expect(await screen.findByRole('alert')).toHaveTextContent(message);
        expect(screen.queryByRole('button', { name: 'Reintentar' })).toBeNull();
    });

    it('lets the cashier retry after a server error and after a lost connection', async () => {
        vi.mocked(fetch).mockResolvedValueOnce(answer(500)).mockRejectedValueOnce(new Error('offline'));
        renderPanel();

        expect(await screen.findByRole('alert')).toHaveTextContent('No se pudo cargar la ficha. Inténtalo de nuevo.');
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        expect(await screen.findByText(/Revisa tu conexión/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));

        expect(await screen.findByText('Principio activo')).toBeInTheDocument();
        expect(fetch).toHaveBeenCalledTimes(3);
    });

    it('does not ask for anything while it is closed, and asks when it opens', async () => {
        const view = renderPanel({ open: false });
        expect(fetch).not.toHaveBeenCalled();

        view.rerender(<DrugSheetPanel product={{ id: 5, name: 'Advil 400' }} open onOpenChange={vi.fn()} onSearch={vi.fn()} />);

        expect(await screen.findByText('Principio activo')).toBeInTheDocument();
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('drops the answer of a product that was replaced before it arrived', async () => {
        let first: (value: Response) => void = () => {};
        vi.mocked(fetch)
            .mockReturnValueOnce(new Promise((done) => (first = done)))
            .mockResolvedValueOnce(answer(200, { ...sheet, sheet: { ...sheet.sheet, laboratory: 'Bayer' } }));
        const view = renderPanel();

        view.rerender(<DrugSheetPanel product={{ id: 6, name: 'Aspirina' }} open onOpenChange={vi.fn()} onSearch={vi.fn()} />);
        expect(await screen.findByText('Bayer')).toBeInTheDocument();
        await act(async () => first(answer(200, sheet)));

        expect(screen.getByText('Bayer')).toBeInTheDocument();
        expect(screen.queryByText('Pfizer')).toBeNull();
    });

    it('cancels the request when it closes', async () => {
        let signal: AbortSignal | undefined;
        vi.mocked(fetch).mockImplementationOnce(((_: string, init?: RequestInit) => {
            signal = init?.signal ?? undefined;
            return new Promise(() => {});
        }) as never);
        const view = renderPanel();

        view.rerender(<DrugSheetPanel product={{ id: 5, name: 'Advil 400' }} open={false} onOpenChange={vi.fn()} onSearch={vi.fn()} />);

        await waitFor(() => expect(signal?.aborted).toBe(true));
    });

    it('hands the focus to the caller when it closes after a search', async () => {
        const onCloseAutoFocus = vi.fn((event: Event) => event.preventDefault());
        const view = renderPanel({ onCloseAutoFocus });
        await screen.findByText('Principio activo');

        view.rerender(
            <DrugSheetPanel
                product={{ id: 5, name: 'Advil 400' }}
                open={false}
                onOpenChange={vi.fn()}
                onSearch={vi.fn()}
                onCloseAutoFocus={onCloseAutoFocus}
            />,
        );

        await waitFor(() => expect(onCloseAutoFocus).toHaveBeenCalled());
    });

    it('never shows the sheet of a product under the name of another one: open A, close, open B', async () => {
        let second: (value: Response) => void = () => {};
        vi.mocked(fetch)
            .mockResolvedValueOnce(answer(200, sheet))
            .mockReturnValueOnce(new Promise((done) => (second = done)));
        const view = renderPanel();
        await screen.findByText('Pfizer');

        view.rerender(<DrugSheetPanel product={{ id: 5, name: 'Advil 400' }} open={false} onOpenChange={vi.fn()} onSearch={vi.fn()} />);
        view.rerender(<DrugSheetPanel product={{ id: 6, name: 'Aspirina' }} open onOpenChange={vi.fn()} onSearch={vi.fn()} />);

        expect(screen.getByRole('dialog')).toHaveAccessibleDescription('Aspirina');
        expect(screen.queryByText('Pfizer')).toBeNull();
        expect(screen.queryByText('Ibuprofeno MK 400')).toBeNull();
        expect(screen.getByRole('status')).toHaveTextContent('Cargando la ficha');

        await act(async () => second(answer(200, { ...sheet, sheet: { ...sheet.sheet, laboratory: 'Bayer' }, same_ingredient: [] })));
        expect(screen.getByText('Bayer')).toBeInTheDocument();
    });

    it('drops the late answer of A once B is open', async () => {
        let first: (value: Response) => void = () => {};
        vi.mocked(fetch)
            .mockReturnValueOnce(new Promise((done) => (first = done)))
            .mockReturnValueOnce(new Promise(() => {}));
        const view = renderPanel();

        view.rerender(<DrugSheetPanel product={{ id: 5, name: 'Advil 400' }} open={false} onOpenChange={vi.fn()} onSearch={vi.fn()} />);
        view.rerender(<DrugSheetPanel product={{ id: 6, name: 'Aspirina' }} open onOpenChange={vi.fn()} onSearch={vi.fn()} />);
        await act(async () => first(answer(200, sheet)));

        expect(screen.queryByText('Pfizer')).toBeNull();
        expect(screen.getByRole('status')).toBeInTheDocument();
    });

    it.each([
        ['401', () => answer(401)],
        ['419', () => answer(419)],
        [
            'a redirect to the login page that answers 200 with HTML',
            () => ({ ...answer(200), redirected: true, headers: new Headers({ 'content-type': 'text/html' }) }) as unknown as Response,
        ],
        [
            'an HTML page without a redirect flag',
            () => ({ ...answer(200), headers: new Headers({ 'content-type': 'text/html; charset=utf-8' }) }) as unknown as Response,
        ],
    ])('tells the session ended, with a link to log in and no retry, on %s', async (_name, response) => {
        vi.mocked(fetch).mockResolvedValueOnce(response());
        renderPanel();

        const alert = await screen.findByRole('alert');

        expect(alert).toHaveTextContent('Tu sesión venció, vuelve a iniciar sesión.');
        expect(screen.getByRole('link', { name: 'Iniciar sesión' })).toHaveAttribute('href', '/login');
        expect(screen.queryByRole('button', { name: 'Reintentar' })).toBeNull();
        expect(alert.querySelector('p')).toHaveClass('text-destructive');
    });

    it('keeps retry for a failure that retrying can fix', async () => {
        vi.mocked(fetch).mockResolvedValueOnce(answer(503));
        renderPanel();

        expect(await screen.findByRole('button', { name: 'Reintentar' })).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Iniciar sesión' })).toBeNull();
    });
});
