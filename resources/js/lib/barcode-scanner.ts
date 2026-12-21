/**
 * Reading barcodes with the phone's camera so it behaves like a hardware scanner: it reads on its own,
 * counts a product once while it is in front of the camera, and does not take a misread for a code.
 * Everything here is plain logic (no React), so it is tested without a camera.
 */

/** The formats of the products we sell, plus QR. Code 39 and ITF have no check digit, hence the double read below. */
export const SCAN_FORMATS = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'itf', 'qr_code'] as const;

export interface DetectedCode {
    rawValue: string;
    format: string;
    boundingBox?: { x: number; y: number; width: number; height: number };
}

/** What both the browser's own BarcodeDetector and the WebAssembly one answer to. */
export interface CodeDetector {
    detect(source: HTMLVideoElement): Promise<DetectedCode[]>;
}

/** How long the same code may be away from the camera and still count as the same product in front of it. */
export const ABSENT_MS = 700;
/** The two reads that confirm a code must come this close together. */
export const CONFIRM_WINDOW_MS = 800;
export const CONFIRM_READS = 2;
/** The camera is looked at about 11 times a second: fast for a hand, light for a cheap phone. */
export const SCAN_INTERVAL_MS = 90;

export interface ScanFilter {
    /** Feed every code read; it answers with the code only when it must be taken as a new scan. */
    push(code: string, now: number): string | null;
    reset(): void;
}

/**
 * Takes a code once per time it is shown: it needs two reads in a row to believe it (a misread rarely repeats
 * itself), ignores it while it stays in view, and takes it again after it has been away for a moment.
 */
export function createScanFilter({ confirmReads = CONFIRM_READS, confirmWindowMs = CONFIRM_WINDOW_MS, absentMs = ABSENT_MS } = {}): ScanFilter {
    let current: { code: string; lastSeenAt: number } | null = null;
    let pending: { code: string; reads: number; lastAt: number } | null = null;

    return {
        push(code, now) {
            if (current && current.code === code && now - current.lastSeenAt < absentMs) {
                current.lastSeenAt = now;
                return null;
            }

            pending =
                pending && pending.code === code && now - pending.lastAt <= confirmWindowMs
                    ? { ...pending, reads: pending.reads + 1, lastAt: now }
                    : { code, reads: 1, lastAt: now };

            if (pending.reads < confirmReads) return null;

            current = { code, lastSeenAt: now };
            pending = null;

            return code;
        },
        reset() {
            current = null;
            pending = null;
        },
    };
}

/** With several codes in the frame, the one nearest to the middle is the one the person is aiming at. */
export function pickCenterMost(codes: DetectedCode[], width: number, height: number): DetectedCode | null {
    const valid = codes.filter((code) => typeof code.rawValue === 'string' && code.rawValue.trim() !== '');
    if (valid.length <= 1) return valid[0] ?? null;

    const distance = (code: DetectedCode) => {
        const box = code.boundingBox;
        if (!box) return Number.POSITIVE_INFINITY;

        return Math.hypot(box.x + box.width / 2 - width / 2, box.y + box.height / 2 - height / 2);
    };

    return [...valid].sort((a, b) => distance(a) - distance(b))[0];
}

/**
 * The codes to look the product up by. A UPC-A (12 digits) is an EAN-13 with a leading zero, and cameras
 * report one or the other depending on the phone, so a product saved either way is still found.
 */
export function candidateCodes(raw: string): string[] {
    const code = raw.trim();
    if (code === '') return [];

    const candidates = [code];
    if (/^\d{12}$/.test(code)) candidates.push(`0${code}`);
    if (/^0\d{12}$/.test(code)) candidates.push(code.slice(1));

    return candidates;
}

interface ScannedProduct {
    code: string;
    scanned_presentation?: unknown;
}

/**
 * The product whose code is exactly the one read. A search by name that happens to match is not a scan:
 * it would put the wrong product in the cart, so only an exact code (or a box's barcode) counts.
 */
