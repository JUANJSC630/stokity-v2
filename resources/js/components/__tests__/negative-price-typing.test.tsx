import { AbonoDialog } from '@/components/credits/credit-dialogs';
import { CreditSaleDialog } from '@/components/pos/credit-sale-dialog';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeAll, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: vi.fn(() => ({ props: { business: { brand_color: '#C4686F' } } })),
    router: { post: vi.fn() },
}));
vi.mock('@/components/PaymentMethodSelect', () => ({ default: () => <div data-testid="method" /> }));

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
});

describe('typing "-5" key by key in the money fields of other forms', () => {
    it('keeps the negative notice in the POS credit dialog initial payment', async () => {
        const user = userEvent.setup();
        render(
            <CreditSaleDialog
                open
                onClose={vi.fn()}
                type="layaway"
                onSelectType={vi.fn()}
                installments={3}
                onInstallmentsChange={vi.fn()}
                dueDate=""
                onDueDateChange={vi.fn()}
                initialPayment={0}
                onInitialPaymentChange={vi.fn()}
                initialMethod="efectivo"
                onInitialMethodChange={vi.fn()}
                notes=""
                onNotesChange={vi.fn()}
                total={90000}
                submitting={false}
                onConfirm={vi.fn()}
            />,
        );
        const input = screen.getByLabelText('Abono inicial');

        await user.click(input);
        await user.type(input, '-5');

        expect(screen.getByRole('status')).toHaveTextContent('No se permiten valores negativos.');
        expect(input).toHaveAttribute('aria-invalid', 'true');
    });

    it('keeps the negative notice in the credit payment dialog', async () => {
        const user = userEvent.setup();
        render(<AbonoDialog open onClose={vi.fn()} credit={{ id: 1, balance: 50000 } as never} hasOpenCashSession />);
        const input = screen.getByPlaceholderText('0');

        await user.type(input, '-5');

        expect(screen.getByRole('status')).toHaveTextContent('No se permiten valores negativos.');
        expect(input).toHaveAttribute('aria-invalid', 'true');
    });
});
