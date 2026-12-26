/** Errors under the `session` key (re-closing a closed shift) must reach the user. */
import { render } from '@testing-library/react';
import toast from 'react-hot-toast';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import FlashToaster from '../flash-toaster';

vi.mock('react-hot-toast', () => ({
    default: Object.assign(vi.fn(), { success: vi.fn(), error: vi.fn() }),
}));

const page = vi.hoisted(() => ({
    current: { component: 'cash-sessions/show', props: { flash: {}, errors: { session: 'Esta sesión ya fue cerrada.' } } },
}));
vi.mock('@inertiajs/react', () => ({ usePage: () => page.current }));

describe('session errors', () => {
    beforeEach(() => vi.clearAllMocks());

    it('shows the "session" error the server sends back', () => {
        render(<FlashToaster />);

        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('ya fue cerrada'), expect.anything());
    });
});
