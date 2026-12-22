import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { printTicketHtml, testTicketHtml, ticketDocument } from '../browser-print';

describe('the page a ticket is printed from', () => {
    it.each([
        [58, 0.72],
        [80, 0.76],
    ] as const)('is %i mm wide, with no margins, and shrinks the on-screen ticket by %s', (width, zoom) => {
        const html = ticketDocument('<div id="t">TICKET</div>', width);

        expect(html).toContain(`size: ${width}mm auto`);
        expect(html).toContain('margin: 0;');
        expect(html).toContain(`body { width: ${width}mm; }`);
        expect(html).toContain(`zoom: ${zoom}`);
        expect(html).toContain('<div id="t">TICKET</div>');
        expect(html).toContain('box-shadow: none !important');
        expect(html).toMatch(/^<!doctype html>/);
    });
});

describe('the test ticket', () => {
    it('says the width and that printing from the browser works, as wide as the ticket of that paper', () => {
        const narrow = testTicketHtml(58);
        const wide = testTicketHtml(80);

        expect(narrow).toContain('Ancho: 58 mm');
        expect(narrow).toContain('width:260px');
        expect(wide).toContain('Ancho: 80 mm');
        expect(wide).toContain('width:368px');
        expect(narrow).toContain('imprimir desde el navegador funciona');
        expect(narrow).toContain('1234567890'.repeat(3));
    });
});

describe('printing a ticket through the browser', () => {
    let frameDocument: Document;
    let frameWindow: {
        document: Document;
        focus: ReturnType<typeof vi.fn>;
        print: ReturnType<typeof vi.fn>;
        addEventListener: ReturnType<typeof vi.fn>;
    };
    let missing = false;

    beforeEach(() => {
        vi.useFakeTimers();
        missing = false;
        frameDocument = document.implementation.createHTMLDocument('');
        frameWindow = { document: frameDocument, focus: vi.fn(), print: vi.fn(), addEventListener: vi.fn() };
        Object.defineProperty(HTMLIFrameElement.prototype, 'contentWindow', { get: () => (missing ? null : frameWindow), configurable: true });
        Object.defineProperty(HTMLIFrameElement.prototype, 'contentDocument', { get: () => (missing ? null : frameDocument), configurable: true });
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
        Reflect.deleteProperty(HTMLIFrameElement.prototype, 'contentWindow');
        Reflect.deleteProperty(HTMLIFrameElement.prototype, 'contentDocument');
        document.querySelectorAll('iframe').forEach((frame) => frame.remove());
    });

    it('prints only the ticket from a hidden frame, with the paper width', async () => {
        await printTicketHtml('<div>ESTE ES EL TICKET</div>', 58);

        const frame = document.querySelector('iframe') as HTMLIFrameElement;
        expect(frame).toHaveAttribute('aria-hidden', 'true');
        expect(frameDocument.documentElement.innerHTML).toContain('ESTE ES EL TICKET');
        expect(frameDocument.documentElement.innerHTML).toContain('size: 58mm auto');
        expect(frameWindow.focus).toHaveBeenCalledTimes(1);
        expect(frameWindow.print).toHaveBeenCalledTimes(1);
    });

    it('removes the frame once the printing is over, or after a minute if the browser never says so', async () => {
        await printTicketHtml('<div>x</div>', 80);
        const [event, listener] = frameWindow.addEventListener.mock.calls[0];
        expect(event).toBe('afterprint');

        listener();
        expect(document.querySelector('iframe')).toBeNull();

        await printTicketHtml('<div>y</div>', 80);
        expect(document.querySelector('iframe')).not.toBeNull();
        vi.advanceTimersByTime(60_000);
        expect(document.querySelector('iframe')).toBeNull();
    });

    it('says so, and leaves nothing behind, when the frame cannot be prepared', async () => {
        missing = true;

        await expect(printTicketHtml('<div>x</div>', 58)).rejects.toThrow('No se pudo preparar la impresión.');
        expect(document.querySelector('iframe')).toBeNull();
    });

    it('waits for the logo to load before printing, and does not wait forever for it', async () => {
        vi.spyOn(HTMLImageElement.prototype, 'complete', 'get').mockReturnValue(false);

        const printing = printTicketHtml('<div><img src="/logo.png" alt="Logo"></div>', 58);
        await vi.advanceTimersByTimeAsync(0);
        expect(frameWindow.print).not.toHaveBeenCalled();

        frameDocument.images[0].dispatchEvent(new Event('load'));
        await printing;
        expect(frameWindow.print).toHaveBeenCalledTimes(1);

        const slow = printTicketHtml('<div><img src="/slow.png" alt="Logo"></div>', 58);
        await vi.advanceTimersByTimeAsync(3000);
        await slow;
        expect(frameWindow.print).toHaveBeenCalledTimes(2);
    });

    it('prints at once when there are no images to wait for', async () => {
        await printTicketHtml('<div>sin logo</div>', 80);

        expect(frameWindow.print).toHaveBeenCalledTimes(1);
    });
});
