const FALLBACK_NAME = 'Stokity';

/** The name the server sets from config('app.name'); never a value baked in at build time. */
export function appName(): string {
    if (typeof document === 'undefined') {
        return FALLBACK_NAME;
    }

    return document.querySelector('meta[name="application-name"]')?.getAttribute('content')?.trim() || FALLBACK_NAME;
}

/** "Ventas - Stokity", or just the name when the page has no title of its own. */
export function pageTitle(title: string | undefined): string {
    return title ? `${title} - ${appName()}` : appName();
}