export async function resolveScannedProduct<T extends ScannedProduct>(raw: string, search: (query: string) => Promise<T[]>): Promise<T | null> {
    for (const code of candidateCodes(raw)) {
        const results = await search(code);
        const exact =
            results.find((product) => product.code?.toLowerCase() === code.toLowerCase()) ?? results.find((product) => product.scanned_presentation);
        if (exact) return exact;
    }

    return null;
}

/** Looks products up on the server by the code read; the screens that add a product by scanning use it with resolveScannedProduct. */
export async function searchProductsByCode<T extends ScannedProduct>(query: string): Promise<T[]> {
    const response = await fetch(`/api/products/search?${new URLSearchParams({ q: query })}`, { headers: { Accept: 'application/json' } });
    if (!response.ok) throw new Error('search');

    return response.json();
}

export interface CameraProblem {
    message: string;
    /** A new try can help (permission just given, camera freed); the others cannot be fixed from the screen. */
    canRetry: boolean;
}

/** Why the camera cannot be used here, before even asking for it; null when it can be tried. */
export function cameraUnsupportedReason(): CameraProblem | null {
    if (typeof navigator === 'undefined' || !navigator.mediaDevices?.getUserMedia) {
        return typeof window !== 'undefined' && window.isSecureContext === false
            ? { message: 'La cámara solo funciona en una conexión segura (https).', canRetry: false }
            : { message: 'Este navegador no permite usar la cámara. Prueba con Chrome o Safari actualizado.', canRetry: false };
    }

    return null;
}

/** The camera is offered only where it can work. */
export function isCameraSupported(): boolean {
    return cameraUnsupportedReason() === null;
}

/** What went wrong opening the camera, in words a cashier understands. */
export function describeCameraError(error: unknown): CameraProblem {
    const name = (error as { name?: string } | null)?.name ?? '';

    if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') {
        return {
            message:
                'No hay permiso para usar la cámara. Actívalo en la configuración del navegador (el candado junto a la dirección) y vuelve a intentarlo.',
            canRetry: true,
        };
    }
    if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
        return { message: 'Este dispositivo no tiene cámara.', canRetry: false };
    }
    if (name === 'NotReadableError' || name === 'TrackStartError' || name === 'AbortError') {
        return { message: 'La cámara está en uso por otra aplicación. Ciérrala y vuelve a intentarlo.', canRetry: true };
    }
    if (name === 'OverconstrainedError') {
        return { message: 'No se pudo abrir la cámara elegida. Prueba con otra.', canRetry: true };
    }

    return { message: 'No se pudo abrir la cámara. Vuelve a intentarlo.', canRetry: true };
}

type NativeDetectorConstructor = {
    new (options: { formats: string[] }): CodeDetector;
    getSupportedFormats(): Promise<string[]>;
};

/**
 * The browser's own detector when it reads what we need (fast, on the chip: Chrome on Android), and ZXing
 * compiled to WebAssembly otherwise (iPhone, Safari, Firefox). The .wasm is served by this app, not by a CDN,
 * so reading does not depend on a third party being up.
 */
export async function loadDetector(): Promise<CodeDetector> {
    const Native = typeof window !== 'undefined' ? (window as unknown as { BarcodeDetector?: NativeDetectorConstructor }).BarcodeDetector : undefined;

    if (Native) {
        try {
            const supported = await Native.getSupportedFormats();
            const formats = SCAN_FORMATS.filter((format) => supported.includes(format));
            if (formats.includes('ean_13') && formats.includes('code_128')) return new Native({ formats });
        } catch {
            // the native one is not usable here: the WebAssembly one takes over
        }
    }

    const [{ BarcodeDetector, prepareZXingModule }, { default: wasmUrl }] = await Promise.all([
        import('barcode-detector/ponyfill'),
        import('zxing-wasm/reader/zxing_reader.wasm?url'),
    ]);

    prepareZXingModule({
        overrides: { locateFile: (path: string, prefix: string) => (path.endsWith('.wasm') ? wasmUrl : prefix + path) },
    });

    return new BarcodeDetector({ formats: [...SCAN_FORMATS] }) as unknown as CodeDetector;
}
