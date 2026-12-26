import { INPUT_CLASS, LabeledField } from '@/components/sales/form-fields';
import { ScanButton } from '@/components/scanner/scan-button';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

type LotField = 'batch_number' | 'expires_at';

interface LotFieldsProps {
    batchNumber: string;
    expiresAt: string;
    /** The server's answer to "must a lot carry its expiry date in this business?". */
    expiryRequired: boolean;
    onChange: (field: LotField, value: string) => void;
    errors: Partial<Record<LotField, string>>;
}

/** Same criterion as the server: a lot number counts once trimmed, up to 64 characters. */
export function hasLotNumber(batchNumber: string): boolean {
    const trimmed = batchNumber.trim();
    return trimmed !== '' && Array.from(trimmed).length <= 64;
}

/** Lot number and expiry date of incoming goods (optional "batches" module). */
export function LotFields({ batchNumber, expiresAt, expiryRequired: expiryRequiredHere, onChange, errors }: LotFieldsProps) {
    const expiryRequired = expiryRequiredHere && hasLotNumber(batchNumber);

    return (
        <>
            <LabeledField id="batch_number" label="Lote" error={errors.batch_number}>
                <div className="flex items-center gap-2">
                    <input
                        id="batch_number"
                        maxLength={64}
                        value={batchNumber}
                        onChange={(e) => onChange('batch_number', e.target.value)}
                        placeholder="Ej: A45"
                        className={INPUT_CLASS}
                    />
                    <ScanButton
                        mode="single"
                        title="Leer el lote"
                        label="Leer el número de lote con la cámara"
                        onDetect={(code) => {
                            onChange('batch_number', code.slice(0, 64));
                            return { kind: 'ok', text: code };
                        }}
                    />
                </div>
                <p className="text-xs text-muted-foreground">Déjalo vacío si la mercancía no trae lote.</p>
            </LabeledField>
            <LabeledField id="expires_at" label="Vence" required={expiryRequired} error={errors.expires_at}>
                <input
                    id="expires_at"
                    type="date"
                    value={expiresAt}
                    onChange={(e) => onChange('expires_at', e.target.value)}
                    className={INPUT_CLASS}
                />
                <p className="text-xs text-muted-foreground">
                    {expiryRequired ? 'Obligatoria para un lote de medicamentos.' : 'Fecha de vencimiento del lote, si la tiene.'}
                </p>
            </LabeledField>
        </>
    );
}

interface LotWarningDialogProps {
    /** What the server found odd about the lot; null keeps the dialog closed. */
    warning: string | null;
    onCancel: () => void;
    onConfirm: () => void;
}

/** The server stopped a lot that looks like a mistake: go back and fix it, or enter it anyway. */
export function LotWarningDialog({ warning, onCancel, onConfirm }: LotWarningDialogProps) {
    return (
        <Dialog open={warning !== null} onOpenChange={(open) => !open && onCancel()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Revisa el lote</DialogTitle>
                    <DialogDescription>{warning} ¿Quieres ingresarlo de todas formas?</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button type="button" variant="outline" className="h-11 sm:h-10" onClick={onCancel}>
                        Corregir
                    </Button>
                    <Button type="button" className="h-11 sm:h-10" onClick={onConfirm}>
                        Ingresar de todas formas
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
