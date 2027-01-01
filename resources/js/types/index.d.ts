import { LucideIcon } from 'lucide-react';
import type { Config } from 'ziggy-js';

export interface Auth {
    user: User;
    // Empty for guests and for the platform super-admin, who has no tenant
    // context/roles — see IdentifyTenant and HandleInertiaRequests.
    permissions: string[];
    // The tenant role as it is named in Configuración → Roles; null without one (guests, super-admin, unmigrated users).
    roleName?: string | null;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
    permission?: string; // Permission required to see this item — omit to show to everyone authenticated
    module?: string; // Business module that must be enabled (business.module_config) — omit if not a toggle-able module
    children?: NavItem[]; // Sub-items for nested navigation
    disabled?: boolean; // Show as disabled (no access)
    highlight?: boolean; // Visual emphasis (e.g., POS button)
    shortTitle?: string; // Compact label for tight spaces such as the phone bottom bar
}

export interface NavGroup {
    label?: string; // Section heading — omit for an unlabeled top group
    items: NavItem[];
}

export interface BusinessSetting {
    name: string;
    logo: string | null;
    logo_url: string;
    default_product_image: string | null;
    default_product_image_url: string | null;
    nit: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
    social_media: string | null;
    currency_symbol: string;
    brand_color: string | null;
    brand_color_secondary: string | null;
    require_cash_session: boolean;
    module_config?: Record<string, boolean> | null;
}

export interface CashSession {
    id: number;
    branch_id: number;
    opened_by_user_id: number;
    closed_by_user_id: number | null;
    status: 'open' | 'closed';
    opening_amount: number;
    opening_notes: string | null;
    opened_at: string;
    closing_amount_declared: number | null;
    closing_notes: string | null;
    closed_at: string | null;
    total_sales_cash: number;
    total_sales_card: number;
    total_sales_transfer: number;
    total_sales_other: number;
    /** Card, transfer and other sales were saved net of returns (shifts closed before that keep them gross). */
    totals_are_net: boolean;
    /** Sales net of returns (cash included), worked out the same way for the history, the page and the ticket. */
    net_sales?: number;
    total_cash_in: number;
    total_cash_out: number;
    total_refunds_cash: number;
    expected_cash: number | null;
    discrepancy: number | null;
    opened_by?: { id: number; name: string };
    closed_by?: { id: number; name: string } | null;
    branch?: { id: number; name: string };
}

export interface CashMovement {
    id: number;
    session_id: number;
    user_id: number;
    type: 'cash_in' | 'cash_out';
    amount: number;
    concept: string;
    notes: string | null;
    created_at: string;
    user?: { id: number; name: string };
}

export interface SharedData {
    name: string;
    business: BusinessSetting;
    quote: { message: string; author: string };
    auth: Auth;
    ziggy: Config & { location: string };
    sidebarOpen: boolean;
    /** The user chose open or closed at some point: the cookie exists, and the default for a tablet no longer applies. */
    sidebarSaved?: boolean;
    flash: {
        success?: string | null;
        error?: string | null;
        warning?: string | null;
        info?: string | null;
        last_sale_id?: number | null;
        last_sale_code?: string | null;
        temporaryPassword?: string | null;
    };
    impersonating: { active: boolean; tenantName: string | null };
    paymentMethodNames?: Record<string, string>; // Name of each payment method of the business by its code
    hasWebStore: boolean; // Tenant has an active storefront API key — gates every web-store-only UI
    features?: string[]; // Optional catalog modules on for this tenant (App\Enums\FeatureModule) — absent when none
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    role: string;
    role_names?: string[]; // The Spatie roles as the business named them (users screens only)
    avatar?: string;
    branch_id?: number | null;
    branch?: Branch | null;
    status?: boolean;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    last_login_at?: string | null;
    photo?: string | null;
    photo_url?: string;
    [key: string]: unknown; // This allows for additional properties...
}

export interface AssignableRole {
    id: number;
    name: string;
    is_system: boolean;
    data_scope: 'all' | 'branch' | 'own';
}

export interface Client {
    id: number;
    name: string;
    document?: string;
    phone?: string;
    email?: string;
    address?: string;
    is_wholesale?: boolean;
    wholesale_discount_pct?: string | null;
}

export interface PaymentMethod {
    id: number;
    name: string;
    code: string;
    description: string | null;
    is_active: boolean;
    sort_order: number;
    created_at: string;
    updated_at: string;
}

export interface Branch {
    id: number;
    name: string;
    address: string;
    phone: string;
    email: string | null;
    business_name?: string;
    status: boolean;
    manager_id: number | null;
    manager?: User;
    employees?: User[];
    created_at: string;
    updated_at: string;
    deleted_at: string | null;
}

