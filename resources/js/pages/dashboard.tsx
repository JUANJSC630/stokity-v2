import {
    AttentionPanel,
    CashStatus,
    ExpiryAlert,
    expiryNeedsAttention,
    LowStockProducts,
    MonthPace,
    OverdueCreditsAlert,
    PendingSalesAlert,
    RecentSales,
    RevenueHero,
    SalesByBranch,
    TopProducts,
    type CashSessionState,
    type DashboardExpiry,
    type OverdueCredits,
    type PaymentRow,
    type PreviousMonth,
} from '@/components/dashboard';
import { StaggerItem } from '@/components/ui/bencho/stagger-item';
import { usePermissions } from '@/hooks/use-permissions';
import { usePolling } from '@/hooks/use-polling';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { format } from 'date-fns';
import { es } from 'date-fns/locale';
import { useCallback, useEffect, useMemo, useState } from 'react';

const DASHBOARD_PROPS = [
    'metrics',
    'growth',
    'topProducts',
    'recentSales',
    'lowStockProducts',
    'pendingSales',
    'salesByBranch',
    'dailySales',
    'paymentBreakdown',
    'cashSession',
    'overdueCredits',
    'previousMonth',
];

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Inicio',
        href: '/dashboard',
    },
];

/**
 * The server only sends the blocks the role may see: a missing one (null after a polled reload that asked for it by
 * name) hides its card.
 */
interface DashboardProps {
    metrics: {
        total_sales_today: number;
        total_sales_month: number;
        /** The money figures travel only with "dashboard.revenue.view". */
        total_revenue_today?: number;
        total_revenue_month?: number;
        credit_payments_today?: number;
        credit_payments_month?: number;
        average_sale_today?: number;
        average_sale_month?: number;
        total_products: number;
        /** Travels only with "dashboard.low_stock.view", like lowStockProducts. */
        low_stock_products?: number;
        total_clients: number;
        total_users: number;
    };

    growth?: {
        sales_growth: number;
        revenue_growth: number;
    } | null;

    topProducts?: Array<{
        id: number;
        name: string;
        code: string;
        image?: string;
        total_quantity: number;
        total_amount?: number;
        sales_count: number;
    }> | null;
    salesByBranch?: Array<{
        id: number;
        name: string;
        business_name: string;
        total_sales: number;
        total_amount: number;
        average_sale: number;
    }> | null;
    recentSales?: Array<{
        id: number;
        code: string;
        total: number;
        date: string;
        status: string;
        client?: {
            name: string;
        };
        seller?: {
            name: string;
        };
        branch?: {
            name: string;
        };
    }> | null;
    lowStockProducts?: Array<{
        id: number;
        name: string;
        code: string;
        stock: number;
        min_stock: number;
        category?: { name: string };
        branch?: { name: string };
    }> | null;
    pendingSales?: {
        total: number;
        items: Array<{
            id: number;
            code: string;
            total: number;
            seller?: { name: string };
            branch?: { name: string };
            products: Array<{ product_id: number; name: string; quantity: number }>;
        }>;
    } | null;
    dailySales?: Array<{
        date: string;
        total_sales: number;
        total_amount: number;
    }> | null;
    paymentBreakdown?: PaymentRow[] | null;
    cashSession?: CashSessionState | null;
    overdueCredits?: OverdueCredits | null;
    previousMonth?: PreviousMonth | null;
    /** Only sent while the optional "batches" module's expiry traffic light is on. */
    expiry?: DashboardExpiry | null;
    userName: string;
}

