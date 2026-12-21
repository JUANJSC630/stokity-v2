import { act, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { CameraScanner, type CameraScannerProps } from '../camera-scanner';
import { ScanButton } from '../scan-button';

const env = vi.hoisted(() => ({
    detect: vi.fn(),
    loadDetector: vi.fn(),
    play: vi.fn(),
}));

vi.mock('@/lib/barcode-scanner', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/barcode-scanner')>()),
    loadDetector: env.loadDetector,
}));
vi.mock('@/hooks/use-sound', () => ({ useSound: () => ({ play: env.play }) }));

const code = (rawValue: string, format = 'ean_13') => [{ rawValue, format, boundingBox: { x: 270, y: 220, width: 100, height: 40 } }];

function makeTrack(options: { torch?: boolean; zoom?: { min: number; max: number; step: number }; deviceId?: string } = {}) {
    return {
        stop: vi.fn(),
        applyConstraints: vi.fn().mockResolvedValue(undefined),
        getCapabilities: vi.fn(() => ({ ...(options.torch ? { torch: true } : {}), ...(options.zoom ? { zoom: options.zoom } : {}) })),
        getSettings: vi.fn(() => ({ deviceId: options.deviceId ?? 'cam-back' })),
    };
}

let track: ReturnType<typeof makeTrack>;
let getUserMedia: ReturnType<typeof vi.fn>;
let enumerateDevices: ReturnType<typeof vi.fn>;

function installCamera(
    trackOptions: Parameters<typeof makeTrack>[0] = {},
    devices: { deviceId: string; kind: string }[] = [{ deviceId: 'cam-back', kind: 'videoinput' }],
) {
    track = makeTrack(trackOptions);
    getUserMedia = vi.fn().mockImplementation(async () => ({ getTracks: () => [track], getVideoTracks: () => [track] }));
    enumerateDevices = vi.fn().mockResolvedValue(devices);
    Object.defineProperty(navigator, 'mediaDevices', { value: { getUserMedia, enumerateDevices }, configurable: true });
}

async function settle(ms = 0) {
    await act(async () => {
        await vi.advanceTimersByTimeAsync(ms);
    });
}

function Harness(props: Partial<CameraScannerProps> & { initialOpen?: boolean }) {
    const [open, setOpen] = useState(props.initialOpen ?? true);
    return (
        <>
            <button onClick={() => setOpen(true)}>abrir</button>
            <CameraScanner open={open} onOpenChange={setOpen} onDetect={props.onDetect ?? vi.fn()} mode={props.mode} beep={props.beep} />
            <span data-testid="state">{open ? 'abierto' : 'cerrado'}</span>
        </>
    );
}

async function openScanner(props: Partial<CameraScannerProps> & { initialOpen?: boolean } = {}) {
    const view = render(<Harness {...props} />);
    await settle(0);
    return view;
}

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
    Object.defineProperty(HTMLMediaElement.prototype, 'play', { value: vi.fn().mockResolvedValue(undefined), configurable: true });
    Object.defineProperty(HTMLVideoElement.prototype, 'readyState', { get: () => 4, configurable: true });
    Object.defineProperty(HTMLVideoElement.prototype, 'videoWidth', { get: () => 640, configurable: true });
    Object.defineProperty(HTMLVideoElement.prototype, 'videoHeight', { get: () => 480, configurable: true });
});

beforeEach(() => {
    vi.clearAllMocks();
    vi.useFakeTimers();
    env.detect.mockResolvedValue([]);
    env.loadDetector.mockResolvedValue({ detect: env.detect });
    Object.defineProperty(navigator, 'vibrate', { value: vi.fn(), configurable: true });
    Object.defineProperty(document, 'hidden', { value: false, configurable: true });
    installCamera();
});

afterEach(() => {
    vi.useRealTimers();
});

