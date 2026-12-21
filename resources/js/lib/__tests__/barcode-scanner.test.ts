import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    ABSENT_MS,
    cameraUnsupportedReason,
    candidateCodes,
    createScanFilter,
    describeCameraError,
    isCameraSupported,
    loadDetector,
    pickCenterMost,
    resolveScannedProduct,
    SCAN_FORMATS,
} from '../barcode-scanner';

const zxing = vi.hoisted(() => ({ prepare: vi.fn(), instances: [] as { formats: string[] }[] }));

vi.mock('barcode-detector/ponyfill', () => ({
    prepareZXingModule: zxing.prepare,
    BarcodeDetector: class {
        formats: string[];
        constructor(options: { formats: string[] }) {
            this.formats = options.formats;
            zxing.instances.push(options);
        }
        detect = vi.fn();
    },
}));
vi.mock('zxing-wasm/reader/zxing_reader.wasm?url', () => ({ default: '/build/assets/zxing_reader-abc.wasm' }));

describe('scan filter: a code counts once per time it is shown', () => {
    it('does not believe a single read, so a misread does not become a scan', () => {
        const filter = createScanFilter();

        expect(filter.push('7701234567890', 1000)).toBeNull();
    });

    it('takes a code on its second read in a row', () => {
        const filter = createScanFilter();

        filter.push('7701234567890', 1000);

        expect(filter.push('7701234567890', 1100)).toBe('7701234567890');
    });

    it('does not repeat the code while it stays in front of the camera', () => {
        const filter = createScanFilter();
        filter.push('A', 1000);
        filter.push('A', 1100);

        const later = [1200, 1300, 1400, 2000, 2600].map((time) => filter.push('A', time));

        expect(later).toEqual([null, null, null, null, null]);
    });

    it('takes the same code again after it was away for a moment, like passing the product again', () => {
        const filter = createScanFilter();
        filter.push('A', 1000);
        filter.push('A', 1100);

        expect(filter.push('A', 1100 + ABSENT_MS + 1)).toBeNull();
        expect(filter.push('A', 1100 + ABSENT_MS + 100)).toBe('A');
    });

    it('does not confirm two reads that are too far apart', () => {
        const filter = createScanFilter();
        filter.push('A', 1000);

        expect(filter.push('A', 2000)).toBeNull();
        expect(filter.push('A', 2100)).toBe('A');
    });

    it('does not mix the reads of two different codes', () => {
        const filter = createScanFilter();

        expect([filter.push('A', 1000), filter.push('B', 1050), filter.push('A', 1100)]).toEqual([null, null, null]);
    });

    it('switches to another code that appears while the first is still in view', () => {
        const filter = createScanFilter();
        filter.push('A', 1000);
        filter.push('A', 1100);

        expect(filter.push('B', 1200)).toBeNull();
        expect(filter.push('B', 1300)).toBe('B');
    });

    it('forgets everything on reset', () => {
        const filter = createScanFilter();
        filter.push('A', 1000);
        filter.push('A', 1100);

        filter.reset();

        expect(filter.push('A', 1200)).toBeNull();
        expect(filter.push('A', 1300)).toBe('A');
    });

    it('lets the number of reads be tuned', () => {
        const filter = createScanFilter({ confirmReads: 1 });

        expect(filter.push('A', 1000)).toBe('A');
    });
});

describe('the code the person is aiming at', () => {
    const code = (rawValue: string, x: number, y: number) => ({ rawValue, format: 'ean_13', boundingBox: { x, y, width: 100, height: 40 } });

    it('is the one nearest to the middle of the picture', () => {
        const picked = pickCenterMost([code('side', 0, 0), code('middle', 270, 220), code('corner', 500, 400)], 640, 480);

        expect(picked?.rawValue).toBe('middle');
    });

    it('is the only one when there is one, and nothing when there is none or they are empty', () => {
        expect(pickCenterMost([code('one', 0, 0)], 640, 480)?.rawValue).toBe('one');
        expect(pickCenterMost([], 640, 480)).toBeNull();
        expect(pickCenterMost([{ rawValue: '  ', format: 'ean_13' }], 640, 480)).toBeNull();
    });

    it('does not fail when a code has no position', () => {
        const picked = pickCenterMost([{ rawValue: 'a', format: 'ean_13' }, code('b', 270, 220)], 640, 480);

        expect(picked?.rawValue).toBe('b');
    });
});

describe('candidate codes', () => {
    it.each([
        ['7701234567890', ['7701234567890']],
        ['  SKU-001  ', ['SKU-001']],
        ['012345678905', ['012345678905', '0012345678905']],
        ['0012345678905', ['0012345678905', '012345678905']],
        ['96385074', ['96385074']],
        ['', []],
        ['   ', []],
    ])('%j → %j', (raw, expected) => {
        expect(candidateCodes(raw)).toEqual(expected);
    });
});

