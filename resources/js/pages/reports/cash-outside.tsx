import { DateField, FilterSelect, IncomeNote, ReportEmpty, ReportKpi, ReportTable } from '@/components/reports/report-parts';
import { Section } from '@/components/sales/form-fields';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { HandCoins, ShoppingCart, Vault } from 'lucide-react';
import { useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Reportes', href: '/reports' },
    { title: 'Efectivo fuera de caja', href: '/reports/cash-outside' },
];

interface OutsideRow {
    type: 'sale' | 'credit_payment';
    /** The sale, or the credit the abono belongs to. */
    id: number;
    code: string | null;
    date: string;
    branch: string | null;
    user: string | null;
    amount: number;
}

interface Props {
    rows: OutsideRow[];
    totals: { sales: number; credit_payments: number; total: number };
    truncated: boolean;
    filters: { date_from: string; date_to: string; branch_id?: number | null };
    availableBranches: Array<{ id: number; name: string }>;
}

export default function CashOutside({ rows, totals, truncated, filters, availableBranches }: Props) {
    const [from, setFrom] = useState(filters.date_from);
    const [to, setTo] = useState(filters.date_to);
    const [branchId, setBranchId] = useState(String(filters.branch_id ?? ''));

    function applyFilters(next: { from?: string; to?: string; branch?: string }) {
        const branch = next.branch ?? branchId;

        router.get(
            route('reports.cash-outside'),
            { date_from: next.from ?? from, date_to: next.to ?? to, ...(branch ? { branch_id: branch } : {}) },
            { preserveState: true, replace: true },
        );
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Efectivo fuera de caja" />

            <div className="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 lg:p-6">
                <div className="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                    <div>
                        <h1 className="text-xl font-bold tracking-tight sm:text-2xl">Efectivo fuera de caja</h1>
                        <p className="text-sm text-muted-foreground">Ventas y abonos cobrados en efectivo sin una caja abierta</p>
                    </div>
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        <DateField
                            id="outside-from"
                            label="Desde"
                            value={from}
                            onChange={(value) => {
                                setFrom(value);
                                applyFilters({ from: value });
                            }}
                        />
                        <DateField
                            id="outside-to"
                            label="Hasta"
                            value={to}
                            onChange={(value) => {
                                setTo(value);
                                applyFilters({ to: value });
                            }}
                        />
                        {availableBranches.length > 1 && (
                            <FilterSelect
                                id="outside-branch"
                                label="Sucursal"
                                value={branchId || 'all'}
                                onChange={(value) => {
                                    const branch = value === 'all' ? '' : value;
                                    setBranchId(branch);
                                    applyFilters({ branch });
                                }}
                                allLabel="Todas las sucursales"
                                options={availableBranches.map((b) => ({ value: String(b.id), label: b.name }))}
                            />
                        )}
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <ReportKpi label="Total fuera de caja" icon={<Vault className="size-4" />} tone="text-amber-700 dark:text-amber-300">
                        {formatCurrency(totals.total)}
                    </ReportKpi>
                    <ReportKpi label="Ventas" icon={<ShoppingCart className="size-4" />}>
                        {formatCurrency(totals.sales)}
                    </ReportKpi>
                    <ReportKpi label="Abonos de crédito" icon={<HandCoins className="size-4" />}>
                        {formatCurrency(totals.credit_payments)}
                    </ReportKpi>
                </div>

                <IncomeNote>
                    Este dinero no aparece en ningún cierre de caja. No resta las devoluciones. Para que no pase, activa «Requerir apertura de caja»
                    en la configuración del negocio.
                </IncomeNote>

                <Section title="Movimientos" description={truncated ? `Se muestran los ${rows.length} más recientes` : undefined}>
                    {rows.length === 0 ? (
                        <ReportEmpty>Todo el efectivo de estas fechas quedó en un turno de caja.</ReportEmpty>
                    ) : (
                        <ReportTable
                            caption="Efectivo fuera de caja"
                            rows={rows}
                            rowKey={(row, index) => `${row.type}-${row.id}-${index}`}
                            columns={[
                                {
                                    key: 'code',
                                    header: 'Movimiento',
                                    mobile: 'title',
                                    cell: (row) => (
                                        <Link
                                            href={row.type === 'sale' ? route('sales.show', row.id) : route('credits.show', row.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {row.type === 'sale' ? 'Venta' : 'Abono'} {row.code}
                                        </Link>
                                    ),
                                },
                                { key: 'date', header: 'Fecha', mobile: 'subtitle', cell: (row) => formatDateTime(row.date) },
                                { key: 'user', header: 'Registró', cell: (row) => row.user ?? '—' },
                                { key: 'branch', header: 'Sucursal', cell: (row) => row.branch ?? '—' },
                                { key: 'amount', header: 'Efectivo', align: 'right', mobile: 'value', cell: (row) => formatCurrency(row.amount) },
                            ]}
                        />
                    )}
                </Section>
            </div>
        </AppLayout>
    );
}
