<?php

namespace App\Http\Controllers;

use App\Models\BusinessSetting;
use App\Models\CashSession;
use App\Models\CreditPayment;
use App\Models\CreditSale;
use App\Models\ElectronicDocument;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SaleReturnProduct;
use App\Services\CashSessionTotals;
use App\Services\ControlledDispensingService;
use App\Services\Einvoicing\ElectronicInvoiceService;
use App\Services\Printing\PrintProfile;
use App\Services\RemoteImageFetcher;
use App\Services\SaleRefunds;
use App\Support\PaymentMethodGroup;
use App\Support\PaymentMethodName;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Mike42\Escpos\EscposImage;
use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Mike42\Escpos\Printer;

class PrintController extends Controller
{
    /** Margins and cut of the computer that asks (see PrintProfile); set at the start of every action. */
    private ?PrintProfile $profile = null;

    /**
     * Serve the QZ Tray public certificate.
     * This endpoint is public — QZ Tray needs it to verify the server signature.
     */
    public function certificate(): Response
    {
        $cert = base64_decode(config('services.qz_tray.certificate_b64', ''));

        return response($cert ?: '', 200)
            ->header('Content-Type', 'text/plain');
    }

    /**
     * Serve the QZ Tray certificate as a downloadable .pem file.
     */
    public function certificateDownload(): Response
    {
        $cert = base64_decode(config('services.qz_tray.certificate_b64', ''));

        return response($cert ?: '', 200)
            ->header('Content-Type', 'application/x-pem-file')
            ->header('Content-Disposition', 'attachment; filename="stokity-qztray.pem"');
    }

    /**
     * Sign a QZ Tray request with the server private key (SHA-512).
     * Only authenticated users can call this.
     */
    public function sign(Request $request): Response
    {
        $data = $request->query('request', '');
        $privateKey = base64_decode(config('services.qz_tray.private_key_b64', ''));

        if (! $privateKey || ! $data) {
            return response('', 400);
        }

        openssl_sign($data, $signature, $privateKey, OPENSSL_ALGO_SHA512);

        return response(base64_encode($signature))
            ->header('Content-Type', 'text/plain');
    }

    /**
     * Generate ESC/POS receipt bytes for a sale, base64-encoded.
     */
    public function receipt(Request $request, Sale $sale)
    {
        $this->profile = PrintProfile::fromRequest($request);
        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a este recibo.');

        $sale->load(['branch', 'client', 'seller', 'saleProducts.product', 'creditSale']);
        $returned = (float) SaleReturnProduct::query()
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_products.sale_return_id')
            ->where('sale_returns.sale_id', $sale->id)
            ->sum('sale_return_products.refund_amount');

        $business = BusinessSetting::getSettings();
        $config = $business->getTicketConfig();
        $paperWidth = (int) $request->query('width', $config['paper_width']);
        $charsPerLine = $paperWidth >= 80 ? 48 : 32;

        $connector = new DummyPrintConnector;
        $printer = $this->createPrinter($connector);

        try {
            $this->printReceipt($printer, $sale, $business, $charsPerLine, $config, $returned, $this->electronicDocument(fn () => $this->invoices()->billOf($sale)), $sale->creditSale?->statement(), app(ControlledDispensingService::class)->ticketLines($sale, $user));
        } finally {
            $bytes = $connector->getData();
            $printer->close();
        }

        return response()->json([
            'data' => base64_encode($bytes),
            'code' => $sale->code,
        ]);
    }

