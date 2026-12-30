<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use App\Services\Lot\LotPatternFormatter;
use App\Support\UnitSerialisation;
use App\Traits\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LotSequence extends Model
{
    use Auditable, HasFactory, HasTenant;
    use SoftDeletesWithAudit;

    public const RESET_PERIODS = ['none', 'yearly', 'monthly', 'daily', 'hourly'];

    /** Batch LOTs, serial numbers and production work order numbers. */
    public const PURPOSE_LOT = 'lot';

    public const PURPOSE_PROCESS_SERIAL = 'process_serial';

    public const PURPOSE_UNIT_SERIAL = 'unit_serial';

    public const PURPOSE_MATERIAL_SERIAL = 'material_serial';

    public const PURPOSE_WORK_ORDER = 'work_order';

    public const MATERIAL_PROJECT_ERROR = '原料核心件序列号规则不能使用 [project]，请移除项目号变量。';

    public const PURPOSES = [
        self::PURPOSE_LOT,
        self::PURPOSE_PROCESS_SERIAL,
        self::PURPOSE_UNIT_SERIAL,
        self::PURPOSE_MATERIAL_SERIAL,
        self::PURPOSE_WORK_ORDER,
    ];

    protected $fillable = [
        'name',
        'product_type_id',
        'material_id',
        'purpose',
        'prefix',
        'suffix',
        'pattern',
        'next_number',
        'pad_size',
        'year_prefix',
        'reset_period',
        'last_reset_key',
        'tenant_id',
    ];

    protected static function booted(): void
    {
        // Cover merged PATCH payloads and writes through the legacy sequence editors.
        static::saving(function (self $sequence) {
            if ($sequence->purpose === self::PURPOSE_MATERIAL_SERIAL && LotPatternFormatter::usesToken((string) $sequence->pattern, 'project')) {
                throw ValidationException::withMessages(['pattern' => self::MATERIAL_PROJECT_ERROR]);
            }
            if ($sequence->purpose === self::PURPOSE_WORK_ORDER || $sequence->reset_period === 'yearly') {
                $sequence->assertResetConfiguration();
            }
            $changedYear = $sequence->exists && $sequence->reset_period === 'yearly' && $sequence->isDirty('pattern')
                && LotPatternFormatter::resetsOnIsoYear((string) $sequence->getOriginal('pattern'))
                    !== LotPatternFormatter::resetsOnIsoYear((string) $sequence->pattern);
            if ($sequence->last_reset_key === null || ($sequence->exists && $sequence->isDirty('reset_period')) || $changedYear) {
                $sequence->last_reset_key = $sequence->currentResetKey();
            }
        });
    }

    /** Validate the effective configuration, including fields omitted from PATCH. */
    public function assertResetConfiguration(string $field = 'reset_period'): void
    {
        $period = $this->reset_period ?? 'none';
        $pattern = $this->pattern ?: (($this->year_prefix ?? true) ? '[year]' : '');
        if (! LotPatternFormatter::distinguishesPeriod($pattern, $period)) {
            throw ValidationException::withMessages([$field => '发号规则缺少能区分重置周期的日期或时间字段，会产生重复编号。请补充对应字段或关闭周期重置。']);
        }
    }

    protected function casts(): array
    {
        return [
            'next_number' => 'integer',
            'pad_size' => 'integer',
            'year_prefix' => 'boolean',
        ];
    }

    public function productType(): BelongsTo
    {
        return $this->belongsTo(ProductType::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    /**
     * Atomically generate the next LOT number.
     * Uses SELECT FOR UPDATE to prevent race conditions; when a reset period
     * is configured the counter restarts at 1 on period boundaries.
     */
    public function generateNext(?string $projectCode = null): string
    {
        return DB::transaction(function () use ($projectCode) {
            // Use the locked template as well as its counter if settings changed after lookup.
            $seq = self::where('tenant_id', $this->tenant_id)->lockForUpdate()->findOrFail($this->id);
            if ($seq->purpose !== ($this->purpose ?? self::PURPOSE_LOT)
                || $seq->product_type_id != $this->product_type_id || $seq->material_id != $this->material_id) {
                throw ValidationException::withMessages(['pattern' => '发号规则的适用范围已变更，请刷新后重试。']);
            }
            if (LotPatternFormatter::usesToken((string) $seq->pattern, 'project') && LotPatternFormatter::sanitizeProjectCode($projectCode) === null) {
                throw ValidationException::withMessages(['project' => ['当前发号规则包含 [project]，工单须先填写有效的 ERP 项目号（仅支持字母、数字及 ._-）后再发号。']]);
            }

            $at = now();
            $resetKey = $seq->currentResetKey($at);
            $number = ($resetKey !== null && $seq->last_reset_key !== null && $seq->last_reset_key !== $resetKey)
                ? 1
                : $seq->next_number;
            // A global WO rule uses the selected revision's product even after reloading the locked row.
            if ($seq->purpose === self::PURPOSE_WORK_ORDER && $seq->product_type_id === null && $this->relationLoaded('productType')) {
                $seq->setRelation('productType', $this->productType);
            }
            $candidate = $seq->formatLot($number, $projectCode, $at);
            $limit = match ($seq->purpose) {
                self::PURPOSE_LOT => 50,
                self::PURPOSE_WORK_ORDER => 100,
                default => UnitSerialisation::IDENTIFIER_MAX_LENGTH,
            };
            if (mb_strlen($candidate) > $limit) {
                throw ValidationException::withMessages(['pattern' => "生成的编号超过 {$limit} 个字符，请缩短发号模板或项目号。"]);
            }

            DB::table('lot_sequences')
                ->where('id', $this->id)
                ->update([
                    'next_number' => $number + 1,
                    'last_reset_key' => $resetKey,
                    'updated_at' => now(),
                ]);

            return $candidate;
        });
    }

    /**
     * Preview the next LOT number without incrementing.
     */
    public function previewNext(?string $projectCode = null, int $offset = 0): string
    {
        $at = now();
        $resetKey = $this->currentResetKey($at);
        $number = ($resetKey !== null && $this->last_reset_key !== null && $this->last_reset_key !== $resetKey)
            ? 1
            : $this->next_number;

        return $this->formatLot($number + $offset, $projectCode, $at);
    }

    /**
     * Period key for the configured reset_period, or null when reset is off.
     * E.g. daily → "2026-06-06", hourly → "2026-06-06-14".
     */
    public function currentResetKey(?CarbonInterface $at = null): ?string
    {
        $at ??= now();

        return match ($this->reset_period) {
            'yearly' => $at->format(LotPatternFormatter::resetsOnIsoYear((string) $this->pattern) ? 'o' : 'Y'),
            'monthly' => $at->format('Y-m'),
            'daily' => $at->format('Y-m-d'),
            'hourly' => $at->format('Y-m-d-H'),
            default => null,
        };
    }

    /**
     * Format a LOT number from sequence number.
     */
    private function formatLot(int $number, ?string $projectCode, CarbonInterface $at): string
    {
        // Pattern mode: token-based template (e.g. "test-[date]-[seq]-[hour]")
        if ($this->pattern) {
            return (new LotPatternFormatter)->format(
                $this->pattern,
                $number,
                $this->pad_size,
                LotPatternFormatter::usesToken($this->pattern, 'product') ? $this->productType?->code : null,
                $at,
                $projectCode,
            );
        }

        // Legacy mode: prefix [- year] - number [- suffix]
        $padded = str_pad($number, $this->pad_size, '0', STR_PAD_LEFT);

        $parts = [$this->prefix];

        if ($this->year_prefix) {
            $parts[] = $at->format('Y');
        }

        $parts[] = $padded;

        $lot = implode('-', $parts);

        if ($this->suffix) {
            $lot .= '-'.$this->suffix;
        }

        return $lot;
    }
}
