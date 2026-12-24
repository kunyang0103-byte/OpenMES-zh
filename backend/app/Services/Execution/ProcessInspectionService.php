<?php

namespace App\Services\Execution;

use App\Models\Batch;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Media\ImageSanitizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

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

    public static function canTriggerNgHold(User $actor): bool
    {
        return $actor->isUserAccount()
            && ! $actor->force_password_change
            && (Execution::can($actor, Execution::QUALITY) || $actor->hasRole('Admin'));
    }

    /** Lock the unit (and optionally its order + batch, strictly in work_orders -> batches -> serial_units order). */
    public function lockUnit(int $id, User $actor, bool $shiftSupport = false, bool $lockOrder = false): SerialUnit
    {
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($id);
        Execution::order($unit->work_order_id, $actor, lock: $lockOrder, shiftSupport: $shiftSupport);
        if ($lockOrder && $unit->batch_id !== null) {
            Execution::lockForNoKeyUpdate(Batch::whereKey($unit->batch_id))->first();
        }

        return Execution::lockForNoKeyUpdate(SerialUnit::where('tenant_id', $actor->tenant_id))->findOrFail($id);
    }

    /** Resolve the sheet and current cycle exclusively from the frozen release. */
    public function context(SerialUnit $unit, int $stepNo, int $cycle, string $actionId, int $station, User $actor, bool $shiftSupport = false, bool $mutual = false, ?string $photoItem = null, ?string $independentRole = null, bool $allowQuality = false): array
    {
        abort_unless($actor->isUserAccount() && ! $actor->force_password_change && $actor->tenant_id === $unit->tenant_id, 403);
        $production = app(UnitProductionService::class);
        $card = Execution::card($unit);
        $held = $photoItem !== null ? self::activeHold($card, $stepNo, $cycle) : null;
        $qualityPhoto = $allowQuality && Execution::can($actor, Execution::QUALITY);
        if ($mutual || $held || $independentRole !== null || $qualityPhoto) {
            if ($independentRole !== null) {
                $allowed = match ($independentRole) {
                    'ipqc' => Execution::can($actor, Execution::QUALITY),
                    'supervisor' => Execution::can($actor, Execution::SUPERVISE),
                    default => false,
                };
                abort_unless($allowed, 403);
            } else {
                abort_unless(Execution::can($actor, Execution::OPERATE) || (($mutual || $allowQuality) && Execution::can($actor, Execution::QUALITY)), 403);
            }
            $plan = Execution::plan($card->release_id);
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            $step = Execution::readyStep($card, $plan, $stepNo);
            Execution::require($step !== null, __('The inspection operation is no longer available.'));
            app(StationAssignments::class)->at($unit, $card, $step, $actor, $station,
                shiftSupport: $shiftSupport, requireCraft: ! $mutual && $independentRole === null && ! $qualityPhoto,
                requireCertifications: $independentRole === null && ! $qualityPhoto
                    && ! ($mutual && (Execution::can($actor, Execution::QUALITY) || Execution::can($actor, Execution::FINAL))));
            if ($held) {
                $failures = collect(json_decode($held->inspection_failures, true, flags: JSON_THROW_ON_ERROR));
                Execution::require($failures->where('action_id', $actionId)->contains('item_id', $photoItem)
                    && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), __('This held inspection accepts photos for the failed items.'));
            } else {
                $production->assertAvailable($unit, $card, $plan, $step, $actor);
            }
        } else {
            [$card, , $step] = $production->station($unit, $stepNo, $station, $actor, shiftSupport: $shiftSupport);
        }
        Execution::require(Execution::stepCycle($card, $stepNo) === $cycle, __('The inspection cycle has changed.'));
        $action = collect(self::sheets(StationActionSequence::actions($step)))->firstWhere('id', $actionId);
        Execution::require($action !== null, __('The inspection sheet is unavailable for this operation.'));
        app(StationActionSequence::class)->assertReady($unit, $card, $step, InspectionDefinition::KIND, actionId: $actionId);
        $key = [
            'tenant_id' => $unit->tenant_id, 'card_id' => $card->id, 'serial_unit_id' => $unit->id,
            'step_no' => $stepNo, 'cycle' => $cycle, 'action_id' => $actionId,
        ];

        return [$card, $action['parameters'], $key];
    }

    public function recordItems(SerialUnit $unit, int $step, int $cycle, string $actionId, array $values, int $station, User $actor, bool $shiftSupport = false, string $inspectorRole = 'self'): array
    {
        Execution::require(in_array($inspectorRole, ['self', 'ipqc'], true), __('Select a supported inspector role.'));
        $ipqc = $inspectorRole === 'ipqc';

        return DB::transaction(function () use ($unit, $step, $cycle, $actionId, $values, $station, $actor, $shiftSupport, $inspectorRole, $ipqc) {
            $unit = $this->lockUnit($unit->id, $actor, $shiftSupport);
            [$card, $sheet, $key] = $this->context($unit, $step, $cycle, $actionId, $station, $actor, $shiftSupport,
                independentRole: $ipqc ? 'ipqc' : null);
            if (! $ipqc) {
                $frozen = Execution::unitStep(Execution::plan($card->release_id), $step);
                app(StepCrew::class)->assertStepCrewReady($unit, $card, $frozen, $actor, $shiftSupport);
            }
            // Only the terminal owner can submit self-inspection values during a handover.
            $canAdopt = $shiftSupport && ! $ipqc && in_array('self', InspectionDefinition::roles($sheet), true)
                && ! $this->active(self::SIGNATURES, [...$key, 'role_type' => 'self'])->exists();
            $changed = [];
            $ids = [];
            foreach ($values as $entry) {
                $id = $entry['item_id'];
                Execution::require(! isset($ids[$id]), __('Submit each inspection item only once.'));
                $ids[$id] = true;
                $item = $this->item($sheet, $id);
                [$numeric, $text, $verdict] = $this->evaluateValue($item, $entry['value'] ?? null);
                $note = $entry['note'] ?? null;
                $itemKey = [...$key, 'item_id' => $id];
                $location = [...$itemKey, 'inspector_role' => $inspectorRole];
                if ($ipqc) {
                    Execution::require($item['ipqc_verify'] ?? false, __('This inspection item does not require IPQC verification.'));
                    $self = $this->active(self::RESULTS, [...$itemKey, 'inspector_role' => 'self'])->where('verdict', '!=', 'pending')->first();
                    Execution::require($self !== null, __('Record the self-inspection value before IPQC verification.'));
                    abort_if((int) $self->recorded_by === $actor->id, 403, __('The IPQC verifier must differ from the self-inspection recorder.'));
                }
                $row = DB::table(self::RESULTS)->where($location)->first();
                $measurementChanged = ! $row || $row->invalidated_at !== null || $this->storedDecimal($row) !== $numeric || $row->text_value !== $text;
                $takeover = $canAdopt && ! $measurementChanged && $verdict !== 'pending'
                    && (int) $row->recorded_by !== $actor->id;
                if (! $measurementChanged && ! $takeover && $row->note === $note) {
                    continue;
                }
                $data = ['numeric_value' => $numeric, 'text_value' => $text, 'verdict' => $verdict, 'note' => $note,
                    'numeric_value_scaled' => $numeric === null ? null : InspectionDefinition::scaled($numeric),
                    'spec_min_inclusive' => $item['min_inclusive'] ?? true, 'spec_max_inclusive' => $item['max_inclusive'] ?? true,
                    'standard_text' => $item['standard'] ?? null, 'method_tool' => $item['method'] ?? null, 'category' => $item['category'] ?? null,
                    'invalidated_at' => null, 'updated_at' => now()];
                if ($measurementChanged || $takeover) {
                    $data += ['recorded_by' => $actor->id, 'recorded_at' => now()];
                    if (! $ipqc && ($item['ipqc_verify'] ?? false)) {
                        $this->active(self::RESULTS, [...$itemKey, 'inspector_role' => 'ipqc'])
                            ->update(['invalidated_at' => now(), 'updated_at' => now()]);
                    }
                }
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
                app(UnitQualityService::class)->reopenReleasedInspection($unit, $card, $step, $cycle, $actor);
                Execution::event($unit, $actor, 'inspection_items_recorded', ['step' => $step, 'cycle' => $cycle,
                    'action_id' => $actionId, 'items' => $changed, ...($ipqc ? ['inspector_role' => 'ipqc'] : [])], $station);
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
            $min = isset($item['min']) ? InspectionDefinition::scaled($item['min']) : null;
            $max = isset($item['max']) ? InspectionDefinition::scaled($item['max']) : null;
            $ok = ($min === null || $scaled > $min || ($scaled === $min && ($item['min_inclusive'] ?? true)))
                && ($max === null || $scaled < $max || ($scaled === $max && ($item['max_inclusive'] ?? true)));

            return [$decimal, null, $ok ? 'ok' : 'ng'];
        }
        if ($item['type'] === 'boolean') {
            Execution::require(is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false'], true), __('Enter a boolean inspection value.'));
            $ok = in_array($value, [true, 1, '1', 'true'], true);

            return [null, $ok ? 'true' : 'false', $ok ? 'ok' : 'ng'];
        }
        Execution::require(is_string($value) && mb_strlen($value) <= 2000, __('Enter a valid inspection text value.'));
        if ($item['type'] === 'enum') {
            Execution::require(in_array($value, $item['options'], true), __('Select a configured inspection option.'));
            $ok = in_array($value, $item['ok_values'], true);

            return [null, $value, $ok ? 'ok' : 'ng'];
        }

        return [null, trim($value), 'ok'];
    }

    public function item(array $sheet, string $id, bool $photo = false): array
    {
        $item = collect($sheet['items'])->firstWhere('id', $id);
        Execution::require($item !== null && (! $photo || $item['photo_policy'] !== 'none'),
            $photo ? __('Photos are unavailable for this inspection item.') : __('The inspection item is unavailable.'));

        return $item;
    }

    public function preparePhoto(mixed $file): InspectionPhotoUpload
    {
        validator(['photo' => $file], ['photo' => self::PHOTO_RULE])->validate();
        try {
            $image = $this->images->sanitize($file->getRealPath());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['photo' => $exception->getMessage()]);
        }

        return new InspectionPhotoUpload($image['bytes'], $image['mime'], $image['extension'],
            mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255));
    }

    public function uploadEvidence(SerialUnit $unit, int $step, int $cycle, string $actionId, string $itemId, InspectionPhotoUpload $photo, int $station, User $actor, string $source = 'web', bool $shiftSupport = false): object
    {
        return $photo->transaction(function () use ($unit, $step, $cycle, $actionId, $itemId, $photo, $station, $actor, $source, $shiftSupport) {
            $unit = $this->lockUnit($unit->id, $actor, $shiftSupport);
            [$card, $sheet, $key] = $this->context($unit, $step, $cycle, $actionId, $station, $actor, $shiftSupport, photoItem: $itemId, allowQuality: true);
            $this->item($sheet, $itemId, photo: true);
            $tenant = $unit->tenant_id ?? 0;
            $path = $photo->store("inspection-evidence/{$tenant}/unit-{$unit->id}/step-{$step}-c{$cycle}");
            $id = DB::table(self::EVIDENCE)->insertGetId([
                ...$key, 'item_id' => $itemId, 'disk' => 'local', 'path' => $path, 'mime_type' => $photo->mime,
                'size_bytes' => strlen($photo->bytes), 'sha256' => $photo->sha256, 'original_name' => $photo->originalName,
                'uploaded_by' => $actor->id, 'source' => $source, 'uploaded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->invalidateSignatures($key);
            app(UnitQualityService::class)->reopenReleasedInspection($unit, $card, $step, $cycle, $actor);
            Execution::event($unit, $actor, 'inspection_evidence_added', ['step' => $step, 'cycle' => $cycle, 'action_id' => $actionId,
                'item_id' => $itemId, 'evidence_id' => $id, 'sha256' => $photo->sha256, 'source' => $source], $station);

            return $this->evidenceRows(DB::table(self::EVIDENCE)->where('id', $id))->first();
        });
    }

    public function invalidateEvidence(SerialUnit $unit, int $step, int $cycle, string $actionId, string $itemId, int $evidenceId, string $reason, int $station, User $actor, bool $shiftSupport = false): void
    {
        DB::transaction(function () use ($unit, $step, $cycle, $actionId, $itemId, $evidenceId, $reason, $station, $actor, $shiftSupport) {
            $unit = $this->lockUnit($unit->id, $actor, $shiftSupport);
            [$card, , $key] = $this->context($unit, $step, $cycle, $actionId, $station, $actor, $shiftSupport, photoItem: $itemId, allowQuality: true);
            $query = DB::table(self::EVIDENCE)->where([...$key, 'id' => $evidenceId, 'item_id' => $itemId]);
            $evidence = (clone $query)->firstOrFail();
            if ($evidence->invalidated_at !== null) {
                return;
            }
            $query->update(['invalidated_at' => now(), 'updated_at' => now()]);
            $this->invalidateSignatures($key);
            app(UnitQualityService::class)->reopenReleasedInspection($unit, $card, $step, $cycle, $actor);
            Execution::event($unit, $actor, 'inspection_evidence_invalidated', ['step' => $step, 'cycle' => $cycle, 'action_id' => $actionId,
                'item_id' => $itemId, 'evidence_id' => $evidenceId, 'sha256' => $evidence->sha256, 'reason' => $reason], $station);
        });
    }

    public function computeDigest(object $card, int $step, int $cycle, string $actionId, bool $selfOnly = false): string
    {
        $key = ['card_id' => $card->id, 'step_no' => $step, 'cycle' => $cycle, 'action_id' => $actionId];
        $results = $this->active(self::RESULTS, $key)->orderBy('item_id')->orderBy('inspector_role')
            ->get(['item_id', 'numeric_value', 'numeric_value_scaled', 'text_value', 'note', 'verdict', 'recorded_by', 'inspector_role']);
        $evidence = $this->active(self::EVIDENCE, $key)->orderBy('item_id')->orderBy('sha256')->get(['item_id', 'sha256']);

        return $this->digestFromRows($results, $evidence, $selfOnly);
    }

    /** Rows must have the same database ordering as computeDigest, including within each sheet. */
    public function digestFromRows(Collection $results, Collection $evidence, bool $selfOnly = false): string
    {
        // Evidence belongs to the sheet. Only result rows carry an inspector role.
        if ($selfOnly) {
            $results = $results->whereStrict('inspector_role', 'self');
        }
        $values = $results->values()->map(fn ($row) => [
            $row->item_id, $this->storedDecimal($row), $row->text_value, $row->note, $row->verdict, (int) $row->recorded_by,
            ...($row->inspector_role === 'self' ? [] : [$row->inspector_role]),
        ])->all();
        $photos = $evidence->values()->map(fn ($row) => [$row->item_id, $row->sha256])->all();

        return hash('sha256', Execution::json([$values, $photos]));
    }

    public function sheetDigests(object $card, int $step, int $cycle, array $actions, bool $selfOnly = false): array
    {
        $digests = [];
        foreach (self::sheets($actions) as $action) {
            $digests[$action['id']] = $this->computeDigest($card, $step, $cycle, $action['id'], $selfOnly);
        }

        return $digests;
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

    public function signInspection(SerialUnit $unit, int $step, int $cycle, string $actionId, string $role, int $station, User $actor, array $credentials = [], bool $shiftSupport = false, ?StationTerminal $terminal = null): void
    {
        DB::transaction(function () use ($unit, $step, $cycle, $actionId, $role, $station, $actor, $credentials, $shiftSupport, $terminal) {
            $unit = $this->lockUnit($unit->id, $actor, $shiftSupport);
            [$card, $sheet, $key] = $this->context($unit, $step, $cycle, $actionId, $station, $actor, $shiftSupport,
                mutual: $role === 'mutual', independentRole: $role === 'supervisor' ? $role : null);
            Execution::require(in_array($role, InspectionDefinition::roles($sheet), true), __('This inspection does not require that signature.'));
            $selfRecorders = $this->requireCompleteSheet($card, $sheet, $key);
            $signer = $actor;
            $method = $credentials['quality_method'] ?? 'session';
            $digest = $this->computeDigest($card, $step, $cycle, $actionId);
            if ($role === 'self') {
                Execution::require($method === 'session' && $selfRecorders !== [] && in_array($actor->id, $selfRecorders, true), __('The inspector who recorded the sheet must sign the self-check.'));
            } elseif ($role === 'supervisor') {
                abort_if(isset($credentials['signer_id']) && (int) $credentials['signer_id'] !== $actor->id, 403);
                $verifier = app(UnitQualitySignature::class);
                $signer = match ($method) {
                    'session' => $actor,
                    'badge' => $verifier->verifyBadge($actor, $credentials['badge_code'] ?? ''),
                    'pin', 'password' => $verifier->verifyInspectionCredential($actor, $actor->id, $method, $credentials['quality_credential'] ?? ''),
                    default => throw ValidationException::withMessages(['quality_method' => __('Select a supported signature method.')]),
                };
                abort_unless($signer->id === $actor->id, 403);
                abort_if(in_array($signer->id, $selfRecorders, true), 403, __('The supervisor must differ from every self-inspection recorder.'));
                abort_if(in_array($signer->id, $this->activeSignerIds($key, 'mutual'), true), 403, __('The supervisor must differ from the mutual checker.'));
            } elseif ($terminal) {
                $signer = $this->terminalMutualSigner($unit, $card, $step, $sheet, $terminal, $actor, $credentials, $selfRecorders);
                app(UnitQualitySignature::class)->verifyTerminalInspection($terminal, $actor, $signer,
                    $this->mutualSubject($card, $step, $cycle, $actionId, $digest), $credentials);
            } else {
                $signer = $this->mutualSigner($unit, $card, $step, $sheet, $station, $actor, $method, $credentials, $shiftSupport);
            }
            if ($role === 'mutual') {
                $this->requireIndependentMutualSigner($signer, $key, $selfRecorders);
            }
            $badge = $role === 'mutual' ? UnitQualitySignature::badgeStamp($signer) : [];
            $signature = $this->active(self::SIGNATURES, [...$key, 'role_type' => $role]);
            if ((clone $signature)->where(['signer_id' => $signer->id, 'payload_digest' => $digest])->exists()) {
                return;
            }
            $signature->update(['invalidated_at' => now(), 'updated_at' => now()]);
            DB::table(self::SIGNATURES)->insert([...$key, ...$badge, 'role_type' => $role,
                'role_label' => $sheet[$role.'_role'] ?? match ($role) {
                    'self' => 'Self-check', 'mutual' => 'Mutual check', 'supervisor' => 'Supervisor',
                },
                'signer_id' => $signer->id, 'station_id' => $station, 'method' => $method, 'payload_digest' => $digest,
                'signed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            Execution::event($unit, $signer, 'inspection_signed', ['step' => $step, 'cycle' => $cycle, 'action_id' => $actionId,
                'role' => $role, 'digest' => $digest, 'method' => $method, ...$badge], $station);
        });
    }

    public function prepareTerminalMutualSignature(SerialUnit $unit, int $step, int $cycle, string $action, StationTerminal $terminal, User $actor, array $credentials): array
    {
        [$card, $sheet, $key] = $this->context($unit, $step, $cycle, $action, $terminal->workstation_id, $actor, shiftSupport: true, mutual: true);
        Execution::require(in_array('mutual', InspectionDefinition::roles($sheet), true), __('This inspection does not require a mutual signature.'));
        $selfRecorders = $this->requireCompleteSheet($card, $sheet, $key);
        $signer = $this->terminalMutualSigner($unit, $card, $step, $sheet, $terminal, $actor, $credentials, $selfRecorders);
        $this->requireIndependentMutualSigner($signer, $key, $selfRecorders);
        $subject = $this->mutualSubject($card, $step, $cycle, $action, $this->computeDigest($card, $step, $cycle, $action));

        return app(UnitQualitySignature::class)->prepareTerminalInspection($terminal, $actor, $signer, $subject);
    }

    private function requireCompleteSheet(object $card, array $sheet, array $key): array
    {
        $gate = $this->evaluateGate($card, $key['step_no'], $key['cycle'], [
            ['kind' => InspectionDefinition::KIND, 'id' => $key['action_id'], 'parameters' => $sheet],
        ]);
        Execution::require($gate['missing_items'] === [] && $gate['missing_ipqc_items'] === []
            && $gate['missing_photos'] === [] && $gate['invalid_evidence'] === [],
            __('Complete the inspection values and verify the photos before signing.'));

        return $this->selfRecorders($key);
    }

    private function selfRecorders(array $key): array
    {
        return $this->active(self::RESULTS, [...$key, 'inspector_role' => 'self'])->where('verdict', '!=', 'pending')
            ->distinct()->pluck('recorded_by')->map(fn ($id) => (int) $id)->all();
    }

    private function activeSignerIds(array $key, string $roleType): array
    {
        return $this->active(self::SIGNATURES, [...$key, 'role_type' => $roleType])
            ->pluck('signer_id')->map(fn ($id) => (int) $id)->all();
    }

    private function requireIndependentMutualSigner(User $signer, array $key, array $selfRecorders): void
    {
        Execution::require($selfRecorders !== [] && ! in_array($signer->id, $selfRecorders, true), __('The mutual checker must be a different person from every recorder.'));
        abort_if(in_array($signer->id, $this->activeSignerIds($key, 'supervisor'), true), 403, __('The mutual checker must differ from the supervisor.'));
    }

    public function authorizeTerminalMutualReplay(SerialUnit $unit, int $step, string $action, StationTerminal $terminal, User $actor, array $credentials): void
    {
        $card = Execution::card($unit);
        $frozen = Execution::unitStep(Execution::plan($card->release_id), $step);
        $sheet = collect(self::sheets(StationActionSequence::actions($frozen)))->firstWhere('id', $action);
        abort_unless($sheet && in_array('mutual', InspectionDefinition::roles($sheet['parameters']), true), 403);
        $key = ['card_id' => $card->id, 'step_no' => $step, 'cycle' => Execution::stepCycle($card, $step), 'action_id' => $action];
        $selfRecorders = $this->selfRecorders($key);
        $signer = $this->terminalMutualSigner($unit, $card, $step, $sheet['parameters'], $terminal, $actor, $credentials, $selfRecorders);
        $this->requireIndependentMutualSigner($signer, $key, $selfRecorders);
    }

    private function mutualSubject(object $card, int $step, int $cycle, string $action, string $digest): array
    {
        return ['unit' => $card->serial_unit_id, 'card' => $card->id, 'release' => $card->release_id,
            'step' => $step, 'cycle' => $cycle, 'action' => $action, 'role' => 'mutual', 'digest' => $digest];
    }

    private function terminalMutualSigner(SerialUnit $unit, object $card, int $step, array $sheet, StationTerminal $terminal, User $actor, array $credentials, array $selfRecorders = []): User
    {
        $signer = app(UnitQualitySignature::class)->verifyBadge($actor, $credentials['badge_code'] ?? '');
        abort_if(isset($credentials['signer_id']) && (int) $credentials['signer_id'] !== $signer->id, 403);
        abort_if($signer->id === $actor->id && in_array($actor->id, $selfRecorders, true), 403);
        $this->qualifyMutualSigner($unit, $card, $step, $sheet, $terminal->workstation_id, $signer, shiftSupport: true);

        return $signer;
    }

    private function mutualSigner(SerialUnit $unit, object $card, int $stepNo, array $sheet, int $station, User $actor, string $method, array $credentials, bool $shiftSupport): User
    {
        $credential = $credentials['quality_credential'] ?? '';
        Execution::require(! $sheet['mutual_reauth'] || $method !== 'session', __('The mutual checker must reauthenticate.'));
        $verifier = app(UnitQualitySignature::class);
        $signer = match ($method) {
            'session' => $actor,
            'badge' => $verifier->verifyBadge($actor, $credentials['badge_code'] ?? ''),
            'password', 'pin' => $verifier->verifyInspectionCredential($actor, (int) ($credentials['signer_id'] ?? $actor->id), $method, $credential),
            default => throw ValidationException::withMessages(['quality_method' => __('Select a supported signature method.')]),
        };
        $this->qualifyMutualSigner($unit, $card, $stepNo, $sheet, $station, $signer, $shiftSupport);

        return $signer;
    }

    private function qualifyMutualSigner(SerialUnit $unit, object $card, int $stepNo, array $sheet, int $station, User $signer, bool $shiftSupport): void
    {
        $isQuality = Execution::can($signer, Execution::QUALITY) || Execution::can($signer, Execution::FINAL);
        abort_unless($signer->isUserAccount() && ! $signer->force_password_change
            && ($isQuality || Execution::can($signer, Execution::OPERATE)), 403, __('You are not authorized to perform this action.'));
        Execution::order($unit->work_order_id, $signer, lock: false, shiftSupport: $shiftSupport);
        $step = Execution::unitStep(Execution::plan($card->release_id), $stepNo);
        app(StationAssignments::class)->at($unit, $card, $step, $signer, $station, critical: true,
            shiftSupport: $shiftSupport, requireCraft: false, requireCertifications: ! $isQuality);
        Execution::require(! isset($sheet['mutual_craft']) || StationCrafts::permitted($signer, ['craft_id' => $sheet['mutual_craft'], 'capability_id' => $step['capability_id'] ?? null], $station),
            __('The mutual checker lacks the configured craft qualification.'));
    }

    public function evaluateGate(object $card, int $step, int $cycle, array $frozenActions): array
    {
        $gate = ['missing_items' => [], 'missing_photos' => [], 'invalid_evidence' => [],
            'ng_items' => [], 'missing_ipqc_items' => [], 'ng_ipqc_items' => [], 'missing_signatures' => [], 'stale_signatures' => []];
        foreach (self::sheets($frozenActions) as $action) {
            $this->evaluateSheet($card, $step, $cycle, $action, $gate);
        }
        if ($gate['ng_items'] !== []) {
            $conceded = $this->concededFailures($card, $step, $cycle);
            $gate['ng_items'] = array_values(array_filter($gate['ng_items'],
                fn ($item) => ! in_array($item, $conceded, true)));
        }
        $ready = ! array_filter($gate);
        $summary = match (true) {
            $ready => __('Inspection complete.'),
            $gate['ng_ipqc_items'] !== [] => __('IPQC verification contains failed items.'),
            $gate['ng_items'] !== [] => __('Process inspection contains failed items.'),
            $gate['missing_items'] !== [] => __('Required process inspection values are missing.'),
            $gate['missing_ipqc_items'] !== [] => __('Required IPQC verification is missing.'),
            $gate['missing_photos'] !== [] => __('Required process inspection photos are missing.'),
            $gate['invalid_evidence'] !== [] => __('Active process inspection evidence could not be verified.'),
            default => __('Process inspection signatures are missing or stale.'),
        };

        return ['ready' => $ready, ...$gate, 'summary' => $summary];
    }

    private function concededFailures(object $card, int $step, int $cycle): array
    {
        $hold = DB::table('execution_holds')->where([
            'card_id' => $card->id, 'step_no' => $step, 'inspection_cycle' => $cycle,
            'kind' => self::HOLD_KIND, 'disposition_type' => 'concession',
        ])->whereNotNull('cleared_at')->latest('id')->first();
        if (! $hold) {
            return [];
        }
        $actions = StationActionSequence::actions(Execution::unitStep(Execution::plan($card->release_id), $step));
        $digest = $this->concessionDigest($hold, $cycle, $this->sheetDigests($card, $step, $cycle, $actions, selfOnly: true));
        $signed = DB::table('execution_signatures')->where([
            'action' => 'clear-hold', 'card_id' => $card->id, 'hold_id' => $hold->id, 'user_id' => $hold->concession_approved_by,
            'payload_digest' => $digest,
        ])->exists();

        return $signed ? json_decode($hold->inspection_failures, true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public function concessionDigest(object $hold, int $cycle, array $digests): string
    {
        return hash('sha256', Execution::json(['reason' => $hold->clear_reason, 'disposition' => 'concession',
            'concession_ref' => $hold->concession_ref, 'inspection_cycle' => $cycle, 'inspection_digests' => $digests]));
    }

    private function evaluateSheet(object $card, int $step, int $cycle, array $action, array &$gate): void
    {
        $actionId = $action['id'];
        $key = ['card_id' => $card->id, 'step_no' => $step, 'cycle' => $cycle, 'action_id' => $actionId];
        $results = $this->active(self::RESULTS, $key)->get(['inspector_role', 'item_id', 'verdict']);
        $photos = [];
        foreach ($this->active(self::EVIDENCE, $key)->orderBy('id')->get() as $evidence) {
            if ($file = $this->verifiedEvidence($evidence)) {
                fclose($file);
                $photos[$evidence->item_id] = true;
            } else {
                $gate['invalid_evidence'][] = ['action_id' => $actionId, 'item_id' => $evidence->item_id, 'evidence_id' => $evidence->id];
            }
        }
        $signed = InspectionDefinition::roles($action['parameters']) !== [];
        $digest = $signed ? $this->computeDigest($card, $step, $cycle, $actionId) : null;
        $signatures = $signed ? DB::table(self::SIGNATURES)->where($key)->orderByDesc('id')->get() : collect();
        foreach ($this->sheetChecks($action, $results, $photos, $signatures, $digest) as $field => $references) {
            array_push($gate[$field], ...$references);
        }
    }

    /** Shared by the verified production gate and the read-only queue projection. */
    public function sheetChecks(array $action, Collection $results, array $photos, Collection $signatures, ?string $digest): array
    {
        $actionId = $action['id'];
        $sheet = $action['parameters'];
        $gate = [];
        $self = $results->where('inspector_role', 'self')->pluck('verdict', 'item_id');
        $ipqc = $results->where('inspector_role', 'ipqc')->pluck('verdict', 'item_id');
        foreach ($sheet['items'] as $item) {
            $id = $item['id'];
            $verdict = $self[$id] ?? 'pending';
            $ipqcVerdict = $ipqc[$id] ?? 'pending';
            $reference = ['action_id' => $actionId, 'item_id' => $id];
            if ($item['required'] && $verdict === 'pending') {
                $gate['missing_items'][] = $reference;
            }
            if ($verdict === 'ng') {
                $gate['ng_items'][] = $reference;
            }
            if ($item['ipqc_verify'] ?? false) {
                if ($ipqcVerdict === 'ng') {
                    $gate['ng_ipqc_items'][] = [...$reference, 'inspector_role' => 'ipqc'];
                } elseif ($ipqcVerdict !== 'ok') {
                    $gate['missing_ipqc_items'][] = $reference;
                }
            }
            if (($item['photo_policy'] === 'required' || ($item['photo_policy'] === 'required_on_ng' && in_array('ng', [$verdict, $ipqcVerdict], true)))
                && ! isset($photos[$id])) {
                $gate['missing_photos'][] = $reference;
            }
        }
        foreach (InspectionDefinition::roles($sheet) as $role) {
            $signature = $signatures->firstWhere('role_type', $role);
            $reference = ['action_id' => $actionId, 'role_type' => $role];
            if (! $signature) {
                $gate['missing_signatures'][] = $reference;
            } elseif ($signature->invalidated_at || ! hash_equals($signature->payload_digest, $digest)) {
                $gate['stale_signatures'][] = $reference;
            }
        }

        return $gate;
    }

    public function triggerNgHold(SerialUnit $unit, int $step, int $cycle, int $station, User $actor, bool $shiftSupport = false, ?string $reason = null, ?int $defectCodeId = null): int
    {
        abort_unless(self::canTriggerNgHold($actor), 403, '仅质量员或系统管理员可执行过程检验 NG 冻结。');

        return DB::transaction(function () use ($unit, $step, $cycle, $station, $actor, $shiftSupport, $reason, $defectCodeId) {
            $unit = $this->lockUnit($unit->id, $actor, $shiftSupport);
            $card = Execution::card($unit);
            $existing = self::activeHold($card, $step, $cycle);
            if ($existing && Execution::stepCycle($card, $step) === $cycle) {
                $frozen = Execution::unitStep(Execution::plan($card->release_id), $step);
                app(StationAssignments::class)->at($unit, $card, $frozen, $actor, $station,
                    shiftSupport: $shiftSupport, requireCraft: false, requireCertifications: false);

                return $existing->id;
            }
            $plan = Execution::plan($card->release_id);
            app(UnitLabelService::class)->assertConfirmed($card, $plan);
            $frozen = Execution::readyStep($card, $plan, $step);
            Execution::require($frozen !== null, __('The inspection operation is no longer available.'));
            app(StationAssignments::class)->at($unit, $card, $frozen, $actor, $station,
                shiftSupport: $shiftSupport, requireCraft: false, requireCertifications: false);
            app(UnitProductionService::class)->assertAvailable($unit, $card, $plan, $frozen, $actor);
            Execution::require(Execution::stepCycle($card, $step) === $cycle, __('The inspection cycle has changed.'));
            $gate = $this->evaluateGate($card, $step, $cycle, StationActionSequence::actions($frozen));
            $failures = [...$gate['ng_items'], ...$gate['ng_ipqc_items']];
            Execution::require($failures !== [], '当前检验没有不合格项。');

            return app(UnitQualityService::class)->holdProcessInspection($unit, $card, $step, $cycle, $failures, $station, $actor, $reason, $defectCodeId);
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

    public function streamEvidence(int $id, User $actor, ?Workstation $station = null): Response
    {
        abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY)
            || Execution::can($actor, Execution::SUPERVISE)
            || (Execution::can($actor, Execution::FINAL) && $actor->can('view work orders')), 403);
        $evidence = DB::table(self::EVIDENCE)->where('tenant_id', $actor->tenant_id)->where('id', $id)->firstOrFail();
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($evidence->serial_unit_id);
        $order = Execution::order($unit->work_order_id, $actor, lock: false, shiftSupport: $station !== null);
        if ($station !== null) {
            abort_unless((int) $order->line_id === (int) $station->line_id, 404);
            $card = Execution::card($unit);
            abort_unless((int) $card->id === (int) $evidence->card_id, 404);
            $step = collect(Execution::unitSteps(Execution::plan($card->release_id)))->firstWhere('number', (int) $evidence->step_no);
            $assignments = app(StationAssignments::class);
            $cycle = (int) $evidence->cycle;
            abort_unless($step && $cycle > 0 && $cycle <= Execution::stepCycle($card, $step['number']), 404);
            $historical = $cycle < Execution::stepCycle($card, $step['number']);
            $actual = $historical && isset($step['stations'])
                ? DB::table('execution_station_claims')->where(['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => $cycle])->value('workstation_id')
                : $assignments->atCycle($card, $step, $cycle);
            abort_unless((int) $actual === $station->id, 404);
            try {
                $assignments->qualify($order, $step, $station->id, $actor, shiftSupport: true, requireCraft: false, requireCertifications: false);
            } catch (ValidationException) {
                abort(403, 'This station qualification is no longer valid.');
            }
        }
        $file = $this->verifiedEvidence($evidence);
        abort_unless(is_resource($file), 404);

        return response()->stream(function () use ($file) {
            try {
                fpassthru($file);
            } finally {
                fclose($file);
            }
        }, 200, [
            'Content-Type' => $evidence->mime_type,
            'Content-Disposition' => 'inline',
            'Content-Length' => $evidence->size_bytes,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @return resource|null */
    private function verifiedEvidence(object $evidence)
    {
        if ($evidence->disk !== 'local') {
            return null;
        }
        try {
            $file = Storage::disk('local')->readStream($evidence->path);
        } catch (\League\Flysystem\FilesystemException) {
            return null;
        }
        if (! is_resource($file)) {
            return null;
        }
        $hash = hash_init('sha256');
        if (hash_update_stream($hash, $file) !== (int) $evidence->size_bytes
            || ! hash_equals($evidence->sha256, hash_final($hash)) || ! rewind($file)) {
            fclose($file);

            return null;
        }

        return $file;
    }

    public function ipqcRecords(object $card, User $actor, bool $newestFirst = false): Collection
    {
        $query = DB::table('execution_ipqc')->where('card_id', $card->id);
        $records = ($newestFirst ? $query->orderByDesc('id') : $query->orderBy('step_no')->orderBy('cycle')->orderBy('id'))
            ->get(['id', 'step_no', 'cycle', 'passed', 'observations', 'inspector_id', 'created_at']);
        if ($records->isEmpty()) {
            return $records;
        }
        $names = User::where('tenant_id', $actor->tenant_id)->withTrashed()
            ->whereIn('id', $records->pluck('inspector_id')->unique())->pluck('name', 'id');

        return $records->map(fn ($row) => [
            'id' => $row->id, 'step_no' => (int) $row->step_no, 'cycle' => (int) $row->cycle, 'passed' => (bool) $row->passed,
            'observations' => $row->observations, 'inspector_id' => (int) $row->inspector_id,
            'inspector_name' => $names->get($row->inspector_id), 'created_at' => $row->created_at,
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

        $items = $query(self::RESULTS)->orderBy('action_id')->orderBy('item_id')->get()->map(function ($item) {
            $item->numeric_value = $this->storedDecimal($item);
            unset($item->numeric_value_scaled);

            return $item;
        });

        return ['cycle' => $cycle, 'items' => $items->where('inspector_role', 'self')->values(),
            'ipqc_items' => $items->where('inspector_role', 'ipqc')->values(),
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

    private function storedDecimal(object $row): ?string
    {
        if ($row->numeric_value_scaled !== null) {
            return InspectionDefinition::formatScaled((int) $row->numeric_value_scaled);
        }
        $value = $row->numeric_value;

        return $value === null ? null : (is_string($value) ? InspectionDefinition::decimal($value, 6) : number_format($value, 6, '.', ''));
    }
}
