<?php

namespace App\Services\Execution;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** One read of the IPQC facts for a station, a whole worklist, or a filtered queue. */
final class IpqcRequirement
{
    public const DAILY = '每日首件必检';

    public const REGULAR = '本台必检巡检';

    private array $daily = [];

    private array $accepted = [];

    public static function check(object $card, array $step, int $cycle, ?string $at = null): ?string
    {
        if (empty($step['ipqc_daily_first']) && ! self::sampled($card, $step)) {
            return null;
        }

        return self::load(collect([$card]), collect([$step]), $at)->reason($card, $step, $cycle);
    }

    private static function sampled(object $card, array $step): bool
    {
        $every = (int) ($step['ipqc_every'] ?? 0);

        return $every > 0 && ($card->ordinal - 1) % $every === 0;
    }

    public function reason(object $card, array $step, int $cycle): ?string
    {
        $number = $step['number'];
        if (! empty($step['ipqc_daily_first']) && ! isset($this->daily[$card->work_order_id][$number])) {
            return self::DAILY;
        }
        if (self::sampled($card, $step) && ! $this->accepted($card, $number, $cycle)) {
            return self::REGULAR;
        }

        return null;
    }

    public static function load(Collection $cards, Collection $steps, ?string $at = null): self
    {
        $facts = new self;
        $daily = $steps->where('ipqc_daily_first', true)->pluck('number')->unique();
        if ($daily->isNotEmpty()) {
            $facts->loadDaily($cards->pluck('work_order_id')->unique(), $daily, $at);
        }
        $regular = $steps->where('ipqc_every', '>', 0)->pluck('number')->unique();
        if ($regular->isNotEmpty()) {
            $facts->loadRegular($cards, $regular);
        }

        return $facts;
    }

    private function loadDaily(Collection $orders, Collection $steps, ?string $at): void
    {
        // These timestamp columns store Laravel's now() as local wall time without an offset.
        // Compute calendar boundaries in the factory zone before converting to the storage zone.
        $storage = date_default_timezone_get();
        $instant = $at === null ? CarbonImmutable::now($storage) : CarbonImmutable::parse($at, $storage);
        $day = $instant->setTimezone(config('app.timezone'))->startOfDay();
        $start = $day->setTimezone($storage);
        $end = $day->addDay()->setTimezone($storage);
        // Include other cards of the order even when a queue search selected only one serial.
        $rows = DB::table('execution_ipqc as i')->join('execution_cards as c', 'c.id', '=', 'i.card_id')
            ->whereIn('c.work_order_id', $orders)->whereIn('i.step_no', $steps)
            ->where('i.created_at', '>=', $start)->where('i.created_at', '<', $end)->where('i.created_at', '<=', $instant)
            ->where(fn ($q) => $q->where('i.passed', true)->orWhereExists(fn ($holds) => $holds->from('execution_holds as h')
                ->whereColumn('h.batch_id', 'c.batch_id')->whereColumn('h.step_no', 'i.step_no')
                ->whereColumn('h.inspection_cycle', 'i.cycle')
                ->where(fn ($scope) => $scope->whereNull('h.card_id')->orWhereColumn('h.card_id', 'c.id'))
                ->where(['h.kind' => 'ipqc', 'h.disposition_type' => 'concession'])
                ->whereColumn('h.cleared_at', '>=', 'i.created_at')->where('h.cleared_at', '<=', $instant)))
            ->distinct()->get(['c.work_order_id', 'i.step_no']);
        foreach ($rows as $row) {
            $this->daily[$row->work_order_id][$row->step_no] = true;
        }
    }

    private function loadRegular(Collection $cards, Collection $steps): void
    {
        $latest = DB::table('execution_ipqc')->whereIn('card_id', $cards->pluck('id'))->whereIn('step_no', $steps)
            ->groupBy('card_id', 'step_no', 'cycle')->selectRaw('max(id)');
        $records = DB::table('execution_ipqc')->whereIn('id', $latest)->get(['card_id', 'step_no', 'cycle', 'passed', 'created_at']);
        $holds = collect();
        if ($records->contains('passed', false)) {
            $holds = DB::table('execution_holds')->whereIn('batch_id', $cards->pluck('batch_id'))->where('kind', 'ipqc')
                ->whereIn('step_no', $steps)->latest('id')->get()->groupBy('batch_id');
        }
        $byId = $cards->keyBy('id');
        foreach ($records as $record) {
            $card = $byId[$record->card_id];
            $hold = $record->passed ? null : $holds->get($card->batch_id, collect())->first(fn ($h) => $h->step_no === $record->step_no
                && $h->inspection_cycle === $record->cycle && ($h->card_id === null || $h->card_id === $card->id));
            $this->accepted[$card->id][$record->step_no][$record->cycle] = $record->passed
                || ($hold?->disposition_type === 'concession' && $hold->cleared_at >= $record->created_at);
        }
    }

    public static function acceptedForCycle(object $card, int $step, int $cycle): bool
    {
        $facts = new self;
        $facts->loadRegular(collect([$card]), collect([$step]));

        return $facts->accepted($card, $step, $cycle);
    }

    private function accepted(object $card, int $step, int $cycle): bool
    {
        return ! empty($this->accepted[$card->id][$step][$cycle]);
    }
}
