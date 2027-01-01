export const MAIN_CONTENT_ID = 'contenido-principal';

/** First stop of the Tab key: jumps over the menu to the page. Hidden until it has the focus. */
export function SkipLink() {
    return (
        <a
            href={`#${MAIN_CONTENT_ID}`}
            className="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-[100] focus:rounded-lg focus:bg-background focus:px-4 focus:py-3 focus:text-sm focus:font-semibold focus:text-foreground focus:shadow-lg focus:ring-2 focus:ring-[var(--brand-primary)] focus:outline-none"
        >
            Saltar al contenido
        </a>
    );
}
