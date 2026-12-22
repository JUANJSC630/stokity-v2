import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import axios from 'axios';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ClientFormFields, type ClientFormData } from '../client-form-fields';
import { FiscalDataFields, type FiscalData } from '../fiscal-data-fields';

vi.mock('axios');
const get = vi.mocked(axios.get);

const SAN_GIL = { code: '68679', name: 'SAN GIL', department: 'SANTANDER' };
const SANTA_MARTA = { code: '47001', name: 'SANTA MARTA', department: 'MAGDALENA' };

const empty: FiscalData = { identification_type: '', legal_organization: '', tribute_code: '', municipality_code: '' };

function Harness({ initial = empty, errors = {} }: { initial?: FiscalData; errors?: Partial<Record<keyof FiscalData, string>> }) {
    const [data, setData] = useState(initial);

    return (
        <>
            <FiscalDataFields data={data} errors={errors} setData={(key, value) => setData((current) => ({ ...current, [key]: value }))} />
            <output data-testid="state">{JSON.stringify(data)}</output>
        </>
    );
}

const state = () => JSON.parse(screen.getByTestId('state').textContent ?? '{}') as FiscalData;

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('route', (name: string, params: Record<string, string> = {}) => `/${name}?${new URLSearchParams(params).toString()}`);
});

afterEach(() => vi.useRealTimers());

describe('FiscalDataFields', () => {
    it('stays closed while empty and opens by itself when it has data or errors', () => {
        const { container, unmount } = render(<Harness />);
        expect(container.querySelector('details')).not.toHaveAttribute('open');
        unmount();

        const filled = render(<Harness initial={{ ...empty, identification_type: '31' }} />);
        expect(filled.container.querySelector('details')).toHaveAttribute('open');
        filled.unmount();

        const failed = render(<Harness errors={{ tribute_code: 'Elige si es responsable de IVA o no.' }} />);
        expect(failed.container.querySelector('details')).toHaveAttribute('open');
        expect(screen.getByText('Elige si es responsable de IVA o no.')).toBeInTheDocument();
    });

    it('lists the kinds of document of the DIAN and keeps what is chosen', () => {
        render(<Harness />);

        fireEvent.change(screen.getByLabelText('Tipo de documento'), { target: { value: '31' } });
        fireEvent.change(screen.getByLabelText('Tipo de persona'), { target: { value: '1' } });
        fireEvent.change(screen.getByLabelText('Responsabilidad de IVA'), { target: { value: '01' } });

        expect(screen.getByRole('option', { name: 'NIT' })).toBeInTheDocument();
        expect(screen.getByRole('option', { name: 'Pasaporte' })).toBeInTheDocument();
        expect(state()).toEqual({ ...empty, identification_type: '31', legal_organization: '1', tribute_code: '01' });
    });

    it('searches the municipality while typing, and keeps its code', async () => {
        vi.useFakeTimers();
        get.mockResolvedValue({ data: { data: [SAN_GIL, SANTA_MARTA] } });
        render(<Harness />);

        fireEvent.change(screen.getByPlaceholderText('Escribe el nombre del municipio'), { target: { value: 'san' } });
        await act(async () => {
            await vi.advanceTimersByTimeAsync(300);
        });

        expect(get).toHaveBeenCalledWith('/einvoicing.municipalities?q=san');
        fireEvent.click(screen.getByRole('button', { name: 'SAN GIL · SANTANDER' }));

        expect(state().municipality_code).toBe('68679');
        expect(screen.getByText('SAN GIL · SANTANDER')).toBeInTheDocument();
        expect(screen.queryByPlaceholderText('Escribe el nombre del municipio')).toBeNull();
    });

    it('does not search for less than two letters', async () => {
        vi.useFakeTimers();
        render(<Harness />);

        fireEvent.change(screen.getByPlaceholderText('Escribe el nombre del municipio'), { target: { value: 's' } });
        await act(async () => {
            await vi.advanceTimersByTimeAsync(400);
        });

        expect(get).not.toHaveBeenCalled();
    });

    it('ignores a slow answer to an earlier search', async () => {
        vi.useFakeTimers();
        let releaseFirst: (value: unknown) => void = () => undefined;
        get.mockImplementationOnce(() => new Promise((resolve) => (releaseFirst = resolve)) as never).mockResolvedValueOnce({
            data: { data: [SANTA_MARTA] },
        });
        render(<Harness />);

        fireEvent.change(screen.getByPlaceholderText('Escribe el nombre del municipio'), { target: { value: 'san' } });
        await act(async () => {
            await vi.advanceTimersByTimeAsync(300);
        });
        fireEvent.change(screen.getByPlaceholderText('Escribe el nombre del municipio'), { target: { value: 'santa m' } });
        await act(async () => {
            await vi.advanceTimersByTimeAsync(300);
        });
        await act(async () => {
            releaseFirst({ data: { data: [SAN_GIL] } });
        });

        expect(screen.getByRole('button', { name: 'SANTA MARTA · MAGDALENA' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'SAN GIL · SANTANDER' })).toBeNull();
    });

    it('shows the name of a saved municipality and lets it be changed', async () => {
        get.mockResolvedValue({ data: { data: [SAN_GIL] } });
        render(<Harness initial={{ ...empty, municipality_code: '68679' }} />);

        await waitFor(() => expect(screen.getByText('SAN GIL · SANTANDER')).toBeInTheDocument());
        expect(get).toHaveBeenCalledWith('/einvoicing.municipalities?code=68679', expect.anything());

        fireEvent.click(screen.getByRole('button', { name: 'Cambiar' }));

        expect(state().municipality_code).toBe('');
        expect(screen.getByPlaceholderText('Escribe el nombre del municipio')).toBeInTheDocument();
    });
});

describe('a saved municipality whose name cannot be read', () => {
    it('keeps the code visible with the way to change it', async () => {
        get.mockRejectedValue(new Error('network'));
        render(<Harness initial={{ ...empty, municipality_code: '68679' }} />);

        await waitFor(() => expect(screen.getByText('Municipio con código 68679')).toBeInTheDocument());
        fireEvent.click(screen.getByRole('button', { name: 'Cambiar' }));

        expect(state().municipality_code).toBe('');
    });
});

describe('ClientFormFields', () => {
    const data: ClientFormData = {
        name: '',
        document: '',
        phone: '',
        address: '',
        email: '',
        birthdate: '',
        is_wholesale: false,
        wholesale_discount_pct: '',
    };

    it('shows the fiscal panel only when asked, and never in the simplified wholesale dialog', () => {
        const { rerender } = render(<ClientFormFields data={data} errors={{}} setData={vi.fn()} />);
        expect(screen.queryByText(/Datos para la factura electrónica/)).toBeNull();

        rerender(<ClientFormFields data={data} errors={{}} setData={vi.fn()} fiscal />);
        expect(screen.getByText(/Datos para la factura electrónica/)).toBeInTheDocument();

        rerender(<ClientFormFields data={data} errors={{}} setData={vi.fn()} fiscal simplified />);
        expect(screen.queryByText(/Datos para la factura electrónica/)).toBeNull();
    });
});
