<?php

namespace App\Http\Controllers;

use App\Models\ElectronicDocument;
use App\Models\Sale;
use App\Services\Einvoicing\ElectronicInvoiceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The electronic invoices and credit notes of the business, with what the DIAN answered to each one (optional
 * "einvoicing" module). Nothing is changed here: a retry goes through the same actions as on the sale.
 */
class ElectronicDocumentController extends Controller
{
    private const PER_PAGE = 20;

    /** Status filter of the page => the statuses it stands for. */
    private const STATUS_GROUPS = [
        'validated' => [ElectronicDocument::STATUS_VALIDATED],
        'pending' => [ElectronicDocument::STATUS_QUEUED, ElectronicDocument::STATUS_SENDING],
        'rejected' => [ElectronicDocument::STATUS_REJECTED],
    ];

    public function __construct(private ElectronicInvoiceService $invoices) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', array_keys(self::STATUS_GROUPS))],
            'kind' => ['nullable', 'in:'.ElectronicDocument::KIND_BILL.','.ElectronicDocument::KIND_CREDIT_NOTE],
            'search' => ['nullable', 'string', 'max:60'],
        ]);

        $user = Auth::user();
        // A deleted sale keeps its documents (and the credit note that annulled it): they stay on the list. Someone
        // limited to a branch sees that branch only, and a user limited to a branch but without one sees nothing.
        $visible = fn () => ElectronicDocument::query()->whereHas('sale', function (Builder $sale) use ($user) {
            $sale->withTrashed();
            if ($user->isRestrictedToOwnBranch()) {
                $user->branch_id === null ? $sale->whereRaw('1 = 0') : $sale->where('branch_id', $user->branch_id);
            }
        });

        $counts = [];
        foreach (self::STATUS_GROUPS as $group => $statuses) {
            $counts[$group] = $visible()->whereIn('status', $statuses)->count();
        }

        $documents = $visible()
            ->with(['sale' => fn ($query) => $query->withTrashed()->with('client:id,name,email,document')])
            ->when($filters['status'] ?? null, fn (Builder $query, string $group) => $query->whereIn('status', self::STATUS_GROUPS[$group]))
            ->when($filters['kind'] ?? null, fn (Builder $query, string $kind) => $query->where('kind', $kind))
            ->when(isset($filters['search']) && $filters['search'] !== '', function (Builder $query) use ($filters) {
                // "!" is the escape character: unlike a backslash it means the same in MySQL and in SQLite.
                $like = '%'.strtr((string) $filters['search'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->where(fn (Builder $query) => $query
                    ->whereRaw("number like ? escape '!'", [$like])
                    ->orWhereRaw("reference_code like ? escape '!'", [$like])
                    ->orWhereHas('sale', fn (Builder $sale) => $sale->withTrashed()->where(fn (Builder $sale) => $sale
                        ->whereRaw("code like ? escape '!'", [$like])
                        ->orWhereHas('electronicBills', fn (Builder $bill) => $this->madeOutTo($bill, $like)))));
            })
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (ElectronicDocument $document) => $this->present($document, $user));

        return Inertia::render('einvoicing/index', [
            'documents' => $documents,
            'filters' => ['status' => $filters['status'] ?? '', 'kind' => $filters['kind'] ?? '', 'search' => $filters['search'] ?? ''],
            'counts' => $counts,
            'can_issue' => $user->can('einvoicing.issue'),
        ]);
    }

    /** Bills whose buyer, by name or number, matches: a credit note is found through the bill of its sale. */
    private function madeOutTo(Builder $bill, string $like): void
    {
        $grammar = $bill->getQuery()->getGrammar();
        $bill->where(fn (Builder $query) => $query
            ->whereRaw('lower('.$grammar->wrap('customer->name').") like ? escape '!'", [mb_strtolower($like)])
            ->orWhereRaw($grammar->wrap('customer->identification')." like ? escape '!'", [$like]));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ElectronicDocument $document, $user): array
    {
        /** @var Sale|null $sale */
        $sale = $document->sale;
        $isBill = $document->kind === ElectronicDocument::KIND_BILL;
        $settled = $document->status === ElectronicDocument::STATUS_VALIDATED;
        $deleted = $sale?->trashed() ?? true;

        return [
            'id' => $document->id,
            'kind' => $document->kind,
            'is_annulment' => ! $isBill && $document->sale_return_id === null,
            'status' => $document->status,
            'number' => $document->number,
            'reference_code' => $document->reference_code,
            'public_url' => $document->public_url,
            'client_email' => $sale === null ? null : $this->invoices->buyerEmail($sale),
            'buyer' => $sale === null ? null : ($this->invoices->buyer($isBill ? $document : $this->invoices->billOf($sale))['name'] ?? $sale->client?->name),
            'total' => $document->total,
            'environment' => $document->environment,
            'error' => $document->last_error['message'] ?? null,
            'rules' => $this->rules($document),
            'attempts' => $document->attempts,
            'validated_at' => $document->validated_at?->toIso8601String(),
            'created_at' => $document->created_at?->toIso8601String(),
            'sale' => $sale === null ? null : ['id' => $sale->id, 'code' => $sale->code, 'client' => $sale->client?->name, 'deleted' => $deleted],
            // A document that is not settled is asked for again from its sale, as everywhere else; the note that
            // annuls a deleted sale is the exception: that sale is already gone, so there is nothing to retry.
            'retry' => $settled || $deleted || ! $user->can('einvoicing.issue') ? null : [
                'sale_id' => $sale->id,
                'sale_return_id' => $document->sale_return_id,
                'annulment' => ! $isBill && $document->sale_return_id === null,
            ],
        ];
    }

    /**
     * The DIAN rules behind a rejection, as readable lines.
     *
     * @return list<string>
     */
    private function rules(ElectronicDocument $document): array
    {
        $details = $document->last_error['details'] ?? [];
        $lines = [];

        foreach ((array) $details as $key => $value) {
            $text = is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value;
            $lines[] = is_string($key) && ! str_contains($text, $key) ? "{$key}: {$text}" : $text;
        }

        return array_slice($lines, 0, 10);
    }
}
