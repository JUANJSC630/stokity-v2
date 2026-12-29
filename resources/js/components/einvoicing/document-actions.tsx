import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { router } from '@inertiajs/react';
import { FileDown, FileText, Link2, Loader2, Mail } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import toast from 'react-hot-toast';

const ACTION =
    'inline-flex h-11 items-center justify-center gap-1.5 rounded-lg border border-border/60 bg-card px-3 text-sm font-medium text-foreground transition-colors hover:bg-muted sm:h-9 sm:text-xs';

/**
 * What the business gives its customer of a validated electronic document: the PDF, the XML, the same by e-mail
 * (sent by Factus) and the public link to share by WhatsApp. Only offered for a document the DIAN validated.
 */
export function DocumentActions({
    documentId,
    number,
    publicUrl,
    defaultEmail,
}: {
    documentId: number;
    number: string | null;
    publicUrl: string | null;
    defaultEmail: string | null;
}) {
    const [open, setOpen] = useState(false);
    const [email, setEmail] = useState(defaultEmail ?? '');
    const [error, setError] = useState<string | null>(null);
    const [sending, setSending] = useState(false);

    const copyLink = async () => {
        if (!publicUrl) return;
        try {
            await navigator.clipboard.writeText(publicUrl);
            toast.success('Enlace copiado. Quien lo abra ve la factura sin iniciar sesión.');
        } catch {
            toast.error('No se pudo copiar. Abre el enlace y cópialo desde el navegador.');
        }
    };

    const send = (event: FormEvent) => {
        event.preventDefault();
        setError(null);
        router.post(
            route('einvoicing.documents.email', documentId),
            { email },
            {
                preserveScroll: true,
                onStart: () => setSending(true),
                onSuccess: () => setOpen(false),
                onError: (errors) => setError(errors.email ?? 'No se pudo enviar el correo.'),
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <>
            <div className="flex flex-wrap gap-2" role="group" aria-label={`Archivos de ${number ?? 'el documento'}`}>
                <a href={route('einvoicing.documents.pdf', documentId)} className={ACTION}>
                    <FileDown className="size-4 sm:size-3.5" aria-hidden="true" />
                    PDF
                </a>
                <a href={route('einvoicing.documents.xml', documentId)} className={ACTION}>
                    <FileText className="size-4 sm:size-3.5" aria-hidden="true" />
                    XML
                </a>
                <button type="button" className={ACTION} onClick={() => setOpen(true)}>
                    <Mail className="size-4 sm:size-3.5" aria-hidden="true" />
                    Enviar por correo
                </button>
                {publicUrl && (
                    <button type="button" className={ACTION} onClick={copyLink}>
                        <Link2 className="size-4 sm:size-3.5" aria-hidden="true" />
                        Copiar enlace
                    </button>
                )}
            </div>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="sm:max-w-md">
                    <form onSubmit={send} className="flex flex-col gap-4">
                        <DialogHeader>
                            <DialogTitle>Enviar {number} por correo</DialogTitle>
                            <DialogDescription>Factus envía el correo con la factura, el PDF y el XML a la dirección que escribas.</DialogDescription>
                        </DialogHeader>
                        <div className="flex flex-col gap-1.5">
                            <label htmlFor={`email-${documentId}`} className="text-sm font-medium">
                                Correo del cliente
                            </label>
                            <input
                                id={`email-${documentId}`}
                                type="email"
                                autoComplete="off"
                                className="h-11 touch-target w-full rounded-lg border border-border/60 bg-background px-3 text-base sm:h-9 sm:text-sm"
                                value={email}
                                onChange={(e) => {
                                    setEmail(e.target.value);
                                    setError(null);
                                }}
                                aria-invalid={error ? true : undefined}
                                required
                            />
                            {error && (
                                <p role="alert" className="text-xs text-red-600">
                                    {error}
                                </p>
                            )}
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)} className="h-11 touch-target sm:h-9">
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={sending} className="h-11 touch-target sm:h-9">
                                {sending && <Loader2 className="size-4 animate-spin" aria-hidden="true" />}
                                Enviar
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