describe('finding the product of a scanned code', () => {
    const product = (code: string, extra: object = {}) => ({ id: 1, code, name: `P ${code}`, ...extra });

    it('takes the product with exactly that code, ignoring case', async () => {
        const search = vi.fn().mockResolvedValue([product('ABC-1')]);

        expect((await resolveScannedProduct('abc-1', search))?.code).toBe('ABC-1');
        expect(search).toHaveBeenCalledWith('abc-1');
    });

    it('does not take a product that only matches by name or description', async () => {
        const search = vi.fn().mockResolvedValue([product('OTHER', { name: 'Contiene 7701234567890 en el nombre' })]);

        expect(await resolveScannedProduct('7701234567890', search)).toBeNull();
    });

    it('finds a product saved as UPC-A when the camera read it as EAN-13, and the other way round', async () => {
        const saved = product('012345678905');
        const search = vi.fn(async (query: string) => (query === '012345678905' ? [saved] : []));

        expect(await resolveScannedProduct('0012345678905', search)).toBe(saved);

        const savedEan = product('0012345678905');
        const searchEan = vi.fn(async (query: string) => (query === '0012345678905' ? [savedEan] : []));

        expect(await resolveScannedProduct('012345678905', searchEan)).toBe(savedEan);
        expect(searchEan).toHaveBeenNthCalledWith(1, '012345678905');
        expect(searchEan).toHaveBeenNthCalledWith(2, '0012345678905');
    });

    it('takes a product found through the barcode of one of its boxes', async () => {
        const box = product('PARACETAMOL', { scanned_presentation: { id: 3, name: 'Caja x30', units: 30 } });

        expect(await resolveScannedProduct('7709990001112', vi.fn().mockResolvedValue([box]))).toBe(box);
    });

    it('answers nothing when nothing matches, and never searches for an empty code', async () => {
        const search = vi.fn().mockResolvedValue([]);

        expect(await resolveScannedProduct('7701234567890', search)).toBeNull();
        expect(await resolveScannedProduct('   ', search)).toBeNull();
        expect(search).toHaveBeenCalledTimes(1);
    });
});

describe('what went wrong with the camera, in words', () => {
    it.each([
        ['NotAllowedError', /No hay permiso/, true],
        ['SecurityError', /No hay permiso/, true],
        ['NotFoundError', /no tiene cámara/, false],
        ['NotReadableError', /en uso por otra aplicación/, true],
        ['OverconstrainedError', /otra/, true],
        ['Whatever', /No se pudo abrir la cámara/, true],
    ])('%s', (name, message, canRetry) => {
        const problem = describeCameraError(Object.assign(new Error('x'), { name }));

        expect(problem.message).toMatch(message);
        expect(problem.canRetry).toBe(canRetry);
    });

    it('does not fail with something that is not an error', () => {
        expect(describeCameraError(null).canRetry).toBe(true);
        expect(describeCameraError('boom').message).toMatch(/No se pudo abrir/);
    });
});

describe('where the camera can be used', () => {
    const original = Object.getOwnPropertyDescriptor(navigator, 'mediaDevices');
    const setMedia = (value: unknown) => Object.defineProperty(navigator, 'mediaDevices', { value, configurable: true });

    afterEach(() => {
        if (original) Object.defineProperty(navigator, 'mediaDevices', original);
        else Reflect.deleteProperty(navigator, 'mediaDevices');
        vi.unstubAllGlobals();
    });

    it('is offered when the browser has getUserMedia', () => {
        setMedia({ getUserMedia: vi.fn() });

        expect(isCameraSupported()).toBe(true);
        expect(cameraUnsupportedReason()).toBeNull();
    });

    it('says the connection must be secure when the page is not', () => {
        setMedia(undefined);
        vi.stubGlobal('isSecureContext', false);

        expect(cameraUnsupportedReason()?.message).toMatch(/conexión segura/);
        expect(isCameraSupported()).toBe(false);
    });

    it('says the browser cannot when it just has no camera API', () => {
        setMedia(undefined);
        vi.stubGlobal('isSecureContext', true);

        expect(cameraUnsupportedReason()?.message).toMatch(/Este navegador no permite/);
    });
});

describe('the detector', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        zxing.instances.length = 0;
    });
    afterEach(() => vi.unstubAllGlobals());

    it('uses the one the browser has when it reads EAN-13 and Code 128, asking only for what it supports', async () => {
        const created: { formats: string[] }[] = [];
        class Native {
            static getSupportedFormats = vi.fn().mockResolvedValue(['ean_13', 'code_128', 'qr_code', 'aztec', 'pdf417']);
            constructor(options: { formats: string[] }) {
                created.push(options);
            }
        }
        vi.stubGlobal('BarcodeDetector', Native);

        const detector = await loadDetector();

        expect(detector).toBeInstanceOf(Native);
        expect(created[0].formats).toEqual(['ean_13', 'code_128', 'qr_code']);
        expect(zxing.prepare).not.toHaveBeenCalled();
    });

    it('uses WebAssembly when the browser has none, serving the .wasm from this app', async () => {
        vi.stubGlobal('BarcodeDetector', undefined);

        await loadDetector();

        expect(zxing.instances[0].formats).toEqual([...SCAN_FORMATS]);
        const { overrides } = zxing.prepare.mock.calls[0][0];
        expect(overrides.locateFile('zxing_reader.wasm', 'https://x/')).toBe('/build/assets/zxing_reader-abc.wasm');
        expect(overrides.locateFile('other.js', 'https://x/')).toBe('https://x/other.js');
    });

    it('uses WebAssembly when the one in the browser cannot read what the shop sells', async () => {
        class Native {
            static getSupportedFormats = vi.fn().mockResolvedValue(['qr_code']);
        }
        vi.stubGlobal('BarcodeDetector', Native);

        await loadDetector();

        expect(zxing.instances).toHaveLength(1);
    });

    it('uses WebAssembly when asking the browser fails', async () => {
        class Native {
            static getSupportedFormats = vi.fn().mockRejectedValue(new Error('no'));
        }
        vi.stubGlobal('BarcodeDetector', Native);

        await loadDetector();

        expect(zxing.instances).toHaveLength(1);
    });
});
