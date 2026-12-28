import { useCallback, useEffect, useRef } from 'react';

/** What one scanned code did: a `problem` the cashier must read, or nothing when it was added. */
export interface ScanOutcome {
    problem?: string;
}

/**
 * Scanned codes wait here in the order they were read and are looked up one at a time, so a scanner that sends the next
 * code before the previous one was found loses none of them. A problem with one code does not stop the others.
 *
 * `isBlocked` says whether a window is asking the cashier for something (a service's price): it is read before each code, so
 * the answer is never older than the code, and `resume` continues once that window has closed.
 */
export function useScanQueue(process: (code: string) => Promise<ScanOutcome>, onProblem: (message: string) => void, isBlocked: () => boolean) {
    const codes = useRef<string[]>([]);
    const running = useRef(false);
    const alive = useRef(true);
    const latest = useRef({ process, onProblem, isBlocked });
    latest.current = { process, onProblem, isBlocked };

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
            while (alive.current && codes.current.length > 0 && !latest.current.isBlocked()) {
                const code = codes.current.shift() as string;
                let outcome: ScanOutcome;
                try {
                    outcome = await latest.current.process(code);
                } catch {
                    outcome = { problem: `No se pudo buscar «${code}». Revisa tu conexión y vuelve a escanearlo.` };
                }
                if (!alive.current) return;
                if (outcome.problem) latest.current.onProblem(outcome.problem);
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

    const resume = useCallback(() => void drain(), [drain]);

    return { enqueue, resume };
}