export interface Category {
    id: number;
    name: string;
    description: string | null;
    status: boolean;
    created_at: string;
    updated_at: string;
    deleted_at: string | null;
    products_count?: number;
}

export interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number;
    to: number;
    links: { url: string | null; label: string; active: boolean }[];
}

export interface ProductImage {
    id: number;
    image_url: string;
    alt_text: string | null;
    sort_order: number;
}

export interface ProductTag {
    id: number;
    name: string;
    slug?: string;
    products_count?: number;
}

export interface Product {
    id: number;
    name: string;
    code: string;
    description: string | null;
    purchase_price: number;
    sale_price: number;
    tax: number;
    stock: number;
    reserved_stock?: number;
    available_stock?: number;
    min_stock: number;
    image: string | null;
    image_url: string;
    /** null = not checked yet; false = the file was gone at the last nightly check. */
    image_ok?: boolean | null;
    category_id: number;
    branch_id: number;
    status: boolean;
    type: 'producto' | 'servicio';
    variable_price: boolean;
    /** The promotion of the product (percentage off `sale_price`, last day as `YYYY-MM-DD`). */
    discount_percent?: number | null;
    discount_ends_on?: string | null;
    /** Percentage of the list price the seller earns (optional commissions module). */
    commission_percent?: number | null;
    /** How a product at 0 % of IVA goes on an electronic invoice (optional einvoicing module); null follows the business. */
    vat_treatment?: 'exempt' | 'excluded' | null;
    /** POS only: the list price when `sale_price` already carries the promotion. */
    list_price?: number | null;
    created_at: string;
    updated_at: string;
    deleted_at: string | null;
    // Relations
    category?: Category;
    branch?: Branch;
    tags?: ProductTag[];
    images?: ProductImage[];
    material?: string | null;
    dimensions?: string | null;
    weight_grams?: number | null;
    origin?: string | null;
    manufacturing?: 'handmade' | 'supplier' | 'mixed' | null;
    care_instructions?: string | null;
    color?: string | null;
    style?: string | null;
    seo_title?: string | null;
    seo_description?: string | null;
    /** Only present while the optional "drug_info" module is on. */
    drug_info?: ProductDrugInfo | null;
    /** Only present while the optional "controlled_drugs" module is on. */
    control?: ProductControlFlags | null;
    /** Only present while the optional "batches" module's expiry traffic light is on. */
    expiry?: import('@/components/batches/expiry-meta').ProductExpiry | null;
    /** Only present while the optional "presentations" module is on. */
    presentations?: ProductPresentation[];
}

/** A box or blister of a product and how many units it holds (optional "presentations" module). */
export interface ProductPresentation {
    id: number;
    name: string;
    units: number;
    barcode: string | null;
}

/** Prescription / controlled flags of a product (optional "controlled_drugs" module). */
export interface ProductControlFlags {
    requires_prescription: boolean;
    is_controlled: boolean;
}

/** Medicine data of a product (optional "drug_info" module). */
export interface ProductDrugInfo {
    active_ingredients: string | null;
    concentration: string | null;
    dosage_form: string | null;
    laboratory: string | null;
    sanitary_registration: string | null;
}

/** What the client has paid and still owes on the credit a sale belongs to (the same figures as its ticket). */
export interface CreditStatement {
    code: string;
    status: CreditStatus;
    total: number;
    paid: number;
    balance: number;
    due_date: string | null;
    payments: Array<{ id: number; amount: number; method: string; date: string }>;
}

export interface Sale {
    id: number;
    branch_id: number;
    credit_sale_id?: number | null;
    credit?: CreditStatement | null;
    code: string;
    client_id: number;
    seller_id: number;
    /** Name of who wrote the quote, when somebody else charged it (sale detail). */
    quoted_by?: string | null;
    tax: number;
    discount_type: 'none' | 'percentage' | 'fixed';
    discount_value: number;
    discount_amount: number;
    net: number;
    total: number;
    /** Money given back on its returns (sales list); the sale is worth total − returned_total. */
    returned_total?: number | string;
    amount_paid: number;
    change_amount: number;
    payment_method: string;
    date: string;
    status: string;
    notes?: string | null;
    created_at: string;
    updated_at: string;
    branch?: Branch | null;
    client?: Client | null;
    seller?: User | null;
    saleProducts: SaleProduct[];
    saleReturns?: SaleReturn[];
}

export interface WholesaleSaleItem {
    id: number;
    wholesale_sale_id: number;
    description: string;
    quantity: number;
    unit_price: number;
    subtotal: number;
}

