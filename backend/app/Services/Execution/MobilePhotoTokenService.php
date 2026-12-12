<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MobilePhotoTokenService
{
    public const TABLE = 'execution_photo_upload_tokens';

    public function __construct(private ProcessInspectionService $inspection) {}

    public function issueToken(SerialUnit $unit, int $step, int $cycle, string $actionId, string $itemId, int $station, User $actor, bool $shiftSupport = false, ?string $workerSessionHash = null): array
    {
        return DB::transaction(function () use ($unit, $step, $cycle, $actionId, $itemId, $station, $actor, $shiftSupport, $workerSessionHash) {
            $unit = $this->inspection->lockUnit($unit->id, $actor, $shiftSupport);
            [, $sheet, $key] = $this->inspection->context($unit, $step, $cycle, $actionId, $station, $actor, $shiftSupport,
                photoItem: $itemId, allowQuality: true);
            $this->inspection->item($sheet, $itemId, photo: true);
            $raw = bin2hex(random_bytes(32));
            $expires = now()->addMinutes(15);
            $id = DB::table(self::TABLE)->insertGetId([...$key, 'item_id' => $itemId, 'station_id' => $station,
                'token_hash' => hash('sha256', $raw), 'created_by' => $actor->id, 'expires_at' => $expires,
                'worker_session_hash' => $workerSessionHash,
                'created_at' => now(), 'updated_at' => now()]);

            return ['id' => $id, 'token' => $raw, 'expires_at' => $expires->toIso8601String(), 'max_uploads' => 5,
                'upload_url' => route('inspection-photo.page').'#token='.$raw];
        });
    }

    public function validateToken(string $rawToken): object
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $rawToken), 404);
        $token = DB::table(self::TABLE)->where('token_hash', hash('sha256', $rawToken))->firstOrFail();
        $this->assertAvailable($token);
        $this->assertWorkerSession($token);

        return $token;
    }

    public function uploadWithToken(string $rawToken, UploadedFile $file): object
    {
        $token = $this->validateToken($rawToken);
        $photo = $this->inspection->preparePhoto($file);

        return $photo->transaction(function () use ($token, $photo) {
            // Badge changes hold the same terminal lock. Take it before the
            // order and unit so the upload and a handover cannot interleave.
            $this->assertWorkerSession($token, lock: true);
            $creator = User::where('tenant_id', $token->tenant_id)->findOrFail($token->created_by);
            $unit = $this->inspection->lockUnit($token->serial_unit_id, $creator, shiftSupport: true);
            $locked = DB::table(self::TABLE)->where('id', $token->id)->lockForUpdate()->firstOrFail();
            $this->assertAvailable($locked);
            abort_unless($locked->station_id !== null, 410);
            DB::table(self::TABLE)->where('id', $token->id)->increment('uploads_count', 1, ['updated_at' => now()]);

            return $this->inspection->uploadEvidence($unit, $locked->step_no, $locked->cycle, $locked->action_id, $locked->item_id,
                $photo, $locked->station_id, $creator, 'mobile_qr', shiftSupport: true);
        });
    }

    public function revokeToken(int $id, SerialUnit $unit, int $step, int $cycle, User $actor, bool $shiftSupport = false): void
    {
        DB::transaction(function () use ($id, $unit, $step, $cycle, $actor, $shiftSupport) {
            $unit = $this->inspection->lockUnit($unit->id, $actor, $shiftSupport);
            $token = DB::table(self::TABLE)->where(['id' => $id, 'tenant_id' => $unit->tenant_id, 'serial_unit_id' => $unit->id,
                'step_no' => $step, 'cycle' => $cycle])->lockForUpdate()->firstOrFail();
            abort_unless((int) $token->created_by === $actor->id || Execution::can($actor, Execution::QUALITY), 403);
            if (! $token->revoked_at) {
                DB::table(self::TABLE)->where('id', $id)->update(['revoked_at' => now(), 'updated_at' => now()]);
            }
        });
    }

    private function assertAvailable(object $token): void
    {
        abort_if($token->revoked_at || Carbon::parse($token->expires_at)->lte(now()), 410, 'The photo upload link has expired or been revoked.');
        abort_if($token->uploads_count >= $token->max_uploads, 429, 'This photo upload link has reached its upload limit.');
    }

    private function assertWorkerSession(object $token, bool $lock = false): void
    {
        if ($token->worker_session_hash === null) {
            return;
        }
        $terminal = StationTerminal::where('tenant_id', $token->tenant_id)->where('workstation_id', $token->station_id)
            ->where('active_user_id', $token->created_by)
            ->whereNotNull('token_hash')->where('bound_at', '>', now()->subDays(StationBadgeAccess::BINDING_DAYS))
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        $badges = app(StationBadgeAccess::class);
        abort_unless($terminal?->session_id && hash_equals($token->worker_session_hash, hash('sha256', $terminal->session_id))
            && $badges->station($terminal) && (int) $badges->currentUser($terminal, persist: false)?->id === (int) $token->created_by,
            410, 'The station session that shared this link has ended.');
    }
}
