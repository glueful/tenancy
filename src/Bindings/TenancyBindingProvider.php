<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Bindings;

use Glueful\Auth\UserIdentity;
use Glueful\Bindings\Binding;
use Glueful\Bindings\Contracts\BindingProvider;
use Glueful\Bindings\Contracts\ValidatesBindingTargets;
use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\RequestLifecycle;
use Glueful\Extensions\Tenancy\Authorization\TenantAccess;
use Glueful\Extensions\Tenancy\Context\CurrentContext;
use Glueful\Extensions\Tenancy\Context\TenantContext;
use Glueful\Extensions\Tenancy\Enforcement\EnforcementState;
use Glueful\Extensions\Tenancy\Models\Tenant;
use Glueful\Extensions\Tenancy\Models\TenantMembership;
use Glueful\Extensions\Tenancy\Resolution\TenantSelectors;
use Symfony\Component\HttpFoundation\Request;

/**
 * Owns the `tenant` binding type: a tenant-bound API key acts as its user ONLY inside its tenant,
 * and a tenant-bound webhook subscription receives only events raised inside its tenant.
 *
 * Registered by the always-on control plane, so it stays registered when enforcement is off —
 * but it only {@see isEnforcing()} once the enforcement-gated TenancyServiceProvider has booted
 * its hooks ({@see EnforcementState}). While it isn't, the framework refuses every tenant-bound
 * key and refuses to create tenant-bound keys or subscriptions.
 *
 * {@see enforce()} PINS the request to the key's tenant at authentication time (before any route
 * middleware), all-or-nothing:
 *   1. the tenant exists and is active, else a refusal (generic 401);
 *   2. the key's user is an active member — a bypass-holding user skips THIS check only — else
 *      a refusal (generic 401);
 *   3. every selector the request carries names that tenant or none, else a 403 conflict;
 *   4. only then: tenant context + `tenancy.pinned_by = api_key` + the CurrentContext pointer.
 *
 * The pin then overrides every looser path (no bypass, no tenant switch, the `tenant` middleware
 * keeps it) until {@see release()} at the request boundary.
 *
 * {@see accepts()} gates CREATING a tenant-bound key or subscription (framework >= 1.106): only an
 * existing, active tenant may own one, whichever route, command or caller creates it.
 */
final class TenancyBindingProvider implements BindingProvider, ValidatesBindingTargets
{
    public const TYPE = 'tenant';
    public const PINNED_BY_API_KEY = 'api_key';

    public function __construct(private readonly ?TenantAccess $access = null)
    {
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function isEnforcing(ApplicationContext $context): bool
    {
        if (!$context->hasContainer()) {
            return false;
        }

        try {
            $container = $context->getContainer();
            if (!$container->has(EnforcementState::class)) {
                return false;
            }
            $state = $container->get(EnforcementState::class);
        } catch (\Throwable) {
            return false;
        }

        return $state instanceof EnforcementState && $state->isActive();
    }

    /**
     * Only an existing, active tenant may own a new bound key or subscription. The framework asks
     * this when one is created ({@see \Glueful\Bindings\BindingRegistry::accepts()}); enforce()
     * checks the same thing again on every request the key makes.
     */
    public function accepts(ApplicationContext $context, Binding $binding): bool
    {
        if ($binding->type !== self::TYPE) {
            return false;
        }

        return $this->activeTenant($context, $binding->id) !== null;
    }

    /**
     * @throws BindingRefusedException  unknown/inactive tenant, or the user may not act in it
     * @throws BindingConflictException a selector on the request names a different tenant
     */
    public function enforce(
        ApplicationContext $context,
        Request $request,
        Binding $binding,
        UserIdentity $user,
    ): void {
        if ($binding->type !== self::TYPE) {
            throw new BindingRefusedException(sprintf('Not a tenant binding: "%s"', $binding->type));
        }

        // 1. The tenant exists and is active.
        $tenant = $this->activeTenant($context, $binding->id);
        if ($tenant === null) {
            throw new BindingRefusedException('The bound tenant is unknown or inactive');
        }

        // 2. The key's user is an active member (re-checked on every request, so removing the
        //    member kills their bound keys). A bypass-holding user skips only this check.
        $userUuid = $user->uuid();
        if (!$this->isActiveMember($context, $tenant->uuid, $userUuid) && !$this->canBypass($context, $userUuid)) {
            throw new BindingRefusedException('The key\'s user is not a member of the bound tenant');
        }

        // 3. Every selector the request already carries must name the same tenant (or none).
        TenantSelectors::assertAgree($request, $context, $tenant);

        // 4. All checks passed: only now write request state.
        (new TenantContext($context))->pin($tenant, self::PINNED_BY_API_KEY);
        CurrentContext::set($context);
    }

    /**
     * Clear the tenancy request state (tenant, bypass mode, pin marker) and, when it points at
     * this context, the CurrentContext pointer. Idempotent.
     */
    public function release(ApplicationContext $context): void
    {
        (new TenantContext($context))->release();
        if (CurrentContext::get() === $context) {
            CurrentContext::clear();
        }
    }

    /**
     * `Binding('tenant', uuid)` whenever a tenant context is set — pinned or not, in a request
     * or in a job restored by PropagatesTenant — else null.
     */
    public function current(ApplicationContext $context): ?Binding
    {
        $uuid = (new TenantContext($context))->currentTenantUuid();

        return $uuid !== null && $uuid !== '' ? new Binding(self::TYPE, $uuid) : null;
    }

    /**
     * Release tenancy state at BOTH request boundaries: at the start (a long-running worker whose
     * previous request never reached terminate() can't carry a pinned tenant into the next one)
     * and at the end.
     */
    public function registerRequestCleanup(RequestLifecycle $lifecycle): void
    {
        $lifecycle->onBeginRequest(function (ApplicationContext $context): void {
            $this->release($context);
        });
        $lifecycle->onEndRequest(function (ApplicationContext $context): void {
            $this->release($context);
        });
    }

    private function activeTenant(ApplicationContext $context, string $uuid): ?Tenant
    {
        $tenant = Tenant::query($context)->where('uuid', $uuid)->first();

        return $tenant instanceof Tenant && $tenant->isActive() ? $tenant : null;
    }

    private function isActiveMember(ApplicationContext $context, string $tenantUuid, string $userUuid): bool
    {
        return TenantMembership::query($context)
            ->where('tenant_uuid', $tenantUuid)
            ->where('user_uuid', $userUuid)
            ->where('status', 'active')
            ->first() !== null;
    }

    /** The same bypass decision the resolution pipeline uses ({@see TenantAccess}). */
    private function canBypass(ApplicationContext $context, string $userUuid): bool
    {
        return $this->access($context)->canBypass($context, $userUuid);
    }

    private function access(ApplicationContext $context): TenantAccess
    {
        if ($this->access !== null) {
            return $this->access;
        }
        if ($context->hasContainer()) {
            $container = $context->getContainer();
            if ($container->has(TenantAccess::class)) {
                $access = $container->get(TenantAccess::class);
                if ($access instanceof TenantAccess) {
                    return $access;
                }
            }
        }

        return new TenantAccess();
    }
}
