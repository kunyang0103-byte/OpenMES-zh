<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Http\Requests\Operator\StationMaterialBatchSignRequest;
use App\Models\StationTerminal;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\TerminalMaterialSignService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StationMaterialSignController extends Controller
{
    public function __construct(
        private StationBadgeAccess $badges,
        private TerminalMaterialSignService $materialSign,
    ) {}

    public function queue(Request $request): JsonResponse
    {
        $data = $request->validate(['voucher_id' => ['nullable', 'integer', 'min:1']]);
        $terminal = $this->terminal($request);
        $signer = $this->resolveSigner($request, $terminal);
        $voucherId = isset($data['voucher_id']) ? (int) $data['voucher_id'] : null;

        return $this->respond([
            'signer' => ['user_id' => $signer->id, 'name' => $signer->name],
            ...$this->materialSign->queue($terminal->workstation, $signer, $voucherId),
        ]);
    }

    public function authorizeSigner(Request $request): JsonResponse
    {
        $data = $request->validate([
            'badge_code' => ['required', ...StationBadgeAccess::CODE_RULES],
        ]);
        $terminal = $this->terminal($request);
        $verified = $this->badges->verifyMaterialSignerBadge($terminal, $data['badge_code'], (string) $request->ip());
        if (! $verified) {
            return $this->respond(['message' => '工牌无效或无本产线物料签收权限。'], 403);
        }

        $issued = $this->materialSign->issueDelegationToken($terminal, $verified['user'], $verified['badge']);
        $queue = $this->materialSign->queue($terminal->workstation, $verified['user']);

        return $this->respond($issued + $queue);
    }

    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', ...StationBadgeAccess::CODE_RULES],
            'mode' => ['sometimes', 'in:quick,verify'],
            'voucher_id' => ['nullable', 'integer', 'min:1'],
            'transfer_id' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999'],
            'discrepancy_reason' => ['nullable', 'string', 'max:1500'],
            'operation' => ['required', 'uuid'],
        ]);

        $voucherId = isset($data['voucher_id']) ? (int) $data['voucher_id'] : null;
        $canonical = [
            'code' => strtoupper(str_replace(' ', '', trim($data['code']))),
            'mode' => $data['mode'] ?? 'quick',
            'voucher_id' => $voucherId,
            'transfer_id' => isset($data['transfer_id']) ? (int) $data['transfer_id'] : null,
            'quantity' => array_key_exists('quantity', $data) && $data['quantity'] !== null ? (string) $data['quantity'] : null,
            'discrepancy_reason' => isset($data['discrepancy_reason']) ? trim((string) $data['discrepancy_reason']) : null,
        ];

        return $this->withReceipt($request, $data['operation'], $canonical,
            fn ($station, $signer) => $this->materialSign->scan($station, $signer, $data));
    }

    public function batchSign(StationMaterialBatchSignRequest $request): JsonResponse
    {
        $data = $request->validated();
        $canonical = [
            'voucher_id' => isset($data['voucher_id']) ? (int) $data['voucher_id'] : null,
            'transfer_ids' => isset($data['transfer_ids']) ? array_map('intval', $data['transfer_ids']) : null,
        ];

        return $this->withReceipt($request, $data['operation'], $canonical,
            fn ($station, $signer) => $this->materialSign->batchSign($station, $signer, $canonical));
    }

    private function withReceipt(Request $request, string $operation, array $canonical, callable $perform): JsonResponse
    {
        $terminal = $this->terminal($request);
        $signer = $this->resolveSigner($request, $terminal);
        $station = $terminal->workstation;
        $voucherId = $canonical['voucher_id'];
        $identity = [
            'worker_session' => hash('sha256', (string) $terminal->session_id),
            'operation_id' => strtolower($operation),
        ];
        $digest = hash_hmac('sha256', Execution::json([
            'path' => $request->path(),
            'signer_id' => $signer->id,
            'body' => $canonical,
        ]), (string) config('app.key'));

        [$result, $replayed] = DB::transaction(function () use ($station, $signer, $perform, $voucherId, $identity, $digest) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('select pg_advisory_xact_lock(hashtext(?))', [
                    'station-material-sign:'.$identity['worker_session'].':'.$identity['operation_id'],
                ]);
            }
            $receipt = DB::table('station_terminal_work_receipts')->where($identity)->lockForUpdate()->first();
            if ($receipt) {
                abort_unless(hash_equals($receipt->digest, $digest), 409, '此请求编号已用于其他签收操作。');
                $saved = json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR);

                return [$saved + ['queue' => $this->materialSign->queue($station, $signer, $voucherId)], true];
            }

            $result = $perform($station, $signer);
            if (($result['status'] ?? null) === 'signed') {
                $persisted = $result;
                unset($persisted['queue']);
                DB::table('station_terminal_work_receipts')->insert([
                    ...$identity,
                    'digest' => $digest,
                    'result' => Execution::json($persisted),
                    'created_at' => now(),
                ]);
            }

            return [$result, false];
        });

        return $this->respond($result + [
            'replayed' => $replayed,
            'signer' => ['user_id' => $signer->id, 'name' => $signer->name],
        ]);
    }

    private function terminal(Request $request): StationTerminal
    {
        return $request->attributes->get('stationTerminal');
    }

    private function resolveSigner(Request $request, StationTerminal $terminal): User
    {
        $token = $request->header('X-Material-Sign-Token');
        if (is_string($token) && trim($token) !== '') {
            $delegated = $this->materialSign->resolveDelegatedSigner($terminal, trim($token));
            if (! $delegated) {
                throw new HttpResponseException($this->respond([
                    'code' => 'MATERIAL_SIGN_AUTH_REQUIRED',
                    'message' => '签收授权已过期或失效，请重新刷签收员工牌。',
                ], 401));
            }

            return $delegated;
        }

        $actor = $request->user();
        if (! $actor || ! $this->badges->canMaterialSign($actor) || ! $this->badges->hasLineAccess($actor, $terminal)) {
            throw new HttpResponseException($this->respond([
                'code' => 'MATERIAL_SIGN_AUTH_REQUIRED',
                'message' => '当前在岗人员无物料签收权限，请刷签收员工牌授权。',
            ], 403));
        }

        return $actor;
    }

    private function respond(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, ['Cache-Control' => 'private, no-store']);
    }
}
