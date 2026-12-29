import { CameraScanner, type CameraScannerProps } from '@/components/scanner/camera-scanner';
import { isCameraSupported } from '@/lib/barcode-scanner';
import { cn } from '@/lib/utils';
import { ScanBarcode } from 'lucide-react';
import { useState } from 'react';

interface ScanButtonProps extends Pick<CameraScannerProps, 'onDetect' | 'mode' | 'title' | 'beep'> {
    /** What the button says to a screen reader (and as a tooltip). */
    label?: string;
    className?: string;
    /** Show the word next to the icon (for roomy places such as a form). */
    showText?: boolean;
}

/** A camera button that opens the scanner. It is not drawn where the device or the page cannot use a camera. */
export function ScanButton({ label = 'Escanear con la cámara', className, showText = false, ...scanner }: ScanButtonProps) {
    const [open, setOpen] = useState(false);

    if (!isCameraSupported()) return null;

    return (
        <>
            <button
                type="button"
                aria-label={label}
                title={label}
                onClick={() => setOpen(true)}
                className={cn(
                    'flex h-11 touch-target shrink-0 items-center justify-center gap-2 rounded-xl border border-border/60 bg-card px-3 text-sm font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground sm:h-9',
                    className,
                )}
            >
                <ScanBarcode className="size-5" aria-hidden="true" />
                {showText && <span>Escanear</span>}
            </button>
            <CameraScanner open={open} onOpenChange={setOpen} {...scanner} />
        </>
    );
}
