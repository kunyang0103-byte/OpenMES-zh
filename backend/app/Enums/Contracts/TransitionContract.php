<?php

namespace App\Enums\Contracts;

interface TransitionContract
{
    /**
     * Determine whether transitioning from the current state to `$target` is permitted.
     */
    public function canTransitionTo(self $target): bool;
}
