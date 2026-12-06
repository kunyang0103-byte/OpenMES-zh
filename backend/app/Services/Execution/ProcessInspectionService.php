<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Media\ImageSanitizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ProcessInspectionService
{
    public const RESULTS = 'execution_inspection_results';

    public const EVIDENCE = 'execution_inspection_evidences';

    public const SIGNATURES = 'execution_inspection_signatures';

    public const HOLD_KIND = 'process_inspection';

    public const PHOTO_RULE = 'required|file|mimetypes:image/jpeg,image/png,image/webp|max:10240';

    public function __construct(private ImageSanitizer $images) {}

    public static function sheets(array $actions): array
    {
        return array_values(array_filter($actions, fn ($action) => $action['kind'] === InspectionDefinition::KIND));
    }

    /** The order and unit locks serialize changes with finish, release and rework. */
    public function lockUnit(int $id, User $actor, bool $shiftSupport = false): SerialUnit
    {
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($id);
        Execution::order($unit->work_order_id, $actor, shiftSupport: $shiftSupport);

        return SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($id);
    }

    /** Resolve the sheet and current cycle exclusively from the frozen release. */
    public function context(SerialUnit $unit, int $stepNo, int $cycle, string $actionId, int $station, User $actor, bool $shiftSupport = false, bool $mutual = false, ?string $photoItem = null): array
    {
        abort_unless($actor->isUserAccount() && ! $actor->force_password_change && $actor->tenant_id === $unit->tenant_id, 403);
        $production = app(UnitProductionService::class);
        $card = Execution::card($unit);
        $held = $photoItem !== null ? self::activeHold($card, $stepNo, $cycle) : null;
        if ($mutual || $held) {
            abort_unless(Execution::can($actor, Execution::OPERATE) || ($mutual && Execution::can($actor, Execution::QUALITY)), 403);
            $plan = Execution::plan($card->release_id);
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            $step = Execution::readyStep($card, $plan, $stepNo);
            Execution::require($step !== null, 'The inspection operation is no longer available.');
            app(StationAssignments::class)->at($unit, $card, $step, $actor, $station, shiftSupport: $shiftSupport, requireCraft: ! $mutual);
            if ($held) {
                Execution::require(in_array(['action_id' => $actionId, 'item_id' => $photoItem], json_decode($held->inspection_failures, true, flags: JSON_THROW_ON_ERROR), true)
                    && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), 'This held inspection accepts photos for the failed items.');
            } else {
                $production->assertAvailable($unit, $card, $plan, $step, $actor);
            }
        } else {
            [$card, , $step] = $production->station($unit, $stepNo, $station, $actor, shiftSupport: $shiftSupport);
        }
        Execution::require(Execution::stepCycle($card, $stepNo) === $cycle, 'The inspection cycle has changed.');
        $action = collect(self::sheets(StationActionSequence::actions($step)))->firstWhere('id', $actionId);
        Execution::require($action !== null, 'The inspection sheet is unavailable for this operation.');
        app(StationActionSequence::class)->assertReady($unit, $card, $step, InspectionDefinition::KIND, actionId: $actionId);
        $key = [
            'tenant_id' => $unit->tenant_id, 'card_id' => $card->id, 'serial_unit_id' => $unit->id,
            'step_no' => $stepNo, 'cycle' => $cycle, 'action_id' => $actionId,
        ];

        return [$card, $action['parameters'], $key];
    }

    public function recordItems(SerialUnit $unit, int $step, int $cycle, string $actionId, array $values, int $station, User $actor, bool $shiftSupport = false): array
    {
        return DB::transaction(function () use ($unit, $step, $cycle, $actionId, $values, $station, $actor, $shiftSupport) {
            $unit = $this->lockUnit($unit->id, $actor, $shiftSupport);
            [$card, $sheet, $key] = $this->context($unit, $step, $cycle, $actionId, $station, $actor, $shiftSupport);
            $changed = [];
            $ids = [];
            foreach ($values as $entry) {
                $id = $entry['item_id'];
                Execution::require(! isset($ids[$id]), 'Submit each inspection item only once.');
                $ids[$id] = true;
                $item = $this->item($sheet, $id);
                [$numeric, $text, $verdict] = $this->evaluateValue($item, $entry['value'] ?? null);
                $note = $entry['note'] ?? null;
                $location = [...$key, 'item_id' => $id];
                $row = $this->active(self::RESULTS, $location)->first();
                if ($row && $this->storedDecimal($row->numeric_value) === $numeric && $row->text_value === $text && $row->note === $note) {
                    continue;
                }
                $data = ['numeric_value' => $numeric, 'text_value' => $text, 'verdict' => $verdict, 'note' => $note,
                    'recorded_by' => $actor->id, 'recorded_at' => now(), 'updated_at' => now()];
                if ($row) {
                    DB::table(self::RESULTS)->where('id', $row->id)->update($data);
                } else {
                    DB::table(self::RESULTS)->insert([...$location, ...$data, 'item_label' => $item['label'], 'item_type' => $item['type'],
                        'unit' => $item['unit'] ?? null, 'spec_min' => $item['min'] ?? null, 'spec_max' => $item['max'] ?? null,
                        'required' => $item['required'], 'created_at' => now()]);
                }
                $changed[] = ['item_id' => $id, 'value' => $numeric ?? $text, 'verdict' => $verdict, 'note' => $note];
            }
            if ($changed !== []) {
                $this->invalidateSignatures($key);
                Execution::event($unit, $actor, 'inspection_items_recorded', ['step' => $step, 'cycle' => $cycle,
                    'action_id' => $actionId, 'items' => $changed], $station);
            }

            return $this->evaluateGate($card, $step, $cycle, [['kind' => InspectionDefinition::KIND, 'id' => $actionId, 'parameters' => $sheet]]);
        });
    }

    private function evaluateValue(array $item, mixed $value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return [null, null, 'pending'];
        }
        if ($item['type'] === 'numeric') {
            $decimal = InspectionDefinition::decimal($value, $item['precision']);
            $scaled = InspectionDefinition::scaled($decimal);
            $ok = (! isset($item['min']) || $scaled >= InspectionDefinition::scaled($item['min']))
                && (! isset($item['max']) || $scaled <= InspectionDefinition::scaled($item['max']));

            return [$decimal, null, $ok ? 'ok' : 'ng'];
        }
        if ($item['type'] === 'boolean') {
            Execution::require(is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true), 'Enter a boolean inspection value.');
            $ok = in_array($value, [true, 1, '1', 'true'], true);

            return [null, $ok ? 'true' : 'false', $ok ? 'ok' : 'ng'];
        }
        Execution::require(is_string($value) && mb_strlen($value) <= 2000, 'Enter a valid inspection text value.');
        if ($item['type'] === 'enum') {
            Execution::require(in_array($value, $item['options'], true), 'Select a configured inspection option.');
            $ok = in_array($value, $item['ok_values'], true);

            return [null, $value, $ok ? 'ok' : 'ng'];
        }

        return [null, trim($value), 'ok'];
    }

    public function item(array $sheet, string $id, bool $photo = false): array
    {
        $item = collect($sheet['items'])->firstWhere('id', $id);
        Execution::require($item !== null && (! $photo || $item['photo_policy'] !== 'none'),
            $photo ? 'Photos are unavailable for this inspection item.' : 'The inspection item is unavailable.');

        return $item;
    }

    public function uploadEvidence(SerialUnit $unit, int $step, int $cycle, string $actionId, string $itemId, UploadedFile $file, int $station, User $actor, string $source = 'web', bool $shiftSupport = false): object
    {
        $path = null;
        try {
            return DB::transaction(function () use ($unit, $step, $cycle, $actionId, $itemId, $file, $station, $actor, $source, $shiftSupport, &$path) {
                $unit = $this->lockUnit($unit->id, $actor, $shiftSupport);
                [, $sheet, $key] = $this->context($unit, $step, $cycle, $actionId, $station, $actor, $shiftSupport, photoItem: $itemId);
                $this->item($sheet, $itemId, photo: true);
                validator(['photo' => $file], ['photo' => self::PHOTO_RULE])->validate();
                Execution::require(function_exists('imagecreatefromstring'), 'Photo processing is unavailable on this server.');
                try {
                    $image = $this->images->sanitize($file->getRealPath());
                } catch (InvalidArgumentException $exception) {
                    throw ValidationException::withMessages(['photo' => $exception->getMessage()]);
                }
                $tenant = $unit->tenant_id ?? 0;
                $path = "inspection-evidence/{$tenant}/unit-{$unit->id}/step-{$step}-c{$cycle}/".Str::ulid().'.'.$image['extension'];
                Execution::require(Storage::disk('local')->put($path, $image['bytes']), 'The inspection photo could not be stored.');
                $sha = hash('sha256', $image['bytes']);
                $id = DB::table(self::EVIDENCE)->insertGetId([
                    ...$key, 'item_id' => $itemId, 'disk' => 'local', 'path' => $path, 'mime_type' => $image['mime'],
                    'size_bytes' => strlen($image['bytes']), 'sha256' => $sha,
                    'original_name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
                    'uploaded_by' => $actor->id, 'source' => $source, 'uploaded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->invalidateSignatures($key);
                Execution::event($unit, $actor, 'inspection_evidence_added', ['step' => $step, 'cycle' => $cycle, 'action_id' => $actionId,
                    'item_id' => $itemId, 'evidence_id' => $id, 'sha256' => $sha, 'source' => $source], $station);

                return $this->evidenceRows(DB::table(self::EVIDENCE)->where('id', $id))->first();
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
    }

    public function computeDigest(object $card, int $step, int $cycle, string $actionId): string
    {
        $key = ['card_id' => $card->id, 'step_no' => $step, 'cycle' => $cycle, 'action_id' => $actionId];
        $values = $this->active(self::RESULTS, $key)->orderBy('item_id')
            ->get(['item_id', 'numeric_value', 'text_value', 'note', 'verdict', 'recorded_by'])
            ->map(fn ($row) => [$row->item_id, $this->storedDecimal($row->numeric_value), $row->text_value, $row->note, $row->verdict, (int) $row->recorded_by])
            ->all();
        $photos = $this->active(self::EVIDENCE, $key)->orderBy('item_id')->orderBy('sha256')->get(['item_id', 'sha256'])
            ->map(fn ($row) => [$row->item_id, $row->sha256])->all();

        return hash('sha256', Execution::json([$values, $photos]));
    }

    public function latestRecordedAt(object $card, int $step, array $actionIds): ?string
    {
        $key = ['card_id' => $card->id, 'step_no' => $step, 'cycle' => Execution::stepCycle($card, $step)];
        $dates = [];
        foreach ([self::RESULTS => 'recorded_at', self::EVIDENCE => 'uploaded_at', self::SIGNATURES => 'signed_at'] as $table => $field) {
            $dates[] = $this->active($table, $key)->whereIn('action_id', $actionIds)->max($field);
        }

        return max($dates);
    }

    public function signInspection(SerialUnit $unit, int $step, int $cycle, string $actionId, string $role, int $station, User $actor, array $credentials = [], bool $shiftSupport = false): void
    {
        DB::transaction(function () use ($unit, $step, $cycle, $actionId, $role, $station, $actor, $credentials, $shiftSupport) {
            $unit = $this->lockUnit($unit->id, $actor, $shiftSupport);
            [$card, $sheet, $key] = $this->context($unit, $step, $cycle, $actionId, $station, $actor, $shiftSupport, mutual: $role === 'mutual');
            Execution::require(in_array($role, InspectionDefinition::roles($sheet), true), 'This inspection does not require that signature.');
            $gate = $this->evaluateGate($card, $step, $cycle, [['kind' => InspectionDefinition::KIND, 'id' => $actionId, 'parameters' => $sheet]]);
            Execution::require($gate['missing_items'] === [] && $gate['missing_photos'] === [], 'Complete the inspection values and required photos before signing.');
            $recorders = $this->active(self::RESULTS, $key)->where('verdict', '!=', 'pending')->distinct()->pluck('recorded_by')->map(fn ($id) => (int) $id)->all();
            $signer = $actor;
            $method = $credentials['quality_method'] ?? 'session';
            if ($role === 'self') {
                Execution::require($method === 'session' && $recorders === [$actor->id], 'The inspector who recorded the sheet must sign the self-check.');
            } else {
                $signer = $this->mutualSigner($unit, $card, $step, $sheet, $station, $actor, $method, $credentials, $shiftSupport);
                Execution::require($recorders !== [] && ! in_array($signer->id, $recorders, true), 'The mutual checker must be a different person from every recorder.');
            }
            $digest = $this->computeDigest($card, $step, $cycle, $actionId);
            $signature = $this->active(self::SIGNATURES, [...$key, 'role_type' => $role]);
            if ((clone $signature)->where(['signer_id' => $signer->id, 'payload_digest' => $digest])->exists()) {
                return;
            }
            $signature->update(['invalidated_at' => now(), 'updated_at' => now()]);
            DB::table(self::SIGNATURES)->insert([...$key, 'role_type' => $role,
                'role_label' => $sheet[$role.'_role'] ?? ($role === 'self' ? 'Self-check' : 'Mutual check'),
                'signer_id' => $signer->id, 'station_id' => $station, 'method' => $method, 'payload_digest' => $digest,
                'signed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            Execution::event($unit, $signer, 'inspection_signed', ['step' => $step, 'cycle' => $cycle, 'action_id' => $actionId,
                'role' => $role, 'digest' => $digest, 'method' => $method], $station);
        });
    }

    private function mutualSigner(SerialUnit $unit, object $card, int $stepNo, array $sheet, int $station, User $actor, string $method, array $credentials, bool $shiftSupport): User
    {
        $credential = $credentials['quality_credential'] ?? '';
        Execution::require(! $sheet['mutual_reauth'] || $method !== 'session', 'The mutual checker must reauthenticate.');
        $verifier = app(UnitQualitySignature::class);
        $signer = match ($method) {
            'session' => $actor,
            'badge' => $verifier->verifyBadge($actor, $credentials['badge_code'] ?? ''),
            'password', 'pin' => $verifier->verifyInspectionCredential($actor, (int) ($credentials['signer_id'] ?? $actor->id), $method, $credential),
            default => throw ValidationException::withMessages(['quality_method' => 'Select a supported signature method.']),
        };
        abort_unless($signer->isUserAccount() && ! $signer->force_password_change
            && (Execution::can($signer, Execution::QUALITY) || (isset($sheet['mutual_craft']) && Execution::can($signer, Execution::OPERATE))), 403);
        Execution::order($unit->work_order_id, $signer, lock: false, shiftSupport: $shiftSupport);
        $step = Execution::unitStep(Execution::plan($card->release_id), $stepNo);
        app(StationAssignments::class)->at($unit, $card, $step, $signer, $station, critical: true, shiftSupport: $shiftSupport, requireCraft: false);
        Execution::require(! isset($sheet['mutual_craft']) || StationCrafts::permitted($signer, ['craft_id' => $sheet['mutual_craft']], $station),
            'The mutual checker lacks the configured craft qualification.');

        return $signer;
    }

    public function evaluateGate(object $card, int $step, int $cycle, array $frozenActions): array
    {
        $gate = ['missing_items' => [], 'missing_photos' => [], 'ng_items' => [], 'missing_signatures' => [], 'stale_signatures' => []];
        foreach (self::sheets($frozenActions) as $action) {
            $this->evaluateSheet($card, $step, $cycle, $action, $gate);
        }
        $ready = ! array_filter($gate);
        $summary = match (true) {
            $ready => 'Inspection complete.',
            $gate['ng_items'] !== [] => 'Process inspection contains failed items.',
            $gate['missing_items'] !== [] => 'Required process inspection values are missing.',
            $gate['missing_photos'] !== [] => 'Required process inspection photos are missing.',
            default => 'Process inspection signatures are missing or stale.',
        };

        return ['ready' => $ready, ...$gate, 'summary' => $summary];
    }

    private function evaluateSheet(object $card, int $step, int $cycle, array $action, array &$gate): void
    {
        $actionId = $action['id'];
        $sheet = $action['parameters'];
        $key = ['card_id' => $card->id, 'step_no' => $step, 'cycle' => $cycle, 'action_id' => $actionId];
        $results = $this->active(self::RESULTS, $key)->pluck('verdict', 'item_id');
        $photos = $this->active(self::EVIDENCE, $key)->distinct()->pluck('item_id')->flip();
        foreach ($sheet['items'] as $item) {
            $id = $item['id'];
            $verdict = $results[$id] ?? 'pending';
            $reference = ['action_id' => $actionId, 'item_id' => $id];
            if ($item['required'] && $verdict === 'pending') {
                $gate['missing_items'][] = $reference;
            }
            if ($verdict === 'ng') {
                $gate['ng_items'][] = $reference;
            }
            if (($item['photo_policy'] === 'required' || ($item['photo_policy'] === 'required_on_ng' && $verdict === 'ng'))
                && ! isset($photos[$id])) {
                $gate['missing_photos'][] = $reference;
            }
        }
        $roles = InspectionDefinition::roles($sheet);
        if ($roles === []) {
            return;
        }
        $digest = $this->computeDigest($card, $step, $cycle, $actionId);
        $signatures = DB::table(self::SIGNATURES)->where($key)->orderByDesc('id')->get()->groupBy('role_type');
        foreach ($roles as $role) {
            $signature = $signatures->get($role)?->first();
            $reference = ['action_id' => $actionId, 'role_type' => $role];
            if (! $signature) {
                $gate['missing_signatures'][] = $reference;
            } elseif ($signature->invalidated_at || ! hash_equals($signature->payload_digest, $digest)) {
                $gate['stale_signatures'][] = $reference;
            }
        }
    }

    public function triggerNgHold(SerialUnit $unit, int $step, int $cycle, int $station, User $actor, bool $shiftSupport = false): int
    {
        return DB::transaction(function () use ($unit, $step, $cycle, $station, $actor, $shiftSupport) {
            $unit = $this->lockUnit($unit->id, $actor, $shiftSupport);
            Execution::authorize($actor, Execution::OPERATE);
            $card = Execution::card($unit);
            $existing = self::activeHold($card, $step, $cycle);
            if ($existing && Execution::stepCycle($card, $step) === $cycle) {
                $frozen = Execution::unitStep(Execution::plan($card->release_id), $step);
                app(StationAssignments::class)->at($unit, $card, $frozen, $actor, $station, shiftSupport: $shiftSupport);

                return $existing->id;
            }
            [$card, , $frozen] = app(UnitProductionService::class)->station($unit, $step, $station, $actor, shiftSupport: $shiftSupport);
            Execution::require(Execution::stepCycle($card, $step) === $cycle, 'The inspection cycle has changed.');
            $gate = $this->evaluateGate($card, $step, $cycle, StationActionSequence::actions($frozen));
            Execution::require($gate['ng_items'] !== [], 'The inspection has no failed items.');

            return app(UnitQualityService::class)->holdProcessInspection($unit, $card, $step, $cycle, $gate['ng_items'], $station, $actor);
        });
    }

    public static function activeHold(object $card, int $step, int $cycle): ?object
    {
        return Execution::holds($card)->where(['card_id' => $card->id, 'step_no' => $step,
            'kind' => self::HOLD_KIND, 'inspection_cycle' => $cycle])->first();
    }

    public function invalidateCycles(object $card, array $steps): void
    {
        foreach ([self::RESULTS, self::EVIDENCE, self::SIGNATURES] as $table) {
            DB::table($table)->where('card_id', $card->id)->whereIn('step_no', $steps)->whereNull('invalidated_at')
                ->update(['invalidated_at' => now(), 'updated_at' => now()]);
        }
        DB::table(MobilePhotoTokenService::TABLE)->where('card_id', $card->id)->whereIn('step_no', $steps)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    public function streamEvidence(int $id, User $actor, ?int $lineId = null): Response
    {
        abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY), 403);
        $evidence = DB::table(self::EVIDENCE)->where('tenant_id', $actor->tenant_id)->where('id', $id)->firstOrFail();
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($evidence->serial_unit_id);
        $order = Execution::order($unit->work_order_id, $actor, lock: false, shiftSupport: $lineId !== null);
        abort_if($lineId !== null && (int) $order->line_id !== $lineId, 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($evidence->path), 404);
        $bytes = $disk->get($evidence->path);
        abort_unless(is_string($bytes) && hash_equals($evidence->sha256, hash('sha256', $bytes)), 404);

        return response()->stream(fn () => print ($bytes), 200, [
            'Content-Type' => $evidence->mime_type,
            'Content-Disposition' => 'inline',
            'Content-Length' => strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function getSheetState(object $card, int $step, int $cycle): array
    {
        $frozen = Execution::unitStep(Execution::plan($card->release_id), $step);
        $sheets = self::sheets(StationActionSequence::actions($frozen));
        $history = [];
        if ($sheets !== []) {
            $cycles = DB::table(self::RESULTS)->where(['card_id' => $card->id, 'step_no' => $step])->where('cycle', '<', $cycle)->select('cycle')
                ->union(DB::table(self::EVIDENCE)->where(['card_id' => $card->id, 'step_no' => $step])->where('cycle', '<', $cycle)->select('cycle'))
                ->union(DB::table(self::SIGNATURES)->where(['card_id' => $card->id, 'step_no' => $step])->where('cycle', '<', $cycle)->select('cycle'))
                ->orderBy('cycle')->pluck('cycle');
            foreach ($cycles as $previous) {
                $history[] = $this->cycleState($card, $step, $previous, historical: true);
            }
        }

        return [...$this->cycleState($card, $step, $cycle), 'sheets' => $sheets,
            'gate' => $this->evaluateGate($card, $step, $cycle, $sheets), 'previous_cycles' => $history];
    }

    private function cycleState(object $card, int $step, int $cycle, bool $historical = false): array
    {
        $key = ['card_id' => $card->id, 'step_no' => $step, 'cycle' => $cycle];
        $query = fn ($table) => $historical ? DB::table($table)->where($key) : $this->active($table, $key);

        return ['cycle' => $cycle, 'items' => $query(self::RESULTS)->orderBy('action_id')->orderBy('item_id')->get(),
            'evidences' => $this->evidenceRows($query(self::EVIDENCE)),
            'signatures' => $query(self::SIGNATURES)->orderBy('id')->get()];
    }

    private function evidenceRows(Builder $query)
    {
        return $query->orderBy('id')->get(['id', 'action_id', 'item_id', 'mime_type', 'size_bytes', 'sha256', 'original_name',
            'uploaded_by', 'source', 'uploaded_at', 'invalidated_at']);
    }

    private function active(string $table, array $key): Builder
    {
        return DB::table($table)->where($key)->whereNull('invalidated_at');
    }

    private function invalidateSignatures(array $key): void
    {
        $this->active(self::SIGNATURES, $key)->update(['invalidated_at' => now(), 'updated_at' => now()]);
    }

    private function storedDecimal(mixed $value): ?string
    {
        return $value === null ? null : (is_string($value) ? InspectionDefinition::decimal($value, 6) : number_format($value, 6, '.', ''));
    }
}
