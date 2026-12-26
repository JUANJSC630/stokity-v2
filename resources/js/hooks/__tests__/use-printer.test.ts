import { CALIBRATION_VARIANTS, DEFAULT_PRINT_PROFILE } from '@/lib/print-profile';
import { act, renderHook, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { usePrinter } from '../use-printer';

// Access the mocked qzTray module
const qzTray = await vi.importMock<typeof import('@/services/qzTray')>('@/services/qzTray');

describe('usePrinter', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        localStorage.clear();
    });

    it('starts with idle status before auto-connect resolves', () => {
        // Make isConnected hang so we can observe initial state
        (qzTray.isConnected as ReturnType<typeof vi.fn>).mockReturnValue(new Promise(() => {}));

        const { result } = renderHook(() => usePrinter());
        // Initial state before any async resolution
        expect(result.current.status).toBe('idle');
    });

    it('auto-connects on mount and transitions to connected', async () => {
        (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
        (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockResolvedValue(undefined);
        (qzTray.listPrinters as ReturnType<typeof vi.fn>).mockResolvedValue(['POS-58', 'PDF']);

        const { result } = renderHook(() => usePrinter());

        await waitFor(() => {
            expect(result.current.status).toBe('connected');
        });

        expect(result.current.printers).toEqual(['POS-58', 'PDF']);
    });

    it('sets status to unavailable when connect fails', async () => {
        (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
        (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockRejectedValue(new Error('No QZ'));

        const { result } = renderHook(() => usePrinter());

        await waitFor(() => {
            expect(result.current.status).toBe('unavailable');
        });

        expect(result.current.errorMessage).toBeTruthy();
    });

    it('persists selected printer to localStorage', async () => {
        (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
        (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockResolvedValue(undefined);
        (qzTray.listPrinters as ReturnType<typeof vi.fn>).mockResolvedValue(['POS-58', 'PDF']);

        const { result } = renderHook(() => usePrinter());

        await waitFor(() => {
            expect(result.current.status).toBe('connected');
        });

        act(() => {
            result.current.setSelectedPrinter('PDF');
        });

        expect(localStorage.setItem).toHaveBeenCalledWith('stokity_printer_name', 'PDF');
    });

    it('never picks nor saves a printer by itself: a new browser cannot print until someone chooses one', async () => {
        (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
        (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockResolvedValue(undefined);
        (qzTray.listPrinters as ReturnType<typeof vi.fn>).mockResolvedValue(['POS-58', 'PDF']);

        const { result } = renderHook(() => usePrinter());
        await waitFor(() => expect(result.current.printers).toEqual(['POS-58', 'PDF']));

        expect(result.current.selectedPrinter).toBe('');
        expect(localStorage.setItem).not.toHaveBeenCalledWith('stokity_printer_name', expect.anything());
        await expect(result.current.printReceipt(1)).rejects.toThrow('No hay impresora seleccionada');
        expect(qzTray.printReceipt).not.toHaveBeenCalled();
    });

    it('keeps the printer this browser had already saved', async () => {
        localStorage.setItem('stokity_printer_name', 'PDF');
        (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
        (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockResolvedValue(undefined);
        (qzTray.listPrinters as ReturnType<typeof vi.fn>).mockResolvedValue(['POS-58', 'PDF']);

        const { result } = renderHook(() => usePrinter());
        await waitFor(() => expect(result.current.printers).toHaveLength(2));

        expect(result.current.selectedPrinter).toBe('PDF');
        await act(() => result.current.printReceipt(5));
        expect(qzTray.printReceipt).toHaveBeenCalledWith(5, 'PDF', DEFAULT_PRINT_PROFILE);
    });

    it('persists paper width to localStorage', async () => {
        (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
        (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockResolvedValue(undefined);
        (qzTray.listPrinters as ReturnType<typeof vi.fn>).mockResolvedValue(['POS-58']);

        const { result } = renderHook(() => usePrinter());

        await waitFor(() => {
            expect(result.current.status).toBe('connected');
        });

        act(() => {
            result.current.setPaperWidth(58);
        });

        expect(localStorage.setItem).toHaveBeenCalledWith('stokity_printer_width', '58');
    });

    it('printReceipt throws when no printer is selected', async () => {
        (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
        (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockResolvedValue(undefined);
        (qzTray.listPrinters as ReturnType<typeof vi.fn>).mockResolvedValue([]);

        const { result } = renderHook(() => usePrinter());

        await waitFor(() => {
            expect(result.current.status).toBe('connected');
        });

        await expect(result.current.printReceipt(1)).rejects.toThrow('No hay impresora seleccionada');
    });

    it('defaults paper width to 80', () => {
        (qzTray.isConnected as ReturnType<typeof vi.fn>).mockReturnValue(new Promise(() => {}));

        const { result } = renderHook(() => usePrinter());
        expect(result.current.paperWidth).toBe(80);
    });

    describe('margins and cut of the printer', () => {
        const connectWith = async () => {
            localStorage.setItem('stokity_printer_name', 'POS-58');
            (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
            (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockResolvedValue(undefined);
            (qzTray.listPrinters as ReturnType<typeof vi.fn>).mockResolvedValue(['POS-58', 'PDF']);
            const hook = renderHook(() => usePrinter());
            await waitFor(() => expect(hook.result.current.status).toBe('connected'));
            return hook;
        };

        it('starts with the profile every ticket always had', async () => {
            const { result } = await connectWith();

            expect(result.current.printProfile).toEqual(DEFAULT_PRINT_PROFILE);

            await act(async () => {
                await result.current.printReceipt(7);
            });
            expect(qzTray.printReceipt).toHaveBeenCalledWith(7, 'POS-58', DEFAULT_PRINT_PROFILE);
        });

        it('loads the profile saved on this computer and sends it with every ticket', async () => {
            const saved = { top: 8, feed: 8, cut: 'in_place', pad: 64 };
            localStorage.setItem('stokity_print_profile', JSON.stringify(saved));
            const { result } = await connectWith();

            expect(result.current.printProfile).toEqual(saved);

            await act(async () => {
                await result.current.printReceipt(1);
                await result.current.printReturn(2);
                await result.current.printCashSession(3);
                await result.current.printTest();
            });
            expect(qzTray.printReceipt).toHaveBeenCalledWith(1, 'POS-58', saved);
            expect(qzTray.printReturn).toHaveBeenCalledWith(2, 'POS-58', saved);
            expect(qzTray.printCashSession).toHaveBeenCalledWith(3, 'POS-58', saved);
            expect(qzTray.printTest).toHaveBeenCalledWith('POS-58', 80, saved);
        });

        it('ignores a damaged saved profile', async () => {
            localStorage.setItem('stokity_print_profile', '{top:');
            const { result } = await connectWith();

            expect(result.current.printProfile).toEqual(DEFAULT_PRINT_PROFILE);
        });

        it('saves a new profile and uses it right away', async () => {
            const { result } = await connectWith();
            const variantD = CALIBRATION_VARIANTS[3];

            act(() => {
                result.current.setPrintProfile(variantD.profile);
            });

            expect(localStorage.setItem).toHaveBeenCalledWith('stokity_print_profile', JSON.stringify(variantD.profile));
            expect(result.current.printProfile).toEqual(variantD.profile);

            await act(async () => {
                await result.current.printReceipt(9);
            });
            expect(qzTray.printReceipt).toHaveBeenLastCalledWith(9, 'POS-58', variantD.profile);
        });

        it('prints a calibration variant with the paper width and without touching the saved profile', async () => {
            const { result } = await connectWith();
            act(() => {
                result.current.setPaperWidth(58);
            });

            await act(async () => {
                await result.current.printCalibration(CALIBRATION_VARIANTS[1]);
            });

            expect(qzTray.printCalibration).toHaveBeenCalledWith('POS-58', 58, CALIBRATION_VARIANTS[1]);
            expect(result.current.printProfile).toEqual(DEFAULT_PRINT_PROFILE);
        });

        it('refuses to calibrate without a printer', async () => {
            (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
            (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockResolvedValue(undefined);
            (qzTray.listPrinters as ReturnType<typeof vi.fn>).mockResolvedValue([]);
            const { result } = renderHook(() => usePrinter());
            await waitFor(() => expect(result.current.status).toBe('connected'));

            await expect(result.current.printCalibration(CALIBRATION_VARIANTS[0])).rejects.toThrow('No hay impresora seleccionada');
            expect(qzTray.printCalibration).not.toHaveBeenCalled();
        });
    });

    describe('width ruler', () => {
        const connectWith = async (printers: string[], selected = '') => {
            localStorage.setItem('stokity_printer_name', selected);
            (qzTray.isConnected as ReturnType<typeof vi.fn>).mockResolvedValue(false);
            (qzTray.connectQZ as ReturnType<typeof vi.fn>).mockResolvedValue(undefined);
            (qzTray.listPrinters as ReturnType<typeof vi.fn>).mockResolvedValue(printers);
            const hook = renderHook(() => usePrinter());
            await waitFor(() => expect(hook.result.current.status).toBe('connected'));
            return hook;
        };

        it('prints the ruler on the selected printer with this computer profile', async () => {
            const { result } = await connectWith(['POS-58'], 'POS-58');

            await act(async () => {
                await result.current.printRuler();
            });

            expect(qzTray.printRuler).toHaveBeenCalledWith('POS-58', DEFAULT_PRINT_PROFILE);
        });

        it('refuses without a printer', async () => {
            const { result } = await connectWith([]);

            await expect(result.current.printRuler()).rejects.toThrow('No hay impresora seleccionada');
            expect(qzTray.printRuler).not.toHaveBeenCalled();
        });
    });
});
