import { afterEach, describe, expect, it, vi } from 'vitest';
import { downloadFile } from '../download';

afterEach(() => vi.unstubAllGlobals());

describe('downloadFile', () => {
    it('raises the first validation error the server sent instead of a generic message', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue({
                ok: false,
                json: async () => ({
                    message: 'The given data was invalid.',
                    errors: { date_to: ['La fecha final no puede ser anterior a la fecha inicial.'] },
                }),
            }),
        );

        await expect(downloadFile('/reports/export/excel')).rejects.toThrow('La fecha final no puede ser anterior a la fecha inicial.');
    });

    it('falls back to a generic message when the answer is not JSON', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, json: async () => Promise.reject(new Error('html')) }));

        await expect(downloadFile('/x')).rejects.toThrow('Error al generar el archivo');
    });
});
