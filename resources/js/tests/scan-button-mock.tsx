/**
 * Stands in for the camera button in page tests: it registers what the page does with a code, so a test can
 * "read" a code without a camera. The scanner itself is tested on its own.
 */
import { act } from '@testing-library/react';

export const scans: Record<string, (code: string) => unknown> = {};

export function ScanButton({ label, onDetect }: { label: string; onDetect: (code: string) => unknown }) {
    scans[label] = onDetect;

    return <button type="button">{label}</button>;
}

/** Reads a code on the page's camera button and returns what the page answered (for a handler that answers at once). */
export function scan(label: string, code: string): unknown {
    let answer: unknown;
    act(() => {
        answer = scans[label](code);
    });

    return answer;
}

/** The same for a handler that looks the product up first. */
export async function scanLater(label: string, code: string): Promise<{ kind: string; text: string; close?: boolean }> {
    let answer: unknown;
    await act(async () => {
        answer = await scans[label](code);
    });

    return answer as { kind: string; text: string; close?: boolean };
}
