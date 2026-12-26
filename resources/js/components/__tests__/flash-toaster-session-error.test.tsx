/** Errors under the `session` key (re-closing a closed shift) must reach the user. */
import { render } from '@testing-library/react';
import toast from 'react-hot-toast';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import FlashToaster from '../flash-toaster';

vi.mock('react-hot-toast', () => ({
    default: Object.assign(vi.fn(), { success: vi.fn(), error: vi.fn() }),
}));

const page = vi.hoisted(() => ({
    current: {
        component: 'cash-sessions/show',
        props: { flash: {}, errors: { session: 'Esta sesión ya fue cerrada.' } as Record<string, string> },
    },
}));
vi.mock('@inertiajs/react', () => ({ usePage: () => page.current }));

describe('session errors', () => {
    beforeEach(() => vi.clearAllMocks());

    it('shows the "session" error the server sends back', () => {
        render(<FlashToaster />);

        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('ya fue cerrada'), expect.anything());
    });

    it('leaves the POS to tell it, since its own forms already toast every error', () => {
        page.current = { component: 'pos/index', props: { flash: {}, errors: { session: 'Ya tienes una sesión de caja abierta.' } } };
        render(<FlashToaster />);

        expect(toast.error).not.toHaveBeenCalled();
    });

    it('does not repeat the toast when the page re-renders with the same error', () => {
        page.current = { component: 'cash-sessions/show', props: { flash: {}, errors: { session: 'Esta sesión ya fue cerrada.' } } };
        const { rerender } = render(<FlashToaster />);
        rerender(<FlashToaster />);

        expect(toast.error).toHaveBeenCalledTimes(1);
    });

    it('ignores errors of other keys, which their forms show', () => {
        page.current = { component: 'cash-sessions/close', props: { flash: {}, errors: { closing_amount_declared: 'Obligatorio' } } };
        render(<FlashToaster />);

        expect(toast.error).not.toHaveBeenCalled();
    });

    it('shows the same error again on each retry', () => {
        const retry = () => ({
            component: 'cash-sessions/show',
            props: { flash: {}, errors: { session: 'Esta sesión ya fue cerrada.' } as Record<string, string> },
        });
        page.current = retry();
        const { rerender } = render(<FlashToaster />);
        page.current = retry();
        rerender(<FlashToaster />);

        expect(toast.error).toHaveBeenCalledTimes(2);
    });
});
