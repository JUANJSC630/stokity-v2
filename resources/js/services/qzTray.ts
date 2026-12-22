/**
 * QZ Tray integration service
 *
 * QZ Tray is a local Java agent that bridges the browser to USB/network
 * printers.  The browser communicates via WebSocket on localhost:8181.
 *
 * Download: https://qz.io/download/
 */

import { DEFAULT_PRINT_PROFILE, printProfileQuery, type CalibrationVariant, type PrintProfile } from '@/lib/print-profile';

// Lazy import — qz-tray ships as a plain JS module (no TS types)
// eslint-disable-next-line @typescript-eslint/no-explicit-any
let _qz: any = null;

async function getQZ() {
    if (!_qz) {
        _qz = (await import('qz-tray')).default;
    }
    return _qz;
}

let _signingReady = false;

async function ensureSigning() {
    if (_signingReady) return;
    const qz = await getQZ();

    qz.security.setCertificatePromise((_resolve: (v: string) => void, _reject: (e: unknown) => void) => {
        fetch('/qz/certificate')
            .then((r) => r.text())
            .then(_resolve)
            .catch(_reject);
    });

    qz.security.setSignatureAlgorithm('SHA512');

    qz.security.setSignaturePromise((toSign: string) => (resolve: (v: string) => void, reject: (e: unknown) => void) => {
        fetch('/qz/sign?request=' + encodeURIComponent(toSign))
            .then((r) => r.text())
            .then(resolve)
            .catch(reject);
    });

    _signingReady = true;
}

/** Establish a WebSocket connection to the local QZ Tray agent. */
export async function connectQZ(): Promise<void> {
    const qz = await getQZ();
    await ensureSigning();

    if (qz.websocket.isActive()) return;

    await qz.websocket.connect({ retries: 1, delay: 1 });
}

/** Disconnect from QZ Tray. */
export async function disconnectQZ(): Promise<void> {
    const qz = await getQZ();
    if (qz.websocket.isActive()) {
        await qz.websocket.disconnect();
    }
}

/** Returns true when QZ Tray WebSocket is connected. */
export async function isConnected(): Promise<boolean> {
    const qz = await getQZ();
    return qz.websocket.isActive();
}

/**
 * List all printers known to the OS.
 * Returns empty array if QZ Tray is not running.
 */
export async function listPrinters(): Promise<string[]> {
    try {
        await connectQZ();
        const qz = await getQZ();
        const timeout = new Promise<never>((_, reject) => setTimeout(() => reject(new Error('timeout')), 5000));
        const result = await Promise.race([qz.printers.find(), timeout]);
        return Array.isArray(result) ? result : [result];
    } catch {
        return [];
    }
}

/**
 * Send raw ESC/POS bytes (base64-encoded) to the selected printer.
 *
 * @param printerName  Exact name as returned by listPrinters()
 * @param base64Data   Base64-encoded ESC/POS bytes from /print/receipt/{id}
 */
export async function printBase64(printerName: string, base64Data: string): Promise<void> {
    await connectQZ();
    const qz = await getQZ();

    // altPrinting / forceRaw: bypass the OS print driver and send raw bytes
    // directly to the USB port. Without this, macOS CUPS (and some Windows
    // drivers) inject their own ESC @ initialization before our data, which
    // retracts the paper and cuts off the top of the receipt.
    // altPrinting works on all QZ Tray versions; forceRaw was added in 2.2+.
    // Both have no effect on platforms that don't need them.
    const config = qz.configs.create(printerName, { altPrinting: true, forceRaw: true });
    const data = [{ type: 'raw', format: 'base64', data: base64Data }];

    try {
        await qz.print(config, data);
    } catch (err) {
        // qz-tray can throw "Cannot read properties of undefined (reading '0')" when
        // the WebSocket is active but the version handshake (semver) never completed.
        // Force a fresh reconnect and retry once.
        if (err instanceof TypeError && String(err.message).includes("reading '0'")) {
            await disconnectQZ();
            await connectQZ();
            const retryConfig = qz.configs.create(printerName, { altPrinting: true, forceRaw: true });
            await qz.print(retryConfig, data);
        } else {
            throw err;
        }
    }
}

/**
 * Fetch the test page from the server (it is built like every ticket, with the same margins and cut)
 * and send it to the printer.
 */
export async function printTest(printerName: string, paperWidth: 58 | 80 = 80, profile: PrintProfile = DEFAULT_PRINT_PROFILE): Promise<void> {
    await printBase64(printerName, await fetchTestPage(paperWidth, profile));
}

