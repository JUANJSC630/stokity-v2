import { parsePrintProfile, type CalibrationVariant, type PrintProfile } from '@/lib/print-profile';
import {
    connectQZ,
    disconnectQZ,
    isConnected,
    listPrinters,
    printCalibration as qzPrintCalibration,
    printCashSession as qzPrintCashSession,
    printLabels as qzPrintLabels,
    printReceipt as qzPrintReceipt,
    printReturn as qzPrintReturn,
    printRuler as qzPrintRuler,
    printTest as qzPrintTest,
} from '@/services/qzTray';
import { useCallback, useEffect, useRef, useState } from 'react';

const STORAGE_PRINTER_KEY = 'stokity_printer_name';
const STORAGE_WIDTH_KEY = 'stokity_printer_width';
const STORAGE_AUTO_PRINT_KEY = 'stokity_auto_print';
const STORAGE_PROFILE_KEY = 'stokity_print_profile';
const STORAGE_QZ_DISABLED_KEY = 'stokity_qz_disabled';

type PrinterStatus = 'idle' | 'connecting' | 'connected' | 'error' | 'unavailable';

export interface PrinterState {
    status: PrinterStatus;
    printers: string[];
    selectedPrinter: string;
    paperWidth: 58 | 80;
    autoPrint: boolean;
    /** Margins and cut of this computer's printer, found with the calibration pages. */
    printProfile: PrintProfile;
    setSelectedPrinter: (name: string) => void;
    setPaperWidth: (w: 58 | 80) => void;
    setAutoPrint: (v: boolean) => void;
    setPrintProfile: (profile: PrintProfile) => void;
    connect: () => Promise<void>;
    disconnect: () => Promise<void>;
    printReceipt: (saleId: number) => Promise<void>;
    printReturn: (saleReturnId: number) => Promise<void>;
    printCashSession: (sessionId: number) => Promise<void>;
    printLabels: (productIds: number[]) => Promise<{ printedCount: number }>;
    printTest: () => Promise<void>;
    /** Prints a variant's test page twice in a row, to see whether the second ticket keeps its first lines. */
    printCalibration: (variant: CalibrationVariant) => Promise<void>;
    /** Prints a ruler of 48 characters: it comes out whole on 80 mm paper and broken in two on 58 mm. */
    printRuler: () => Promise<void>;
    errorMessage: string | null;
}

