import { BAND, formatDay } from '@/components/batches/expiry-meta';
import { formatCurrency } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type ExpirySummary } from '@/pages/batches/expiring';
import { Link } from '@inertiajs/react';
import { CalendarClock, ChevronRight } from 'lucide-react';

export interface DashboardExpiry {
    summary: ExpirySummary;
    next_return: { product: string; batch_number: string; return_deadline: string } | null;
}

const BANDS = ['expired', 'red', 'yellow', 'green'] as const;

/** Whether the expiry card has anything that needs attention today: expired or red lots, or a return to arrange. */
export const expiryNeedsAttention = (expiry?: DashboardExpiry | null): boolean =>
    !!expiry && (expiry.summary.expired.lots > 0 || expiry.summary.red.lots > 0 || expiry.summary.returns_due > 0);

/**
 * The expiry traffic light on the dashboard (optional "batches" module):
 * the share of lots in each band, the money in the urgent ones and the next
 * supplier return deadline. Renders nothing while the module is off.
 */
export function ExpiryAlert({ expiry }: { expiry?: DashboardExpiry | null }) {
    if (!expiry) return null;

    const { summary, next_return } = expiry;
    const total = BANDS.reduce((sum, band) => sum + summary[band].lots, 0);
    // Only the lots due soon: a green lot two years away is not something to attend today.
    const urgentUnsold = summary.red.will_not_sell + summary.yellow.will_not_sell;
    if (total === 0) return null;

    return (
        <Link
            href="/batches/expiring"
            className="flex flex-col gap-2.5 rounded-xl border border-border/60 bg-card px-4 py-3 transition-colors hover:bg-muted/50"
        >
            <span className="flex items-center gap-3">
                <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-muted">
                    <CalendarClock className="size-3.5" aria-hidden="true" />
                </span>
                <span className="flex-1 text-sm font-semibold">Vencimientos</span>
                <ChevronRight className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
            </span>
            <span className="flex h-2.5 overflow-hidden rounded-full" role="img" aria-label="Lotes por color del semáforo">
                {BANDS.map((band) =>
                    summary[band].lots > 0 ? (
                        <span key={band} className={BAND[band].bar} style={{ width: `${(summary[band].lots / total) * 100}%` }} />
                    ) : null,
                )}
            </span>
            <span className="grid grid-cols-2 gap-1 text-[13px]">
                <span>
                    <b className="tabular-nums">{summary.expired.lots}</b> vencidos ·{' '}
                    <span className="text-muted-foreground tabular-nums">{formatCurrency(summary.expired.value)}</span>
                </span>
                <span>
                    <b className="tabular-nums">{summary.red.lots}</b> en rojo ·{' '}
                    <span className="text-muted-foreground tabular-nums">{formatCurrency(summary.red.value)}</span>
                </span>
                {summary.returns_due > 0 && (
                    <span>
                        <b className="tabular-nums">{summary.returns_due}</b> devoluciones por gestionar
                    </span>
                )}
                {urgentUnsold > 0 && (
                    <span className="col-span-2">
                        <b className="tabular-nums">{urgentUnsold}</b>{' '}
                        {urgentUnsold === 1 ? 'lote en rojo o amarillo no alcanza' : 'lotes en rojo o amarillo no alcanzan'} a venderse a este ritmo
                    </span>
                )}
            </span>
            {next_return && (
                <span className={cn('text-xs font-semibold', BAND.red.text)}>
                    Próxima fecha límite: devolver {next_return.product} ({next_return.batch_number}) antes del{' '}
                    {formatDay(next_return.return_deadline)}
                </span>
            )}
        </Link>
    );
}
