import { act, renderHook } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { useScanQueue, type ScanOutcome } from '../use-scan-queue';

const tick = () => act(async () => void (await new Promise((resolve) => setTimeout(resolve, 0))));

describe('useScanQueue', () => {
    it('processes one code at a time, in order, even when they all arrive at once', async () => {
        const order: string[] = [];
        let running = 0;
        let overlapped = false;
        const process = vi.fn(async (code: string): Promise<ScanOutcome> => {
            running++;
            overlapped ||= running > 1;
            await new Promise((resolve) => setTimeout(resolve, 5));
            order.push(code);
            running--;
            return {};
        });
        const { result } = renderHook(() => useScanQueue(process, vi.fn(), () => false));

        act(() => ['A', 'B', 'C'].forEach(result.current.enqueue));
        await act(async () => void (await new Promise((resolve) => setTimeout(resolve, 60))));

        expect(order).toEqual(['A', 'B', 'C']);
        expect(overlapped).toBe(false);
    });

    it('reports a problem and goes on with the next code', async () => {
        const onProblem = vi.fn();
        const process = vi.fn(async (code: string): Promise<ScanOutcome> => (code === 'B' ? { problem: 'sin stock' } : {}));
        const { result } = renderHook(() => useScanQueue(process, onProblem, () => false));

        act(() => ['A', 'B', 'C'].forEach(result.current.enqueue));
        await tick();
        await tick();

        expect(process).toHaveBeenCalledTimes(3);
        expect(onProblem).toHaveBeenCalledExactlyOnceWith('sin stock');
    });

    it('turns an exception into a message naming the code, and goes on', async () => {
        const onProblem = vi.fn();
        const process = vi.fn(async (code: string): Promise<ScanOutcome> => {
            if (code === 'A') throw new Error('network');
            return {};
        });
        const { result } = renderHook(() => useScanQueue(process, onProblem, () => false));

        act(() => ['A', 'B'].forEach(result.current.enqueue));
        await tick();
        await tick();

        expect(onProblem).toHaveBeenCalledWith(expect.stringContaining('«A»'));
        expect(process).toHaveBeenCalledWith('B');
    });

    it('waits while a window is open and continues with the rest once it closes', async () => {
        let open = false;
        const process = vi.fn(async (code: string): Promise<ScanOutcome> => {
            if (code === 'A') open = true;
            return {};
        });
        const { result } = renderHook(() => useScanQueue(process, vi.fn(), () => open));

        act(() => ['A', 'B'].forEach(result.current.enqueue));
        await tick();
        await tick();
        expect(process).toHaveBeenCalledTimes(1);

        open = false;
        act(() => result.current.resume());
        await tick();
        expect(process).toHaveBeenCalledTimes(2);
    });

    it('does not stay stuck when the window closes before the code that opened it has finished', async () => {
        let open = false;
        let finish: () => void = () => {};
        const process = vi.fn(async (code: string): Promise<ScanOutcome> => {
            if (code === 'A') {
                open = true;
                await new Promise<void>((resolve) => (finish = resolve));
            }
            return {};
        });
        const { result } = renderHook(() => useScanQueue(process, vi.fn(), () => open));

        act(() => ['A', 'B'].forEach(result.current.enqueue));
        await tick();
        // The window is cancelled (and the page asks to resume) while A is still being looked up.
        open = false;
        act(() => result.current.resume());
        await act(async () => finish());
        await tick();

        expect(process).toHaveBeenCalledTimes(2);
    });

    it('keeps the codes when the window is cancelled after the queue stopped', async () => {
        let open = false;
        const process = vi.fn(async (code: string): Promise<ScanOutcome> => {
            if (code === 'A') open = true;
            return {};
        });
        const { result } = renderHook(() => useScanQueue(process, vi.fn(), () => open));

        act(() => ['A', 'B', 'C'].forEach(result.current.enqueue));
        await tick();
        await tick();
        expect(process).toHaveBeenCalledTimes(1);

        open = false;
        act(() => result.current.resume());
        await tick();
        await tick();

        expect(process.mock.calls.map(([code]) => code)).toEqual(['A', 'B', 'C']);
    });

    it('ignores a resume when nothing is waiting', async () => {
        const process = vi.fn(async (): Promise<ScanOutcome> => ({}));
        const { result } = renderHook(() => useScanQueue(process, vi.fn(), () => false));

        act(() => result.current.resume());
        await tick();

        expect(process).not.toHaveBeenCalled();
    });

    it('drops what is waiting and stays silent after unmounting', async () => {
        const onProblem = vi.fn();
        const process = vi.fn(async (): Promise<ScanOutcome> => {
            await new Promise((resolve) => setTimeout(resolve, 10));
            return { problem: 'late' };
        });
        const { result, unmount } = renderHook(() => useScanQueue(process, onProblem, () => false));

        act(() => ['A', 'B'].forEach(result.current.enqueue));
        unmount();
        await act(async () => void (await new Promise((resolve) => setTimeout(resolve, 40))));

        expect(process).toHaveBeenCalledTimes(1);
        expect(onProblem).not.toHaveBeenCalled();
    });
});
