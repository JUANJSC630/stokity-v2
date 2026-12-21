import { Button } from '@/components/ui/button';
import { Dialog, DialogDescription, DialogOverlay, DialogPortal, DialogTitle } from '@/components/ui/dialog';
import { useSound } from '@/hooks/use-sound';
import {
    cameraUnsupportedReason,
    createScanFilter,
    describeCameraError,
    loadDetector,
    pickCenterMost,
    SCAN_INTERVAL_MS,
    type CameraProblem,
} from '@/lib/barcode-scanner';
import { cn } from '@/lib/utils';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { Flashlight, FlashlightOff, Loader2, SwitchCamera, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

/** What the screen that used the code answers, shown over the picture so the person sees it without looking away. */
export interface ScanResult {
    kind: 'ok' | 'error';
    text: string;
    /** Close the camera now (an `ok` in `single` mode does it by itself). */
    close?: boolean;
}

export interface CameraScannerProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Called once per code taken; it may answer with what to show. */
    onDetect: (code: string, format: string) => ScanResult | void | Promise<ScanResult | void>;
    /** `continuous` keeps scanning product after product (POS); `single` closes after the first good code. */
    mode?: 'continuous' | 'single';
    title?: string;
    /** Beep on each code. Off where the screen already plays its own sound. */
    beep?: boolean;
}

type TrackCapabilities = MediaTrackCapabilities & { torch?: boolean; zoom?: { min: number; max: number; step?: number } };

const FEEDBACK_MS = 2500;

/**
 * Reads barcodes with the camera as a hardware scanner would: no button to press, one scan per product shown,
 * with a beep and a flash. It asks for the camera only while it is open and gives it back when it closes or
 * the page goes to the background.
 */