    /**
     * Generate ESC/POS price-label bytes for one or more products, base64-encoded.
     * One label per product, each ending in its own cut. F6 of PLAN.md.
     */
    public function labels(Request $request)
    {
        $this->profile = PrintProfile::fromRequest($request);
        $user = Auth::user();

        $validated = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:100'],
            'product_ids.*' => ['integer'],
        ]);

        $query = Product::whereIn('id', $validated['product_ids']);
        if ($user->isRestrictedToOwnBranch()) {
            // where('branch_id', null) becomes a `branch_id IS NULL` filter,
            // so a restricted user whose own branch_id is null (e.g. their
            // branch was deleted, which nullOnDelete()s it) fails closed —
            // sees nothing — instead of the earlier `&& $user->branch_id`
            // check silently skipping the filter and leaking every branch.
            $query->where('branch_id', $user->branch_id);
        }
        $products = $query->get();

        abort_if($products->isEmpty(), 404, 'Ninguno de los productos seleccionados está disponible para imprimir.');

        $config = BusinessSetting::getSettings()->getTicketConfig();
        $paperWidth = (int) $request->query('width', $config['paper_width']);
        $cols = $paperWidth >= 80 ? 48 : 32;

        $connector = new DummyPrintConnector;
        $printer = $this->createPrinter($connector);

        try {
            foreach ($products as $product) {
                $this->printLabel($printer, $product, $cols);
            }
        } finally {
            $bytes = $connector->getData();
            $printer->close();
        }

        return response()->json([
            'data' => base64_encode($bytes),
            // Lets the caller tell the user when fewer labels printed than
            // requested (e.g. a branch-restricted user's batch mixed in a
            // product from another branch, silently dropped above).
            'printed_count' => $products->count(),
        ]);
    }

    /**
     * Generate ESC/POS arqueo report for a cash session, base64-encoded.
     */
    public function cashSessionReport(Request $request, CashSession $session)
    {
        $this->profile = PrintProfile::fromRequest($request);
        $user = Auth::user();
        abort_unless($session->isVisibleTo($user), 403, 'No tienes acceso a este reporte de caja.');
        abort_if($session->status === 'open' && ! $user->can('cash_sessions.view_expected'), 403, 'El arqueo de una caja abierta no está disponible en cierre ciego.');

        $session->load(['branch:id,name', 'openedBy:id,name', 'closedBy:id,name', 'movements']);

        $business = BusinessSetting::getSettings();
        $config = $business->getTicketConfig();
        $cfg = array_merge(BusinessSetting::TICKET_DEFAULTS, $config);
        $paperWidth = (int) $request->query('width', $cfg['paper_width']);
        $charsPerLine = $paperWidth >= 80 ? 48 : 32;

        $sep = str_repeat('-', $charsPerLine);
        $sep2 = str_repeat('=', $charsPerLine);

        $connector = new DummyPrintConnector;
        $printer = $this->createPrinter($connector);

        try {
            $p = $printer;

            // ── Header (same style as sale receipts) ─────────────────────────
            $this->printBusinessHeader($p, $business, $charsPerLine, $cfg);

            $p->text($sep2."\n");
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->setEmphasis(true);
            $p->text("ARQUEO DE CAJA\n");
            $p->setEmphasis(false);
            $p->text($sep."\n");

            // ── Session info ─────────────────────────────────────────────────
            $p->setJustification(Printer::JUSTIFY_LEFT);

            $tz = 'America/Bogota';
            $openedAt = Carbon::parse($session->opened_at)->setTimezone($tz);
            $closedAt = $session->closed_at ? Carbon::parse($session->closed_at)->setTimezone($tz) : null;

            $p->setEmphasis(true);
            $p->text('Turno:   ');
            $p->setEmphasis(false);
            $p->text('#'.$session->id."\n");

            if ($session->branch) {
                $p->setEmphasis(true);
                $p->text('Sucursal:');
                $p->setEmphasis(false);
                $p->text(' '.$this->truncate($session->branch->name, $charsPerLine - 10)."\n");
            }
            if ($session->openedBy) {
                $p->setEmphasis(true);
                $p->text('Cajero:  ');
                $p->setEmphasis(false);
                $p->text($this->truncate($session->openedBy->name, $charsPerLine - 9)."\n");
            }

            $p->setEmphasis(true);
            $p->text('Apertura:');
            $p->setEmphasis(false);
            $p->text(' '.$openedAt->format('d/m/Y H:i')."\n");

            if ($closedAt) {
                $p->setEmphasis(true);
                $p->text('Cierre:  ');
                $p->setEmphasis(false);
                $p->text($closedAt->format('d/m/Y H:i')."\n");
            }
            if ($session->closedBy) {
                $p->setEmphasis(true);
                $p->text('Cerro:   ');
                $p->setEmphasis(false);
                $p->text($this->truncate($session->closedBy->name, $charsPerLine - 9)."\n");
            }

            $p->text($sep."\n");

            // ── Sales summary ────────────────────────────────────────────────
            $salesByMethod = Sale::where('session_id', $session->id)
                ->tap(fn ($q) => SaleRefunds::onlyCountedSales($q))
                ->whereNull('credit_sale_id')
                ->selectRaw('payment_method, SUM(total) as total, COUNT(*) as count')
                ->groupBy('payment_method')
                ->get();

            // Map payment method codes → display names from DB
            $pmNames = \App\Models\PaymentMethod::pluck('name', 'code');

            if ($salesByMethod->isNotEmpty()) {
                $p->setEmphasis(true);
                $p->text("VENTAS\n");
                $p->setEmphasis(false);
                $totalSales = 0;
                foreach ($salesByMethod as $row) {
                    $code = (string) data_get($row, 'payment_method', '');
                    $name = $pmNames->get($code, ucfirst($code)); // fallback to ucfirst if not found
                    $total = (float) data_get($row, 'total', 0);
                    $totalSales += $total;
                    $this->printTotalRow($p, $name.' ('.(int) data_get($row, 'count', 0).'):', $this->formatMoney($total), $charsPerLine);
                }
                $p->text($sep."\n");
                $p->setEmphasis(true);
                $this->printTotalRow($p, 'Total ventas:', $this->formatMoney($totalSales), $charsPerLine);
                $p->setEmphasis(false);
            }

            $netSales = app(CashSessionTotals::class)->netSales([$session])[$session->id];
            $this->printTotalRow($p, 'Ventas netas de dev.:', $this->formatMoney($netSales), $charsPerLine);

            // Cash given back has its own row in the count below; the other methods read once: collected, given back, net
            $refundsByGroup = app(SaleRefunds::class)->forSessionByGroup($session->id);
            $refundedGroups = array_filter(Arr::except($refundsByGroup, 'cash'), fn (float $refunded) => $refunded > 0);
            $netByGroup = match (true) {
                $session->status === 'open' => app(CashSessionTotals::class)->forSession($session->id),
                $session->totals_are_net => [
                    PaymentMethodGroup::CARD => (float) $session->total_sales_card,
                    PaymentMethodGroup::TRANSFER => (float) $session->total_sales_transfer,
                    PaymentMethodGroup::OTHER => (float) $session->total_sales_other,
                ],
                default => null,
            };
            if ($refundedGroups !== [] && $netByGroup !== null) {
                $p->text($sep."\n");
                $p->setEmphasis(true);
                $p->text("OTROS METODOS (NETO)\n");
                $p->setEmphasis(false);
                foreach ($refundedGroups as $group => $refunded) {
                    $label = ucfirst(PaymentMethodGroup::LABELS[$group]);
                    $this->printTotalRow($p, $label.' cobrado:', $this->formatMoney($netByGroup[$group] + $refunded), $charsPerLine);
                    $this->printTotalRow($p, '- Dev. '.PaymentMethodGroup::LABELS[$group].':', $this->formatMoney($refunded), $charsPerLine);
                    $p->setEmphasis(true);
                    $this->printTotalRow($p, '= '.$label.' neto:', $this->formatMoney($netByGroup[$group]), $charsPerLine);
                    $p->setEmphasis(false);
                }
            } else {
                foreach ($refundedGroups as $group => $refunded) {
                    $this->printTotalRow($p, '- Dev. '.PaymentMethodGroup::LABELS[$group].':', $this->formatMoney($refunded), $charsPerLine);
                }
            }

            $abonos = app(\App\Services\Credit\CreditPaymentIncome::class)->forSessionByMethod($session);
            if ($abonos->isNotEmpty()) {
                $p->text($sep."\n");
                $p->setEmphasis(true);
                $p->text("ABONOS DE CREDITO\n");
                $p->setEmphasis(false);
                foreach ($abonos as $abono) {
                    $name = $pmNames->get($abono->payment_method, ucfirst($abono->payment_method));
                    $this->printTotalRow($p, $name.' ('.$abono->count.'):', $this->formatMoney($abono->total), $charsPerLine);
                }
            }

            // ── Cash movements ───────────────────────────────────────────────
            $nonCashIds = app(\App\Services\Credit\CreditPaymentIncome::class)->nonCashMovementIds($session->id);
            $movements = $session->movements->reject(fn ($m) => in_array($m->id, $nonCashIds, true));
            if ($movements->isNotEmpty()) {
                $p->text($sep."\n");
                $p->setEmphasis(true);
                $p->text("MOVIMIENTOS\n");
                $p->setEmphasis(false);
                foreach ($movements as $m) {
                    /** @var \App\Models\CashMovement $m */
                    $label = ($m->type === 'cash_in' ? '+' : '-').' '.$this->truncate($m->concept, $charsPerLine - 12);
                    $this->printTotalRow($p, $label.':', $this->formatMoney($m->amount), $charsPerLine);
                }
            }

            // ── Cuadre (only for closed sessions) ────────────────────────────
            if ($session->status === 'closed') {
                $p->text($sep2."\n");
                $p->setEmphasis(true);
                $p->text("CUADRE DE CAJA\n");
                $p->setEmphasis(false);
                $p->text($sep."\n");
                $this->printTotalRow($p, '+ Fondo inicial:', $this->formatMoney($session->opening_amount), $charsPerLine);
                $this->printTotalRow($p, '+ Ventas efectivo:', $this->formatMoney($session->total_sales_cash), $charsPerLine);
                $this->printTotalRow($p, '+ Ingresos manuales:', $this->formatMoney($session->total_cash_in), $charsPerLine);
                $this->printTotalRow($p, '- Egresos manuales:', $this->formatMoney($session->total_cash_out), $charsPerLine);
                if ((float) $session->total_refunds_cash > 0) {
                    $this->printTotalRow($p, '- Devoluciones:', $this->formatMoney($session->total_refunds_cash), $charsPerLine);
                }
                $p->text($sep."\n");
                $p->setEmphasis(true);
                $this->printTotalRow($p, '= Esperado:', $this->formatMoney($session->expected_cash), $charsPerLine);
                $this->printTotalRow($p, '  Contado:', $this->formatMoney($session->closing_amount_declared), $charsPerLine);
                $p->setEmphasis(false);
                $p->text($sep2."\n");
                $disc = (float) $session->discrepancy;
                $discLabel = $disc > 0 ? 'SOBRANTE:' : ($disc < 0 ? 'FALTANTE:' : 'SIN DIFERENCIA:');
                $discStr = ($disc > 0 ? '+' : '').$this->formatMoney(abs($disc));
                $p->setEmphasis(true);
                $this->printTotalRow($p, $discLabel, $discStr, $charsPerLine);
                $p->setEmphasis(false);

                if (filled($session->closing_notes)) {
                    $p->text($sep."\n");
                    $p->setEmphasis(true);
                    $p->text("NOTAS DE CIERRE\n");
                    $p->setEmphasis(false);
                    $p->text(wordwrap(Str::ascii((string) $session->closing_notes), $charsPerLine, "\n", true)."\n");
                }
            }

            // ── Footer (arqueo — internal document, no customer message) ────
            $printedAt = \Carbon\Carbon::now('America/Bogota')->format('d/m/Y H:i');
            $p->text($sep."\n");
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->text("Documento de uso interno\n");
            $p->text('Impreso: '.$printedAt."\n");
            $this->feedPastDeadZone($p);
            $this->cutPaper($p);
        } finally {
            $bytes = $connector->getData();
            $printer->close();
        }

        return response()->json(['data' => base64_encode($bytes)]);
    }

    /**
     * Generate ESC/POS return receipt bytes for a sale return, base64-encoded.
     */
    public function returnReceipt(Request $request, SaleReturn $saleReturn)
    {
        $this->profile = PrintProfile::fromRequest($request);
        $saleReturn->load(['sale.branch', 'sale.client', 'sale.seller', 'sale.saleProducts', 'products']);

        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $saleReturn->sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a este recibo de devolución.');

        $business = BusinessSetting::getSettings();
        $config = $business->getTicketConfig();
        $cfg = array_merge(BusinessSetting::TICKET_DEFAULTS, $config);
        $paperWidth = (int) $request->query('width', $cfg['paper_width']);
        $charsPerLine = $paperWidth >= 80 ? 48 : 32;

        $sep = str_repeat('-', $charsPerLine);
        $sep2 = str_repeat('=', $charsPerLine);

        $connector = new DummyPrintConnector;
        $printer = $this->createPrinter($connector);

        try {
            $p = $printer;
            $sale = $saleReturn->sale;

            // ── Header (same style as sale receipts) ─────────────────────────
            $this->printBusinessHeader($p, $business, $charsPerLine, $cfg);

            $p->text($sep2."\n");
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->setEmphasis(true);
            $p->text("RECIBO DE DEVOLUCIÓN\n");
            $p->setEmphasis(false);
            $p->text($sep."\n");

            // ── Return info ──────────────────────────────────────────────────
            $p->setJustification(Printer::JUSTIFY_LEFT);
            $p->setEmphasis(true);
            $p->text('Devol.:  ');
            $p->setEmphasis(false);
            $p->text(($saleReturn->id)."\n");

            $p->setEmphasis(true);
            $p->text('Venta:   ');
            $p->setEmphasis(false);
            $p->text($sale->code."\n");

            $p->setEmphasis(true);
            $p->text('Fecha:   ');
            $p->setEmphasis(false);
            $p->text($saleReturn->created_at->setTimezone('America/Bogota')->format('d/m/Y H:i')."\n");

            $buyer = $this->invoices()->buyer($this->electronicDocument(fn () => $this->invoices()->billOf($sale)));
            if ($buyer !== null || $sale->client) {
                $p->setEmphasis(true);
                $p->text('Cliente: ');
                $p->setEmphasis(false);
                $p->text($this->truncate($buyer['name'] ?? $sale->client->name, $charsPerLine - 9)."\n");
            }
            if ($cfg['return_show_seller'] && $sale->seller) {
                $p->setEmphasis(true);
                $p->text('Vendedor:');
                $p->setEmphasis(false);
                $p->text(' '.$this->truncate($sale->seller->name, $charsPerLine - 10)."\n");
            }
            if ($cfg['return_show_branch'] && $sale->branch) {
                $p->setEmphasis(true);
                $p->text('Sucursal:');
                $p->setEmphasis(false);
                $p->text(' '.$this->truncate($sale->branch->name, $charsPerLine - 10)."\n");
            }
            if (($cfg['return_show_reason'] ?? true) && $saleReturn->reason) {
                $p->setEmphasis(true);
                $p->text('Motivo:  ');
                $p->setEmphasis(false);
                $p->text($this->truncate($saleReturn->reason, $charsPerLine - 9)."\n");
            }

            $p->text($sep."\n");

            // ── Products ─────────────────────────────────────────────────────
            // What the customer got back, as stored with the return (taxes and the sale discount included).
            // Old returns without it fall back to the price of the sale plus the product's tax.
            $refunded = 0;
            foreach ($saleReturn->products as $product) {
                $qty = (int) $product->pivot->quantity;
                $saleLine = $sale->saleProducts->firstWhere('product_id', $product->id);
                $lineTotal = $product->pivot->refund_amount !== null
                    ? (float) $product->pivot->refund_amount
                    : (float) ($saleLine->price ?? 0) * $qty * (1 + ($product->tax ?? 0) / 100);
                $refunded += $lineTotal;

                $this->printItemLine($p, $product->name, $qty, $qty > 0 ? $lineTotal / $qty : 0, $lineTotal, $charsPerLine);
            }

            $p->text($sep."\n");
            $p->text($this->truncate('Valores con impuestos y descuento.', $charsPerLine)."\n");
            $p->text($sep2."\n");
            $p->setEmphasis(true);
            $p->setTextSize(1, 2);
            $this->printTotalRow($p, 'DEVUELTO:', $this->formatMoney($refunded), $charsPerLine);
            $p->setTextSize(1, 1);
            $p->setEmphasis(false);
            $p->text($sep2."\n");

            // ── Electronic credit note (optional "einvoicing" module) ─────────
            $note = $this->electronicDocument(fn () => ElectronicDocument::query()->where('sale_return_id', $saleReturn->id)->where('kind', ElectronicDocument::KIND_CREDIT_NOTE)->latest('id')->first());
            if ($note !== null) {
                $this->printElectronicDocument($p, $charsPerLine, 'NOTA CRÉDITO ELECTRÓNICA', 'CUDE', $note, $business);
                $p->text($sep2."\n");
            }

            // ── Code graphic (QR or barcode) ──────────────────────────────────
            $returnCodeGraphic = $cfg['return_code_graphic'] ?? 'none';
            if ($returnCodeGraphic !== 'none') {
                $p->text(str_repeat('-', $charsPerLine)."\n");
                $this->printCodeGraphic($p, (string) $saleReturn->id, $returnCodeGraphic);
            }

            // ── Footer (return-specific lines) ────────────────────────────────
            $cfg['footer_line1'] = $cfg['return_footer_line1'] ?? 'Devolución procesada.';
            $cfg['footer_line2'] = $cfg['return_footer_line2'] ?? 'Gracias por su preferencia.';
            $this->printFooter($p, $charsPerLine, $cfg, $business->social_media ?? '');
        } finally {
            $bytes = $connector->getData();
            $printer->close();
        }

        return response()->json([
            'data' => base64_encode($bytes),
            'id' => $saleReturn->id,
        ]);
    }

    /**
     * Generate a test ESC/POS page (simple connectivity check).
     */
    public function test(Request $request)
    {
        $this->profile = PrintProfile::fromRequest($request);
        $business = BusinessSetting::getSettings();
        $config = $business->getTicketConfig();
        $cfg = array_merge(BusinessSetting::TICKET_DEFAULTS, $config);
        $paperWidth = (int) $request->query('width', $cfg['paper_width']);
        $charsPerLine = $paperWidth >= 80 ? 48 : 32;

        // A calibration page says which variant of margins and cut it was printed with.
        $variant = $request->query('variant');
        $variant = is_string($variant) && in_array($variant, ['A', 'B', 'C', 'D', 'E', 'F', 'G'], true) ? $variant : null;

        $sep = str_repeat('-', $charsPerLine);
        $sep2 = str_repeat('=', $charsPerLine);

        $connector = new DummyPrintConnector;
        $printer = $this->createPrinter($connector);

        try {
            $p = $printer;

            $p->setLineSpacing();  // ESC 2: reset to default
            $p->setEmphasis(false);
            $p->setTextSize(1, 1);
            $p->setJustification(Printer::JUSTIFY_CENTER);

            $this->feedUnits($p, $this->profile()->topUnits);

            if ($request->boolean('ruler')) {
                $this->printWidthRuler($p);
            } else {
                $p->setTextSize(2, 2);
                $p->text("Stokity POS\n");
                $p->setTextSize(1, 1);
                $p->text($variant !== null ? "Prueba de corte: variante {$variant}\n" : "Prueba de impresora\n");
                $p->text($sep2."\n");
                $p->setJustification(Printer::JUSTIFY_LEFT);
                $p->text("Ancho: {$paperWidth} mm   Cols: {$charsPerLine}\n");
                $p->text('Fecha: '.now()->setTimezone('America/Bogota')->format('d/m/Y H:i')."\n");
                $p->text($sep."\n");
                $p->setJustification(Printer::JUSTIFY_CENTER);
                $p->setEmphasis(true);
                $p->text("Si ves este recibo,\n");
                $p->text("la impresora funciona!\n");
                $p->setEmphasis(false);
                $p->text($sep2."\n");
            }
            $this->feedPastDeadZone($p);
            $this->cutPaper($p);
        } finally {
            $bytes = $connector->getData();
            $printer->close();
        }

        return response()->json(['data' => base64_encode($bytes)]);
    }

    /**
     * A ruler of 48 characters, whatever width the computer says it has. A printer of 80 mm holds it in one
     * line; one of 58 mm (32 characters) breaks it in two, which is how a person tells the paper width without
     * knowing the model of the printer.
     */
    private function printWidthRuler(Printer $p): void
    {
        $line = str_repeat('=', 48);
        $numbers = str_repeat('1234567890', 4).'12345678';

        $p->setEmphasis(true);
        $p->text("REGLA DE ANCHO\n");
        $p->setEmphasis(false);
        $p->setJustification(Printer::JUSTIFY_LEFT);
        $p->text($line."\n");
        $p->text($numbers."\n");
        $p->text($line."\n");
        $p->text("Mira si la linea de numeros salio completa en una sola linea.\n");
    }

    /**
     * Generate ESC/POS with sample data to preview the ticket template.
     *
     * When called via POST (from the settings page "Imprimir prueba" button),
     * the request body may contain the full unsaved config from the form.
     * Those values override the DB config so the user can preview changes
     * before saving. When called via GET (legacy / test), only ?width= is used.
     */
    public function testTemplate(Request $request)
    {
        $this->profile = PrintProfile::fromRequest($request);
        $business = BusinessSetting::getSettings();
        $dbConfig = $business->getTicketConfig();

        // Merge form config (POST body) over DB config — allows preview of
        // unsaved changes. Only recognised keys are merged; unknown keys ignored.
        $formConfig = [];
        if ($request->isMethod('POST')) {
            $allowed = array_merge(array_keys(BusinessSetting::TICKET_DEFAULTS), ['template_type']);
            $bodyValues = $request->only($allowed);
            // Remove nulls (keys the form did not send) so DB values fill the gaps.
            // Keep false booleans — they are intentional "hide" settings.
            $formConfig = array_filter($bodyValues, fn ($v) => $v !== null);
            if (isset($formConfig['paper_width'])) {
                $formConfig['paper_width'] = (int) $formConfig['paper_width'];
            }
        }

        $templateType = $formConfig['template_type'] ?? 'sale';
        unset($formConfig['template_type']);

        $config = array_merge($dbConfig, $formConfig);
        $paperWidth = (int) ($config['paper_width'] ?? $dbConfig['paper_width']);
        $charsPerLine = $paperWidth >= 80 ? 48 : 32;

        $connector = new DummyPrintConnector;
        $printer = $this->createPrinter($connector);

        try {
            if ($templateType === 'return') {
                $this->printReturnTemplate($printer, $business, $charsPerLine, $config);
            } else {
                $this->printSaleTemplate($printer, $business, $charsPerLine, $config);
            }
        } finally {
            $bytes = $connector->getData();
            $printer->close();
        }

        return response()->json(['data' => base64_encode($bytes)]);
    }

    /**
     * Generate a sample sale receipt for template preview.
     */
    private function printSaleTemplate(Printer $p, BusinessSetting $biz, int $cols, array $config): void
    {
        $sale = new \stdClass;
        $sale->code = '20260303154938742';
        $sale->created_at = now()->setTimezone('America/Bogota');
        $sale->net = 24500;
        $sale->tax = 1500;
        $sale->discount_type = 'percentage';
        $sale->discount_value = 10;
        $sale->discount_amount = 2600;
        $sale->total = 23400;
        $sale->payment_method = 'cash';
        $sale->amount_paid = 25000;
        $sale->change_amount = 1600;
        $sale->notes = null;

        $sale->client = (object) ['name' => 'Consumidor Final'];
        $sale->seller = (object) ['name' => 'Administrador User'];
        $sale->branch = (object) ['name' => 'Sucursal Principal'];

        $sale->saleProducts = collect([
            (object) ['quantity' => 2, 'price' => 7500, 'list_price' => null, 'subtotal' => 15000,
                'product' => (object) ['name' => 'Chocolate Bon Bon']],
            (object) ['quantity' => 1, 'price' => 5000, 'list_price' => 6250, 'subtotal' => 5000,
                'product' => (object) ['name' => 'Gaseosa 2L']],
            (object) ['quantity' => 3, 'price' => 1500, 'list_price' => null, 'subtotal' => 4500,
                'product' => (object) ['name' => 'Chicle Trident Pack']],
        ]);

        $this->printReceipt($p, $sale, $biz, $cols, $config);
    }

    /**
     * Generate a sample return receipt for template preview.
     */
    private function printReturnTemplate(Printer $p, BusinessSetting $biz, int $cols, array $config): void
    {
        $cfg = array_merge(BusinessSetting::TICKET_DEFAULTS, $config);

        $sep = str_repeat('-', $cols);
        $sep2 = str_repeat('=', $cols);

        // ── Header ──────────────────────────────────────────────────────────
        $this->printBusinessHeader($p, $biz, $cols, $cfg);

        $p->text($sep2."\n");
        $p->setJustification(Printer::JUSTIFY_CENTER);
        $p->setEmphasis(true);
        $p->text("RECIBO DE DEVOLUCIÓN\n");
        $p->setEmphasis(false);
        $p->text($sep."\n");

        // ── Return info ──────────────────────────────────────────────────────
        $p->setJustification(Printer::JUSTIFY_LEFT);
        $p->setEmphasis(true);
        $p->text('Devol.:  ');
        $p->setEmphasis(false);
        $p->text("42\n");

        $p->setEmphasis(true);
        $p->text('Venta:   ');
        $p->setEmphasis(false);
        $p->text("20260303154938742\n");

        $p->setEmphasis(true);
        $p->text('Fecha:   ');
        $p->setEmphasis(false);
        $p->text(now()->setTimezone('America/Bogota')->format('d/m/Y H:i')."\n");

        $p->setEmphasis(true);
        $p->text('Cliente: ');
        $p->setEmphasis(false);
        $p->text("Consumidor Final\n");

        if ($cfg['return_show_seller']) {
            $p->setEmphasis(true);
            $p->text('Vendedor:');
            $p->setEmphasis(false);
            $p->text(" Administrador User\n");
        }
        if ($cfg['return_show_branch']) {
            $p->setEmphasis(true);
            $p->text('Sucursal:');
            $p->setEmphasis(false);
            $p->text(" Sucursal Principal\n");
        }
        if ($cfg['return_show_reason'] ?? true) {
            $p->setEmphasis(true);
            $p->text('Motivo:  ');
            $p->setEmphasis(false);
            $p->text("Producto en mal estado\n");
        }

        $p->text($sep."\n");

        // ── Products ─────────────────────────────────────────────────────────
        $this->printItemLine($p, 'Chocolate Bon Bon', 1, 7500, 7500, $cols);

        $p->text($sep."\n");

        // ── Totals ───────────────────────────────────────────────────────────
        $this->printTotalRow($p, 'Subtotal:', $this->formatMoney(7500), $cols);
        $p->text($sep2."\n");
        $p->setEmphasis(true);
        $p->setTextSize(1, 2);
        $this->printTotalRow($p, 'TOTAL:', $this->formatMoney(7500), $cols);
        $p->setTextSize(1, 1);
        $p->setEmphasis(false);
        $p->text($sep2."\n");

        // ── Code graphic ──────────────────────────────────────────────────────
        $returnCodeGraphic = $cfg['return_code_graphic'] ?? 'none';
        if ($returnCodeGraphic !== 'none') {
            $p->text($sep."\n");
            $this->printCodeGraphic($p, '42', $returnCodeGraphic);
        }

        // ── Footer ───────────────────────────────────────────────────────────
        $cfg['footer_line1'] = $cfg['return_footer_line1'] ?? 'Devolución procesada.';
        $cfg['footer_line2'] = $cfg['return_footer_line2'] ?? 'Gracias por su preferencia.';
        $this->printFooter($p, $cols, $cfg, $biz->social_media ?? '');
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Create a Printer instance with a clean byte buffer.
     *
     * The Printer constructor always calls initialize() which sends ESC @
     * (0x1B 0x40). On many thermal printers this command retracts the paper,
     * pulling the top of the receipt into the dead zone between the print head
     * and the cutter blade — causing the header to be cut off on subsequent
     * prints. We clear the DummyPrintConnector buffer immediately after
     * construction to strip those bytes from the output.
     */
    private function createPrinter(DummyPrintConnector $connector): Printer
    {
        $printer = new Printer($connector);
        $connector->clear();

        if ($this->profile()->padBytes > 0) {
            $connector->write(str_repeat("\x00", $this->profile()->padBytes));
        }

        return $printer;
    }

    /**
     * Print the standardized business header: logo, name, NIT, address, phone.
     * Used by all receipt types to ensure a consistent look.
     */
    private function printBusinessHeader(Printer $p, BusinessSetting $biz, int $cols, array $cfg): void
    {
        // Full manual reset — since we removed ESC @ (which retracts paper),
        // we must explicitly reset ALL relevant settings. The previous print
        // job may have left line spacing at a tiny value (e.g. 16 dots from
        // logo column-format printing), making LF feeds nearly useless.
        $p->setLineSpacing();  // ESC 2: reset to default (~30 dots per line)
        $p->setEmphasis(false);
        $p->setTextSize(1, 1);
        $p->setJustification(Printer::JUSTIFY_CENTER);

        // Top margin of the profile (12 mm by default). It bridges the gap between the previous
        // ticket's bottom feed and the dead zone between the print head and the cutter blade.
        $this->feedUnits($p, $this->profile()->topUnits);

        // Logo (optional)
        if (! empty($cfg['show_logo']) && $biz->logo) {
            $this->printLogo($p, $biz->logo);
        }

        // Business name
        // At double size a 58 mm line holds only 16 letters: a longer name keeps the height but not
        // the width, so it is neither split in two nor cut in the middle of a word.
        if ($cfg['header_size'] === 'large') {
            $name = $this->stripControlBytes($biz->name);
            $p->setTextSize(mb_strlen(trim($name)) <= intdiv($cols, 2) ? 2 : 1, 2);
            foreach ($this->wrapLines($name, $cols, 2) as $line) {
                $p->text($line."\n");
            }
            $p->setTextSize(1, 1);
        } else {
            $p->setEmphasis(true);
            foreach ($this->wrapLines($this->stripControlBytes($biz->name), $cols, 2) as $line) {
                $p->text($line."\n");
            }
            $p->setEmphasis(false);
        }

        if ($cfg['show_nit'] && $biz->nit) {
            $p->text('NIT: '.$biz->nit."\n");
        }
        if ($cfg['show_address'] && $biz->address) {
            $p->text($this->wrapCenter($biz->address, $cols)."\n");
        }
        if ($cfg['show_phone'] && $biz->phone) {
            $p->text('Tel: '.$biz->phone."\n");
        }
    }

    /**
     * Print a logo image using ESC * column format with correct 24-dot spacing.
     */
    private function printLogo(Printer $p, string $logo): void
    {
        $tmpFile = null;
        try {
            if (! str_starts_with($logo, 'http')) {
                return;
            }

            $logoPath = $this->downloadToTempFile($logo);
            $tmpFile = $logoPath;

            if (empty($logoPath) || ! file_exists($logoPath)) {
                return;
            }

            // Only print if we can produce a clean B&W resized PNG.
            // Never fall back to the original — it may be huge and cause
            // many blank ESC* passes, wasting paper.
            $resized = $this->resizeLogoForPrint($logoPath);
            if ($resized === null) {
                return;
            }

            $image = EscposImage::load($resized, false);

            // Print logo using ESC * (column format) with correct 24-dot line spacing.
            //
            // Why NOT bitImage() (GS v 0 raster): many 58mm printers don't support
            // this command and print the raw bytes as garbled text characters instead.
            //
            // Why NOT the library's bitImageColumnFormat(): it hardcodes
            //   setLineSpacing(16) inside, but each band is 24 dots tall,
            //   leaving 8-dot white gaps (horizontal lines) between bands.
            //
            // Fix: write ESC * bytes manually with ESC J 24 (immediate paper feed)
            // so each band advances exactly 24 dots — no gaps.
            try {
                $colData = $image->toColumnFormat(true); // high-density 24-dot bands
                $imgWidth = $image->getWidth();
                $nL = $imgWidth & 0xFF;
                $nH = ($imgWidth >> 8) & 0xFF;
                $escHeader = "\x1b\x2a\x21".chr($nL).chr($nH); // ESC * 33 nL nH
                $conn = $p->getPrintConnector();

                foreach ($colData as $rowData) {
                    $conn->write($escHeader.$rowData."\x1b\x4a\x18");
                    // ESC J 24 = feed exactly 24 dots (matches 24-dot band height)
                }
            } catch (\Throwable) {
                // Last resort fallback — image may have horizontal lines
                $p->bitImageColumnFormat($image, Printer::IMG_DEFAULT);
            }

            $p->text("\n");
            @unlink($resized);
        } catch (\Throwable $e) {
            \Log::warning('printLogo failed: '.$e->getMessage(), ['logo' => $logo]);
        } finally {
            if ($tmpFile && file_exists($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * Print the standardized footer: separator, footer lines, feed and cut.
     * Used by all receipt types to ensure a consistent ending.
     */
    private function printFooter(Printer $p, int $cols, array $cfg, string $socialMedia = ''): void
    {
        $sep = str_repeat('-', $cols);

        $p->text($sep."\n");
        $p->setJustification(Printer::JUSTIFY_CENTER);

        $footer1 = $cfg['footer_line1'] ?? '¡Gracias por su compra!';
        $footer2 = $cfg['footer_line2'] ?? 'Vuelva pronto';

        if ($footer1) {
            $p->text($footer1."\n");
        }
        if ($socialMedia && $cfg['show_social_media']) {
            $p->text("Síguenos en:\n");
            $p->text($socialMedia."\n");
        }
        if ($footer2) {
            $p->text("\n".$footer2."\n");
        }

        $this->feedPastDeadZone($p);
        $this->cutPaper($p);
    }

    /**
     * Feed enough paper so all printed content clears the dead zone between
     * the print head and the cutter blade before cutting.
     *
     * On thermal printers, after a cut the paper edge sits at the cutter blade
     * while the print head is ~20-25mm above it (closer to the roll). If the
     * next receipt starts printing immediately, its first ~25mm would be hidden
     * inside the printer body. By feeding generously at the END of each receipt
     * (before the cut), we push all content past the cutter so it's visible,
     * and the blank paper that remains inside the printer becomes the (invisible)
     * top of the next receipt — which starts printing with no wasted space.
     *
     * ESC J n feeds n dots immediately (max 255 per command, ~32mm at 203 DPI).
     * We use 8 × ESC J 24 = 192 dots ≈ 24mm — enough for typical 58mm printers
     * (~20-25mm dead zone) without excessive paper waste.
     */
    private function feedPastDeadZone(Printer $p): void
    {
        $this->feedUnits($p, $this->profile()->feedUnits);
    }

    /** Feeds the paper $units × ESC J 24 (24 dots each, about 3 mm), which is also what keeps the logo bands gap-free. */
    private function feedUnits(Printer $p, int $units): void
    {
        $connector = $p->getPrintConnector();
        for ($i = 0; $i < $units; $i++) {
            $connector->write("\x1b\x4a\x18");
        }
    }

    /** Ends the ticket the way the printer's profile says: feed to the blade and cut, cut in place, or leave it to tear. */
    private function cutPaper(Printer $p): void
    {
        match ($this->profile()->cut) {
            PrintProfile::CUT_NONE => null,
            PrintProfile::CUT_IN_PLACE => $p->getPrintConnector()->write("\x1d\x56\x01"),
            default => $p->cut(),
        };
    }

    private function profile(): PrintProfile
    {
        return $this->profile ??= new PrintProfile;
    }

    /**
     * Print one price label: name, price, code, and a scannable QR of the
     * code (same value the POS's own QR/manual-entry search matches on —
     * see resources/js/pages/products/show.tsx). Ends with its own feed +
     * cut so labels can be printed back-to-back for a multi-product batch.
     */
    private function printLabel(Printer $p, Product $product, int $cols = 32): void
    {
        // Defensive reset — same reasoning as printBusinessHeader(): ESC @
        // is never sent (it retracts paper), so a previous job's line
        // spacing/size/emphasis can still be in effect on the physical
        // printer when this one starts.
        $p->setLineSpacing();
        $p->setEmphasis(false);
        $p->setTextSize(1, 1);
        $p->setJustification(Printer::JUSTIFY_CENTER);

        $p->setEmphasis(true);
        $p->text($this->truncate($this->stripControlBytes($product->name), $cols)."\n");
        $p->setEmphasis(false);

        $p->setTextSize(2, 2);
        $p->text($this->formatMoney($product->sale_price)."\n");
        $p->setTextSize(1, 1);

        $code = $this->stripControlBytes($product->code);
        $p->text($code."\n");
        $this->printQrBitmap($p, $code);
        $p->text("\n");

        $p->setJustification(Printer::JUSTIFY_LEFT);
        $this->feedPastDeadZone($p);
        $this->cutPaper($p);
    }

    /**
     * Strip ASCII control bytes (0x00-0x1F, 0x7F) from user-entered text
     * before it reaches the raw ESC/POS byte stream. Without this, a
     * product name/code containing a raw ESC (0x1B) or GS (0x1D) byte
     * could inject printer commands (unexpected cuts, cash-drawer kick,
     * corrupted state) — labels are the most direct path from an editable
     * text field to raw printer bytes in this controller.
     */
    private function stripControlBytes(string $text): string
    {
        return preg_replace('/[\x00-\x1F\x7F]/', '', $text) ?? '';
    }

    /**
     * Generate a complete sale receipt on the given Printer.
     *
     * @param  float  $returned  money given back on the sale's returns, printed on a reprint
     * @param  array<string, mixed>|null  $credit  the statement of the credit the sale belongs to (CreditSale::statement())
     * @param  array<int, list<string>>  $controlled  what each controlled line says (ControlledDispensingService::ticketLines), by sale line id
     */
    private function printReceipt(Printer $p, object $sale, BusinessSetting $biz, int $cols, array $config = [], float $returned = 0.0, ?ElectronicDocument $electronic = null, ?array $credit = null, array $controlled = []): void
    {
        $cfg = array_merge(BusinessSetting::TICKET_DEFAULTS, $config);

        $sep = str_repeat('-', $cols);
        $sep2 = str_repeat('=', $cols);

        // ── Header ──────────────────────────────────────────────────────────
        $this->printBusinessHeader($p, $biz, $cols, $cfg);

        $p->text($sep2."\n");

        // ── Sale info ────────────────────────────────────────────────────────
        $p->setJustification(Printer::JUSTIFY_LEFT);
        $p->setEmphasis(true);
        $p->text('Recibo:  ');
        $p->setEmphasis(false);
        $p->text($sale->code."\n");

        $p->setEmphasis(true);
        $p->text('Fecha:   ');
        $p->setEmphasis(false);
        $date = ($sale->created_at instanceof \Carbon\Carbon)
            ? $sale->created_at->setTimezone('America/Bogota')->format('d/m/Y H:i')
            : now()->format('d/m/Y H:i');
        $p->text($date."\n");

        // An invoiced sale names who the invoice was made out to, as the DIAN has it.
        $buyer = $this->invoices()->buyer($electronic);
        if ($buyer !== null || $sale->client) {
            $p->setEmphasis(true);
            $p->text('Cliente: ');
            $p->setEmphasis(false);
            $p->text($this->truncate($buyer['name'] ?? $sale->client->name, $cols - 9)."\n");
        }
        if (filled($buyer['identification'] ?? null)) {
            $p->setEmphasis(true);
            $p->text('Documento:');
            $p->setEmphasis(false);
            $p->text(' '.$buyer['identification']."\n");
        }

        if ($cfg['show_seller'] && $sale->seller) {
            $p->setEmphasis(true);
            $p->text('Vendedor:');
            $p->setEmphasis(false);
            $p->text(' '.$this->truncate($sale->seller->name, $cols - 10)."\n");
        }

        if ($cfg['show_branch'] && $sale->branch) {
            $p->setEmphasis(true);
            $p->text('Sucursal:');
            $p->setEmphasis(false);
            $p->text(' '.$this->truncate($sale->branch->name, $cols - 10)."\n");
        }

        $p->text($sep."\n");

        // ── Products ─────────────────────────────────────────────────────────
        foreach ($sale->saleProducts as $item) {
            $this->printItemLine(
                $p,
                $item->product?->name ?? 'Producto', // @phpstan-ignore nullsafe.neverNull
                (int) $item->quantity,
                (float) $item->price,
                (float) ($item->subtotal ?? ($item->price * $item->quantity)),
                $cols,
                $item->list_price !== null ? (float) $item->list_price : null,
            );
            if (isset($item->id, $controlled[$item->id])) {
                $this->printControlledLine($p, $controlled[$item->id], $cols);
            }
        }

        $p->text($sep."\n");

        // ── Totals ───────────────────────────────────────────────────────────
        $this->printTotalRow($p, 'Subtotal:', $this->formatMoney($sale->net), $cols);

        if ($cfg['show_tax'] && (float) $sale->tax > 0) {
            $this->printTotalRow($p, 'Impuesto:', $this->formatMoney($sale->tax), $cols);
        }

        if ($sale->discount_type !== 'none' && (float) $sale->discount_amount > 0) {
            $label = 'Descuento:';
            if ($sale->discount_type === 'percentage') {
                $pct = number_format($sale->discount_value, 0);
                $label = $cols < 40 ? "Descto ({$pct}%):" : "Descuento ({$pct}%):";
            }
            $this->printTotalRow($p, $label, '- '.$this->formatMoney($sale->discount_amount), $cols);
        }

        $p->text($sep2."\n");
        $p->setEmphasis(true);
        $p->setTextSize(1, 2);
        $this->printTotalRow($p, 'TOTAL:', $this->formatMoney($sale->total), $cols);
        $p->setTextSize(1, 1);
        $p->setEmphasis(false);

        // A reprint after a return says what was given back and what the sale is worth now.
        if ($returned > 0) {
            $this->printTotalRow($p, 'Devuelto:', '- '.$this->formatMoney($returned), $cols);
            $this->printTotalRow($p, 'Neto:', $this->formatMoney((float) $sale->total - $returned), $cols);
        }
        $p->text($sep."\n");

        // ── Payment info ─────────────────────────────────────────────────────
        $this->printTotalRow($p, 'Método pago:', PaymentMethodName::of($sale->payment_method ?? ''), $cols);

        if (strtolower($sale->payment_method ?? '') === 'cash' && (float) $sale->amount_paid > 0) {
            $recLabel = $cols < 40 ? 'Efectivo:' : 'Efectivo recibido:';
            $this->printTotalRow($p, $recLabel, $this->formatMoney($sale->amount_paid), $cols);

            $change = (float) $sale->change_amount;
            if ($change > 0) {
                $this->printTotalRow($p, 'Cambio:', $this->formatMoney($change), $cols);
            }
        }

        if ($credit !== null) {
            $this->printCreditStatement($p, $credit, (float) $sale->total, $cols);
        }

        if ($sale->notes) {
            $p->text($sep."\n");
            foreach ($this->wrapLines('Nota: '.$this->stripControlBytes($sale->notes), $cols, 6) as $line) {
                $p->text($line."\n");
            }
        }

        // ── Electronic invoice (optional "einvoicing" module) ─────────────────
        if ($electronic !== null) {
            $p->text($sep."\n");
            $this->printElectronicDocument($p, $cols, 'FACTURA ELECTRÓNICA DE VENTA', 'CUFE', $electronic, $biz);
        }

        // ── Code graphic (QR or barcode) ──────────────────────────────────────
        $saleCodeGraphic = $cfg['sale_code_graphic'] ?? 'none';
        if ($saleCodeGraphic !== 'none') {
            $p->text($sep."\n");
            $this->printCodeGraphic($p, (string) $sale->code, $saleCodeGraphic);
        }

        // ── Footer ───────────────────────────────────────────────────────────
        $p->text($sep2."\n");
        $this->printFooter($p, $cols, $cfg, $biz->social_media ?? '');
    }

    private function invoices(): ElectronicInvoiceService
    {
        return app(ElectronicInvoiceService::class);
    }

    /**
     * The validated electronic document to print on a ticket: null for a business without the module, and for a
     * document the DIAN has not validated (a ticket never claims an invoice that does not exist).
     *
     * @param  \Closure(): ?ElectronicDocument  $find
     */
    private function electronicDocument(\Closure $find): ?ElectronicDocument
    {
        if (! $this->invoices()->enabled()) {
            return null;
        }

        $document = $find();

        return $document?->isValidated() ? $document : null;
    }

    /**
     * The block a validated electronic invoice or credit note adds to the ticket: what it is, its number, the NIT of
     * the issuer, the key (CUFE or CUDE) in lines that fit the paper, and the DIAN QR to check it.
     */
    private function printElectronicDocument(Printer $p, int $cols, string $title, string $keyLabel, ElectronicDocument $document, BusinessSetting $biz): void
    {
        $p->setJustification(Printer::JUSTIFY_CENTER);
        $p->setEmphasis(true);
        $p->text($title."\n");
        $p->setEmphasis(false);
        $p->text('No. '.$document->number."\n");
        $nit = $document->issuer_nit ?: $biz->nit;
        if (filled($nit)) {
            $p->text('NIT '.$nit."\n");
        }
        $p->text("Validada por la DIAN\n");

        $p->setJustification(Printer::JUSTIFY_LEFT);
        $p->setEmphasis(true);
        $p->text($keyLabel.":\n");
        $p->setEmphasis(false);
        foreach (str_split((string) $document->document_key, $cols) as $line) {
            $p->text($line."\n");
        }

        if (filled($document->qr_url)) {
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $this->printQrBitmap($p, (string) $document->qr_url, 5);
            $p->text("\n");
            $p->setJustification(Printer::JUSTIFY_LEFT);
        }
    }

    /**
     * Print a QR code (as a raster bitmap via ESC *) or a CODE128 barcode.
     *
     * QR codes are software-rendered with chillerlan/php-qrcode and sent as
     * ESC * column-format bands — the same technique used for logos.  This
     * avoids relying on the printer's native GS ( k command, which many cheap
     * 58 mm printers silently ignore or do not implement.
     *
     * CODE128 still uses the native GS k command (widely supported).
     */
    private function printCodeGraphic(Printer $p, string $code, string $type): void
    {
        if ($type === 'none' || $code === '') {
            return;
        }

        $p->setJustification(Printer::JUSTIFY_CENTER);

        if ($type === 'qr') {
            $this->printQrBitmap($p, $code);
        } elseif ($type === 'barcode') {
            $this->printBarcodeBitmap($p, $code);
        }

        $p->text("\n");
        $p->setJustification(Printer::JUSTIFY_LEFT);
    }

    /**
     * Render a QR code as a 1-bit ESC * (column-format) bitmap.
     *
     * Uses chillerlan/php-qrcode to generate a clean black-on-white PNG,
     * then pushes each 24-dot band using the same manual ESC * + ESC J 24
     * approach that works for logos on this printer model.
     */
    private function printQrBitmap(Printer $p, string $data, int $scale = 8): void
    {
        if (! class_exists(\chillerlan\QRCode\QRCode::class) || ! extension_loaded('gd')) {
            // Fallback: try native QR command (may not work on all printers)
            try {
                $p->qrCode($data, Printer::QR_ECLEVEL_M, 6, Printer::QR_MODEL_2);
            } catch (\Throwable) {
            }

            return;
        }

        try {
            $options = new \chillerlan\QRCode\QROptions([
                'outputType' => \chillerlan\QRCode\QRCode::OUTPUT_IMAGE_PNG,
                'eccLevel' => \chillerlan\QRCode\QRCode::ECC_M,
                'scale' => $scale,      // 8 px/module → ~240 px for the short codes of a sale; less for long ones (the DIAN URL)
                'outputBase64' => false,
                'addQuietzone' => true,
                'quietzoneSize' => 2,
            ]);

            $pngData = (new \chillerlan\QRCode\QRCode($options))->render($data);

            // Save to a temp file so resizeLogoForPrint() can process it
            $tmpQr = $this->tempPng('stokity_qr_');
            file_put_contents($tmpQr, $pngData);

            // Convert to 1-bit (grayscale + threshold), capped at 360 × 360 px
            $processed = $this->resizeLogoForPrint($tmpQr, 360, 360);
            @unlink($tmpQr);

            if ($processed === null) {
                return;
            }

            // Print via ESC * column format (same as logo, gap-free with ESC J 24).
            // IMPORTANT: EscposImage uses lazy loading — getWidth() returns 0 until
            // toColumnFormat() (or similar) forces the image to be read from disk.
            // Always call toColumnFormat() first, then getWidth().
            $image = EscposImage::load($processed, false);
            $colData = $image->toColumnFormat(true); // forces image load, caches result
            $imgWidth = $image->getWidth();
            $nL = $imgWidth & 0xFF;
            $nH = ($imgWidth >> 8) & 0xFF;
            $header = "\x1b\x2a\x21".chr($nL).chr($nH); // ESC * 33 nL nH
            $conn = $p->getPrintConnector();

            foreach ($colData as $rowData) {
                $conn->write($header.$rowData."\x1b\x4a\x18"); // ESC J 24 per band
            }
        } catch (\Throwable $e) {
            \Log::warning('printQrBitmap failed: '.$e->getMessage(), ['data' => $data]);
        } finally {
            foreach ([$tmpQr ?? null, $processed ?? null] as $file) {
                if ($file !== null) {
                    @unlink($file);
                }
            }
        }
    }

    /** A temporary .png path with a single file behind it (tempnam would leave its extensionless twin). */
    private function tempPng(string $prefix): string
    {
        $base = tempnam(sys_get_temp_dir(), $prefix);
        $path = $base.'.png';
        rename($base, $path);

        return $path;
    }

    /**
     * Render a CODE128 barcode as a 1-bit ESC * (column-format) bitmap.
     *
     * Uses picqer/php-barcode-generator to build a PNG, then converts it to
     * a B&W raster and sends it via the same ESC * + ESC J 24 band approach
     * used for logos and QR codes.  The barcode number is also printed as
     * plain text below for readability.
     */
    private function printBarcodeBitmap(Printer $p, string $data): void
    {
        if (! class_exists(\Picqer\Barcode\BarcodeGeneratorPNG::class) || ! extension_loaded('gd')) {
            return;
        }

        try {
            $gen = new \Picqer\Barcode\BarcodeGeneratorPNG;
            // widthFactor=2 → ~290 px wide (fits 58mm); height=80 px ≈ 10 mm (scannable)
            $pngData = $gen->getBarcode(
                $data,
                \Picqer\Barcode\BarcodeGenerator::TYPE_CODE_128,
                2,   // widthFactor
                80,  // height (px)
                [0, 0, 0]
            );

            $tmpBar = $this->tempPng('stokity_bar_');
            file_put_contents($tmpBar, $pngData);

            // Convert to 1-bit, capped at 360 × 120 px to preserve bar height
            $processed = $this->resizeLogoForPrint($tmpBar, 360, 120);
            @unlink($tmpBar);

            if ($processed === null) {
                return;
            }

            $image = EscposImage::load($processed, false);
            $colData = $image->toColumnFormat(true); // force load FIRST
            $imgWidth = $image->getWidth();
            $nL = $imgWidth & 0xFF;
            $nH = ($imgWidth >> 8) & 0xFF;
            $header = "\x1b\x2a\x21".chr($nL).chr($nH);
            $conn = $p->getPrintConnector();

            foreach ($colData as $rowData) {
                $conn->write($header.$rowData."\x1b\x4a\x18");
            }

            @unlink($processed);

            // Print the code as text below the barcode for readability
            $p->text($data."\n");
        } catch (\Throwable $e) {
            \Log::warning('printBarcodeBitmap failed: '.$e->getMessage(), ['data' => $data]);
        }
    }

    /**
     * What a credit sale owes after its payments: each abono (the last ones when there are many), what was paid, the
     * balance and the agreed date. Every amount is a row of its own so it fits 32 and 48 columns alike.
     *
     * @param  array<string, mixed>  $credit  CreditSale::statement()
     */
    private function printCreditStatement(Printer $p, array $credit, float $saleTotal, int $cols): void
    {
        $sep = str_repeat('-', $cols);
        $shown = 6;
        $payments = $credit['payments'];

        $p->text($sep."\n");
        $p->setEmphasis(true);
        $p->text($this->truncate('Crédito '.$credit['code'], $cols)."\n");
        $p->setEmphasis(false);

        if (abs($credit['total'] - $saleTotal) >= 1) {
            $this->printTotalRow($p, 'Total crédito:', $this->formatMoney($credit['total']), $cols);
        }

        $omitted = array_slice($payments, 0, max(0, count($payments) - $shown));
        if ($omitted !== []) {
            $this->printTotalRow($p, 'Anteriores ('.count($omitted).'):', $this->formatMoney(array_sum(array_column($omitted, 'amount'))), $cols);
        }

        foreach (array_slice($payments, -$shown) as $payment) {
            $label = Carbon::parse($payment['date'])->format('d/m/y').' '.PaymentMethodName::of($payment['method']);
            $this->printTotalRow($p, $label, $this->formatMoney($payment['amount']), $cols);
        }

        $this->printTotalRow($p, 'Abonado:', $this->formatMoney($credit['paid']), $cols);
        $p->setEmphasis(true);
        $this->printTotalRow($p, 'Saldo:', $this->formatMoney($credit['balance']), $cols);
        $p->setEmphasis(false);

        if ($credit['status'] === CreditSale::STATUS_CANCELLED) {
            $p->text("Crédito cancelado\n");
        } elseif ($credit['due_date'] !== null && $credit['balance'] > 0) {
            $this->printTotalRow($p, 'Fecha límite:', Carbon::parse($credit['due_date'])->format('d/m/Y'), $cols);
        }
    }

    /**
     * A label on the left and its value on the right edge. The value always fits whole: a long
     * amount takes room from the label, never from the line.
     */
    private function printTotalRow(Printer $p, string $label, string $value, int $cols): void
    {
        $valueW = max($cols >= 40 ? 18 : 13, mb_strlen($value) + 1);
        $labelW = max(0, $cols - $valueW);
        $p->text(
            $this->padTo($this->truncate($label, $labelW), $labelW)
            .$this->padTo($value, $cols - $labelW, STR_PAD_LEFT)
            ."\n"
        );
    }

    /**
     * One product: its whole name (wrapped over up to two lines), then "quantity x unit price"
     * with the line total on the right. A long amount drops to its own line instead of
     * pushing the columns out of place.
     */
    private function printItemLine(Printer $p, string $name, int $quantity, float $unitPrice, float $total, int $cols, ?float $listPrice = null): void
    {
        foreach ($this->wrapLines($this->stripControlBytes($name), $cols, 2) as $line) {
            $p->text($line."\n");
        }

        $detail = '  '.number_format($quantity, 0, ',', '.').' x '.$this->formatMoney($unitPrice);
        $amount = $this->formatMoney($total);
        if (mb_strlen($detail) + 1 + mb_strlen($amount) > $cols) {
            $p->text($detail."\n");
            $p->text($this->padTo($amount, $cols, STR_PAD_LEFT)."\n");
        } else {
            $p->text($this->padTo($detail, $cols - mb_strlen($amount)).$amount."\n");
        }

        if ($listPrice !== null && $listPrice > $unitPrice && $unitPrice >= 0) {
            $percent = rtrim(rtrim(number_format((1 - $unitPrice / $listPrice) * 100, 1, ',', '.'), '0'), ',');
            $p->text($this->truncate("  Dcto {$percent} % (antes ".$this->formatMoney($listPrice).')', $cols)."\n");
        }
    }

    /**
     * Under a controlled product: its prescription and lot lines, wrapped to the paper and never shortened, since what
     * identifies a prescription or a lot must be read whole.
     *
     * @param  list<string>  $lines
     */
    private function printControlledLine(Printer $p, array $lines, int $cols): void
    {
        foreach ($lines as $line) {
            foreach ($this->wrapLines($this->stripControlBytes($line), $cols - 2, PHP_INT_MAX) as $piece) {
                $p->text('  '.$piece."\n");
            }
        }
    }

    /**
     * Word-wraps text to the paper width, counting letters rather than bytes. A text longer
     * than $maxLines ends with a period on the last line (no "…": cheap printers lack it).
     *
     * @return list<string>
     */
    private function wrapLines(string $text, int $cols, int $maxLines): array
    {
        $lines = [];
        $current = '';
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            while (mb_strlen($word) > $cols) {
                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                }
                $lines[] = mb_substr($word, 0, $cols);
                $word = mb_substr($word, $cols);
            }
            if ($current === '') {
                $current = $word;
            } elseif (mb_strlen($current) + 1 + mb_strlen($word) <= $cols) {
                $current .= ' '.$word;
            } else {
                $lines[] = $current;
                $current = $word;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $last = $lines[$maxLines - 1];
            $lines[$maxLines - 1] = mb_strlen($last) < $cols ? $last.'.' : mb_substr($last, 0, $cols - 1).'.';
        }

        return $lines;
    }

    /** str_pad counts bytes, so "Acetaminofén" would come out one space short: this counts letters. */
    private function padTo(string $text, int $width, int $type = STR_PAD_RIGHT): string
    {
        $missing = $width - mb_strlen($text);
        if ($missing <= 0) {
            return $text;
        }

        return $type === STR_PAD_LEFT ? str_repeat(' ', $missing).$text : $text.str_repeat(' ', $missing);
    }

    private function formatMoney(float|string $value): string
    {
        $num = is_string($value) ? (float) $value : $value;

        return '$'.number_format($num, 0, ',', '.');
    }

    private function truncate(string $text, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return mb_substr($text, 0, $max - 1).'.';
    }

    private function wrapCenter(string $text, int $cols): string
    {
        if (mb_strlen($text) <= $cols) {
            return str_pad($text, $cols, ' ', STR_PAD_BOTH);
        }

        return mb_substr($text, 0, $cols);
    }

    /**
     * Download a remote image to a temp file and return its path, or null on
     * failure. Goes through RemoteImageFetcher, which refuses anything that is not
     * a public http(s) address, and only keeps content that really is an image.
     */
    private function downloadToTempFile(string $url): ?string
    {
        $download = app(RemoteImageFetcher::class)->fetch($url);

        if ($download === null) {
            return null;
        }

        $imageInfo = @getimagesizefromstring($download['body']);

        if ($imageInfo === false) {
            return null;
        }

        $ext = match ($imageInfo[2]) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_WEBP => 'webp',
            default => 'jpg',
        };

        $tmpFile = sys_get_temp_dir().'/stokity_logo_'.uniqid().'.'.$ext;

        return file_put_contents($tmpFile, $download['body']) === false ? null : $tmpFile;
    }

    /**
     * Resize, dither and threshold a logo image for ESC/POS printing.
     * Returns path to a temporary 1-bit-style PNG, or null on failure.
     */
    private function resizeLogoForPrint(string $srcPath, int $maxWidth = 360, int $maxHeight = 140): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }
        try {
            $mime = mime_content_type($srcPath);
            $src = match (true) {
                str_contains($mime, 'png') => imagecreatefrompng($srcPath),
                str_contains($mime, 'jpeg') => imagecreatefromjpeg($srcPath),
                str_contains($mime, 'gif') => imagecreatefromgif($srcPath),
                str_contains($mime, 'webp') => imagecreatefromwebp($srcPath),
                default => null,
            };
            if (! $src) {
                return null;
            }

            $origW = imagesx($src);
            $origH = imagesy($src);

            $scale = min(1.0, $maxWidth / $origW, $maxHeight / $origH);
            $newW = (int) (ceil($origW * $scale / 8) * 8);
            $newH = max(1, (int) round($origH * $scale));

            $dst = imagecreatetruecolor($newW, $newH);
            $white = imagecolorallocate($dst, 255, 255, 255);
            $black = imagecolorallocate($dst, 0, 0, 0);

            imagefill($dst, 0, 0, $white);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
            imagedestroy($src);

            imagefilter($dst, IMG_FILTER_GRAYSCALE);
            imagefilter($dst, IMG_FILTER_BRIGHTNESS, -20);
            imagefilter($dst, IMG_FILTER_CONTRAST, -70);

            for ($y = 0; $y < $newH; $y++) {
                for ($x = 0; $x < $newW; $x++) {
                    $c = imagecolorat($dst, $x, $y);
                    imagesetpixel($dst, $x, $y, (($c >> 16) & 0xFF) < 160 ? $black : $white);
                }
            }

            $tmpFile = $this->tempPng('stokity_logo_r_');
            imagepng($dst, $tmpFile);
            imagedestroy($dst);

            return $tmpFile;
        } catch (\Throwable) {
            return null;
        }
    }

    // ── Credit Receipt ──────────────────────────────────────────────────────

    /**
     * Generate ESC/POS receipt for a credit sale, base64-encoded.
     */
    public function creditReceipt(Request $request, CreditSale $credit)
    {
        $this->profile = PrintProfile::fromRequest($request);
        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $credit->branch_id !== $user->branch_id, 403);

        $credit->load(['branch', 'client', 'seller', 'items.product']);

        $business = BusinessSetting::getSettings();
        $config = $business->getTicketConfig();
        $paperWidth = (int) $request->query('width', $config['paper_width'] ?? 58);
        $cols = $paperWidth >= 80 ? 48 : 32;
        $sep = str_repeat('-', $cols);
        $sep2 = str_repeat('=', $cols);

        $typeLabels = [
            'layaway' => 'SEPARADO',
            'installments' => 'CUOTAS',
            'due_date' => 'FECHA ACORDADA',
            'hold' => 'RESERVADO',
        ];

        $connector = new DummyPrintConnector;
        $p = $this->createPrinter($connector);

        try {
            $cfg = array_merge(BusinessSetting::TICKET_DEFAULTS, $config);
            $this->printBusinessHeader($p, $business, $cols, $cfg);
            $p->text($sep2."\n");

            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->setEmphasis(true);
            $p->setTextSize(2, 1);
            $p->text("CREDITO\n");
            $p->setTextSize(1, 1);
            $p->text(($typeLabels[$credit->type] ?? $credit->type)."\n");
            $p->setEmphasis(false);

            $p->text($sep."\n");
            $p->setJustification(Printer::JUSTIFY_LEFT);

            $p->setEmphasis(true);
            $p->text('Código:  ');
            $p->setEmphasis(false);
            $p->text($credit->code."\n");

            $date = $credit->created_at->setTimezone('America/Bogota')->format('d/m/Y H:i');
            $p->setEmphasis(true);
            $p->text('Fecha:   ');
            $p->setEmphasis(false);
            $p->text($date."\n");

            if ($credit->client) {
                $p->setEmphasis(true);
                $p->text('Cliente: ');
                $p->setEmphasis(false);
                $p->text($this->truncate($credit->client->name, $cols - 9)."\n");
            }

            if ($credit->seller) {
                $p->setEmphasis(true);
                $p->text('Vendedor:');
                $p->setEmphasis(false);
                $p->text(' '.$this->truncate($credit->seller->name, $cols - 10)."\n");
            }

            $p->text($sep."\n");

            // Products
            foreach ($credit->items as $item) {
                $name = $this->truncate($item->product_name, $cols - 12);
                $qty = $item->quantity;
                $sub = $this->formatMoney($item->subtotal);
                $p->text($name."\n");
                $p->text(str_pad("  {$qty} x ".$this->formatMoney($item->unit_price), $cols - strlen($sub)).$sub."\n");
            }

            $p->text($sep."\n");

            // Totals
            $p->setEmphasis(true);
            $totalStr = $this->formatMoney($credit->total_amount);
            $p->text(str_pad('TOTAL:', $cols - strlen($totalStr)).$totalStr."\n");
            $p->setEmphasis(false);

            $paidStr = $this->formatMoney($credit->amount_paid);
            $p->text(str_pad('Abonado:', $cols - strlen($paidStr)).$paidStr."\n");

            $balStr = $this->formatMoney($credit->balance);
            $p->text(str_pad('Saldo:', $cols - strlen($balStr)).$balStr."\n");

            if ($credit->due_date) {
                $p->text("\n");
                $p->setJustification(Printer::JUSTIFY_CENTER);
                $p->text('Fecha limite: '.$credit->due_date->format('d/m/Y')."\n");
            }

            if ($credit->installments_count) {
                $plural = $credit->installments_count === 1 ? 'cuota' : 'cuotas';
                $p->text($credit->installments_count.' '.$plural.' de '.$this->formatMoney($credit->installment_amount ?? 0)."\n");
            }

            $p->text("\n");
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->text("Gracias por su compra\n");
            $this->feedPastDeadZone($p);
            $this->cutPaper($p);
        } finally {
            $bytes = $connector->getData();
            $p->close();
        }

        return response()->json([
            'data' => base64_encode($bytes),
            'code' => $credit->code,
        ]);
    }

    /**
     * Generate ESC/POS receipt for a credit payment (abono), base64-encoded.
     */
    public function creditPaymentReceipt(Request $request, CreditPayment $payment)
    {
        $this->profile = PrintProfile::fromRequest($request);
        $payment->load(['creditSale.client', 'creditSale.branch', 'registeredBy']);
        $credit = $payment->creditSale;

        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $credit->branch_id !== $user->branch_id, 403);

        $business = BusinessSetting::getSettings();
        $config = $business->getTicketConfig();
        $paperWidth = (int) $request->query('width', $config['paper_width'] ?? 58);
        $cols = $paperWidth >= 80 ? 48 : 32;
        $sep = str_repeat('-', $cols);
        $sep2 = str_repeat('=', $cols);

        $connector = new DummyPrintConnector;
        $p = $this->createPrinter($connector);

        try {
            $cfg = array_merge(BusinessSetting::TICKET_DEFAULTS, $config);
            $this->printBusinessHeader($p, $business, $cols, $cfg);
            $p->text($sep2."\n");

            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->setEmphasis(true);
            $p->setTextSize(2, 1);
            $p->text("COMPROBANTE\n");
            $p->setTextSize(1, 1);
            $p->text("ABONO DE CREDITO\n");
            $p->setEmphasis(false);

            $p->text($sep."\n");
            $p->setJustification(Printer::JUSTIFY_LEFT);

            $p->setEmphasis(true);
            $p->text('Crédito: ');
            $p->setEmphasis(false);
            $p->text($credit->code."\n");

            $date = $payment->payment_date->setTimezone('America/Bogota')->format('d/m/Y H:i');
            $p->setEmphasis(true);
            $p->text('Fecha:   ');
            $p->setEmphasis(false);
            $p->text($date."\n");

            if ($credit->client) {
                $p->setEmphasis(true);
                $p->text('Cliente: ');
                $p->setEmphasis(false);
                $p->text($this->truncate($credit->client->name, $cols - 9)."\n");
            }

            $p->text($sep."\n");

            // Payment detail
            $p->setEmphasis(true);
            $amtStr = $this->formatMoney($payment->amount);
            $p->text(str_pad('ABONO:', $cols - strlen($amtStr)).$amtStr."\n");
            $p->setEmphasis(false);

            $this->printTotalRow($p, 'Método:', PaymentMethodName::of($payment->payment_method), $cols);

            $p->text($sep."\n");

            // Credit balance
            $credit->refresh();
            $totalStr = $this->formatMoney($credit->total_amount);
            $p->text(str_pad('Total crédito:', $cols - strlen($totalStr)).$totalStr."\n");

            $paidStr = $this->formatMoney($credit->amount_paid);
            $p->text(str_pad('Total abonado:', $cols - strlen($paidStr)).$paidStr."\n");

            $balStr = $this->formatMoney($credit->balance);
            $p->setEmphasis(true);
            $p->text(str_pad('Saldo pendiente:', $cols - strlen($balStr)).$balStr."\n");
            $p->setEmphasis(false);

            $p->text("\n");
            $p->setJustification(Printer::JUSTIFY_CENTER);

            if ($credit->balance <= 0) {
                $p->setEmphasis(true);
                $p->text("*** CREDITO COMPLETADO ***\n");
                $p->setEmphasis(false);
            }

            $p->text("Gracias por su abono\n");
            $this->feedPastDeadZone($p);
            $this->cutPaper($p);
        } finally {
            $bytes = $connector->getData();
            $p->close();
        }

        return response()->json([
            'data' => base64_encode($bytes),
            'code' => $credit->code,
        ]);
    }
}
