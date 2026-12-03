<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Context;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Tenancy\Models\Tenant;

/**
 * Request-scoped holder for the currently active tenant and bypass mode.
 *
 * State lives in {@see ApplicationContext::requestState} (NOT a static/singleton), so it is
 * naturally isolated per request and reset with the rest of the request state. Three keys are
 * used: 'tenancy.tenant' (the current {@see Tenant}), 'tenancy.bypass' (a bypass-mode string
 * consumed by enforcement) and 'tenancy.pinned_by' (set when a bound credential, e.g. a
 * tenant-bound API key, pinned the request to its tenant at authentication time).
 *
 * A PINNED request is confined to its tenant for the rest of the request: no bypass mode is
 * honored, the tenant can't be switched, and {@see clearUnlessPinned()} (used by the `tenant`
 * middleware) leaves the pin in place. Only {@see release()} removes it, at the request boundary.
 */
final class TenantContext
{
    public const KEY_TENANT = 'tenancy.tenant';
    public const KEY_BYPASS = 'tenancy.bypass';
    public const KEY_PINNED_BY = 'tenancy.pinned_by';

    public function __construct(private readonly ApplicationContext $context)
    {
    }

    /**
     * Set the currently active tenant.
     */
    public function setTenant(Tenant $tenant): void
    {
        $this->context->setRequestState(self::KEY_TENANT, $tenant);
    }

    /**
     * The currently active tenant, or null when none is set.
     */
    public function currentTenant(): ?Tenant
    {
        $tenant = $this->context->getRequestState(self::KEY_TENANT);

        return $tenant instanceof Tenant ? $tenant : null;
    }

    /**
     * The uuid of the currently active tenant, or null when none is set.
     */
    public function currentTenantUuid(): ?string
    {
        return $this->currentTenant()?->uuid;
    }

    /**
     * Whether a tenant is currently active.
     */
    public function hasTenant(): bool
    {
        return $this->currentTenant() !== null;
    }

    /**
     * Set (or clear, with null) the bypass mode.
     */
    public function setBypass(?string $mode): void
    {
        $this->context->setRequestState(self::KEY_BYPASS, $mode);
    }

    /**
     * The current bypass mode, or null when not bypassing.
     */
    public function bypassMode(): ?string
    {
        $mode = $this->context->getRequestState(self::KEY_BYPASS);

        return is_string($mode) ? $mode : null;
    }

    /**
     * Clear both the active tenant and the bypass mode.
     *
     * Only the two tenancy keys are nulled — this intentionally does NOT call
     * resetRequestState(), which would wipe unrelated request state.
     */
    public function clear(): void
    {
        $this->context->setRequestState(self::KEY_TENANT, null);
        $this->context->setRequestState(self::KEY_BYPASS, null);
    }

    /**
     * Pin the request to $tenant: set it as the active tenant, drop any bypass, and mark the
     * request pinned by $pinnedBy (e.g. 'api_key'). Callers validate everything first.
     */
    public function pin(Tenant $tenant, string $pinnedBy): void
    {
        $this->context->setRequestState(self::KEY_TENANT, $tenant);
        $this->context->setRequestState(self::KEY_BYPASS, null);
        $this->context->setRequestState(self::KEY_PINNED_BY, $pinnedBy);
    }

    /**
     * What pinned this request to its tenant (e.g. 'api_key'), or null when it is not pinned.
     */
    public function pinnedBy(): ?string
    {
        return self::pinnedByIn($this->context);
    }

    /**
     * Whether this request is pinned to its tenant.
     */
    public function isPinned(): bool
    {
        return $this->pinnedBy() !== null;
    }

    /**
     * Clear the tenant and bypass mode unless the request is pinned. A pinned request keeps its
     * tenant and marker (only the bypass mode is dropped, which a pinned request never has).
     */
    public function clearUnlessPinned(): void
    {
        if ($this->isPinned()) {
            $this->context->setRequestState(self::KEY_BYPASS, null);
            return;
        }

        $this->clear();
    }

    /**
     * Clear every tenancy key this class owns, the pin included. Used at the request boundary.
     */
    public function release(): void
    {
        $this->clear();
        $this->context->setRequestState(self::KEY_PINNED_BY, null);
    }

    /**
     * What pinned the given context's request to its tenant, or null when it is not pinned.
     */
    public static function pinnedByIn(ApplicationContext $context): ?string
    {
        $pinnedBy = $context->getRequestState(self::KEY_PINNED_BY);

        return is_string($pinnedBy) && $pinnedBy !== '' ? $pinnedBy : null;
    }

    /**
     * Whether a bypass mode is in effect for the given context. A pinned request never
     * bypasses: a bypass mode written into it anyway (by any path) is ignored, so scoping still
     * applies to the pinned tenant.
     */
    public static function bypassActiveIn(ApplicationContext $context): bool
    {
        return $context->getRequestState(self::KEY_BYPASS) !== null && self::pinnedByIn($context) === null;
    }
}
