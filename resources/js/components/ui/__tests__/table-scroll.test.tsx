import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { TableScroll } from '../table-scroll';

/** jsdom does not measure: the real widths are checked in a browser. */
const tables = import.meta.glob('/resources/js/{components,pages}/**/*.tsx', { query: '?raw', import: 'default', eager: true }) as Record<string, string>;

/** Tables of two or three short columns, which fit on any screen that shows them. */
const FIT_ANYWHERE = ['components/cash/cash-sections.tsx', 'pages/reports/cash-balance.tsx'];

describe('TableScroll', () => {
    it('scrolls sideways and keeps the classes it is given', () => {
        render(
            <TableScroll className="print:overflow-visible">
                <table />
            </TableScroll>,
        );

        expect(screen.getByRole('table').parentElement).toHaveClass('overflow-x-auto', 'print:overflow-visible');
    });

    it('is around every table a page draws, or its card scrolls', () => {
        const exported = Object.values(tables)
            .flatMap((source) => [...source.matchAll(/export function (\w+Table)\b[\s\S]*?\n}/g)])
            .filter(([body]) => /\n {4}return \(\n {8}<table/.test(body))
            .map(([, name]) => name);
        expect(exported).toContain('SalesTable');

        const unwrapped = Object.entries(tables).flatMap(([path, source]) => {
            const lines = source.split('\n');
            return lines.flatMap((line, index) => {
                const inline = /<table[\s>]/.test(line) && !/\n {4}return \(\n$/.test(`${lines.slice(0, index).join('\n')}\n`);
                const used = exported.some((name) => line.includes(`<${name} `));
                if (!inline && !used) return [];
                const above = lines.slice(Math.max(0, index - 45), index).join('\n');
                return /<TableScroll|overflow-x-auto/.test(above) ? [] : [path.replace('/resources/js/', '')];
            });
        });

        expect(unwrapped.filter((path) => !FIT_ANYWHERE.includes(path) && !path.includes('__tests__'))).toEqual([]);
    });
});
