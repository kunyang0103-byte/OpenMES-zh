<?php

namespace App\Policies;

use App\Models\Attachment;
use App\Models\Batch;
use App\Models\Issue;
use App\Models\User;
use App\Models\WorkOrder;

class AttachmentPolicy
{
    public function viewAny(User $u): bool
    {
        return $u->hasAnyRole(['Admin', 'Supervisor', 'Operator']);
    }

    public function view(User $u, Attachment $a): bool
    {
        if ($u->tenant_id !== $a->tenant_id) {
            return false;
        }

        if ($u->hasAnyRole(['Admin', 'Supervisor'])) {
            return true;
        }

        if (! $u->hasRole('Operator')) {
            return false;
        }

        if ($a->uploaded_by_id === $u->id) {
            return true;
        }

        if ($a->entity_type === 'work_order') {
            $wo = WorkOrder::find($a->entity_id);

            return $wo !== null && $u->can('view', $wo);
        }

        if ($a->entity_type === 'batch') {
            $batch = Batch::with('workOrder')->find($a->entity_id);

            return $batch?->workOrder !== null && $u->can('view', $batch->workOrder);
        }

        if ($a->entity_type === 'issue') {
            $issue = Issue::with('workOrder')->find($a->entity_id);

            return $issue?->workOrder !== null && $u->can('view', $issue->workOrder);
        }

        return false;
    }

    public function create(User $u): bool
    {
        return $u->hasAnyRole(['Admin', 'Supervisor', 'Operator']);
    }

    public function delete(User $u, Attachment $a): bool
    {
        if ($u->tenant_id !== $a->tenant_id) {
            return false;
        }

        if ($u->hasAnyRole(['Admin', 'Supervisor'])) {
            return true;
        }

        return $u->hasRole('Operator') && $a->uploaded_by_id === $u->id;
    }
}
