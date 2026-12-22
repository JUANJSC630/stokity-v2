/**
 * Printing a ticket through the browser's own print dialog: the way to print on a business that has not
 * installed QZ Tray, with the driver the operating system already has for the printer. Slower than QZ Tray (the
 * dialog opens each time) but it works with any printer.
 */

export type PaperWidth = 58 | 80;

/** How much the on-screen ticket (260 px or 368 px wide) is shrunk so it fits what the paper can print. */
const ZOOM: Record<PaperWidth, number> = { 58: 0.72, 80: 0.76 };

/** The page a ticket is printed from: the paper's width, no margins, and the ticket as it looks on screen without its shadow. */
export function ticketDocument(ticketHtml: string, width: PaperWidth): string {
    return `<!doctype html>
<html lang="es"><head><meta charset="utf-8"><title>Recibo</title>
<style>
@page { size: ${width}mm auto; margin: 0; }
html, body { margin: 0; padding: 0; background: #fff; }
body { width: ${width}mm; }
body > div { zoom: ${ZOOM[width]}; margin: 0 auto !important; box-shadow: none !important; border-radius: 0 !important; background: #fff !important; }
img { max-width: 100%; }
</style></head><body>${ticketHtml}</body></html>`;
}

/** A page to check that printing from the browser works and how it looks on this paper. */
export function testTicketHtml(width: PaperWidth): string {
    const mono = "font-family:'Courier New',Courier,monospace;font-size:12px;line-height:1.6;color:#111;";
    const ruler = '1234567890'.repeat(3);

    return `<div style="${mono}padding:16px 14px;width:${width === 58 ? 260 : 368}px">
<div style="text-align:center"><strong style="font-size:16px">Stokity POS</strong><br>Prueba desde el navegador</div>
<div style="border-top:1px dashed #555;margin:6px 0"></div>
<div>Ancho: ${width} mm</div>
<div style="overflow:hidden;white-space:nowrap">${ruler}</div>
<div style="border-top:1px dashed #555;margin:6px 0"></div>
<div style="text-align:center"><strong>Si ves este recibo completo,<br>imprimir desde el navegador funciona.</strong></div>
</div>`;
}

const IMAGES_WAIT_MS = 3000;
const FRAME_LIFETIME_MS = 60_000;

/** The logo and any image of the ticket must be loaded before printing, or they come out blank. */
async function imagesLoaded(doc: Document): Promise<void> {
    const pending = Array.from(doc.images).filter((image) => !image.complete);
    if (pending.length === 0) return;

    await Promise.race([
        Promise.all(
            pending.map((image) =>
                new Promise<void>((resolve) => image.addEventListener('load', () => resolve(), { once: true })).catch(() => undefined),
            ),
        ),
        new Promise<void>((resolve) => setTimeout(resolve, IMAGES_WAIT_MS)),
    ]);
}

/**
 * Opens the browser's print dialog for a ticket. It prints from a hidden frame, so only the ticket goes to the
 * printer and not the screen around it.
 */
export async function printTicketHtml(ticketHtml: string, width: PaperWidth): Promise<void> {
    const frame = document.createElement('iframe');
    frame.title = 'Recibo para imprimir';
    frame.setAttribute('aria-hidden', 'true');
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
    document.body.appendChild(frame);

    const win = frame.contentWindow;
    const doc = frame.contentDocument;
    if (!win || !doc) {
        frame.remove();
        throw new Error('No se pudo preparar la impresión.');
    }

    doc.open();
    doc.write(ticketDocument(ticketHtml, width));
    doc.close();
    await imagesLoaded(doc);

    const cleanup = () => frame.remove();
    win.addEventListener('afterprint', cleanup, { once: true });
    setTimeout(cleanup, FRAME_LIFETIME_MS);

    win.focus();
    win.print();
}
