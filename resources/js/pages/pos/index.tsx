import { sellableStock } from '@/components/batches/expiry-meta';
import { Can } from '@/components/can';
import { ClosedDrawerNotice } from '@/components/cash/closed-drawer-notice';
import { useConfirm } from '@/components/confirm-dialog';
import PaymentMethodSelect, { type PaymentMethod } from '@/components/PaymentMethodSelect';
import { CartLine } from '@/components/pos/cart-line';
import { CashMovementDialog, OpenSessionDialog, VariablePriceDialog } from '@/components/pos/cash-dialogs';
import { CashSessionWidget } from '@/components/pos/cash-session-widget';
import { CashTender } from '@/components/pos/cash-tender';
import { ClientPicker } from '@/components/pos/client-picker';
import { ControlledDispensingFields } from '@/components/pos/controlled-dispensing-fields';
import { CreditSaleDialog } from '@/components/pos/credit-sale-dialog';
import { DrugSheetPanel, type DrugSheetProduct } from '@/components/pos/drug-sheet-panel';
import { MobileTabs } from '@/components/pos/mobile-tabs';
import { PendingQuotesSheet } from '@/components/pos/pending-quotes-sheet';
import { PrinterWidget } from '@/components/pos/printer-widget';
import { ProductSearchPanel } from '@/components/pos/product-search-panel';
import { SaleNotes } from '@/components/pos/sale-notes';
import { type ScanResult } from '@/components/scanner/camera-scanner';
import { ScanButton } from '@/components/scanner/scan-button';
import { RollingNumber } from '@/components/ui/bencho/rolling-number';
import { CurrencyInput } from '@/components/ui/currency-input';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { PRESCRIPTION_FIELD_ID, useControlledDispensing } from '@/hooks/use-controlled-dispensing';
import { useModules } from '@/hooks/use-modules';
import { useOnBrandColor } from '@/hooks/use-on-brand-color';
import { usePermissions } from '@/hooks/use-permissions';
import { usePolling } from '@/hooks/use-polling';
import { usePrinter } from '@/hooks/use-printer';
import { useSavedCart } from '@/hooks/use-saved-cart';
import { useScanQueue, type ScanOutcome } from '@/hooks/use-scan-queue';
import { useSound } from '@/hooks/use-sound';
import { useSubmitGuard } from '@/hooks/use-submit-guard';
import AppLayout from '@/layouts/app-layout';
import { resolveScannedProduct } from '@/lib/barcode-scanner';
import { isSessionOpenTooLong } from '@/lib/cash-session';
import { discountProblem, isDiscountExempt, percentLabel } from '@/lib/discount-limit';
import { formatCurrency, toDateInput } from '@/lib/format';
import { readLastPrintedSale, writeLastPrintedSale } from '@/lib/last-printed-sale';
import { isModalOpen } from '@/lib/modal';
import { cyclePaymentMethod, paymentMethodKey, readPaymentMethod, resolveActiveMethod, writePaymentMethod } from '@/lib/pos-payment-method';
import { exceedsStock, fetchProductsById, hasTypedPrice } from '@/lib/pos-products';
import { forgetSavedCarts, savedCartKey, type SavedCart } from '@/lib/pos-saved-cart';
import { exactScanMatch, scanBlockReason } from '@/lib/pos-scan';
import { grossOf, saleTotals } from '@/lib/sale-totals';
import { resolveWholesaleDiscount } from '@/lib/wholesale-discount';
import { type Branch, type BreadcrumbItem, type CashSession, type Client, type ProductControlFlags, type SharedData } from '@/types';
import type { Product } from '@/types/product';
import { Head, router, usePage } from '@inertiajs/react';
import { AlertTriangle, ClipboardList, HandCoins, ShoppingCart, Trash2, X } from 'lucide-react';
import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import toast from 'react-hot-toast';

interface Category {
    id: number;
    name: string;
}

interface Props {
    branches: Branch[];
    clients: Client[];
    categories: Category[];
    pendingSalesCount: number;
    currentSession: CashSession | null;
    requireCashSession: boolean;
    discountCap: number;
    /** The user cannot manage the quotes of others: the list of quotes starts with their own. */
    quotesOwnOnlyByDefault?: boolean;
}

interface PendingProduct {
    product_id: number;
    product_name: string;
    quantity: number;
    price: number;
    subtotal: number;
    tax: number;
    stock: number;
    image_url: string | null;
    control?: ProductControlFlags | null;
}

interface PendingSale {
    id: number;
    code: string;
    client_id: string;
    client_name: string;
    discount_type: 'none' | 'percentage' | 'fixed';
    discount_value: number;
    product_count: number;
    net: number;
    total: number;
    notes: string | null;
    created_at: string;
    products: PendingProduct[];
}

interface CartItem {
    product: Product;
    quantity: number;
    subtotal: number;
}

function formatCOP(value: number | string) {
    const num = typeof value === 'string' ? parseFloat(value) : value;
    if (isNaN(num)) return '$0';
    return formatCurrency(num);
}

function formatNumber(value: number) {
    return new Intl.NumberFormat('es-CO', { minimumFractionDigits: 0, maximumFractionDigits: 0 }).format(value);
}

/**
 * F7: reads the per-session dismissal flag for the stale-session banner.
 * Wrapped in try/catch — sessionStorage can throw (Safari "Block All
 * Cookies", restrictive iframe/storage-access policies), and this is a
 * purely cosmetic reminder that must never be able to crash the POS page.
 */
function readStaleSessionDismissed(sessionId: number | undefined): boolean {
    if (!sessionId) return false;
    try {
        return sessionStorage.getItem(`stokity_stale_session_dismissed_${sessionId}`) === 'true';
    } catch {
        return false;
    }
}

const savedQuoteDiscount = (quote: PendingSale) => ({
    type: quote.discount_type as string,
    value: Number(quote.discount_value),
    gross: grossOf(quote.products.map((line) => ({ subtotal: Number(line.subtotal), tax: Number(line.tax) }))),
});

const SALE_ERROR_TOASTS = ['pos-discount', 'pos-error', ...Array.from({ length: 10 }, (_, i) => `pos-error-${i}`)];
/** The product a stock error of the server is about (`products.N.quantity` or `stock_ID`, saying how many were needed), or null for any other error. */
const stockErrorProductId = (key: string, message: string, cart: CartItem[]): number | null => {
    if (!/necesitas \d+/.test(message)) return null;
    const line = /^products\.(\d+)\.quantity$/.exec(key);
    if (line) return cart[Number(line[1])]?.product.id ?? null;
    const byId = /^stock_(\d+)$/.exec(key);

    return byId ? Number(byId[1]) : null;
};

const dismissSaleErrors = () => SALE_ERROR_TOASTS.forEach((id) => toast.dismiss(id));

/** The category and type chosen in the filters of the list; either may be empty. */
interface SearchFilters {
    category: string;
    type: string;
}

const hasFilters = (filters: SearchFilters): boolean => filters.category !== '' || filters.type !== '';

/** Tells one list apart from another: a list answers for a text and the filters that were on when it was asked. */
const searchKey = (text: string, filters: SearchFilters): string => `${text}\u0000${filters.category}\u0000${filters.type}`;

const searchProductsByCode = async (query: string, filters?: SearchFilters): Promise<Product[]> => {
    const params: Record<string, string> = { q: query };
    if (filters?.category) params.category_id = filters.category;
    if (filters?.type) params.type = filters.type;
    const res = await fetch(route('api.products.search') + '?' + new URLSearchParams(params));
    if (!res.ok) throw new Error('search');
    return res.json();
};

/** The product a code stands for: the one whose code is exactly it or, when there is none and the text is a name, the first the search finds. */
async function findScannedProduct(code: string, fallbackToName: boolean, filters?: SearchFilters): Promise<Product | null> {
    let byName: Product[] = [];
    const exact = await resolveScannedProduct<Product>(code, async (query) => {
        const found = await searchProductsByCode(query);
        if (query === code) byName = found;
        return found;
    });
    if (exact || !fallbackToName) return exact;
    // A code that matches exactly is found whatever the filters say, as a scanner needs; a name is looked up only among what
    // the list would show with the filters that were on when Enter was pressed.
    if (filters && hasFilters(filters)) byName = await searchProductsByCode(code, filters);

    return byName[0] ?? null;
}

type ScanVerdict = { kind: 'problem'; text: string } | { kind: 'needs-price' } | { kind: 'added' };

const breadcrumbs: BreadcrumbItem[] = [{ title: 'POS', href: '/pos' }];

