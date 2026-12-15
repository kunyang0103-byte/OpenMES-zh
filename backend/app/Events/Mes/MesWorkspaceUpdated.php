<?php

namespace App\Events\Mes;

use App\Sync\MesRealtimeBroadcaster;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Invalidate a workspace snapshot. Clients fetch its data through the authorized API. */
class MesWorkspaceUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public ?int $tenantId,
        public string $topic,
        public string $reason = 'updated',
        public ?int $entityId = null,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel(MesRealtimeBroadcaster::channelName($this->tenantId, $this->topic))];
    }

    public function broadcastAs(): string
    {
        return 'mes.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'topic' => $this->topic,
            'reason' => $this->reason,
            'entity_id' => $this->entityId,
            'at' => now()->toIso8601String(),
        ];
    }
}
