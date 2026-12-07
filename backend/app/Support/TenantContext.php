<?php

namespace App\Support;

/**
 * Holds the current request's tenant id for headless (no logged-in user)
 * contexts — chiefly the ERP API, where requests authenticate with an API key
 * rather than a session/Sanctum user.
 *
 * The tenant-aware pieces (TenantScope global scope, HasTenant creating hook)
 * use this context when it is explicitly established, including a null tenant
 * for standalone installations. Other requests use the authenticated user.
 *
 * The container resets scoped bindings between request and job lifecycles.
 */
class TenantContext
{
    private ?int $tenantId = null;

    private bool $established = false;

    public function set(?int $tenantId): void
    {
        $this->tenantId = $tenantId;
        $this->established = true;
    }

    public function isEstablished(): bool
    {
        return $this->established;
    }

    public function id(): ?int
    {
        return $this->tenantId;
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->established = false;
    }

    public function within(?int $tenantId, callable $callback): mixed
    {
        $previous = $this->tenantId;
        $established = $this->established;
        $this->set($tenantId);

        try {
            return $callback();
        } finally {
            $this->tenantId = $previous;
            $this->established = $established;
        }
    }
}
