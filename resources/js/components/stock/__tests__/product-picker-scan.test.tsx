/** Choosing the product of a stock movement by reading its code with the camera. */
import { act, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ProductPicker } from '../movement-form-fields';

const env = vi.hoisted(() => ({
    get: vi.fn(),
    onDetect: null as null | ((code: string) => Promise<{ kind: string; text: string }>),
    props: null as null | Record<string, unknown>,
}));

vi.mock('axios', () => ({ default: { get: env.get } }));
vi.mock('@/components/scanner/scan-button', () => ({
    ScanButton: (props: { label: string; onDetect: (code: string) => Promise<{ kind: string; text: string }> }) => {
        env.onDetect = props.onDetect;
        env.props = props;
        return <button type="button">{props.label}</button>;
    },
}));

const aspirin = { id: 1, name: 'Aspirina 100 mg', code: '7701234567890', stock: 5 };

const scan = async (code: string) => {
    let answer: { kind: string; text: string } | undefined;
    await act(async () => {
        answer = await env.onDetect!(code);
    });
    return answer!;
};

beforeEach(() => {
    vi.clearAllMocks();
    env.get.mockImplementation(async (_url: string, { params }: { params: { q: string } }) => ({ data: params.q === aspirin.code ? [aspirin] : [] }));
});

describe('ProductPicker: camera', () => {
    it('offers the camera beside the search box and closes it after one product', () => {
        render(<ProductPicker selected={null} onSelect={vi.fn()} onClear={vi.fn()} />);

        expect(screen.getByRole('button', { name: 'Escanear el código del producto' })).toBeInTheDocument();
        expect(env.props).toMatchObject({ mode: 'single' });
    });

    it('does not offer it once a product is chosen', () => {
        render(<ProductPicker selected={aspirin as never} onSelect={vi.fn()} onClear={vi.fn()} />);

        expect(screen.queryByRole('button', { name: 'Escanear el código del producto' })).not.toBeInTheDocument();
    });

    it('chooses the product whose code was read', async () => {
        const onSelect = vi.fn();
        render(<ProductPicker selected={null} onSelect={onSelect} onClear={vi.fn()} />);

        const answer = await scan('7701234567890');

        expect(onSelect).toHaveBeenCalledWith(aspirin);
        expect(answer).toEqual({ kind: 'ok', text: 'Aspirina 100 mg' });
        expect(env.get).toHaveBeenCalledWith('/api/products/search', { params: { q: '7701234567890' } });
    });

    it('does not choose anything when no product has that code, and says so', async () => {
        const onSelect = vi.fn();
        render(<ProductPicker selected={null} onSelect={onSelect} onClear={vi.fn()} />);

        const answer = await scan('0000000000000');

        expect(onSelect).not.toHaveBeenCalled();
        expect(answer).toEqual({ kind: 'error', text: 'No se encontró «0000000000000»' });
    });

    it('does not choose a product that only matches by name', async () => {
        env.get.mockResolvedValue({ data: [{ ...aspirin, code: 'OTRO' }] });
        const onSelect = vi.fn();
        render(<ProductPicker selected={null} onSelect={onSelect} onClear={vi.fn()} />);

        const answer = await scan('7701234567890');

        expect(onSelect).not.toHaveBeenCalled();
        expect(answer.kind).toBe('error');
    });

    it('says the search failed when the server cannot be reached', async () => {
        env.get.mockRejectedValue(new Error('offline'));
        const onSelect = vi.fn();
        render(<ProductPicker selected={null} onSelect={onSelect} onClear={vi.fn()} />);

        const answer = await scan('7701234567890');

        expect(onSelect).not.toHaveBeenCalled();
        expect(answer).toEqual({ kind: 'error', text: 'No se pudo buscar el producto. Revisa tu conexión.' });
    });

    it('finds a product saved as UPC-A when the camera read it as EAN-13', async () => {
        env.get.mockImplementation(async (_url: string, { params }: { params: { q: string } }) => ({
            data: params.q === '012345678905' ? [{ ...aspirin, code: '012345678905' }] : [],
        }));
        const onSelect = vi.fn();
        render(<ProductPicker selected={null} onSelect={onSelect} onClear={vi.fn()} />);

        const answer = await scan('0012345678905');

        expect(answer.kind).toBe('ok');
        expect(onSelect).toHaveBeenCalledWith(expect.objectContaining({ code: '012345678905' }));
    });
});