/**
 * Print the same calibration page several times in a row with the margins and cut of one variant.
 * The loss of the first lines shows from the second ticket on, so one print is not enough to judge.
 */
export async function printCalibration(printerName: string, paperWidth: 58 | 80, variant: CalibrationVariant, copies = 2): Promise<void> {
    const data = await fetchTestPage(paperWidth, variant.profile, variant.id);
    for (let copy = 0; copy < copies; copy++) {
        await printBase64(printerName, data);
    }
}

/**
 * Prints a ruler of 48 characters. It does not depend on the width chosen: an 80 mm printer holds it in one line
 * and a 58 mm one breaks it in two, which tells the paper width without knowing the printer's model.
 */
export async function printRuler(printerName: string, profile: PrintProfile): Promise<void> {
    const data = await fetchTestPage(80, profile, undefined, true);
    await printBase64(printerName, data);
}

async function fetchTestPage(paperWidth: number, profile: PrintProfile, variant?: string, ruler = false): Promise<string> {
    const query = `width=${paperWidth}&${printProfileQuery(profile)}${variant ? `&variant=${variant}` : ''}${ruler ? '&ruler=1' : ''}`;
    const res = await fetch(`/print/test?${query}`, {
        cache: 'no-cache',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });

    if (!res.ok) {
        throw new Error(`Test page fetch failed: ${res.status}`);
    }

    return ((await res.json()) as { data: string }).data;
}

/**
 * Fetch ESC/POS receipt bytes from the server and send to printer.
 */
export async function printReceipt(saleId: number, printerName: string, profile: PrintProfile = DEFAULT_PRINT_PROFILE): Promise<void> {
    // paper_width is read from ticket_config in DB — single source of truth.
    const res = await fetch(`/print/receipt/${saleId}?${printProfileQuery(profile)}`, {
        cache: 'no-cache',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });

    if (!res.ok) {
        throw new Error(`Receipt fetch failed: ${res.status}`);
    }

    const { data } = (await res.json()) as { data: string };
    await printBase64(printerName, data);
}

/**
 * Fetch ESC/POS cash session arqueo report from the server and send to printer.
 */
export async function printCashSession(sessionId: number, printerName: string, profile: PrintProfile = DEFAULT_PRINT_PROFILE): Promise<void> {
    const res = await fetch(`/print/cash-session/${sessionId}?${printProfileQuery(profile)}`, {
        cache: 'no-cache',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });

    if (!res.ok) {
        throw new Error(`Cash session report fetch failed: ${res.status}`);
    }

    const { data } = (await res.json()) as { data: string };
    await printBase64(printerName, data);
}

/**
 * Fetch ESC/POS return receipt bytes from the server and send to printer.
 */
export async function printReturn(saleReturnId: number, printerName: string, profile: PrintProfile = DEFAULT_PRINT_PROFILE): Promise<void> {
    const res = await fetch(`/print/return-receipt/${saleReturnId}?${printProfileQuery(profile)}`, {
        cache: 'no-cache',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });

    if (!res.ok) {
        throw new Error(`Return receipt fetch failed: ${res.status}`);
    }

    const { data } = (await res.json()) as { data: string };
    await printBase64(printerName, data);
}

/** Reads the XSRF-TOKEN cookie Laravel sets for the current session (needed for a plain `fetch` POST, unlike Inertia's own router which attaches it automatically). */
function readXsrfToken(): string {
    return decodeURIComponent(
        document.cookie
            .split('; ')
            .find((c) => c.startsWith('XSRF-TOKEN='))
            ?.split('=')
            .slice(1)
            .join('=') ?? '',
    );
}

/**
 * Fetch ESC/POS price-label bytes for one or more products and send to
 * printer — one cut label per product, in the order given.
 *
 * Returns how many labels the server actually printed, which can be less
 * than productIds.length: the server silently drops any product outside
 * the caller's branch/tenant instead of failing the whole batch.
 */
export async function printLabels(
    productIds: number[],
    printerName: string,
    profile: PrintProfile = DEFAULT_PRINT_PROFILE,
): Promise<{ printedCount: number }> {
    const res = await fetch(`/print/labels?${printProfileQuery(profile)}`, {
        method: 'POST',
        cache: 'no-cache',
        headers: {
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': readXsrfToken(),
        },
        body: JSON.stringify({ product_ids: productIds }),
    });

    if (!res.ok) {
        throw new Error(`Label print failed: ${res.status}`);
    }

    const { data, printed_count: printedCount } = (await res.json()) as { data: string; printed_count: number };
    await printBase64(printerName, data);
    return { printedCount };
}
