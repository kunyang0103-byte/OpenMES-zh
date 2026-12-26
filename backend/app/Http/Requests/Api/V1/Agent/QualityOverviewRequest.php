<?php

namespace App\Http\Requests\Api\V1\Agent;

use App\Http\Requests\Api\Mes\Execution\QualityAnalyticsRequest;

class QualityOverviewRequest extends QualityAnalyticsRequest
{
    // The original request keys its date defaults, line scope and range checks to the web route.
    public function routeIs(...$patterns): bool
    {
        return parent::routeIs(...$patterns)
            || (parent::routeIs('api.agent.quality-overview') && in_array('mes.execution.quality-analytics.overview', $patterns, true));
    }
}