export default function PosIndex({
    branches,
    clients,
    categories,
    pendingSalesCount: initialPendingCount,
    currentSession: initialSession,
    requireCashSession,
    discountCap,
    quotesOwnOnlyByDefault = false,
}: Props) {
    const { confirm, dialog } = useConfirm();
    const { auth } = usePage<SharedData>().props;
    const { moduleEnabled } = useModules();
    const { can } = usePermissions();
    const canDiscount = can('pos.apply_discount');
    const onBrand = useOnBrandColor();

    // Polling: refresh clients, session state and pending sales count every 60 seconds
    usePolling(['clients', 'currentSession', 'pendingSalesCount'], 60_000);

    const sortedClients = [...clients].sort((a, b) => b.id - a.id);
    const anonymous = sortedClients.find((c) => c.name.toLowerCase() === 'consumidor final');
    const defaultClientId = anonymous ? String(anonymous.id) : sortedClients[0] ? String(sortedClients[0].id) : '';
    const defaultBranchId = auth.user.branch_id ? String(auth.user.branch_id) : branches[0] ? String(branches[0].id) : '';

    // --- State ---
    const [cart, setCartState] = useState<CartItem[]>([]);
    // The cart as the code sees it right now: updated together with the state, not after the next draw, so a burst of
    // scans never works on a cart that is one scan behind.
    const cartRef = useRef(cart);
    const setCart = useCallback((update: CartItem[] | ((previous: CartItem[]) => CartItem[])) => {
        const next = typeof update === 'function' ? update(cartRef.current) : update;
        cartRef.current = next;
        setCartState(next);
    }, []);
    // Cart lines whose quantity box shows an error: the cart still holds their last valid quantity, so nothing can be charged or saved.
    const [invalidQuantityIds, setInvalidQuantityIds] = useState<ReadonlySet<number>>(() => new Set());
    const [clientId, setClientId] = useState(defaultClientId);
    const paymentKey = paymentMethodKey(auth.user, defaultBranchId);
    // What the cashier chose, kept with the key it belongs to so another branch reads its own at once. A default picked
    // for lack of a choice is never stored: only what a person chose is remembered.
    const [chosen, setChosen] = useState(() => ({ key: paymentKey, code: readPaymentMethod(paymentKey) }));
    const chosenMethod = chosen.key === paymentKey ? chosen.code : readPaymentMethod(paymentKey);
    const choosePaymentMethod = useCallback(
        (code: string) => {
            setChosen({ key: paymentKey, code });
            writePaymentMethod(paymentKey, code);
        },
        [paymentKey],
    );
    // The active methods are known here, whether or not the selector is on screen (mobile shows it only on the cart tab).
    const [activeMethods, setActiveMethods] = useState<PaymentMethod[] | null>(null);
    const [methodsFailed, setMethodsFailed] = useState(false);
    useEffect(() => {
        let cancelled = false;
        fetch(route('api.payment-methods.active'))
            .then((response) => (response.ok ? (response.json() as Promise<PaymentMethod[]>) : Promise.reject(new Error('methods'))))
            .then((methods) => {
                if (!cancelled) setActiveMethods(methods);
            })
            .catch(() => {
                if (!cancelled) setMethodsFailed(true);
            });
        return () => {
            cancelled = true;
        };
    }, []);
    // What is charged: the chosen method if it is still active (or its current equivalent), else the default one.
    const paymentMethod = (activeMethods === null ? null : resolveActiveMethod(chosenMethod, activeMethods)) ?? chosenMethod;
    // Lazy-initialized from the default client so a wholesale client that
    // happens to be pre-selected on mount (e.g. no "Consumidor final" seeded,
    // or it was itself marked wholesale) still gets its discount applied
    // without requiring the cashier to reselect it from the dropdown.
    const quoteDiscounts = useRef(new Map<number, { type: string; value: number; gross: number }>());
    const defaultDiscount = resolveWholesaleDiscount(sortedClients.find((c) => String(c.id) === defaultClientId));
    const [discountType, setDiscountType] = useState<'none' | 'percentage' | 'fixed'>(() => defaultDiscount?.type ?? 'none');
    const [discountValue, setDiscountValue] = useState(() => defaultDiscount?.value ?? '0');
    const [notes, setNotes] = useState('');
    const [amountPaidDisplay, setAmountPaidDisplay] = useState('');
    const [amountPaid, setAmountPaid] = useState(0);
    const { submitting, start: startSubmit, finish: finishSubmit } = useSubmitGuard();
    const [formKey, setFormKey] = useState(0);

    // F1: switching clients always recalculates the default discount for
    // the newly selected client — a wholesale client gets their % applied,
    // anyone else resets to no discount. The discount picker below stays
    // fully editable (no permission gate on it today), so the cashier can
    // still clear or adjust it for a one-off sale that isn't wholesale.
    const handleClientChange = (id: string, force = false) => {
        const previous = resolveWholesaleDiscount(sortedClients.find((c) => String(c.id) === clientId));
        setClientId(id);
        const client = sortedClients.find((c) => String(c.id) === id);
        const suggestion = resolveWholesaleDiscount(client);
        if (suggestion) {
            setDiscountType(suggestion.type);
            setDiscountValue(suggestion.value);
        } else if (force || (!!previous && discountType === previous.type && Number(discountValue) === Number(previous.value))) {
            setDiscountType('none');
            setDiscountValue('0');
        }
    };

    // Pending sales (cotizaciones)
    const [pendingCount, setPendingCount] = useState(initialPendingCount);
    const [showPendingPanel, setShowPendingPanel] = useState(false);
    const [pendingSales, setPendingSales] = useState<PendingSale[]>([]);
    const [loadingPending, setLoadingPending] = useState(false);
    const [activePendingId, setActivePendingId] = useState<number | null>(null); // pending sale being completed

    // Search
    const [query, setQuery] = useState('');
    const [selectedCategory, setSelectedCategoryState] = useState<string>('');
    const [selectedType, setSelectedTypeState] = useState<'servicio' | ''>('');
    // The filters as the keyboard sees them, changed together with the state (like the list and the highlighted row).
    const filtersRef = useRef<SearchFilters>({ category: '', type: '' });
    const setSelectedCategory = useCallback((category: string) => {
        filtersRef.current = { ...filtersRef.current, category };
        setSelectedCategoryState(category);
    }, []);
    const setSelectedType = useCallback((type: 'servicio' | '') => {
        filtersRef.current = { ...filtersRef.current, type };
        setSelectedTypeState(type);
    }, []);
    const [results, setResultsState] = useState<Product[]>([]);
    const [activeIndex, setActiveIndexState] = useState(0);
    // The list and the highlighted row as the keyboard sees them: changed together with the state, so a key pressed before the
    // screen has been drawn again (an arrow and Enter in a row) still acts on what the arrow just did.
    const resultsRef = useRef<Product[]>([]);
    const activeIndexRef = useRef(0);
    const setResults = useCallback((list: Product[]) => {
        resultsRef.current = list;
        activeIndexRef.current = 0;
        setResultsState(list);
        setActiveIndexState(0);
    }, []);
    const setActiveIndex = useCallback((index: number) => {
        activeIndexRef.current = index;
        setActiveIndexState(index);
    }, []);
    const [searching, setSearching] = useState(false);
    const searchRef = useRef<HTMLInputElement>(null);
    const clientRef = useRef<HTMLInputElement>(null);
    const searchTimeout = useRef<NodeJS.Timeout | null>(null);
    const abortRef = useRef<AbortController | null>(null);
    // Counts the searches: an answer is used only if it belongs to the latest one.
    const searchSeq = useRef(0);
    // A text brought back to the box after a failed lookup: it needs no list search.
    const noListFor = useRef<string | null>(null);
    const [restored, setRestored] = useState<string | null>(null);
    // The query the current results belong to.
    const resultsKeyRef = useRef<string | null>(null);
    // The Enters sent to the scan queue, in order: a text that is not found comes back to the box only if no Enter came after it.
    const sentEnters = useRef({ last: 0, waiting: [] as { id: number; filters: SearchFilters }[] });

    // Credit mini-modal
    const [showCreditModal, setShowCreditModal] = useState(false);
    const [creditType, setCreditType] = useState<'layaway' | 'installments' | 'due_date' | 'hold'>('layaway');
    const [creditInstallments, setCreditInstallments] = useState(3);
    const [creditDueDate, setCreditDueDate] = useState('');
    const [creditInitialPayment, setCreditInitialPayment] = useState(0);
    const [creditInitialMethod, setCreditInitialMethod] = useState('efectivo');
    const [creditNotes, setCreditNotes] = useState('');

    // Cash session
    const [currentSession, setCurrentSession] = useState<CashSession | null>(initialSession);
    const [showOpenSessionModal, setShowOpenSessionModal] = useState(false);
    // F7: non-blocking "session open too long" banner. `now` ticks every
    // minute so the banner can appear without a page reload once a session
    // crosses the 10h mark; dismissal is per-session (sessionStorage key
    // includes the session id) so a NEW session always starts un-dismissed.
    const [now, setNow] = useState(() => Date.now());
    const [staleSessionDismissed, setStaleSessionDismissed] = useState(() => readStaleSessionDismissed(initialSession?.id));
    const [showShortcuts, setShowShortcuts] = useState(false);
    const [drugSheetProduct, setDrugSheetProduct] = useState<DrugSheetProduct | null>(null);
    const [drugSheetOpen, setDrugSheetOpen] = useState(false);
    const searchAfterSheet = useRef(false);
    const sheetOpener = useRef<HTMLElement | null>(null);
    const drugSheetOn = moduleEnabled('drug_info');
    const openDrugSheet = useCallback((product: Product, opener: HTMLElement | null) => {
        sheetOpener.current = opener;
        setDrugSheetProduct({ id: product.id, name: product.name });
        setDrugSheetOpen(true);
    }, []);
    const [openingAmount, setOpeningAmount] = useState('');
    const [openingNotes, setOpeningNotes] = useState('');
    const [submittingSession, setSubmittingSession] = useState(false);
    // Cash movements modal
    const [showMovementModal, setShowMovementModal] = useState(false);
    const [movementType, setMovementType] = useState<'cash_in' | 'cash_out'>('cash_in');
    const [movementAmount, setMovementAmount] = useState('');
    const [movementConcept, setMovementConcept] = useState('');
    const [movementNotes, setMovementNotes] = useState('');

    // Variable-price service modal
    const [varPriceProduct, setVarPriceProduct] = useState<Product | null>(null);
    const [varPriceValue, setVarPriceValue] = useState(0);
    // Whether the price window is open, known at once: the scan queue reads it before each code.
    const varPriceOpen = useRef(false);
    const showVarPrice = useCallback((product: Product | null) => {
        varPriceOpen.current = product !== null;
        setVarPriceProduct(product);
    }, []);

    // Mobile tab navigation (search | cart) — desktop shows both panels simultaneously
    const [mobileTab, setMobileTab] = useState<'search' | 'cart'>('search');

    // Printer
    const printer = usePrinter();
    const { play: playSound } = useSound();

    // Track the last sale ID we've already printed to avoid double-printing
    const lastPrintedSaleId = useRef<number | null>(readLastPrintedSale());
    const markPrinted = (saleId: number) => {
        lastPrintedSaleId.current = saleId;
        writeLastPrintedSale(saleId);
    };

    // --- Totals ---
    const { net, tax, savings, total } = saleTotals(
        cart.map((i) => ({ subtotal: i.subtotal, tax: i.product.tax })),
        discountType,
        discountValue,
    );
    // An empty "Recibido" box means the exact amount: most cash sales need no change.
    const received = amountPaid > 0 ? amountPaid : total;
    const change = Math.max(0, received - total);

    // F1: shown next to the discount picker when the currently active
    // discount still matches the selected client's wholesale default — the
    // cashier changing type/value away from it (a one-off non-wholesale
    // sale) makes the badge disappear, without needing separate state.
    const dispensing = useControlledDispensing(cart);
    const identifiedClient = clientId !== defaultClientId;
    const selectedClient = sortedClients.find((c) => String(c.id) === clientId);
    const wholesaleSuggestion = resolveWholesaleDiscount(selectedClient);
    const wholesaleDiscountActive =
        !!wholesaleSuggestion && discountType === wholesaleSuggestion.type && Number(discountValue) === Number(wholesaleSuggestion.value);
    const savedDiscount = activePendingId === null ? undefined : quoteDiscounts.current.get(activePendingId);
    const discountLines = cart.map((i) => ({ subtotal: i.subtotal, tax: i.product.tax }));
    const discountExempt = isDiscountExempt({
        lines: discountLines,
        type: discountType,
        value: discountValue,
        wholesaleRate: wholesaleSuggestion ? Number(wholesaleSuggestion.value) : null,
        quote: savedDiscount,
    });
    const discountError = discountProblem({
        lines: discountLines,
        type: discountType,
        value: discountValue,
        cap: discountCap,
        exempt: discountExempt,
    });

    // Ref to printer so we can access it inside router.post callbacks without stale closures
    const printerRef = useRef(printer);
    printerRef.current = printer;

    // Fallback: print when printer finishes connecting after a page reload (Inertia 409 hard-reload case).
    // The onSuccess path handles the fast case; this handles the reload case.
    const { flash } = usePage<SharedData>().props;
    useEffect(() => {
        const saleId = flash?.last_sale_id;
        if (!saleId || saleId === lastPrintedSaleId.current) return;
        if (!printer.autoPrint || printer.status !== 'connected' || !printer.selectedPrinter) return;

        markPrinted(saleId);
        printerRef.current.printReceipt(saleId).catch((err: Error) => {
            toast.error('Error al imprimir: ' + err.message);
        });
        // Run whenever printer connects OR a new sale flash arrives
    }, [flash?.last_sale_id, printer.autoPrint, printer.status, printer.selectedPrinter]);

    // The text brought back is selected as soon as it is drawn, before the browser can show it or take a key.
    useLayoutEffect(() => {
        if (restored === null) return;
        if (searchRef.current?.value === restored) searchRef.current.select();
        setRestored(null);
    }, [restored]);

    // --- Product search ---
    // Each run of the effect is one search: whatever the one before still waits for is dropped at once, and an answer counts only
    // if no other search (another text, category or type, or an Enter that took the text) has started since.
    useEffect(() => {
        if (searchTimeout.current) clearTimeout(searchTimeout.current);
        const seq = ++searchSeq.current;
        abortRef.current?.abort();
        abortRef.current = null;
        // The list on screen belongs to the text and filters before this run: Enter must not take a product from it.
        resultsKeyRef.current = null;
        const hasFilter = selectedType !== '' || selectedCategory !== '';
        if (!query || query.trim().length < 1) {
            if (!hasFilter) {
                resultsKeyRef.current = null;
                setResults([]);
                setSearching(false);
                return;
            }
        }
        // A text that was just brought back to the box because nothing matched it needs no list.
        if (query === noListFor.current) {
            noListFor.current = null;
            setSearching(false);
            return;
        }
        setSearching(true);
        searchTimeout.current = setTimeout(async () => {
            const controller = new AbortController();
            abortRef.current = controller;
            try {
                const params: Record<string, string> = { q: query || '' };
                if (selectedCategory) params.category_id = selectedCategory;
                if (selectedType) params.type = selectedType;
                const res = await fetch(route('api.products.search') + '?' + new URLSearchParams(params), {
                    signal: controller.signal,
                });
                if (res.ok) {
                    const data: Product[] = await res.json();
                    if (seq !== searchSeq.current) return;
                    resultsKeyRef.current = searchKey(query, { category: selectedCategory, type: selectedType });
                    setResults(data);
                }
            } catch (e) {
                if ((e as Error).name !== 'AbortError') console.error(e);
            } finally {
                if (seq === searchSeq.current) setSearching(false);
            }
        }, 250);
    }, [query, selectedCategory, selectedType, setResults]);

    // --- Cart helpers ---
    const addToCartWithPrice = useCallback(
        (product: Product, qty = 1, overridePrice?: number, keepSearch = false) => {
            const price = overridePrice ?? product.sale_price;
            setCart((prev) => {
                const idx = prev.findIndex((i) => i.product.id === product.id);
                if (idx !== -1) {
                    const updated = [...prev];
                    const isProduct = product.type !== 'servicio';
                    const newQty = isProduct ? Math.min(updated[idx].quantity + qty, sellableStock(product)) : updated[idx].quantity + qty;
                    if (isProduct && newQty === updated[idx].quantity) {
                        playSound('warning');
                        toast.error('Stock máximo alcanzado');
                        return prev;
                    }
                    updated[idx] = { ...updated[idx], quantity: newQty, subtotal: newQty * price };
                    playSound('success');
                    return updated;
                }
                // A scanned box may hold more units than there are in stock.
                const startQty = product.type !== 'servicio' ? Math.min(qty, sellableStock(product)) : qty;
                if (startQty < qty) toast.error(`Solo hay ${startQty} disponibles`);
                playSound('success');
                return [{ product: { ...product, sale_price: price }, quantity: startQty, subtotal: startQty * price }, ...prev];
            });
            // A scanned code leaves the box alone: the next code may already be half typed in it.
            if (keepSearch) return;
            setQuery('');
            resultsKeyRef.current = null;
            setResults([]);
            setSelectedCategory('');
            setSelectedType('');
            setTimeout(() => searchRef.current?.focus(), 0);
        },
        [playSound, setCart, setResults, setSelectedCategory, setSelectedType],
    );

    const addToCart = useCallback(
        // A product found by a box's barcode (optional "presentations" module) adds the box's units.
        (product: Product, qty = product.scanned_presentation?.units ?? 1, keepSearch = false): 'added' | 'no-stock' | 'needs-price' => {
            const isService = product.type === 'servicio';

            if (!isService && sellableStock(product) <= 0) {
                playSound('error');
                toast.error('Sin stock disponible');
                return 'no-stock';
            }

            // Services with variable price: show price input modal first
            if (isService && product.variable_price) {
                showVarPrice(product);
                setVarPriceValue(product.sale_price);
                return 'needs-price';
            }

            addToCartWithPrice(product, qty, undefined, keepSearch);
            return 'added';
        },
        [playSound, addToCartWithPrice, showVarPrice],
    );

    const updateQty = (productId: number, qty: number) => {
        setCart((prev) =>
            prev
                .map((i) => (i.product.id === productId ? { ...i, quantity: qty, subtotal: qty * i.product.sale_price } : i))
                .filter((i) => i.quantity > 0),
        );
    };

    const removeFromCart = (productId: number) => setCart((prev) => prev.filter((i) => i.product.id !== productId));

    const setQuantityValidity = useCallback((productId: number, valid: boolean) => {
        setInvalidQuantityIds((prev) => {
            if (valid !== prev.has(productId)) return prev;
            const next = new Set(prev);
            if (valid) next.delete(productId);
            else next.add(productId);
            return next;
        });
    }, []);

    const hasInvalidQuantity = cart.some((i) => invalidQuantityIds.has(i.product.id) || exceedsStock(i));

    /** True (and says why) when a quantity box still shows an error, so what is charged is never different from what is on screen. */
    const blockOnInvalidQuantity = () => {
        if (!hasInvalidQuantity) return false;
        toast.error('Corrige la cantidad marcada en rojo antes de continuar');
        return true;
    };

    /**
     * Brings the stock of the cart up to date, and the catalog prices too unless the lines are those of a quote, which
     * keeps the price it was given. A product that cannot be read any more stays as it was: the server has the last word.
     * Resolves to the ids of the products whose line now shows a stock problem of its own, so the same news is not told
     * twice; an empty set when the stock could not be read (offline, slow: the notices already on screen stay as they are).
     */
    const refreshCart = async (items: CartItem[], isQuote: boolean): Promise<Set<number>> => {
        try {
            const fresh = await fetchProductsById(items.map((i) => i.product.id));
            setCart((prev) =>
                prev.map((item) => {
                    const product = fresh.get(item.product.id);
                    if (!product) return item;
                    if (isQuote || hasTypedPrice(product)) {
                        const { sale_price, list_price, discount_percent } = item.product;
                        return { ...item, product: { ...product, sale_price, list_price, discount_percent } };
                    }
                    return { ...item, product, subtotal: item.quantity * product.sale_price };
                }),
            );

            return new Set(
                items
                    .filter((item) => exceedsStock({ product: fresh.get(item.product.id) ?? item.product, quantity: item.quantity }))
                    .map((item) => item.product.id),
            );
        } catch {
            return new Set<number>();
        }
    };

    const restoreCart = async (saved: SavedCart) => {
        // The page reloaded while it was being charged, and there is a newer sale: it went through.
        if (saved.sending && flash?.last_sale_id && flash.last_sale_id !== saved.lastSaleId) return;

        const fresh = await fetchProductsById(saved.lines.map((line) => line.id));
        let quote: PendingSale | undefined;
        if (saved.pendingId) {
            quote = (await fetchRawPendingSales()).find((sale) => sale.id === saved.pendingId);
            if (!quote) {
                toast.error('La cotización que tenías abierta ya no está pendiente.');
                return;
            }
        }

        const items = saved.lines.flatMap(({ id, quantity, price }): CartItem[] => {
            const product = fresh.get(id);
            if (!product) return [];
            const quoted = quote?.products.find((line) => line.product_id === id);
            const fixedPrice = quoted ? Number(quoted.price) : hasTypedPrice(product) ? price : undefined;
            const priced = fixedPrice === undefined ? product : { ...product, sale_price: fixedPrice, list_price: undefined };
            return [{ product: priced, quantity, subtotal: quantity * priced.sale_price }];
        });
        if (items.length > 0) {
            setCart((prev) => [...prev, ...items.filter((item) => !prev.some((i) => i.product.id === item.product.id))]);
            if (clients.some((c) => String(c.id) === saved.clientId)) setClientId(saved.clientId);
            setDiscountType(saved.discountType);
            setDiscountValue(saved.discountValue);
            if (quote) quoteDiscounts.current.set(quote.id, savedQuoteDiscount(quote));
            setActivePendingId(quote?.id ?? null);
            setNotes(quote?.notes ?? '');
        }

        if (saved.sending) {
            toast.error('La página se recargó mientras se guardaba. Revisa en Ventas si quedó registrada antes de cobrar de nuevo.', {
                duration: 10000,
            });
        } else if (items.length > 0) {
            toast.success('Recuperamos la venta que tenías sin terminar', { id: 'pos-cart' });
        }
        const missing = saved.lines.length - items.length;
        if (missing > 0)
            toast.error(missing === 1 ? 'Un producto del carrito ya no está disponible' : `${missing} productos del carrito ya no están disponibles`);
    };

    useSavedCart({
        storageKey: savedCartKey(auth.user, defaultBranchId),
        user: auth.user,
        skip: new URLSearchParams(window.location.search).has('pending'),
        restore: restoreCart,
        current: {
            lines: cart.map(({ product, quantity }) => ({ id: product.id, quantity, ...(hasTypedPrice(product) && { price: product.sale_price }) })),
            clientId,
            discountType,
            discountValue,
            pendingId: activePendingId,
            sending: submitting,
            lastSaleId: flash?.last_sale_id ?? null,
        },
    });

    // --- Cash session handlers ---
    const blockOnMissingPrescription = () => {
        const missing = dispensing.missing(identifiedClient);
        if (missing === null) return false;
        toast.error(missing);
        setMobileTab('cart');
        if (identifiedClient) setTimeout(() => document.getElementById(PRESCRIPTION_FIELD_ID)?.focus(), 0);
        return true;
    };

    function handleOpenSession(e: React.FormEvent) {
        e.preventDefault();
        setSubmittingSession(true);
        router.post(
            route('cash-sessions.store'),
            { opening_amount: openingAmount || '0', opening_notes: openingNotes },
            {
                onSuccess: (page) => {
                    const props = page.props as unknown as Props;
                    if (props.currentSession) {
                        setCurrentSession(props.currentSession);
                    }
                    setOpeningAmount('');
                    setOpeningNotes('');
                    setShowOpenSessionModal(false);
                },
                onError: (errors) => {
                    Object.values(errors).forEach((msg, i) => toast.error(String(msg), { id: `pos-error-${i}` }));
                },
                onFinish: () => setSubmittingSession(false),
            },
        );
    }

    function handleAddMovement(e: React.FormEvent) {
        e.preventDefault();
        submitMovement();
    }

    function submitMovement(confirmOverExpected = false) {
        if (!currentSession) return;
        setSubmittingSession(true);
        router.post(
            route('cash-sessions.movements.store', currentSession.id),
            {
                type: movementType,
                amount: movementAmount,
                concept: movementConcept,
                notes: movementNotes,
                confirm_over_expected: confirmOverExpected,
            },
            {
                onSuccess: () => {
                    setShowMovementModal(false);
                    setMovementAmount('');
                    setMovementConcept('');
                    setMovementNotes('');
                },
                onError: async (errors) => {
                    if (errors.over_expected) {
                        const accepted = await confirm({
                            title: '¿Retirar más de lo que hay en la caja?',
                            description: errors.over_expected,
                            confirmLabel: 'Registrar egreso',
                        });
                        if (accepted) submitMovement(true);
                        return;
                    }
                    Object.values(errors).forEach((msg, i) => toast.error(String(msg), { id: `pos-error-${i}` }));
                },
                onFinish: () => setSubmittingSession(false),
            },
        );
    }

    // --- Submit ---
    const handleSubmit = useCallback(() => {
        if (cart.length === 0) {
            toast.error('Agrega al menos un producto');
            return;
        }
        if (blockOnInvalidQuantity()) return;
        if (!paymentMethod) {
            toast.error('Selecciona un método de pago');
            return;
        }
        if (!currentSession && requireCashSession) {
            toast.error('Debes abrir la caja antes de registrar una venta');
            setShowOpenSessionModal(true);
            return;
        }
        if (paymentMethod === 'cash' && received < total) {
            toast.error('El monto recibido es menor al total');
            return;
        }
        if (blockOnMissingPrescription()) return;
        if (discountError) {
            toast.error(discountError, { id: 'pos-discount' });
            return;
        }
        dismissSaleErrors();

        const saleChange = paymentMethod === 'cash' ? change : 0;

        const onSuccess = (page: { props: unknown }) => {
            const pageFlash = (page.props as unknown as SharedData).flash;
            const saleId = pageFlash?.last_sale_id;
            const saleCode = pageFlash?.last_sale_code;

            // Toast with change amount and link to sale. One at a time: the next sale replaces it.
            toast.dismiss('pos-cart');
            dismissSaleErrors();
            toast.success(
                (t) =>
                    React.createElement(
                        'div',
                        { className: 'text-sm' },
                        React.createElement('p', { className: 'font-semibold' }, '¡Venta registrada!'),
                        saleChange > 0 &&
                            React.createElement('p', { className: 'mt-1 text-base font-bold text-green-700' }, `Cambio: ${formatCOP(saleChange)}`),
                        saleId &&
                            React.createElement(
                                'button',
                                {
                                    onClick: () => {
                                        toast.dismiss(t.id);
                                        router.visit(`/sales/${saleId}`);
                                    },
                                    className: 'mt-1 text-xs text-blue-600 underline hover:text-blue-800',
                                },
                                `Ver venta ${saleCode || ''}`,
                            ),
                    ),
                { id: 'pos-sale', duration: saleChange > 0 ? 6000 : 4000 },
            );

            setCart([]);
            setAmountPaid(0);
            setAmountPaidDisplay('');
            setNotes('');
            handleClientChange(defaultClientId, true);
            setFormKey((k) => k + 1);
            dispensing.reset();
            setActivePendingId(null);
            setPendingCount((c) => Math.max(0, activePendingId ? c - 1 : c));
            setMobileTab('search');
            setTimeout(() => searchRef.current?.focus(), 0);

            // Auto-print si hay impresora conectada y la opción está habilitada
            const p = printerRef.current;
            if (saleId && p.autoPrint && p.status === 'connected' && p.selectedPrinter) {
                markPrinted(saleId);
                p.printReceipt(saleId).catch((err: Error) => {
                    toast.error('Error al imprimir: ' + err.message);
                });
            }
        };

        const showSaleErrors = (messages: string[]) => {
            if (messages.length === 0) return;
            if (messages.length === 1) {
                messages.forEach((msg, i) => toast.error(msg, { id: `pos-error-${i}` }));
            } else {
                toast.error(
                    (t) =>
                        React.createElement(
                            'div',
                            { className: 'text-sm' },
                            React.createElement('p', { className: 'mb-1 font-semibold' }, `${messages.length} errores:`),
                            React.createElement(
                                'ul',
                                { className: 'list-inside list-disc space-y-0.5' },
                                ...messages.map((msg, i) => React.createElement('li', { key: i }, msg)),
                            ),
                            React.createElement(
                                'button',
                                {
                                    onClick: () => toast.dismiss(t.id),
                                    className: 'mt-2 text-xs text-red-300 underline',
                                },
                                'Cerrar',
                            ),
                        ),
                    { id: 'pos-error', duration: 10000 },
                );
            }
        };

        const onError = (errors: Record<string, string>) => {
            playSound('error');
            const entries = Object.entries(errors).map(([key, message]) => ({ key, message: String(message) }));
            showSaleErrors(entries.map((entry) => entry.message));
            // Somebody else may have sold the last units, or the price changed: show the cart as it is now. A stock notice of the
            // server goes away once its own line says the same thing; every other notice stays until the cashier fixes it.
            refreshCart(cart, activePendingId !== null).then((explainedProductIds) => {
                if (explainedProductIds.size === 0) return;
                const remaining = entries.filter((entry) => {
                    const productId = stockErrorProductId(entry.key, entry.message, cart);
                    return productId === null || !explainedProductIds.has(productId);
                });
                if (remaining.length === entries.length) return;
                dismissSaleErrors();
                showSaleErrors(remaining.map((entry) => entry.message));
            });
        };

        if (!startSubmit()) return;

        // Completing a previously saved pending sale
        if (activePendingId) {
            router.post(
                route('sales.complete', activePendingId),
                {
                    payment_method: paymentMethod,
                    amount_paid: paymentMethod === 'cash' ? received.toFixed(2) : total.toFixed(2),
                    change_amount: paymentMethod === 'cash' ? change.toFixed(2) : '0',
                    net: net.toFixed(2),
                    total: total.toFixed(2),
                    discount_type: discountType,
                    discount_value: discountValue,
                    notes,
                    ...dispensing.payload,
                    ...(dispensing.needed ? { client_id: clientId } : {}),
                    products: cart.map((i) => ({
                        id: i.product.id,
                        quantity: i.quantity,
                        price: i.product.sale_price,
                        subtotal: i.subtotal,
                    })),
                },
                { onSuccess, onError, onFinish: finishSubmit },
            );
            return;
        }

        // Regular completed sale
        router.post(
            route('sales.store'),
            {
                source: 'pos',
                branch_id: defaultBranchId,
                client_id: clientId,
                seller_id: String(auth.user.id),
                net: net.toFixed(2),
                total: total.toFixed(2),
                amount_paid: paymentMethod === 'cash' ? received.toFixed(2) : total.toFixed(2),
                change_amount: paymentMethod === 'cash' ? change.toFixed(2) : '0',
                payment_method: paymentMethod,
                date: new Date().toLocaleString('sv-SE', { timeZone: 'America/Bogota' }).slice(0, 16),
                status: 'completed',
                discount_type: discountType,
                discount_value: discountValue,
                notes,
                ...dispensing.payload,
                products: cart.map((i) => ({
                    id: i.product.id,
                    quantity: i.quantity,
                    price: i.product.sale_price,
                    subtotal: i.subtotal,
                })),
            },
            { onSuccess, onError, onFinish: finishSubmit },
        );
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        cart,
        paymentMethod,
        amountPaid,
        total,
        change,
        discountType,
        discountValue,
        discountError,
        activePendingId,
        defaultBranchId,
        defaultClientId,
        clientId,
        currentSession,
        requireCashSession,
        hasInvalidQuantity,
        notes,
        dispensing,
    ]);

    // --- Camera scanner ---
    // What the scanner reads goes the same way a hardware scanner's code does, but looked up by its exact code.
    // What the camera and the scanner share once a product is known: it is added, or the cashier is told why it cannot be.
    const addScannedProduct = useCallback(
        (product: Product, keepSearch: boolean): ScanVerdict => {
            const blocked = scanBlockReason(product);
            if (blocked) {
                playSound('error');
                return { kind: 'problem', text: blocked };
            }

            const inCart = cartRef.current.find((item) => item.product.id === product.id)?.quantity ?? 0;
            if (product.type !== 'servicio' && inCart > 0 && inCart >= sellableStock(product)) {
                playSound('warning');
                return { kind: 'problem', text: `Stock máximo: ${product.name}` };
            }

            const outcome = addToCart(product, undefined, keepSearch);
            if (outcome === 'no-stock') return { kind: 'problem', text: `Sin stock: ${product.name}` };

            return { kind: outcome === 'needs-price' ? 'needs-price' : 'added' };
        },
        [addToCart, playSound],
    );

    const handleCameraScan = useCallback(
        async (code: string): Promise<ScanResult> => {
            let product: Product | null;
            try {
                product = await findScannedProduct(code, false);
            } catch {
                playSound('error');
                return { kind: 'error', text: 'No se pudo buscar el producto. Revisa tu conexión.' };
            }

            if (!product) {
                playSound('error');
                return { kind: 'error', text: `No se encontró «${code}»` };
            }

            const verdict = addScannedProduct(product, false);
            if (verdict.kind === 'problem') return { kind: 'error', text: verdict.text };
            if (verdict.kind === 'needs-price') return { kind: 'ok', text: `${product.name}: escribe el precio`, close: true };

            return { kind: 'ok', text: `Agregado: ${product.name}` };
        },
        [addScannedProduct, playSound],
    );

    // What a scanner or the keyboard sends: each code waits its turn, and one that cannot be sold only warns. A code that is
    // not exactly a product's code is taken as a name, as when it was typed: the first product found is added.
    const processTypedCode = useCallback(
        async (code: string): Promise<ScanOutcome> => {
            const sent = sentEnters.current.waiting.shift() ?? { id: 0, filters: { category: '', type: '' } };
            const enter = sent.id;
            const product = await findScannedProduct(code, true, sent.filters);

            const notFound = hasFilters(sent.filters)
                ? `No hay resultados para «${code}» ${sent.filters.category ? 'en esta categoría' : 'en este tipo de producto'}`
                : `No se encontró «${code}»`;
            const verdict: ScanVerdict = product ? addScannedProduct(product, true) : { kind: 'problem', text: notFound };
            if (!product) playSound('error');
            if (verdict.kind !== 'problem') return {};

            // Nothing was found, or the product that a typed name led to cannot be sold: the text comes back to the box, selected,
            // for the cashier to correct (a scanner's next code types over it), unless the box was already used again, since the
            // Enter that sent it emptied it. A product found by its exact code has nothing to correct and leaves the box empty.
            const foundByCode = product !== null && exactScanMatch([product], code) !== null;
            if (!foundByCode && enter === sentEnters.current.last && searchRef.current?.value === '') {
                noListFor.current = code;
                setQuery(code);
                setRestored(code);
            }
            return { problem: verdict.text };
        },
        [addScannedProduct, playSound],
    );
    const scanQueue = useScanQueue(
        processTypedCode,
        (message) => toast.error(message, { id: `pos-scan-${message}` }),
        () => varPriceOpen.current,
    );
    const { enqueue: enqueueScan, resume: resumeScanQueue } = scanQueue;
    useEffect(() => {
        if (varPriceProduct === null) resumeScanQueue();
    }, [varPriceProduct, resumeScanQueue]);

    const cyclePayment = useCallback(
        (step: 1 | -1) => {
            if (activeMethods === null || activeMethods.length === 0) {
                const text = methodsFailed
                    ? 'No se pudieron cargar los métodos de pago'
                    : activeMethods === null
                      ? 'Cargando los métodos de pago…'
                      : 'No hay métodos de pago activos';
                toast(text, { id: 'pos-payment-method' });
                return;
            }
            const next = cyclePaymentMethod(
                activeMethods.map((method) => method.code),
                paymentMethod,
                step,
            );
            if (next === null) return;
            choosePaymentMethod(next);
            toast.success(`Método de pago: ${activeMethods.find((method) => method.code === next)?.name ?? next}`, {
                id: 'pos-payment-method',
                duration: 1500,
            });
        },
        [activeMethods, methodsFailed, paymentMethod, choosePaymentMethod],
    );

    // --- Keyboard shortcuts ---
    // The listener is attached once, before the first paint, and calls the handler of the latest render: a key pressed right after
    // the screen changed never meets a handler that still holds the list, the cart or the totals of the render before.
    const keyHandler = useRef<(e: KeyboardEvent) => void>(() => {});
    keyHandler.current = onKeyDown;
    useLayoutEffect(() => {
        const listener = (e: KeyboardEvent) => keyHandler.current(e);
        window.addEventListener('keydown', listener);
        return () => window.removeEventListener('keydown', listener);
    }, []);
    function onKeyDown(e: KeyboardEvent) {
        if (isModalOpen()) return;

        const tag = (e.target as HTMLElement).tagName;
        const isInput = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';

        if (e.altKey && !e.ctrlKey && !e.metaKey && e.code === 'KeyI') {
            const highlighted = resultsRef.current[activeIndexRef.current];
            if (drugSheetOn && highlighted?.drug_info) {
                e.preventDefault();
                openDrugSheet(highlighted, searchRef.current);
            }
            return;
        }

        if (e.key === '/' && !isInput) {
            e.preventDefault();
            searchRef.current?.focus();
            return;
        }
        if (e.key === 'Escape' && showShortcuts) {
            e.preventDefault();
            setShowShortcuts(false);
            return;
        }
        if (e.key === 'Escape' && document.activeElement === searchRef.current) {
            resultsKeyRef.current = null;
            setQuery('');
            setResults([]);
            return;
        }
        if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && document.activeElement === searchRef.current && resultsRef.current.length > 0) {
            e.preventDefault();
            const last = resultsRef.current.length - 1;
            setActiveIndex(e.key === 'ArrowDown' ? Math.min(activeIndexRef.current + 1, last) : Math.max(activeIndexRef.current - 1, 0));
            return;
        }
        if (e.key === 'Enter' && document.activeElement === searchRef.current) {
            e.preventDefault();
            const typed = searchRef.current?.value ?? query;
            const list = resultsRef.current;
            if (resultsKeyRef.current === searchKey(typed, filtersRef.current) && list.length > 0) {
                // The same text gives the same product whether or not the list had arrived: a code that matches exactly wins.
                addToCart(exactScanMatch(list, typed) ?? list[activeIndexRef.current] ?? list[0]);
                return;
            }
            // Enter often comes before the search answers (a scanner sends it right after the code, then the next code):
            // the box is emptied at once and the text goes to the queue, which finds it in its turn.
            if (typed.trim() !== '') {
                sentEnters.current.last += 1;
                sentEnters.current.waiting.push({ id: sentEnters.current.last, filters: filtersRef.current });
                // The queue looks this text up itself: the search for the list would only repeat it.
                if (searchTimeout.current) clearTimeout(searchTimeout.current);
                searchSeq.current++;
                abortRef.current?.abort();
                abortRef.current = null;
                setSearching(false);
                resultsKeyRef.current = null;
                setQuery('');
                setResults([]);
                enqueueScan(typed.trim());
            }
            return;
        }
        if (e.key === 'F4' && !e.altKey && !e.ctrlKey && !e.metaKey) {
            e.preventDefault();
            if (!e.repeat && document.querySelector('[role="listbox"]:not([data-pos-results])') === null) cyclePayment(e.shiftKey ? -1 : 1);
            return;
        }
        if (e.key === 'F2') {
            e.preventDefault();
            setMobileTab('cart');
            clientRef.current?.focus();
            return;
        }
        if (e.key === 'F9') {
            e.preventDefault();
            handleSubmit();
        }
        if (e.key === '?' && !isInput) {
            e.preventDefault();
            setShowShortcuts((v) => !v);
        }
    }

    // Auto-focus search on mount
    useEffect(() => {
        searchRef.current?.focus();
    }, []);

    // Sync currentSession when Inertia reloads page props
    useEffect(() => {
        setCurrentSession(initialSession);
    }, [initialSession]);

    // F7: tick `now` every minute so the stale-session banner can appear
    // without requiring a page reload once a long-open session crosses 10h.
    // Skips ticking while the tab is hidden, matching usePolling's behavior.
    useEffect(() => {
        const interval = setInterval(() => {
            if (document.visibilityState === 'hidden') return;
            setNow(Date.now());
        }, 60_000);
        return () => clearInterval(interval);
    }, []);

    // F7: re-check dismissal (per session id) whenever the active session
    // changes — covers both a new session opening (undismissed) and the
    // current one closing out from under the page (nothing to dismiss).
    useEffect(() => {
        setStaleSessionDismissed(readStaleSessionDismissed(currentSession?.id));
    }, [currentSession?.id]);

    const sessionOpenTooLong = currentSession ? isSessionOpenTooLong(currentSession.opened_at, now) : false;

    const dismissStaleSessionBanner = () => {
        if (!currentSession) return;
        try {
            sessionStorage.setItem(`stokity_stale_session_dismissed_${currentSession.id}`, 'true');
        } catch {
            // Storage unavailable — dismissal just won't survive a remount, not worth surfacing.
        }
        setStaleSessionDismissed(true);
    };

    // --- Pending sales (cotizaciones) ---
    async function fetchRawPendingSales(): Promise<PendingSale[]> {
        const res = await fetch(route('sales.pending'), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        if (!res.ok) throw new Error('fetch_failed');
        return res.json();
    }

    async function fetchPendingSales() {
        setLoadingPending(true);
        try {
            const data = await fetchRawPendingSales();
            setPendingSales(data);
            setPendingCount(data.length);
        } catch {
            toast.error('Error al cargar cotizaciones');
        } finally {
            setLoadingPending(false);
        }
    }

    function openPendingPanel() {
        setShowPendingPanel(true);
        fetchPendingSales();
    }

    function loadPendingSale(sale: PendingSale) {
        // Convert pending sale products into cart items
        const newCart: CartItem[] = sale.products.map((p) => ({
            product: {
                id: p.product_id,
                name: p.product_name,
                code: '',
                sale_price: Number(p.price),
                tax: Number(p.tax),
                stock: Number(p.stock),
                image_url: p.image_url ?? undefined,
                control: p.control,
            } as Product,
            quantity: Number(p.quantity),
            subtotal: Number(p.subtotal),
        }));

        setCart(newCart);
        setClientId(String(sale.client_id));
        setDiscountType(sale.discount_type);
        setDiscountValue(String(sale.discount_value));
        quoteDiscounts.current.set(sale.id, savedQuoteDiscount(sale));
        setActivePendingId(sale.id);
        setNotes(sale.notes ?? '');
        setShowPendingPanel(false);
        toast.success(`Cotización #${sale.code.slice(-6)} cargada`, { id: 'pos-cart' });
        refreshCart(newCart, true);
    }

    // Auto-load pending sale when arriving from dashboard (?pending=ID).
    useEffect(() => {
        const params = new URLSearchParams(window.location.search);
        const pendingId = params.get('pending');
        if (!pendingId) return;

        (async () => {
            setLoadingPending(true);
            try {
                const data = await fetchRawPendingSales();
                setPendingSales(data);
                setPendingCount(data.length);
                const target = data.find((s) => s.id === Number(pendingId));
                // Clean URL only after resolving — preserves ?pending param for retry on network error.
                window.history.replaceState({}, '', route('pos.index'));
                if (target) {
                    loadPendingSale(target);
                } else {
                    toast.error('La cotización no fue encontrada');
                }
            } catch {
                toast.error('No se pudo cargar la cotización');
            } finally {
                setLoadingPending(false);
            }
        })();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    function cancelActivePending() {
        setActivePendingId(null);
        setNotes('');
        setCart([]);
        handleClientChange(defaultClientId, true);
        setAmountPaid(0);
        setAmountPaidDisplay('');
        setFormKey((k) => k + 1);
    }

    function deletePendingSale(id: number) {
        router.delete(route('sales.pending.destroy', id), {
            onSuccess: () => {
                setPendingSales((prev) => prev.filter((s) => s.id !== id));
                setPendingCount((c) => Math.max(0, c - 1));
                if (activePendingId === id) cancelActivePending();
            },
            onError: () => toast.error('Error al eliminar cotización'),
        });
    }

    function handleSaveQuote() {
        if (cart.length === 0) {
            toast.error('Agrega al menos un producto');
            return;
        }
        if (blockOnInvalidQuantity()) return;
        if (discountError) {
            toast.error(discountError, { id: 'pos-discount' });
            return;
        }
        dismissSaleErrors();

        const resetCart = () => {
            setCart([]);
            setNotes('');
            setAmountPaid(0);
            setAmountPaidDisplay('');
            handleClientChange(defaultClientId, true);
            setFormKey((k) => k + 1);
            setActivePendingId(null);
            setMobileTab('search');
            setTimeout(() => searchRef.current?.focus(), 0);
        };

        if (!startSubmit()) return;

        // Update existing pending sale if one is loaded
        if (activePendingId) {
            router.patch(
                route('sales.pending.update', activePendingId),
                {
                    net: net.toFixed(2),
                    total: total.toFixed(2),
                    discount_type: discountType,
                    discount_value: discountValue,
                    notes,
                    products: cart.map((i) => ({
                        id: i.product.id,
                        quantity: i.quantity,
                        price: i.product.sale_price,
                        subtotal: i.subtotal,
                    })),
                },
                {
                    onSuccess: resetCart,
                    onError: (errors) => {
                        Object.values(errors).forEach((msg, i) => toast.error(String(msg), { id: `pos-error-${i}` }));
                    },
                    onFinish: finishSubmit,
                },
            );
            return;
        }

        // Create new pending sale
        router.post(
            route('sales.store'),
            {
                source: 'pos',
                branch_id: defaultBranchId,
                client_id: clientId,
                seller_id: String(auth.user.id),
                net: net.toFixed(2),
                total: total.toFixed(2),
                amount_paid: '0',
                change_amount: '0',
                payment_method: '',
                date: new Date().toLocaleString('sv-SE', { timeZone: 'America/Bogota' }).slice(0, 16),
                status: 'pending',
                discount_type: discountType,
                discount_value: discountValue,
                notes,
                products: cart.map((i) => ({
                    id: i.product.id,
                    quantity: i.quantity,
                    price: i.product.sale_price,
                    subtotal: i.subtotal,
                })),
            },
            {
                onSuccess: () => {
                    resetCart();
                    setPendingCount((c) => c + 1);
                },
                onError: (errors) => {
                    Object.values(errors).forEach((msg, i) => toast.error(String(msg), { id: `pos-error-${i}` }));
                },
                onFinish: finishSubmit,
            },
        );
    }

    function handleCreditSubmit() {
        if (cart.length === 0) return;
        if (blockOnInvalidQuantity()) return;
        if (!clientId || clientId === defaultClientId) {
            toast.error('Selecciona un cliente para registrar un crédito');
            return;
        }
        if (blockOnMissingPrescription()) return;

        if (!startSubmit()) return;
        router.post(
            '/credits',
            {
                type: creditType,
                client_id: parseInt(clientId),
                branch_id: parseInt(defaultBranchId),
                due_date: creditDueDate || null,
                installments_count: creditType === 'installments' ? creditInstallments : null,
                initial_payment: creditInitialPayment > 0 ? creditInitialPayment : null,
                initial_payment_method: creditInitialPayment > 0 ? creditInitialMethod : null,
                notes: creditNotes || null,
                ...dispensing.payload,
                items: cart.map((i) => ({
                    product_id: i.product.id,
                    quantity: i.quantity,
                    unit_price: i.product.sale_price,
                    subtotal: i.subtotal,
                })),
            },
            {
                onSuccess: () => {
                    // The credit opens next, so this page is gone before it could write its empty cart.
                    forgetSavedCarts();
                    setShowCreditModal(false);
                    setCart([]);
                    handleClientChange(defaultClientId, true);
                    setFormKey((k) => k + 1);
                    setCreditType('layaway');
                    setCreditInitialPayment(0);
                    setCreditNotes('');
                    setCreditDueDate('');
                    setTimeout(() => searchRef.current?.focus(), 0);
                },
                onError: (errors) => {
                    Object.values(errors).forEach((e) => toast.error(String(e)));
                },
                onFinish: finishSubmit,
            },
        );
    }

    const headerActions = (
        <>
            <CashSessionWidget
                session={currentSession}
                requireCashSession={requireCashSession}
                onOpen={() => setShowOpenSessionModal(true)}
                onMovement={(type) => {
                    setMovementType(type);
                    setShowMovementModal(true);
                }}
            />
            <PrinterWidget printer={printer} />
        </>
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs} headerActions={headerActions} collapseSidebarOnTablet>
            <Head title="POS — Punto de Venta" />

            <OpenSessionDialog
                open={(!currentSession && requireCashSession) || (showOpenSessionModal && !requireCashSession)}
                blocking={!currentSession && requireCashSession}
                amount={openingAmount}
                notes={openingNotes}
                submitting={submittingSession}
                onAmountChange={setOpeningAmount}
                onNotesChange={setOpeningNotes}
                onSubmit={handleOpenSession}
                onClose={() => setShowOpenSessionModal(false)}
            />

            <VariablePriceDialog
                productName={varPriceProduct ? varPriceProduct.name : null}
                value={varPriceValue}
                onChange={setVarPriceValue}
                onCancel={() => showVarPrice(null)}
                onConfirm={() => {
                    if (!varPriceProduct) return;
                    if (varPriceValue <= 0) {
                        toast.error('Ingresa un precio válido');
                        return;
                    }
                    addToCartWithPrice(varPriceProduct, 1, varPriceValue);
                    showVarPrice(null);
                }}
            />

            <CashMovementDialog
                open={showMovementModal && !!currentSession}
                type={movementType}
                amount={movementAmount}
                concept={movementConcept}
                notes={movementNotes}
                submitting={submittingSession}
                onTypeChange={setMovementType}
                onAmountChange={setMovementAmount}
                onConceptChange={setMovementConcept}
                onNotesChange={setMovementNotes}
                onSubmit={handleAddMovement}
                onClose={() => setShowMovementModal(false)}
            />

            <div className="flex h-[calc(100dvh-64px)] flex-col">
                {/* ── F7: session open too long — non-blocking, dismissible per session ── */}
                {sessionOpenTooLong && !staleSessionDismissed && (
                    <div className="flex items-center justify-between gap-2 border-b border-amber-200 bg-amber-50 px-3 py-2 text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-300">
                        <div className="flex items-center gap-2">
                            <AlertTriangle className="h-4 w-4 shrink-0" />
                            <span className="text-xs font-medium sm:text-sm">La caja lleva más de 10 horas abierta. ¿Olvidaste cerrar el turno?</span>
                        </div>
                        <button
                            type="button"
                            onClick={dismissStaleSessionBanner}
                            className="shrink-0 rounded p-1 hover:bg-amber-100 dark:hover:bg-amber-900/40"
                            aria-label="Descartar aviso"
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    </div>
                )}

                {!currentSession && !requireCashSession && (
                    <ClosedDrawerNotice
                        className="border-b border-amber-200 dark:border-amber-800"
                        action={
                            <Can permission="cash_sessions.open">
                                <button
                                    type="button"
                                    onClick={() => setShowOpenSessionModal(true)}
                                    className="h-11 shrink-0 rounded-lg border border-amber-300 px-3 text-xs font-semibold hover:bg-amber-100 lg:h-9 dark:border-amber-700 dark:hover:bg-amber-900/40"
                                >
                                    Abrir mi caja
                                </button>
                            </Can>
                        }
                    >
                        Tu caja está cerrada: el efectivo que cobres no entrará en ningún cierre.
                    </ClosedDrawerNotice>
                )}

                {/* ── Panels (LEFT + RIGHT) — stacked on mobile, side-by-side on desktop ── */}
                <div className="flex min-h-0 flex-1 flex-col overflow-hidden md:flex-row">
                    {/* ── LEFT: Search + Results ── */}
                    <div
                        className={`min-h-0 w-full min-w-0 flex-1 flex-col border-r border-neutral-200 md:w-auto dark:border-neutral-700 ${mobileTab === 'cart' ? 'hidden md:flex' : 'flex'}`}
                    >
                        <ProductSearchPanel
                            query={query}
                            onQueryChange={setQuery}
                            searching={searching}
                            searchRef={searchRef}
                            categories={categories}
                            selectedCategory={selectedCategory}
                            selectedType={selectedType}
                            onSelectAll={() => {
                                setSelectedCategory('');
                                setSelectedType('');
                                searchRef.current?.focus();
                            }}
                            onSelectServices={() => {
                                setSelectedType('servicio');
                                setSelectedCategory('');
                                searchRef.current?.focus();
                            }}
                            onSelectCategory={(id) => {
                                setSelectedCategory(id);
                                setSelectedType('');
                                searchRef.current?.focus();
                            }}
                            results={results}
                            activeIndex={activeIndex}
                            onActiveIndexChange={setActiveIndex}
                            onAdd={addToCart}
                            onOpenDrugSheet={drugSheetOn ? (product, opener) => openDrugSheet(product, opener) : undefined}
                            scanner={
                                <ScanButton
                                    mode="continuous"
                                    beep={false}
                                    onDetect={handleCameraScan}
                                    title="Escanear productos"
                                    label="Escanear con la cámara"
                                    className="h-12 md:h-11"
                                />
                            }
                            cartIsEmpty={cart.length === 0}
                            showShortcuts={showShortcuts}
                            onShowShortcuts={setShowShortcuts}
                        />
                    </div>

                    {/* ── RIGHT: Cart + Payment ── */}
                    <div
                        className={`min-h-0 w-full flex-1 flex-col overflow-hidden md:w-[360px] md:flex-none lg:w-[420px] ${mobileTab === 'search' ? 'hidden md:flex' : 'flex'}`}
                    >
                        {/* Client, quotes and clear cart */}
                        <div className="flex items-center gap-2 border-b border-border/60 p-3">
                            <ClientPicker
                                clients={sortedClients}
                                value={clientId}
                                onChange={(id) => handleClientChange(id)}
                                disabled={!!activePendingId && !dispensing.needed}
                                inputRef={clientRef}
                            />

                            <Can permission="sales.manage_pending">
                                <button
                                    type="button"
                                    onClick={openPendingPanel}
                                    className="relative flex size-11 flex-shrink-0 items-center justify-center rounded-xl border border-amber-300 bg-amber-50 text-amber-700 transition-colors hover:bg-amber-100 lg:size-10 dark:border-amber-700 dark:bg-amber-900/20 dark:text-amber-300"
                                    title="Cotizaciones pendientes"
                                    aria-label="Cotizaciones pendientes"
                                >
                                    <ClipboardList className="size-4" aria-hidden="true" />
                                    {pendingCount > 0 && (
                                        <span className="absolute -top-1.5 -right-1.5 flex size-5 items-center justify-center rounded-full bg-amber-700 text-[10px] font-bold text-white">
                                            {pendingCount}
                                        </span>
                                    )}
                                </button>
                            </Can>

                            {cart.length > 0 && (
                                <button
                                    type="button"
                                    onClick={async () => {
                                        const accepted = await confirm({ title: '¿Vaciar el carrito?', confirmLabel: 'Vaciar' });
                                        if (accepted) {
                                            setCart([]);
                                            setNotes('');
                                            setAmountPaid(0);
                                            setAmountPaidDisplay('');
                                        }
                                    }}
                                    title="Vaciar carrito"
                                    aria-label="Vaciar carrito"
                                    className="flex size-11 flex-shrink-0 items-center justify-center rounded-xl border border-red-200 text-red-500 transition-colors hover:bg-red-50 lg:size-10 dark:border-red-900 dark:hover:bg-red-950/30"
                                >
                                    <Trash2 className="size-4" aria-hidden="true" />
                                </button>
                            )}
                        </div>

                        {activePendingId && (
                            <div className="flex items-center justify-between border-b border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-800 dark:bg-amber-900/20">
                                <span className="text-sm font-medium text-amber-800 dark:text-amber-300">Completando cotización</span>
                                <button
                                    type="button"
                                    onClick={cancelActivePending}
                                    className="flex min-h-11 items-center gap-1 px-2 text-sm text-amber-700 hover:text-red-600 md:min-h-0 dark:text-amber-300"
                                >
                                    <X className="size-3.5" aria-hidden="true" /> Cancelar
                                </button>
                            </div>
                        )}

                        {/* On mobile: cart list + bottom panel scroll together. On desktop: split layout (cart scrolls, bottom fixed when it fits; parent scrolls if bottom is too tall for the viewport). */}
                        <div className="min-h-0 flex-1 overflow-y-auto md:flex md:flex-col md:overflow-y-auto">
                            <div className="md:min-h-0 md:flex-1 md:overflow-y-auto">
                                {cart.length === 0 ? (
                                    <div className="flex min-h-[120px] flex-col items-center justify-center gap-2 py-8 text-muted-foreground md:h-full md:py-0">
                                        <ShoppingCart className="size-10 opacity-20" aria-hidden="true" />
                                        <p className="text-sm">Carrito vacío</p>
                                    </div>
                                ) : (
                                    <ul aria-label="Productos del carrito" className="divide-y divide-border/50">
                                        {cart.map((item) => (
                                            <CartLine
                                                key={item.product.id}
                                                item={item}
                                                onDecrease={() => updateQty(item.product.id, item.quantity - 1)}
                                                onIncrease={() =>
                                                    updateQty(
                                                        item.product.id,
                                                        item.product.type === 'servicio'
                                                            ? item.quantity + 1
                                                            : Math.min(item.quantity + 1, sellableStock(item.product)),
                                                    )
                                                }
                                                onTypeQuantity={(val) =>
                                                    updateQty(
                                                        item.product.id,
                                                        item.product.type === 'servicio' ? val : Math.min(val, sellableStock(item.product)),
                                                    )
                                                }
                                                onRemove={() => removeFromCart(item.product.id)}
                                                onSellBox={(units) => updateQty(item.product.id, Math.min(units, sellableStock(item.product)))}
                                                onValidityChange={(valid) => setQuantityValidity(item.product.id, valid)}
                                            />
                                        ))}
                                    </ul>
                                )}
                            </div>

                            {/* Bottom panel: discount + totals + payment + submit */}
                            <div className="border-t border-border/60 bg-muted/30 md:flex-shrink-0">
                                <ControlledDispensingFields dispensing={dispensing} identifiedClient={identifiedClient} />
                                {cart.length > 0 && !canDiscount && discountType !== 'none' && (
                                    <div className="flex items-center gap-2 border-b border-border/60 px-3 py-2.5 text-sm text-muted-foreground">
                                        <span>{wholesaleDiscountActive ? 'Descuento mayorista:' : 'Descuento de la cotización:'}</span>
                                        <span className="font-medium text-foreground tabular-nums">
                                            {discountType === 'fixed' ? formatCOP(Number(discountValue)) : percentLabel(Number(discountValue))}
                                        </span>
                                        {savings > 0 && (
                                            <span className="ml-auto font-semibold text-red-600 tabular-nums">− {formatCOP(savings)}</span>
                                        )}
                                    </div>
                                )}
                                {cart.length > 0 && canDiscount && (
                                    <div className="flex flex-wrap items-center gap-2 border-b border-border/60 px-3 py-2.5">
                                        <Label className="text-sm text-muted-foreground">Descuento:</Label>
                                        {wholesaleDiscountActive && (
                                            <span className="rounded-full bg-violet-50 px-2.5 py-1 text-[11px] font-medium text-violet-700 dark:bg-violet-950/40 dark:text-violet-300">
                                                Cliente mayorista · {wholesaleSuggestion?.value}% aplicado
                                            </span>
                                        )}
                                        <Select value={discountType} onValueChange={(v) => setDiscountType(v as typeof discountType)}>
                                            <SelectTrigger
                                                aria-label="Tipo de descuento"
                                                className="h-11 w-36 bg-background text-base lg:h-9 lg:text-xs"
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="none">Ninguno</SelectItem>
                                                <SelectItem value="percentage">% Porcentaje</SelectItem>
                                                <SelectItem value="fixed">$ Fijo</SelectItem>
                                            </SelectContent>
                                        </Select>
                                        {discountType !== 'none' &&
                                            (discountType === 'fixed' ? (
                                                <CurrencyInput
                                                    value={Number(discountValue) || 0}
                                                    onChange={(v) => setDiscountValue(v > 0 ? String(v) : '0')}
                                                    className="h-11 w-28 text-base lg:h-9 lg:text-xs"
                                                    placeholder="0"
                                                />
                                            ) : (
                                                <Input
                                                    type="number"
                                                    inputMode="decimal"
                                                    min={0}
                                                    max={discountExempt ? undefined : discountCap}
                                                    aria-label="Porcentaje de descuento"
                                                    aria-invalid={discountError !== null}
                                                    value={discountValue === '0' ? '' : discountValue}
                                                    onChange={(e) => setDiscountValue(e.target.value || '0')}
                                                    className="h-11 w-24 text-base lg:h-9 lg:text-xs"
                                                    placeholder="0"
                                                />
                                            ))}
                                        {discountType !== 'none' && !discountExempt && (
                                            <span className="text-xs text-muted-foreground">
                                                Máximo {percentLabel(discountCap)}
                                                {discountType === 'fixed' && ' de la venta'}
                                            </span>
                                        )}
                                        {savings > 0 && !discountError && (
                                            <span className="ml-auto text-sm font-semibold text-red-600 tabular-nums">− {formatCOP(savings)}</span>
                                        )}
                                    </div>
                                )}

                                {cart.length > 0 && discountError && (
                                    <p
                                        role="alert"
                                        className="border-b border-border/60 px-3 py-2 text-xs font-medium text-red-600 dark:text-red-400"
                                    >
                                        {discountError}
                                    </p>
                                )}

                                <div className="space-y-1.5 px-3 py-3 text-sm">
                                    <div className="flex justify-between text-muted-foreground">
                                        <span>Subtotal</span>
                                        <span className="tabular-nums">{formatCOP(net)}</span>
                                    </div>
                                    {tax > 0 && (
                                        <div className="flex justify-between text-muted-foreground">
                                            <span>Impuesto</span>
                                            <span className="tabular-nums">{formatCOP(tax)}</span>
                                        </div>
                                    )}
                                    <div className="flex items-baseline justify-between border-t border-border/60 pt-2">
                                        <span className="text-base font-semibold">Total</span>
                                        <span className="text-3xl font-bold tracking-tight tabular-nums">
                                            <RollingNumber value={total} format={formatCOP} />
                                        </span>
                                    </div>
                                </div>

                                {cart.length > 0 && (
                                    <div className="px-3 pb-3">
                                        <PaymentMethodSelect
                                            key={formKey}
                                            value={paymentMethod || undefined}
                                            onValueChange={choosePaymentMethod}
                                            methods={methodsFailed ? [] : activeMethods}
                                            label=""
                                            placeholder="Método de pago *"
                                            required
                                            triggerClassName="h-12 text-base lg:h-10 lg:text-sm"
                                        />
                                    </div>
                                )}

                                {cart.length > 0 && <SaleNotes key={`notes-${formKey}`} value={notes} onChange={setNotes} />}

                                {paymentMethod === 'cash' && cart.length > 0 && (
                                    <CashTender
                                        total={total}
                                        amountPaid={amountPaid}
                                        amountDisplay={amountPaidDisplay}
                                        onAmountTyped={(raw) => {
                                            const formatted = raw.replace(/[^\d]/g, '');
                                            const num = parseInt(formatted, 10) || 0;
                                            setAmountPaid(num);
                                            setAmountPaidDisplay(num > 0 ? formatNumber(num) : '');
                                        }}
                                        onExact={() => {
                                            setAmountPaid(total);
                                            setAmountPaidDisplay(formatNumber(total));
                                        }}
                                        onBill={(bill) => {
                                            setAmountPaid(bill);
                                            setAmountPaidDisplay(formatNumber(bill));
                                        }}
                                        change={change}
                                    />
                                )}

                                <div className="sticky bottom-0 z-10 border-t border-border/60 bg-background/95 px-3 py-2 backdrop-blur md:static md:border-0 md:bg-transparent md:pt-0 md:pb-2 md:backdrop-blur-none">
                                    <button
                                        type="button"
                                        onClick={handleSubmit}
                                        disabled={submitting || cart.length === 0 || discountError !== null}
                                        className="flex h-14 w-full items-center justify-center gap-2 rounded-xl bg-[var(--brand-primary)] text-lg font-bold shadow-md transition-opacity hover:opacity-90 disabled:opacity-40 md:h-12 md:text-base"
                                        style={{ color: onBrand.hex }}
                                    >
                                        {submitting ? (
                                            'Procesando...'
                                        ) : (
                                            <>
                                                Cobrar {total > 0 && formatCOP(total)}
                                                <kbd className="hidden rounded border border-current/40 bg-white/20 px-1.5 py-0.5 text-xs font-normal md:inline">
                                                    F9
                                                </kbd>
                                            </>
                                        )}
                                    </button>
                                </div>
                                <div className="flex flex-col gap-2 px-3 pb-3">
                                    <div className="flex gap-2">
                                        <button
                                            type="button"
                                            onClick={handleSaveQuote}
                                            disabled={submitting || cart.length === 0 || discountError !== null}
                                            className="flex h-11 flex-1 items-center justify-center gap-1.5 rounded-xl border border-amber-300 bg-amber-50 text-sm font-medium text-amber-800 transition-colors hover:bg-amber-100 disabled:opacity-40 lg:h-10 lg:text-xs dark:border-amber-700 dark:bg-amber-900/20 dark:text-amber-300"
                                        >
                                            <ClipboardList className="size-4 shrink-0" aria-hidden="true" />
                                            <span className="truncate">{activePendingId ? 'Actualizar cotización' : 'Guardar cotización'}</span>
                                        </button>
                                        {moduleEnabled('credits') && can('credits.create') && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    if (cart.length === 0) {
                                                        toast.error('Agrega al menos un producto');
                                                        return;
                                                    }
                                                    if (!clientId || clientId === defaultClientId) {
                                                        toast.error('Selecciona un cliente para registrar un crédito');
                                                        return;
                                                    }
                                                    if (blockOnMissingPrescription()) return;
                                                    setShowCreditModal(true);
                                                }}
                                                disabled={submitting || cart.length === 0}
                                                className="flex h-11 flex-1 items-center justify-center gap-1.5 rounded-xl border border-blue-300 bg-blue-50 text-sm font-medium text-blue-800 transition-colors hover:bg-blue-100 disabled:opacity-40 lg:h-10 lg:text-xs dark:border-blue-700 dark:bg-blue-900/20 dark:text-blue-300"
                                            >
                                                <HandCoins className="size-4 shrink-0" aria-hidden="true" />
                                                <span className="truncate">Vender a crédito</span>
                                            </button>
                                        )}
                                    </div>
                                </div>
                            </div>
                        </div>
                        {/* ── end mobile scroll wrapper ── */}
                    </div>
                </div>
                {/* ── end panels wrapper ── */}

                <MobileTabs active={mobileTab} onChange={setMobileTab} itemCount={cart.length} total={total} />
            </div>
            <PendingQuotesSheet
                open={showPendingPanel}
                loading={loadingPending}
                quotes={pendingSales}
                ownOnlyByDefault={quotesOwnOnlyByDefault}
                onClose={() => setShowPendingPanel(false)}
                onLoad={(quote) => loadPendingSale(pendingSales.find((sale) => sale.id === quote.id) ?? (quote as PendingSale))}
                onDelete={async (quote) => {
                    const accepted = await confirm({ title: '¿Eliminar esta cotización?', confirmLabel: 'Eliminar' });
                    if (accepted) deletePendingSale(quote.id);
                }}
            />
            <DrugSheetPanel
                product={drugSheetProduct}
                open={drugSheetOpen}
                onOpenChange={setDrugSheetOpen}
                onSearch={(name) => {
                    searchAfterSheet.current = true;
                    setDrugSheetOpen(false);
                    setQuery(name);
                }}
                onCloseAutoFocus={(event) => {
                    event.preventDefault();
                    const opener = sheetOpener.current;
                    const target = !searchAfterSheet.current && opener?.isConnected ? opener : searchRef.current;
                    searchAfterSheet.current = false;
                    target?.focus();
                }}
            />
            <CreditSaleDialog
                open={showCreditModal}
                onClose={() => setShowCreditModal(false)}
                type={creditType}
                onSelectType={(key) => {
                    setCreditType(key);
                    if (key === 'hold') setCreditInitialPayment(0);
                    if (key === 'installments') {
                        const d = new Date();
                        d.setMonth(d.getMonth() + creditInstallments);
                        setCreditDueDate(toDateInput(d));
                    } else if (key !== 'due_date') {
                        setCreditDueDate('');
                    }
                }}
                installments={creditInstallments}
                onInstallmentsChange={(n) => {
                    setCreditInstallments(n);
                    const d = new Date();
                    d.setMonth(d.getMonth() + n);
                    setCreditDueDate(toDateInput(d));
                }}
                dueDate={creditDueDate}
                onDueDateChange={setCreditDueDate}
                initialPayment={creditInitialPayment}
                onInitialPaymentChange={setCreditInitialPayment}
                initialMethod={creditInitialMethod}
                onInitialMethodChange={setCreditInitialMethod}
                notes={creditNotes}
                onNotesChange={setCreditNotes}
                total={total}
                submitting={submitting}
                onConfirm={handleCreditSubmit}
            />
            {dialog}
        </AppLayout>
    );
}