describe('opening the camera', () => {
    it('asks for the rear camera and says it is opening until it is ready', async () => {
        render(<Harness />);

        expect(screen.getByText('Abriendo la cámara…')).toBeInTheDocument();
        await settle(0);

        expect(getUserMedia).toHaveBeenCalledWith({ video: expect.objectContaining({ facingMode: { ideal: 'environment' } }), audio: false });
        expect(screen.queryByText('Abriendo la cámara…')).not.toBeInTheDocument();
        expect(screen.getByLabelText('Imagen de la cámara')).toBeInTheDocument();
    });

    it('does not ask for the camera while it is closed', async () => {
        await openScanner({ initialOpen: false });

        expect(getUserMedia).not.toHaveBeenCalled();
    });

    it('asks for continuous focus', async () => {
        await openScanner();

        expect(track.applyConstraints).toHaveBeenCalledWith({ advanced: [{ focusMode: 'continuous' }] });
    });

    it('says how to give the permission when it is denied, and tries again on request', async () => {
        getUserMedia.mockRejectedValueOnce(Object.assign(new Error('x'), { name: 'NotAllowedError' }));
        await openScanner();

        expect(screen.getByRole('alert')).toHaveTextContent(/No hay permiso para usar la cámara/);

        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        await settle(0);

        expect(getUserMedia).toHaveBeenCalledTimes(2);
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('says there is no camera, without offering to retry', async () => {
        getUserMedia.mockRejectedValueOnce(Object.assign(new Error('x'), { name: 'NotFoundError' }));
        await openScanner();

        expect(screen.getByRole('alert')).toHaveTextContent('Este dispositivo no tiene cámara.');
        expect(screen.queryByRole('button', { name: 'Reintentar' })).not.toBeInTheDocument();
    });

    it('says the camera is busy when another app has it', async () => {
        getUserMedia.mockRejectedValueOnce(Object.assign(new Error('x'), { name: 'NotReadableError' }));
        await openScanner();

        expect(screen.getByRole('alert')).toHaveTextContent(/en uso por otra aplicación/);
    });

    it('says so when the browser has no camera at all', async () => {
        Object.defineProperty(navigator, 'mediaDevices', { value: undefined, configurable: true });
        await openScanner();

        expect(screen.getByRole('alert')).toHaveTextContent(/Este navegador no permite usar la cámara|conexión segura/);
    });

    it('says so when the reader could not be loaded, and gives the camera back', async () => {
        env.loadDetector.mockRejectedValueOnce(new Error('offline'));
        await openScanner();

        expect(screen.getByRole('alert')).toHaveTextContent(/No se pudo cargar el lector de códigos/);
        expect(screen.getByRole('button', { name: 'Reintentar' })).toBeInTheDocument();
        expect(track.stop).toHaveBeenCalled();
    });
});

describe('reading codes', () => {
    it('takes a code on its second read, tells the screen once, beeps and vibrates', async () => {
        const onDetect = vi.fn();
        env.detect.mockResolvedValue(code('7701234567890'));
        await openScanner({ onDetect });

        expect(onDetect).not.toHaveBeenCalled();

        await settle(100);
        expect(onDetect).toHaveBeenCalledTimes(1);
        expect(onDetect).toHaveBeenCalledWith('7701234567890', 'ean_13');
        expect(env.play).toHaveBeenCalledWith('success');
        expect(navigator.vibrate).toHaveBeenCalledWith(60);
    });

    it('does not repeat the code while the product stays in front of the camera', async () => {
        const onDetect = vi.fn();
        env.detect.mockResolvedValue(code('A1'));
        await openScanner({ onDetect });

        await settle(3000);

        expect(onDetect).toHaveBeenCalledTimes(1);
    });

    it('counts the product again after it was taken away and shown again', async () => {
        const onDetect = vi.fn();
        env.detect.mockResolvedValue(code('A1'));
        await openScanner({ onDetect });
        await settle(400);
        expect(onDetect).toHaveBeenCalledTimes(1);

        env.detect.mockResolvedValue([]);
        await settle(1200);
        env.detect.mockResolvedValue(code('A1'));
        await settle(400);

        expect(onDetect).toHaveBeenCalledTimes(2);
    });

    it('takes the next product after the first without closing', async () => {
        const onDetect = vi.fn();
        env.detect.mockResolvedValue(code('A1'));
        await openScanner({ onDetect });
        await settle(400);

        env.detect.mockResolvedValue(code('B2'));
        await settle(400);

        expect(onDetect.mock.calls.map((call) => call[0])).toEqual(['A1', 'B2']);
        expect(screen.getByTestId('state')).toHaveTextContent('abierto');
    });

    it('does not take a code that was read only once, like a misread', async () => {
        const onDetect = vi.fn();
        env.detect.mockResolvedValueOnce(code('7700000000000')).mockResolvedValue([]);
        await openScanner({ onDetect });

        await settle(2000);

        expect(onDetect).not.toHaveBeenCalled();
    });

    it('reads the code nearest to the middle when there are several', async () => {
        const onDetect = vi.fn();
        env.detect.mockResolvedValue([
            { rawValue: 'CORNER', format: 'ean_13', boundingBox: { x: 0, y: 0, width: 80, height: 30 } },
            { rawValue: 'MIDDLE', format: 'code_128', boundingBox: { x: 280, y: 220, width: 80, height: 30 } },
        ]);
        await openScanner({ onDetect });

        await settle(400);

        expect(onDetect).toHaveBeenCalledWith('MIDDLE', 'code_128');
    });

    it('keeps looking when a frame fails to be read', async () => {
        const onDetect = vi.fn();
        env.detect.mockRejectedValueOnce(new Error('frame')).mockResolvedValue(code('A1'));
        await openScanner({ onDetect });

        await settle(500);

        expect(onDetect).toHaveBeenCalledWith('A1', 'ean_13');
    });
});

describe('what the screen answers', () => {
    it('shows the answer over the picture and hides it after a moment', async () => {
        env.detect.mockResolvedValue(code('A1'));
        await openScanner({ onDetect: () => ({ kind: 'ok', text: 'Agregado: Aspirina' }) });

        await settle(400);
        expect(screen.getByText('Agregado: Aspirina')).toBeInTheDocument();

        await settle(2600);
        expect(screen.queryByText('Agregado: Aspirina')).not.toBeInTheDocument();
    });

    it('shows a refusal, vibrates differently and does not beep as a success, but keeps scanning', async () => {
        env.detect.mockResolvedValue(code('A1'));
        await openScanner({ onDetect: () => ({ kind: 'error', text: 'No se encontró «A1»' }), mode: 'single' });

        await settle(400);

        expect(screen.getByText('No se encontró «A1»')).toBeInTheDocument();
        expect(navigator.vibrate).toHaveBeenCalledWith([80, 60, 80]);
        expect(env.play).not.toHaveBeenCalled();
        expect(screen.getByTestId('state')).toHaveTextContent('abierto');
    });

    it('waits for an answer that takes time', async () => {
        env.detect.mockResolvedValue(code('A1'));
        const onDetect = vi.fn(
            () => new Promise<{ kind: 'ok'; text: string }>((resolve) => setTimeout(() => resolve({ kind: 'ok', text: 'Listo' }), 300)),
        );
        await openScanner({ onDetect });

        await settle(200);
        expect(screen.queryByText('Listo')).not.toBeInTheDocument();

        await settle(400);
        expect(screen.getByText('Listo')).toBeInTheDocument();
    });

    it('turns a failure of the screen into a refusal instead of breaking', async () => {
        env.detect.mockResolvedValue(code('A1'));
        await openScanner({
            onDetect: () => {
                throw new Error('boom');
            },
        });

        await settle(400);

        expect(screen.getByText('No se pudo usar el código leído.')).toBeInTheDocument();
    });

    it('closes after the first good code in single mode', async () => {
        env.detect.mockResolvedValue(code('A1'));
        await openScanner({ onDetect: vi.fn(), mode: 'single' });

        await settle(400);

        expect(screen.getByTestId('state')).toHaveTextContent('cerrado');
    });

    it('stays open in continuous mode, unless the screen asks to close', async () => {
        env.detect.mockResolvedValue(code('A1'));
        const { unmount } = await openScanner({ onDetect: () => ({ kind: 'ok', text: 'x' }) });
        await settle(400);
        expect(screen.getByTestId('state')).toHaveTextContent('abierto');
        unmount();

        await openScanner({ onDetect: () => ({ kind: 'ok', text: 'x', close: true }) });
        await settle(400);
        expect(screen.getByTestId('state')).toHaveTextContent('cerrado');
    });

    it('does not beep when asked not to', async () => {
        env.detect.mockResolvedValue(code('A1'));
        await openScanner({ onDetect: vi.fn(), beep: false });

        await settle(400);

        expect(env.play).not.toHaveBeenCalled();
    });
});

describe('giving the camera back', () => {
    it('stops the camera and the reading when it is closed', async () => {
        await openScanner();

        fireEvent.click(screen.getByRole('button', { name: 'Cerrar cámara' }));
        await settle(0);
        const calls = env.detect.mock.calls.length;
        await settle(1000);

        expect(screen.getByTestId('state')).toHaveTextContent('cerrado');
        expect(track.stop).toHaveBeenCalled();
        expect(env.detect.mock.calls.length).toBe(calls);
    });

    it('stops the camera when the page goes to the background and opens it again when it comes back', async () => {
        await openScanner();
        expect(getUserMedia).toHaveBeenCalledTimes(1);

        Object.defineProperty(document, 'hidden', { value: true, configurable: true });
        await act(async () => {
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await settle(0);
        expect(track.stop).toHaveBeenCalled();

        Object.defineProperty(document, 'hidden', { value: false, configurable: true });
        await act(async () => {
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await settle(0);

        expect(getUserMedia).toHaveBeenCalledTimes(2);
    });

    it('stops the camera when the screen is left', async () => {
        const { unmount } = await openScanner();

        unmount();

        expect(track.stop).toHaveBeenCalled();
    });

    it('gives the camera back when the person closes it before it was ready', async () => {
        let resolve: (stream: unknown) => void = () => undefined;
        getUserMedia.mockImplementationOnce(() => new Promise((r) => (resolve = r)));
        render(<Harness />);
        await settle(0);

        fireEvent.click(screen.getByRole('button', { name: 'Cerrar cámara' }));
        await settle(0);
        await act(async () => resolve({ getTracks: () => [track], getVideoTracks: () => [track] }));
        await settle(0);

        expect(track.stop).toHaveBeenCalled();
    });

    it('opens again on the rear camera, without asking for the camera twice', async () => {
        await openScanner();
        fireEvent.click(screen.getByRole('button', { name: 'Cerrar cámara' }));
        await settle(0);

        fireEvent.click(screen.getByText('abrir'));
        await settle(0);

        expect(getUserMedia).toHaveBeenCalledTimes(2);
        expect(getUserMedia).toHaveBeenLastCalledWith({ video: expect.objectContaining({ facingMode: { ideal: 'environment' } }), audio: false });
    });
});

describe('torch, zoom and cameras', () => {
    it('offers the torch only when the phone has one, and turns it on and off', async () => {
        installCamera({ torch: true });
        await openScanner();

        fireEvent.click(screen.getByRole('button', { name: 'Encender la linterna' }));
        await settle(0);
        expect(track.applyConstraints).toHaveBeenCalledWith({ advanced: [{ torch: true }] });

        fireEvent.click(screen.getByRole('button', { name: 'Apagar la linterna' }));
        await settle(0);
        expect(track.applyConstraints).toHaveBeenCalledWith({ advanced: [{ torch: false }] });
    });

    it('hides the torch when the phone has none', async () => {
        await openScanner();

        expect(screen.queryByRole('button', { name: /linterna/ })).not.toBeInTheDocument();
    });

    it('hides the torch again when the phone refuses it', async () => {
        installCamera({ torch: true });
        await openScanner();
        track.applyConstraints.mockRejectedValueOnce(new Error('no'));

        fireEvent.click(screen.getByRole('button', { name: 'Encender la linterna' }));
        await settle(0);

        expect(screen.queryByRole('button', { name: /linterna/ })).not.toBeInTheDocument();
    });

    it('offers a zoom slider when the camera has zoom', async () => {
        installCamera({ zoom: { min: 1, max: 4, step: 0.5 } });
        await openScanner();

        const slider = screen.getByLabelText('Zoom');
        fireEvent.change(slider, { target: { value: '2.5' } });
        await settle(0);

        expect(slider).toHaveAttribute('min', '1');
        expect(slider).toHaveAttribute('max', '4');
        expect(track.applyConstraints).toHaveBeenCalledWith({ advanced: [{ zoom: 2.5 }] });
    });

    it('has no zoom slider without zoom', async () => {
        await openScanner();

        expect(screen.queryByLabelText('Zoom')).not.toBeInTheDocument();
    });

    it('offers switching cameras only when there are several, and opens the next one', async () => {
        installCamera({}, [
            { deviceId: 'cam-back', kind: 'videoinput' },
            { deviceId: 'cam-front', kind: 'videoinput' },
            { deviceId: 'mic', kind: 'audioinput' },
        ]);
        await openScanner();

        fireEvent.click(screen.getByRole('button', { name: 'Cambiar de cámara' }));
        await settle(0);

        expect(getUserMedia).toHaveBeenCalledTimes(2);
        expect(getUserMedia).toHaveBeenLastCalledWith({ video: expect.objectContaining({ deviceId: { exact: 'cam-front' } }), audio: false });
    });

    it('does not offer switching with a single camera', async () => {
        await openScanner();

        expect(screen.queryByRole('button', { name: 'Cambiar de cámara' })).not.toBeInTheDocument();
    });
});

describe('the camera button', () => {
    it('is not drawn where there is no camera', () => {
        Object.defineProperty(navigator, 'mediaDevices', { value: undefined, configurable: true });

        render(<ScanButton onDetect={vi.fn()} />);

        expect(screen.queryByRole('button', { name: 'Escanear con la cámara' })).not.toBeInTheDocument();
    });

    it('opens the scanner and passes the codes on', async () => {
        const onDetect = vi.fn();
        env.detect.mockResolvedValue(code('7701234567890'));
        render(<ScanButton onDetect={onDetect} mode="single" label="Escanear el código del producto" />);

        fireEvent.click(screen.getByRole('button', { name: 'Escanear el código del producto' }));
        await settle(500);

        expect(onDetect).toHaveBeenCalledWith('7701234567890', 'ean_13');
    });
});
