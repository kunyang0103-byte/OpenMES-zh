<?php

namespace App\Models\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DowntimeReasonRelation extends BelongsTo
{
    public function addConstraints()
    {
        parent::addConstraints();

        if (static::$constraints) {
            $this->query->availableTo($this->child->tenant_id);
        }
    }

    public function getEager()
    {
        // Projected reason lists still need the scope key for eager matching.
        if ($this->query->getQuery()->columns !== null) {
            $this->query->addSelect('downtime_reasons.tenant_id as reason_scope');
        }

        return parent::getEager();
    }

    public function match(array $models, Collection $results, $relation)
    {
        foreach ($results as $reason) {
            $reason->makeHidden('reason_scope');
        }

        foreach (parent::match($models, $results, $relation) as $downtime) {
            $reason = $downtime->getRelation($relation);
            $reasonTenant = $reason?->getRawOriginal('reason_scope', $reason->getRawOriginal('tenant_id'));
            if ($reason !== null && (string) $reasonTenant !== (string) $downtime->tenant_id) {
                $downtime->setRelation($relation, null);
            }
        }

        return $models;
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        $reasonTenant = $query->qualifyColumn('tenant_id');
        $downtimeTenant = $parentQuery->qualifyColumn('tenant_id');

        return parent::getRelationExistenceQuery($query, $parentQuery, $columns)
            ->where(fn (Builder $scope) => $scope->whereColumn($reasonTenant, $downtimeTenant)
                ->orWhere(fn (Builder $standalone) => $standalone->whereNull($reasonTenant)->whereNull($downtimeTenant)));
    }
}