export function usePrinter(): PrinterState {
    const [status, setStatus] = useState<PrinterStatus>('idle');
    const [printers, setPrinters] = useState<string[]>([]);
    const [selectedPrinter, setSelectedPrinterState] = useState<string>(() => localStorage.getItem(STORAGE_PRINTER_KEY) ?? '');
    const [paperWidth, setPaperWidthState] = useState<58 | 80>(() => (Number(localStorage.getItem(STORAGE_WIDTH_KEY)) as 58 | 80) || 80);
    const [autoPrint, setAutoPrintState] = useState<boolean>(() => localStorage.getItem(STORAGE_AUTO_PRINT_KEY) !== 'false');
    const [printProfile, setPrintProfileState] = useState<PrintProfile>(() => parsePrintProfile(localStorage.getItem(STORAGE_PROFILE_KEY)));
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const didAutoConnect = useRef(false);

    const setSelectedPrinter = useCallback((name: string) => {
        setSelectedPrinterState(name);
        localStorage.setItem(STORAGE_PRINTER_KEY, name);
    }, []);

    const setPaperWidth = useCallback((w: 58 | 80) => {
        setPaperWidthState(w);
        localStorage.setItem(STORAGE_WIDTH_KEY, String(w));
    }, []);

    const setAutoPrint = useCallback((v: boolean) => {
        setAutoPrintState(v);
        localStorage.setItem(STORAGE_AUTO_PRINT_KEY, String(v));
    }, []);

    const setPrintProfile = useCallback((profile: PrintProfile) => {
        setPrintProfileState(profile);
        localStorage.setItem(STORAGE_PROFILE_KEY, JSON.stringify(profile));
    }, []);

    const connect = useCallback(async () => {
        sessionStorage.removeItem(STORAGE_QZ_DISABLED_KEY);
        setStatus('connecting');
        setErrorMessage(null);
        try {
            await connectQZ();
            setStatus('connected');
            const found = await listPrinters();
            setPrinters(found);

            // Auto-select saved printer if still available
            const saved = localStorage.getItem(STORAGE_PRINTER_KEY) ?? '';
            if (saved && found.includes(saved)) {
                setSelectedPrinterState(saved);
            } else if (found.length > 0 && !saved) {
                setSelectedPrinter(found[0]);
            }
        } catch {
            setStatus('unavailable');
            setErrorMessage('QZ Tray no está instalado o no está ejecutándose.');
        }
    }, [setSelectedPrinter]);

    // Auto-connect once on mount — skipped if user explicitly disconnected
    useEffect(() => {
        if (didAutoConnect.current) return;
        didAutoConnect.current = true;

        if (sessionStorage.getItem(STORAGE_QZ_DISABLED_KEY) === 'true') {
            setStatus('idle');
            return;
        }

        isConnected()
            .then((active) => {
                if (active) {
                    setStatus('connected');
                    listPrinters().then(setPrinters);
                } else {
                    connect();
                }
            })
            .catch(() => {
                connect();
            });
    }, [connect]);

    const disconnect = useCallback(async () => {
        sessionStorage.setItem(STORAGE_QZ_DISABLED_KEY, 'true');
        await disconnectQZ();
        setStatus('idle');
        setPrinters([]);
    }, []);

    // No disconnect on unmount — QZ Tray WebSocket is a singleton that should
    // stay alive across page navigations. Disconnecting here breaks pages that
    // mount right after (e.g. navigating from /printer to /ticket).
    // The browser naturally closes the WebSocket when the tab is closed.

    const printReceipt = useCallback(
        async (saleId: number) => {
            if (!selectedPrinter) throw new Error('No hay impresora seleccionada');
            if (status !== 'connected') throw new Error('QZ Tray no está conectado');

            await qzPrintReceipt(saleId, selectedPrinter, printProfile);
        },
        [selectedPrinter, status, printProfile],
    );

    const printReturn = useCallback(
        async (saleReturnId: number) => {
            if (!selectedPrinter) throw new Error('No hay impresora seleccionada');
            if (status !== 'connected') throw new Error('QZ Tray no está conectado');

            await qzPrintReturn(saleReturnId, selectedPrinter, printProfile);
        },
        [selectedPrinter, status, printProfile],
    );

    const printCashSession = useCallback(
        async (sessionId: number) => {
            if (!selectedPrinter) throw new Error('No hay impresora seleccionada');
            if (status !== 'connected') throw new Error('QZ Tray no está conectado');

            await qzPrintCashSession(sessionId, selectedPrinter, printProfile);
        },
        [selectedPrinter, status, printProfile],
    );

    const printLabels = useCallback(
        async (productIds: number[]) => {
            if (!selectedPrinter) throw new Error('No hay impresora seleccionada');
            if (status !== 'connected') throw new Error('QZ Tray no está conectado');

            return await qzPrintLabels(productIds, selectedPrinter, printProfile);
        },
        [selectedPrinter, status, printProfile],
    );

    const printTest = useCallback(async () => {
        if (!selectedPrinter) throw new Error('No hay impresora seleccionada');
        if (status !== 'connected') throw new Error('QZ Tray no está conectado');

        await qzPrintTest(selectedPrinter, paperWidth, printProfile);
    }, [selectedPrinter, paperWidth, status, printProfile]);

    const printCalibration = useCallback(
        async (variant: CalibrationVariant) => {
            if (!selectedPrinter) throw new Error('No hay impresora seleccionada');
            if (status !== 'connected') throw new Error('QZ Tray no está conectado');

            await qzPrintCalibration(selectedPrinter, paperWidth, variant);
        },
        [selectedPrinter, paperWidth, status],
    );

    const printRuler = useCallback(async () => {
        if (!selectedPrinter) throw new Error('No hay impresora seleccionada');
        if (status !== 'connected') throw new Error('QZ Tray no está conectado');

        await qzPrintRuler(selectedPrinter, printProfile);
    }, [selectedPrinter, status, printProfile]);

    return {
        status,
        printers,
        selectedPrinter,
        paperWidth,
        autoPrint,
        printProfile,
        setSelectedPrinter,
        setPaperWidth,
        setAutoPrint,
        setPrintProfile,
        connect,
        disconnect,
        printReceipt,
        printReturn,
        printCashSession,
        printLabels,
        printTest,
        printCalibration,
        printRuler,
        errorMessage,
    };
}