export function CameraScanner({ open, onOpenChange, onDetect, mode = 'continuous', title = 'Escanear código', beep = true }: CameraScannerProps) {
    const videoRef = useRef<HTMLVideoElement>(null);
    const trackRef = useRef<MediaStreamTrack | null>(null);
    const onDetectRef = useRef(onDetect);
    const onOpenChangeRef = useRef(onOpenChange);
    const modeRef = useRef(mode);
    const beepRef = useRef(beep);
    const { play } = useSound();
    const playRef = useRef(play);

    const [status, setStatus] = useState<'starting' | 'scanning' | 'error'>('starting');
    const [problem, setProblem] = useState<CameraProblem | null>(null);
    const [hidden, setHidden] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const [deviceId, setDeviceId] = useState<string | null>(null);
    const [devices, setDevices] = useState<MediaDeviceInfo[]>([]);
    const [torch, setTorch] = useState<{ supported: boolean; on: boolean }>({ supported: false, on: false });
    const [zoom, setZoom] = useState<{ min: number; max: number; step: number; value: number } | null>(null);
    const [flash, setFlash] = useState(false);
    const [feedback, setFeedback] = useState<ScanResult | null>(null);
    const feedbackTimer = useRef<ReturnType<typeof setTimeout> | null>(null);

    useEffect(() => {
        onDetectRef.current = onDetect;
        onOpenChangeRef.current = onOpenChange;
        modeRef.current = mode;
        beepRef.current = beep;
        playRef.current = play;
    });

    // The camera is not kept while the page is in the background.
    useEffect(() => {
        const onVisibility = () => setHidden(document.hidden);
        document.addEventListener('visibilitychange', onVisibility);

        return () => document.removeEventListener('visibilitychange', onVisibility);
    }, []);

    // Each time it is opened again it starts on the default (rear) camera, with nothing left over.
    useEffect(() => {
        if (!open) {
            setDeviceId(null);
            setFeedback(null);
        }
    }, [open]);

    useEffect(() => {
        if (!open || hidden) return;

        let cancelled = false;
        let stream: MediaStream | null = null;
        let attached: HTMLVideoElement | null = null;
        let timer: ReturnType<typeof setTimeout> | null = null;
        const filter = createScanFilter();

        const show = (result: ScanResult) => {
            setFeedback(result);
            if (feedbackTimer.current) clearTimeout(feedbackTimer.current);
            feedbackTimer.current = setTimeout(() => setFeedback(null), FEEDBACK_MS);
        };

        const accept = async (code: string, format: string) => {
            setFlash(true);
            setTimeout(() => setFlash(false), 300);
            navigator.vibrate?.(60);

            let result: ScanResult | void;
            try {
                result = await onDetectRef.current(code, format);
            } catch {
                result = { kind: 'error', text: 'No se pudo usar el código leído.' };
            }

            if (result?.kind === 'error') {
                navigator.vibrate?.([80, 60, 80]);
            } else if (beepRef.current) {
                playRef.current('success');
            }
            if (result) show(result);

            const closes = result?.kind !== 'error' && (result?.close || modeRef.current === 'single');
            if (closes && !cancelled) onOpenChangeRef.current(false);
        };

        const start = async () => {
            setStatus('starting');
            setProblem(null);

            const unsupported = cameraUnsupportedReason();
            if (unsupported) {
                setProblem(unsupported);
                setStatus('error');
                return;
            }

            try {
                // The reader loads while the camera opens, so neither waits for the other. If the reader fails,
                // a camera that was already granted is given back instead of staying on.
                const camera = navigator.mediaDevices
                    .getUserMedia({
                        video: {
                            ...(deviceId ? { deviceId: { exact: deviceId } } : { facingMode: { ideal: 'environment' } }),
                            width: { ideal: 1280 },
                            height: { ideal: 720 },
                        },
                        audio: false,
                    })
                    .then(
                        (value) => ({ value }),
                        (reason: unknown) => ({ reason }),
                    );

                let detector: Awaited<ReturnType<typeof loadDetector>>;
                try {
                    detector = await loadDetector();
                } catch {
                    void camera.then((result) => 'value' in result && result.value.getTracks().forEach((track) => track.stop()));
                    throw Object.assign(new Error('detector'), { name: 'DetectorLoadError' });
                }

                const opened = await camera;
                if ('reason' in opened) throw opened.reason;
                const media = opened.value;

                stream = media;
                if (cancelled) {
                    media.getTracks().forEach((track) => track.stop());
                    return;
                }

                const track = media.getVideoTracks()[0];
                trackRef.current = track;
                const capabilities = (track.getCapabilities?.() ?? {}) as TrackCapabilities;
                // Continuous focus where the phone allows it; a phone that does not simply ignores this.
                await track.applyConstraints({ advanced: [{ focusMode: 'continuous' } as MediaTrackConstraintSet] }).catch(() => undefined);

                setTorch({ supported: Boolean(capabilities.torch), on: false });
                setZoom(
                    capabilities.zoom && capabilities.zoom.max > capabilities.zoom.min
                        ? {
                              min: capabilities.zoom.min,
                              max: capabilities.zoom.max,
                              step: capabilities.zoom.step || 0.1,
                              value: capabilities.zoom.min,
                          }
                        : null,
                );

                const video = videoRef.current;
                if (!video) return;
                video.srcObject = media;
                attached = video;
                await video.play().catch(() => undefined);

                navigator.mediaDevices
                    .enumerateDevices?.()
                    .then((all) => !cancelled && setDevices(all.filter((device) => device.kind === 'videoinput')))
                    .catch(() => undefined);

                setStatus('scanning');

                const tick = async () => {
                    if (cancelled) return;
                    const frame = videoRef.current;
                    if (frame && frame.readyState >= 2 && frame.videoWidth > 0) {
                        try {
                            const found = await detector.detect(frame);
                            const best = pickCenterMost(found, frame.videoWidth, frame.videoHeight);
                            if (best && !cancelled) {
                                const code = filter.push(best.rawValue.trim(), Date.now());
                                if (code) void accept(code, best.format);
                            }
                        } catch {
                            // a frame that cannot be read is skipped: the next one is already coming
                        }
                    }
                    if (!cancelled) timer = setTimeout(tick, SCAN_INTERVAL_MS);
                };
                void tick();
            } catch (error) {
                if (cancelled) return;
                setProblem(
                    (error as { name?: string }).name === 'DetectorLoadError'
                        ? { message: 'No se pudo cargar el lector de códigos. Revisa tu conexión e inténtalo de nuevo.', canRetry: true }
                        : describeCameraError(error),
                );
                setStatus('error');
            }
        };

        void start();

        return () => {
            cancelled = true;
            if (timer) clearTimeout(timer);
            stream?.getTracks().forEach((track) => track.stop());
            trackRef.current = null;
            if (attached) attached.srcObject = null;
        };
    }, [open, hidden, deviceId, attempt]);

    useEffect(
        () => () => {
            if (feedbackTimer.current) clearTimeout(feedbackTimer.current);
        },
        [],
    );

    const toggleTorch = async () => {
        const track = trackRef.current;
        if (!track) return;
        const next = !torch.on;
        try {
            await track.applyConstraints({ advanced: [{ torch: next } as MediaTrackConstraintSet] });
            setTorch({ supported: true, on: next });
        } catch {
            setTorch({ supported: false, on: false });
        }
    };

    const changeZoom = async (value: number) => {
        setZoom((current) => (current ? { ...current, value } : current));
        await trackRef.current?.applyConstraints({ advanced: [{ zoom: value } as MediaTrackConstraintSet] }).catch(() => undefined);
    };

    const switchCamera = () => {
        const currentId = trackRef.current?.getSettings().deviceId ?? deviceId;
        const index = devices.findIndex((device) => device.deviceId === currentId);
        const next = devices[(index + 1) % devices.length];
        if (next) setDeviceId(next.deviceId);
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogPortal>
                <DialogOverlay className="bg-black/90" />
                <DialogPrimitive.Content
                    aria-describedby="camera-scanner-hint"
                    className="fixed inset-0 z-50 flex flex-col overflow-hidden bg-black text-white outline-none sm:inset-auto sm:top-1/2 sm:left-1/2 sm:h-[36rem] sm:w-[28rem] sm:-translate-x-1/2 sm:-translate-y-1/2 sm:rounded-2xl"
                >
                    <div className="flex items-center justify-between gap-3 px-4 py-3">
                        <DialogTitle className="text-base font-semibold">{title}</DialogTitle>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label="Cerrar cámara"
                            onClick={() => onOpenChange(false)}
                            className="size-11 text-white hover:bg-white/15 hover:text-white"
                        >
                            <X className="size-5" aria-hidden="true" />
                        </Button>
                    </div>

                    <div className="relative min-h-0 flex-1 bg-black">
                        <video ref={videoRef} aria-label="Imagen de la cámara" playsInline muted autoPlay className="size-full object-cover" />

                        {status === 'scanning' && (
                            <div aria-hidden="true" className="pointer-events-none absolute inset-0 flex items-center justify-center">
                                <div
                                    className={cn(
                                        'h-2/5 w-4/5 rounded-2xl border-2 transition-colors duration-150',
                                        flash ? 'border-green-400 bg-green-400/20' : 'border-white/70',
                                    )}
                                />
                            </div>
                        )}

                        {status === 'starting' && (
                            <div role="status" className="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-black/70">
                                <Loader2 className="size-8 animate-spin" aria-hidden="true" />
                                <p className="text-sm">Abriendo la cámara…</p>
                            </div>
                        )}

                        {status === 'error' && problem && (
                            <div
                                role="alert"
                                className="absolute inset-0 flex flex-col items-center justify-center gap-4 bg-black/85 px-8 text-center"
                            >
                                <p className="text-sm leading-relaxed">{problem.message}</p>
                                <div className="flex gap-2">
                                    {problem.canRetry && (
                                        <Button type="button" onClick={() => setAttempt((n) => n + 1)}>
                                            Reintentar
                                        </Button>
                                    )}
                                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)} className="text-black">
                                        Cerrar
                                    </Button>
                                </div>
                            </div>
                        )}

                        <div aria-live="polite" className="pointer-events-none absolute inset-x-0 bottom-3 flex justify-center px-4">
                            {feedback && (
                                <p
                                    className={cn(
                                        'max-w-full truncate rounded-full px-4 py-2 text-sm font-semibold shadow-lg',
                                        feedback.kind === 'ok' ? 'bg-green-600 text-white' : 'bg-red-600 text-white',
                                    )}
                                >
                                    {feedback.text}
                                </p>
                            )}
                        </div>
                    </div>

                    <div className="flex flex-col gap-3 px-4 py-3">
                        <DialogDescription id="camera-scanner-hint" className="text-center text-sm text-white/80">
                            {mode === 'continuous'
                                ? 'Apunta al código de barras. Cada producto se agrega al leerlo; puedes seguir con el siguiente.'
                                : 'Apunta al código de barras de un producto.'}
                        </DialogDescription>

                        {status === 'scanning' && (
                            <div className="flex items-center justify-center gap-3">
                                {torch.supported && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        aria-pressed={torch.on}
                                        aria-label={torch.on ? 'Apagar la linterna' : 'Encender la linterna'}
                                        onClick={toggleTorch}
                                        className="size-11 border-white/40 bg-transparent text-white hover:bg-white/15 hover:text-white"
                                    >
                                        {torch.on ? (
                                            <FlashlightOff className="size-5" aria-hidden="true" />
                                        ) : (
                                            <Flashlight className="size-5" aria-hidden="true" />
                                        )}
                                    </Button>
                                )}
                                {devices.length > 1 && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        aria-label="Cambiar de cámara"
                                        onClick={switchCamera}
                                        className="size-11 border-white/40 bg-transparent text-white hover:bg-white/15 hover:text-white"
                                    >
                                        <SwitchCamera className="size-5" aria-hidden="true" />
                                    </Button>
                                )}
                                {zoom && (
                                    <input
                                        type="range"
                                        aria-label="Zoom"
                                        min={zoom.min}
                                        max={zoom.max}
                                        step={zoom.step}
                                        value={zoom.value}
                                        onChange={(event) => void changeZoom(Number(event.target.value))}
                                        className="h-11 flex-1"
                                    />
                                )}
                            </div>
                        )}
                    </div>
                </DialogPrimitive.Content>
            </DialogPortal>
        </Dialog>
    );
}
