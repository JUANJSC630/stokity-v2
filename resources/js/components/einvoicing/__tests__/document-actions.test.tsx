import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import toast from 'react-hot-toast';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { DocumentActions } from '../document-actions';

vi.mock('@inertiajs/react', () => ({ router: { post: vi.fn() } }));
vi.mock('react-hot-toast', () => ({ default: { success: vi.fn(), error: vi.fn() } }));

const setup = (overrides: Partial<React.ComponentProps<typeof DocumentActions>> = {}) =>
    render(
        <DocumentActions
            documentId={5}
            number="SETP990049710"
            publicUrl="https://factus.test/d/abc"
            defaultEmail="ana@cliente.test"
            {...overrides}
        />,
    );

beforeAll(() => {
    vi.stubGlobal('route', (name: string, id: number) => `/${name}/${id}`);
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
});

beforeEach(() => vi.clearAllMocks());

describe('DocumentActions', () => {
    it('links to the PDF and the XML of the document', () => {
        setup();

        expect(screen.getByRole('group', { name: 'Archivos de SETP990049710' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'PDF' })).toHaveAttribute('href', '/einvoicing.documents.pdf/5');
        expect(screen.getByRole('link', { name: 'XML' })).toHaveAttribute('href', '/einvoicing.documents.xml/5');
    });

    it('asks for the e-mail with the address of the client already written, and sends it', () => {
        setup();

        fireEvent.click(screen.getByRole('button', { name: 'Enviar por correo' }));
        const input = screen.getByLabelText('Correo del cliente') as HTMLInputElement;
        expect(input.value).toBe('ana@cliente.test');

        fireEvent.change(input, { target: { value: 'contabilidad@cliente.test' } });
        fireEvent.click(screen.getByRole('button', { name: 'Enviar' }));

        expect(router.post).toHaveBeenCalledWith(
            '/einvoicing.documents.email/5',
            { email: 'contabilidad@cliente.test' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('shows what the server says is wrong with the address', () => {
        vi.mocked(router.post).mockImplementation(((_url: string, _data: unknown, options: { onError?: (errors: Record<string, string>) => void }) =>
            options.onError?.({ email: 'El correo no es válido.' })) as never);
        setup({ defaultEmail: null });

        fireEvent.click(screen.getByRole('button', { name: 'Enviar por correo' }));
        fireEvent.change(screen.getByLabelText('Correo del cliente'), { target: { value: 'x@y.co' } });
        fireEvent.click(screen.getByRole('button', { name: 'Enviar' }));

        expect(screen.getByRole('alert')).toHaveTextContent('El correo no es válido.');
    });

    it('closes the dialog once the e-mail went', () => {
        vi.mocked(router.post).mockImplementation(((_url: string, _data: unknown, options: { onSuccess?: () => void }) =>
            options.onSuccess?.()) as never);
        setup();

        fireEvent.click(screen.getByRole('button', { name: 'Enviar por correo' }));
        fireEvent.click(screen.getByRole('button', { name: 'Enviar' }));

        expect(screen.queryByLabelText('Correo del cliente')).toBeNull();
    });

    it('copies the public link and says so', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        setup();

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Copiar enlace' }));
        });

        expect(writeText).toHaveBeenCalledWith('https://factus.test/d/abc');
        expect(toast.success).toHaveBeenCalledWith(expect.stringContaining('Enlace copiado'));
    });

    it('says it could not copy when the browser refuses', async () => {
        vi.stubGlobal('navigator', { clipboard: { writeText: vi.fn().mockRejectedValue(new Error('denied')) } });
        setup();

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Copiar enlace' }));
        });

        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('No se pudo copiar'));
    });

    it('has no link button for a document without a public link', () => {
        setup({ publicUrl: null });

        expect(screen.queryByRole('button', { name: 'Copiar enlace' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Enviar por correo' })).toBeInTheDocument();
    });
});
