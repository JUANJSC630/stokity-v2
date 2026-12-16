import PaginationFooter from '@/components/common/PaginationFooter';
import { INPUT_CLASS } from '@/components/sales/form-fields';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDateTime } from '@/lib/format';
import { type BreadcrumbItem, type PaginatedData } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

interface PaymentRow {
    id: number;
    payment_date: string;
    amount: number;
    payment_method: string;
    notes: string | null;
    credit: { id: number; code: string; client: string | null } | null;
    registered_by: string | null;
}

interface Props {
    payments: PaginatedData<PaymentRow>;
    summary: { total: number; count: number };
    filters: { date_from: string; date_to: string; payment_method: string | null };
    paymentMethods: Record<string, string>;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inicio', href: '/dashboard' },
    { title: 'Créditos', href: '/credits' },
    { title: 'Abonos', href: '/credits/payments' },
];

export default function CreditPayments({ payments, summary, filters, paymentMethods }: Props) {
    const [dateFrom, setDateFrom] = useState(filters.date_from);
    const [dateTo, setDateTo] = useState(filters.date_to);
    const [method, setMethod] = useState(filters.payment_method ?? '');

    function apply() {
        router.get(
            route('credits.payments.index'),
            { date_from: dateFrom || undefined, date_to: dateTo || undefined, payment_method: method || undefined },
            { preserveState: true },
        );
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Abonos de crédito" />

            <div className="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight">Abonos de crédito</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Cada abono es un ingreso del día en que se registra. Aquí ves de dónde viene.
                    </p>
                </div>

                <div className="flex flex-col gap-3 rounded-2xl border border-border/60 bg-card p-4 sm:flex-row sm:items-end">
                    <label className="flex flex-1 flex-col gap-1 text-xs font-medium text-muted-foreground">
                        Desde
                        <input type="date" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} className={INPUT_CLASS} />
                    </label>
                    <label className="flex flex-1 flex-col gap-1 text-xs font-medium text-muted-foreground">
                        Hasta
                        <input type="date" value={dateTo} onChange={(e) => setDateTo(e.target.value)} className={INPUT_CLASS} />
                    </label>
                    <label className="flex flex-1 flex-col gap-1 text-xs font-medium text-muted-foreground">
                        Método de pago
                        <select value={method} onChange={(e) => setMethod(e.target.value)} className={INPUT_CLASS}>
                            <option value="">Todos</option>
                            {Object.entries(paymentMethods).map(([code, name]) => (
                                <option key={code} value={code}>
                                    {name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <button type="button" onClick={apply} className="h-11 rounded-xl bg-primary px-5 text-sm font-medium text-primary-foreground">
                        Filtrar
                    </button>
                </div>

                <dl className="grid grid-cols-2 gap-4 rounded-2xl border border-border/60 bg-card p-4">
                    <div>
                        <dt className="text-xs text-muted-foreground">Total abonado</dt>
                        <dd className="mt-0.5 text-2xl font-semibold tabular-nums">{formatCurrency(summary.total)}</dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">Abonos</dt>
                        <dd className="mt-0.5 text-2xl font-semibold tabular-nums">{summary.count}</dd>
                    </div>
                </dl>

                {payments.data.length === 0 ? (
                    <p className="rounded-2xl border border-dashed border-border/60 p-8 text-center text-sm text-muted-foreground">
                        No hay abonos en estas fechas.
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border/60 rounded-2xl border border-border/60 bg-card">
                        {payments.data.map((payment) => (
                            <li key={payment.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                                <div className="min-w-0">
                                    {payment.credit ? (
                                        <Link href={route('credits.show', payment.credit.id)} className="font-medium hover:underline">
                                            {payment.credit.code}
                                            {payment.credit.client ? ` · ${payment.credit.client}` : ''}
                                        </Link>
                                    ) : (
                                        <span className="font-medium">Crédito eliminado</span>
                                    )}
                                    <p className="text-xs text-muted-foreground">
                                        {formatDateTime(payment.payment_date)} · {paymentMethods[payment.payment_method] ?? payment.payment_method}
                                        {payment.registered_by ? ` · Registró ${payment.registered_by}` : ''}
                                    </p>
                                    {payment.notes && <p className="text-xs text-muted-foreground">{payment.notes}</p>}
                                </div>
                                <span className="font-semibold tabular-nums">{formatCurrency(payment.amount)}</span>
                            </li>
                        ))}
                    </ul>
                )}

                <PaginationFooter data={payments} />
            </div>
        </AppLayout>
    );
}