export interface WholesaleSale {
    id: number;
    branch_id: number;
    client_id: number;
    seller_id: number;
    sale_id: number | null;
    code: string;
    total: number;
    estimated_cost: number | null;
    payment_method: string;
    date: string;
    status: 'completed' | 'cancelled';
    notes?: string | null;
    created_at: string;
    updated_at: string;
    branch?: Branch | null;
    client?: Client | null;
    seller?: User | null;
    sale?: { id: number; code: string } | null;
    items: WholesaleSaleItem[];
}

export interface SaleProduct {
    id: number;
    sale_id: number;
    product_id: number;
    quantity: number;
    price: number;
    /** The list price at the time of the sale when the product was sold with its promotion. */
    list_price?: number | null;
    subtotal: number;
    /** The prescription and lot lines the ticket prints under a controlled product, built by the server; null when there are none or this person may not read them. */
    controlled_lines?: string[] | null;
    product?: Product | null;
}

export interface SaleReturn {
    id: number;
    reason: string | null;
    created_at: string;
    products: SaleReturnProduct[];
    total: number;
}
export interface SaleReturnProduct {
    id: number;
    name: string;
    pivot: {
        quantity: number;
        effective_price: number | null;
        /** Money given back for this line (taxes and the sale discount included). */
        refund_amount?: number | string | null;
    };
    price: number;
}

export interface StockMovement {
    id: number;
    product_id: number;
    user_id: number;
    branch_id: number;
    supplier_id: number | null;
    type: 'in' | 'out' | 'adjustment' | 'purchase' | 'write_off' | 'supplier_return';
    quantity: number;
    previous_stock: number;
    new_stock: number;
    unit_cost: number | null;
    reference: string | null;
    notes: string | null;
    movement_date: string;
    created_at: string;
    updated_at: string;
    // Relations
    product?: Product | null;
    user?: User | null;
    branch?: Branch | null;
    supplier?: Supplier | null;
}

export interface Supplier {
    id: number;
    branch_id: number;
    name: string;
    nit: string | null;
    contact_name: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
    notes: string | null;
    status: boolean;
    created_at: string;
    updated_at: string;
    deleted_at: string | null;
    // Relations
    branch?: Branch | null;
    products?: SupplierProduct[];
}

export interface SupplierProduct extends Product {
    pivot: {
        purchase_price: number | null;
        supplier_code: string | null;
        is_default: boolean;
    };
}

export interface SupplierPivot {
    purchase_price: number | null;
    supplier_code: string | null;
    is_default: boolean;
}

export type CreditType = 'layaway' | 'installments' | 'due_date' | 'hold';
export type CreditStatus = 'active' | 'overdue' | 'completed' | 'cancelled';

export interface CreditSale {
    id: number;
    sale_id: number | null;
    client_id: number;
    branch_id: number;
    seller_id: number;
    code: string;
    type: CreditType;
    total_amount: number;
    amount_paid: number;
    balance: number;
    installments_count: number | null;
    installment_amount: number | null;
    due_date: string | null;
    notes: string | null;
    status: CreditStatus;
    type_label: string;
    status_label: string;
    created_at: string;
    updated_at: string;
    // Relations
    sale?: Sale | null;
    client?: Client | null;
    seller?: { id: number; name: string } | null;
    branch?: { id: number; name: string } | null;
    items?: CreditSaleItem[];
    payments?: CreditPayment[];
}

export interface CreditSaleItem {
    id: number;
    credit_sale_id: number;
    product_id: number;
    product_name: string;
    quantity: number;
    unit_price: number;
    subtotal: number;
    purchase_price_snapshot: number | null;
    product?: {
        id: number;
        name: string;
        code: string;
        image?: string | null;
        image_url?: string;
    } | null;
}

export interface CreditPayment {
    id: number;
    credit_sale_id: number;
    amount: number;
    payment_method: string;
    /** Loaded with its relation, which replaces the id under the same key. */
    registered_by: { id: number; name: string } | null;
    cash_movement_id: number | null;
    payment_date: string;
    notes: string | null;
    created_at: string;
}

export interface ExpenseCategory {
    id: number;
    name: string;
    icon: string | null;
    color: string | null;
    is_system: boolean;
}

export interface ExpenseTemplate {
    id: number;
    branch_id: number;
    expense_category_id: number | null;
    name: string;
    reference_amount: number;
    due_day: number | null;
    is_active: boolean;
    due_status?: 'registered' | 'overdue' | 'due_soon' | 'pending' | 'inactive';
    category: ExpenseCategory | null;
    branch?: { id: number; name: string };
}

export interface Expense {
    id: number;
    branch_id: number;
    user_id: number;
    expense_category_id: number | null;
    expense_template_id: number | null;
    amount: number;
    description: string | null;
    expense_date: string;
    notes: string | null;
    category: ExpenseCategory | null;
    template: ExpenseTemplate | null;
    user: { id: number; name: string };
    branch: { id: number; name: string };
}