export default function Dashboard({
    metrics,
    growth,
    topProducts,
    salesByBranch,
    recentSales,
    lowStockProducts,
    pendingSales,
    dailySales,
    paymentBreakdown,
    cashSession = null,
    overdueCredits = null,
    previousMonth = null,
    expiry = null,
    userName,
}: DashboardProps) {
    // Polling: refresh dashboard data every 2 minutes
    // The expiry card is only polled where it was sent on load: other tenants never ask for it, and a
    // tenant that had it keeps asking (null while the option is off, the card again once it is back on).
    const [pollsExpiry] = useState(() => expiry !== null);
    const polledProps = useMemo(() => (pollsExpiry ? [...DASHBOARD_PROPS, 'expiry'] : DASHBOARD_PROPS), [pollsExpiry]);
    usePolling(polledProps, 120_000);

    const refresh = useCallback(
        () =>
            new Promise<void>((resolve) => {
                router.reload({ only: polledProps, onFinish: () => resolve() });
            }),
        [polledProps],
    );
    const { can } = usePermissions();
    const revenueToday = metrics.total_revenue_today;
    const revenueMonth = metrics.total_revenue_month;
    const watched = [
        ...(lowStockProducts ? ['stock bajo'] : []),
        ...(pendingSales ? ['ventas pendientes'] : []),
        ...(overdueCredits ? ['créditos vencidos'] : []),
    ];

    const [currentGreeting, setCurrentGreeting] = useState('');

    const getGreeting = () => {
        const hour = new Date().getHours();
        if (hour >= 5 && hour < 12) return 'Buenos días';
        if (hour >= 12 && hour < 19) return 'Buenas tardes';
        return 'Buenas noches';
    };

    useEffect(() => {
        setCurrentGreeting(getGreeting());
        const interval = setInterval(() => setCurrentGreeting(getGreeting()), 3600000);
        return () => clearInterval(interval);
    }, []);

    const attentionCount =
        (lowStockProducts && lowStockProducts.length > 0 ? 1 : 0) +
        (pendingSales && (pendingSales.total > 0 || pendingSales.items.length > 0) ? 1 : 0) +
        (overdueCredits && overdueCredits.count > 0 ? 1 : 0) +
        (expiryNeedsAttention(expiry) ? 1 : 0);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Inicio" />
            <div className="mx-auto flex w-full max-w-7xl flex-col gap-5 overflow-x-clip p-4 md:p-6">
                <StaggerItem index={0} className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h1 className="text-2xl font-bold tracking-tight">
                            {currentGreeting}, {userName}!
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground first-letter:uppercase">
                            {format(new Date(), "EEEE d 'de' MMMM", { locale: es })}
                        </p>
                    </div>
                    <CashStatus cashSession={cashSession} openHref={can('pos.access') ? route('pos.index') : undefined} />
                </StaggerItem>

                {/*
                  On a phone every card is an item of one column, ordered with order-N so the alerts come right after
                  the revenue. From lg up each column stacks on its own: a long alert list in the right column must not
                  stretch the rows of the left one and open gaps between its cards.
                */}
                <div className="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_23rem] lg:items-start">
                    <div className="contents lg:col-start-1 lg:row-start-1 lg:flex lg:min-w-0 lg:flex-col lg:gap-5">
                        {revenueToday !== undefined && (
                            <StaggerItem index={1} className="order-1">
                                <RevenueHero
                                    revenueToday={revenueToday}
                                    revenueGrowth={growth?.revenue_growth ?? 0}
                                    creditPaymentsToday={metrics.credit_payments_today ?? 0}
                                    salesToday={metrics.total_sales_today}
                                    averageSale={metrics.average_sale_today ?? 0}
                                    dailySales={dailySales ?? []}
                                    paymentBreakdown={paymentBreakdown ?? []}
                                    onRefresh={refresh}
                                />
                            </StaggerItem>
                        )}

                        {revenueMonth !== undefined && (
                            <StaggerItem index={3} className="order-3">
                                <MonthPace
                                    revenue={revenueMonth}
                                    sales={metrics.total_sales_month}
                                    averageSale={metrics.average_sale_month ?? 0}
                                    previous={previousMonth}
                                    financesHref={can('finances.view') ? route('finances.summary') : undefined}
                                />
                            </StaggerItem>
                        )}

                        {topProducts && (
                            <StaggerItem index={5} className="order-5">
                                <TopProducts products={topProducts} />
                            </StaggerItem>
                        )}
                        {recentSales && (
                            <StaggerItem index={4} className="order-4">
                                <RecentSales sales={recentSales} />
                            </StaggerItem>
                        )}
                    </div>

                    <div className="contents lg:col-start-2 lg:row-start-1 lg:flex lg:min-w-0 lg:flex-col lg:gap-5">
                        <StaggerItem index={2} className="order-2">
                            <AttentionPanel count={attentionCount} watched={watched}>
                                {lowStockProducts && <LowStockProducts products={lowStockProducts} />}
                                {pendingSales && <PendingSalesAlert sales={pendingSales.items} total={pendingSales.total} />}
                                <OverdueCreditsAlert overdue={overdueCredits} href={route('credits.index', { tab: 'overdue' })} />
                                <ExpiryAlert expiry={expiry} />
                            </AttentionPanel>
                        </StaggerItem>
                    </div>
                </div>

                {salesByBranch && salesByBranch.length > 0 && (
                    <StaggerItem index={6}>
                        <SalesByBranch branches={salesByBranch} />
                    </StaggerItem>
                )}
            </div>
        </AppLayout>
    );
}
