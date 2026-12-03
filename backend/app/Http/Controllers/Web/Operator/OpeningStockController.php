<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Line;
use App\Models\OpeningStockCount;
use App\Services\Execution\Execution;
use App\Services\Production\OperatorWorkstationSelection;
use App\Services\Warehouse\OpeningStockService;
use App\Support\InspectionPermissions;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use JsonException;

class OpeningStockController extends Controller
{
    public function __construct(private OpeningStockService $stock) {}

    public function index(Request $request): Response
    {
        $actor = $request->user();
        $query = $this->stock->counts($actor);
        $filters = $request->validate([
            'state' => ['nullable', Rule::in(OpeningStockCount::STATES)],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);
        $records = $query->when($filters['state'] ?? null, fn ($rows, $state) => $rows->where('quality_state', $state))
            ->when($filters['reference'] ?? null, fn ($rows, $reference) => $rows->where('source_reference', $reference))
            ->with(['recordedBy:id,name', 'reviewedBy:id,name', 'lot:id,lot_number,status', 'stockDocument:id,document_no,status'])
            ->latest('id')->paginate(20)->withQueryString()->through(fn (OpeningStockCount $count) => [
                ...$count->only('id', 'source_reference', 'source_row', 'quality_state', 'initial_count', 'review_count',
                    'initial_unit', 'review_unit', 'created_at', 'reviewed_at'),
                'recorded_by' => $count->recordedBy?->name,
                'reviewed_by' => $count->reviewedBy?->name,
                'lot' => $count->lot,
                'document' => $count->stockDocument?->only('document_no', 'status'),
            ]);
        $lineId = app(OperatorWorkstationSelection::class)->resolveLine($request);

        return Inertia::render('operator/receiving/OpeningStock', [
            'line' => $lineId ? Line::find($lineId)?->only('id', 'name') : null,
            'filters' => $filters,
            'records' => $records,
            'preview' => $request->session()->get('opening_stock_preview'),
            'canClear' => Execution::can($actor, InspectionPermissions::DISPOSITION),
            'canReceive' => Execution::can($actor, InspectionPermissions::RECEIVE),
        ]);
    }

    public function preview(Request $request): RedirectResponse
    {
        $actor = $request->user();
        $preview = $this->stock->preview($request->all(), $actor);
        $token = Crypt::encryptString(json_encode([
            'actor' => $actor->id,
            'tenant' => $actor->tenant_id,
            'expires' => now()->addMinutes(30)->timestamp,
            'preview' => $preview,
        ], JSON_THROW_ON_ERROR));

        return back()->with('opening_stock_preview', [...$preview, 'token' => $token]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $actor = $request->user();
        $token = $request->validate(['token' => ['required', 'string', 'max:40000']])['token'];
        try {
            $ticket = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $ticket = null;
        }

        if (! is_array($ticket) || ($ticket['actor'] ?? null) !== $actor->id || ! array_key_exists('tenant', $ticket)
            || $ticket['tenant'] !== $actor->tenant_id || ($ticket['expires'] ?? 0) < now()->timestamp || ! is_array($ticket['preview'] ?? null)) {
            throw ValidationException::withMessages(['token' => '预览已失效，请重新核对。']);
        }

        $count = $this->stock->confirm($ticket['preview'], $actor);

        return redirect()->route('operator.receiving.opening-stock.index', ['reference' => $count->source_reference])
            ->with('success', $count->stock_document_id ? '期初数量已登记至 MES 库存。' : '期初盘点已登记。');
    }
}
