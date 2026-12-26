import { type NavGroup } from '@/types';
import {
    Activity,
    Banknote,
    BarChart3,
    BookOpen,
    Building,
    Building2,
    CalendarClock,
    CreditCard,
    FileCheck2,
    Gem,
    HandCoins,
    History,
    LayoutGrid,
    Package,
    Package2,
    Percent,
    Receipt,
    RotateCcw,
    ScanLine,
    ShieldAlert,
    ShieldCheck,
    Tags,
    TrendingUp,
    Truck,
    UserRound,
    Users,
    Users2,
    Vault,
    Wallet,
} from 'lucide-react';

// Tenant navigation, grouped by task. Permissions and modules still gate every
// item; a group (or an accordion) with nothing visible is not rendered.
export const tenantNavGroups: NavGroup[] = [
    {
        items: [
            {
                title: 'POS',
                href: '/pos',
                icon: ScanLine,
                permission: 'pos.access',
                highlight: true,
            },
            {
                title: 'Inicio',
                href: '/dashboard',
                icon: LayoutGrid,
                permission: 'dashboard.view',
            },
        ],
    },
    {
        label: 'Vender',
        items: [
            {
                title: 'Ventas',
                href: '/sales',
                icon: Banknote,
                permission: 'sales.view',
            },
            {
                title: 'Facturas electrónicas',
                href: '/einvoicing',
                icon: FileCheck2,
                permission: 'einvoicing.view',
                // Optional catalog module — fails closed (useModules).
                module: 'einvoicing',
            },
            {
                title: 'Clientes',
                href: '/clients',
                icon: UserRound,
                permission: 'clients.view',
            },
            {
                title: 'Créditos',
                href: '/credits',
                icon: HandCoins,
                permission: 'credits.view',
                module: 'credits',
            },
            {
                title: 'Mayorista',
                href: '/wholesale',
                icon: Gem,
                permission: 'wholesale.view',
                module: 'wholesale',
            },
        ],
    },
    {
        label: 'Inventario',
        items: [
            {
                title: 'Catálogo',
                href: '/products',
                icon: Package,
                // products.view is also held by Vendedor (needed for POS lookups) —
                // products.create is what actually separates admin/encargado from
                // vendedor for this catalog-management page, and matches the group
                // this item's routes fall under (routes/products.php).
                permission: 'products.create',
            },
            {
                title: 'Categorías',
                href: '/categories',
                icon: Tags,
                permission: 'categories.view',
            },
            {
                title: 'Movimientos de Stock',
                href: '/stock-movements',
                icon: Activity,
                permission: 'stock_movements.view',
            },
            {
                title: 'Vencimientos',
                href: '/batches/expiring',
                icon: CalendarClock,
                permission: 'batches.view',
                // Optional catalog module option — fails closed (useModules).
                module: 'batches.expiry_alerts',
            },
            {
                title: 'Control especial',
                href: '/controlled-drugs/register',
                icon: ShieldAlert,
                permission: 'controlled_drugs.view_register',
                // Optional catalog module — fails closed (useModules).
                module: 'controlled_drugs',
            },
            {
                title: 'Proveedores',
                href: '/suppliers',
                icon: Truck,
                permission: 'suppliers.view',
                module: 'suppliers',
            },
        ],
    },
    {
        label: 'Dinero',
        items: [
            {
                title: 'Historial de Caja',
                shortTitle: 'Caja',
                href: '/cash-sessions',
                icon: BookOpen,
                permission: 'cash_sessions.view',
            },
            {
                title: 'Finanzas',
                href: '/finances',
                icon: TrendingUp,
                permission: 'finances.view',
                module: 'finances',
            },
            {
                title: 'Gastos',
                href: '/expenses',
                icon: Receipt,
                permission: 'expenses.view',
                module: 'finances',
                children: [
                    {
                        title: 'Historial de gastos',
                        href: '/expenses',
                        icon: Receipt,
                    },
                    {
                        title: 'Gastos fijos',
                        href: '/expense-templates',
                        icon: RotateCcw,
                    },
                    {
                        title: 'Categorías',
                        href: '/expense-categories',
                        icon: Tags,
                    },
                ],
            },
            {
                title: 'Comisiones',
                href: '/commissions',
                icon: Percent,
                permission: 'commissions.view_own',
                // Optional catalog module — fails closed (useModules).
                module: 'commissions',
            },
            {
                title: 'Métodos de Pago',
                href: '/payment-methods',
                icon: CreditCard,
                // payment_methods.view is held by every role (POS needs it): it
                // opens the page read-only, but only whoever manages the methods
                // needs it in the menu.
                permission: 'payment_methods.create',
            },
            {
                title: 'Reportes',
                href: '',
                icon: BarChart3,
                permission: 'reports.view',
                children: [
                    {
                        title: 'Principal',
                        href: '/reports',
                        icon: BarChart3,
                    },
                    {
                        title: 'Detalle de Ventas',
                        href: '/reports/sales-detail',
                        icon: TrendingUp,
                        permission: 'reports.sales_detail.view',
                    },
                    {
                        title: 'Productos',
                        href: '/reports/products',
                        icon: Package2,
                        permission: 'reports.products.view',
                    },
                    {
                        title: 'Vendedores',
                        href: '/reports/sellers',
                        icon: Users2,
                        permission: 'reports.sellers.view',
                    },
                    {
                        title: 'Sucursales',
                        href: '/reports/branches',
                        icon: Building,
                        permission: 'reports.branches.view',
                    },
                    {
                        title: 'Balance de Caja',
                        href: '/reports/cash-balance',
                        icon: Vault,
                        permission: 'reports.cash_balance.view',
                    },
                    {
                        title: 'Efectivo fuera de caja',
                        href: '/reports/cash-outside',
                        icon: Wallet,
                        permission: 'reports.cash_balance.view',
                    },
                    {
                        title: 'Devoluciones',
                        href: '/reports/returns',
                        icon: RotateCcw,
                        permission: 'reports.returns.view',
                    },
                ],
            },
        ],
    },
    {
        label: 'Negocio',
        items: [
            {
                title: 'Usuarios',
                href: '/users',
                icon: Users,
                permission: 'users.view',
            },
            {
                title: 'Sucursales',
                href: '/branches',
                icon: Building2,
                permission: 'branches.view',
            },
        ],
    },
];

// Navigation for the platform owner (super_admin) — manages tenants, not a store.
export const adminNavGroups: NavGroup[] = [
    {
        label: 'Plataforma',
        items: [
            {
                title: 'Negocios',
                href: '/admin/tenants',
                icon: Building2,
            },
            {
                title: 'Auditoría',
                href: '/admin/impersonations',
                icon: History,
            },
            {
                title: 'Super Admins',
                href: '/admin/super-admins',
                icon: ShieldCheck,
            },
        ],
    },
    {
        label: 'Cuenta',
        items: [
            {
                title: 'Mi cuenta',
                href: '/admin/account',
                icon: UserRound,
            },
        ],
    },
];
