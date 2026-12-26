import { cn } from '@/lib/utils';
import { AlertTriangle } from 'lucide-react';
import { type ReactNode } from 'react';

const CASH_CODES = ['cash', 'efectivo'];

/** Whether money paid with this method goes into the drawer (mirrors PaymentMethodGroup::CASH_CODES). */
export const isCashMethod = (code: string): boolean => CASH_CODES.includes(code);

/** Says that cash taken now, with no drawer open, will not be in any closing. */
export function ClosedDrawerNotice({ children, action, className }: { children: ReactNode; action?: ReactNode; className?: string }) {
    return (
        <div
            role="status"
            className={cn(
                'flex items-center justify-between gap-3 bg-amber-50 px-3 py-2 text-amber-800 dark:bg-amber-900/20 dark:text-amber-300',
                className,
            )}
        >
            <span className="flex items-start gap-2 text-xs font-medium sm:text-sm">
                <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <span>{children}</span>
            </span>
            {action}
        </div>
    );
}
