import { CALIBRATION_VARIANTS, DEFAULT_PRINT_PROFILE } from '@/lib/print-profile';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const qz = vi.hoisted(() => ({
    websocket: { isActive: vi.fn(() => true), connect: vi.fn(), disconnect: vi.fn() },
    security: { setCertificatePromise: vi.fn(), setSignatureAlgorithm: vi.fn(), setSignaturePromise: vi.fn() },
    configs: { create: vi.fn((name: string) => ({ printer: name })) },
    print: vi.fn().mockResolvedValue(undefined),
}));

vi.mock('qz-tray', () => ({ default: qz }));

// The test setup replaces the service with a mock for every other test: this one needs the real one.
const { printCalibration, printRuler, printTest } = await vi.importActual<typeof import('../qzTray')>('../qzTray');

const fetchMock = vi.fn();

beforeEach(() => {
    vi.clearAllMocks();
    fetchMock.mockResolvedValue({ ok: true, json: async () => ({ data: 'UlVMRVI=' }) });
    vi.stubGlobal('fetch', fetchMock);
});

describe('test pages sent to the printer', () => {
    it('prints the width ruler as a 48-character page whatever width was chosen, once', async () => {
        await printRuler('POS-58', { ...DEFAULT_PRINT_PROFILE, pad: 64 });

        const url = String(fetchMock.mock.calls[0][0]);
        expect(url).toContain('/print/test?');
        expect(url).toContain('width=80');
        expect(url).toContain('ruler=1');
        expect(url).toContain('pad=64');
        expect(qz.configs.create).toHaveBeenCalledWith('POS-58', expect.objectContaining({ forceRaw: true }));
        expect(qz.print).toHaveBeenCalledTimes(1);
        expect(qz.print).toHaveBeenCalledWith({ printer: 'POS-58' }, [{ type: 'raw', format: 'base64', data: 'UlVMRVI=' }]);
    });

    it('says the page could not be fetched instead of printing nothing', async () => {
        fetchMock.mockResolvedValue({ ok: false, status: 500 });

        await expect(printRuler('POS-58', DEFAULT_PRINT_PROFILE)).rejects.toThrow('Test page fetch failed: 500');
        expect(qz.print).not.toHaveBeenCalled();
    });

    it('does not ask for the ruler on the ordinary test page or on a calibration page', async () => {
        await printTest('POS-58', 58, DEFAULT_PRINT_PROFILE);
        await printCalibration('POS-58', 58, CALIBRATION_VARIANTS[5], 2);

        expect(String(fetchMock.mock.calls[0][0])).not.toContain('ruler');
        expect(String(fetchMock.mock.calls[1][0])).not.toContain('ruler');
        expect(String(fetchMock.mock.calls[1][0])).toContain('variant=F');
        expect(qz.print).toHaveBeenCalledTimes(3);
    });
});
