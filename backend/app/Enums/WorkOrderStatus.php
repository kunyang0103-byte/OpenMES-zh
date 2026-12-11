<?php

namespace App\Enums;

use App\Enums\Contracts\TransitionContract;

/**
 * Work order lifecycle states and their legal transition graph.
 *
 * REJECTED and CANCELLED are strictly irreversible terminal states.
 * DONE -> IN_PROGRESS is only permitted when no goods have been shipped/dispatched.
 */
enum WorkOrderStatus: string implements TransitionContract
{
    case Pending = 'PENDING';
    case Accepted = 'ACCEPTED';
    case InProgress = 'IN_PROGRESS';
    case Blocked = 'BLOCKED';
    case Paused = 'PAUSED';
    case ChangeHold = 'CHANGE_HOLD';
    case Done = 'DONE';
    case Rejected = 'REJECTED';
    case Cancelled = 'CANCELLED';

    /** @return list<self> */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Accepted, self::Rejected, self::Cancelled],
            self::Accepted => [self::InProgress, self::ChangeHold, self::Rejected, self::Cancelled],
            self::InProgress => [self::Paused, self::Blocked, self::ChangeHold, self::Done, self::Cancelled],
            self::Paused => [self::InProgress, self::ChangeHold, self::Cancelled],
            self::Blocked => [self::InProgress, self::Paused, self::ChangeHold, self::Cancelled],
            self::ChangeHold => [self::InProgress, self::Accepted, self::Paused, self::Cancelled],
            self::Done => [self::InProgress],
            self::Rejected, self::Cancelled => [],
        };
    }

    public function canTransitionTo(TransitionContract $target): bool
    {
        return $target instanceof self && in_array($target, $this->allowedNext(), true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Done, self::Rejected, self::Cancelled], true);
    }

    public function isIrreversibleTerminal(): bool
    {
        return in_array($this, [self::Rejected, self::Cancelled], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
