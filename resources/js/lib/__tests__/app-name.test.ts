import { afterEach, describe, expect, it } from 'vitest';
import { appName, pageTitle } from '../app-name';

afterEach(() => {
    document.head.innerHTML = '';
});

describe('app name', () => {
    it('reads the name the server sets', () => {
        document.head.innerHTML = '<meta name="application-name" content="Mi Tienda">';

        expect(appName()).toBe('Mi Tienda');
        expect(pageTitle('Ventas')).toBe('Ventas - Mi Tienda');
    });

    it('falls back to Stokity, never to Laravel, when the server sent nothing or an empty name', () => {
        expect(pageTitle('Ventas')).toBe('Ventas - Stokity');
        document.head.innerHTML = '<meta name="application-name" content="  ">';
        expect(appName()).toBe('Stokity');
    });

    it('prefers the shared Inertia prop, which is what the server render has in place of a document', () => {
        document.head.innerHTML = '<meta name="application-name" content="Del meta">';

        expect(pageTitle('Ventas', 'Mi Tienda')).toBe('Ventas - Mi Tienda');
        expect(pageTitle('Ventas', '  ')).toBe('Ventas - Del meta');
        expect(pageTitle('Ventas', 42)).toBe('Ventas - Del meta');
    });

    it('uses only the name when there is no page title', () => {
        expect(pageTitle('')).toBe('Stokity');
        expect(pageTitle(undefined)).toBe('Stokity');
    });
});
