import { useCallback, useEffect, useRef } from 'react';

/** What one scanned code did: `added` or a `problem` the cashier must read, and `hold` when the rest must wait until `resume` (a window asks for something). */
export interface ScanOutcome {
    problem?: string;
    hold?: boolean;
}

/**
 * Scanned codes wait here in the order they were read and are looked up one at a time, so a scanner that sends the next
 * code before the previous one was found loses none of them. A problem with one code does not stop the others.
 */
export function useScanQueue(process: (code: string) => Promise<ScanOutcome>, onProblem: (message: string) => void) {
    const codes = useRef<string[]>([]);
    const running = useRef(false);
    const held = useRef(false);
    const alive = useRef(true);
    const latest = useRef({ process, onProblem });
    latest.current = { process, onProblem };

    useEffect(() => {
        alive.current = true;
        return () => {
            alive.current = false;
            codes.current = [];
        };
    }, []);

    const drain = useCallback(async () => {
        if (running.current) return;
        running.current = true;
        try {
            while (alive.current && !held.current && codes.current.length > 0) {
                const code = codes.current.shift() as string;
                let outcome: ScanOutcome;
                try {
                    outcome = await latest.current.process(code);
                } catch {
                    outcome = { problem: `No se pudo buscar «${code}». Revisa tu conexión y vuelve a escanearlo.` };
                }
                if (!alive.current) return;
                if (outcome.problem) latest.current.onProblem(outcome.problem);
                if (outcome.hold) held.current = true;
            }
        } finally {
            running.current = false;
        }
    }, []);

    const enqueue = useCallback(
        (code: string) => {
            codes.current.push(code);
            void drain();
        },
        [drain],
    );

    const resume = useCallback(() => {
        if (!held.current) return;
        held.current = false;
        void drain();
    }, [drain]);

    return { enqueue, resume };
}
