<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Resolution;

use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Tenancy\Authorization\TenantAccess;
use Glueful\Extensions\Tenancy\Context\TenantContext;
use Glueful\Extensions\Tenancy\Exceptions\TenantAccessDeniedException;
use Glueful\Extensions\Tenancy\Exceptions\TenantContextRequiredException;
use Glueful\Extensions\Tenancy\Exceptions\TenantNotFoundException;
use Glueful\Extensions\Tenancy\Models\Tenant;
use Glueful\Extensions\Tenancy\Models\TenantMembership;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves a tenant candidate from the request, then VALIDATES it before trusting it.
 *
 * This is the security boundary of the extension: a raw candidate (e.g. an X-Tenant-Id
 * header) is never authoritative on its own. The pipeline fails CLOSED —
 *
 *   - existence/active is checked BEFORE membership, so an unknown OR inactive tenant is a
 *     404 ({@see TenantNotFoundException}) and never leaks whether a tenant exists;
 *   - an authenticated principal who is not an active member (and has no bypass) gets a 403
 *     ({@see TenantAccessDeniedException});
 *   - a bypass-holding principal is marked 'forAnyTenant' and skips membership;
 *   - unauthenticated tenant selection fails closed by default.
 *
 * A request PINNED at authentication (a tenant-bound API key) takes none of those paths: its
 * tenant is already validated and set. The pipeline only re-checks that every selector names the
 * pinned tenant (else a 403 {@see BindingConflictException}), keeps the pin when no selector is
 * present (even on required routes), and never sets a bypass mode — not even for a
 * bypass-holding user, and not on membership-waiving profiles.
 */
final class TenantResolutionPipeline
{
    public function __construct(
        private ResolverChain $chain,
        private TenantAccess $access,
    ) {
    }

    /**
     * Resolve + validate the tenant and set {@see TenantContext}, or fail closed.
     *
     * @throws TenantNotFoundException     no candidate (when required) | unknown | inactive tenant
     * @throws TenantAccessDeniedException authenticated non-member without bypass
     * @throws BindingConflictException    pinned request whose selector names another tenant
     */
    public function resolve(
        Request $request,
        ApplicationContext $context,
        bool $required,
        ?ResolutionProfile $profile = null
    ): void {
        $tc = new TenantContext($context);

        if ($tc->isPinned()) {
            $this->confirmPin($request, $context, $tc, $profile);
            return;
        }

        $candidate = $profile === null
            ? $this->chain->resolve($request, $context)
            : $this->profileCandidate($request, $context, $profile);

        if ($candidate === null) {
            if ($required) {
                throw new TenantNotFoundException('No tenant resolved');
            }

            // Central/optional route — leave the context empty.
            return;
        }

        // Legacy/public candidates may be a stable uuid or a human-facing slug.
        $tenant = Tenant::query($context)->where('uuid', $candidate)->first();
        if ($tenant === null && !($profile?->uuidOnly ?? false)) {
            $tenant = Tenant::query($context)->where('slug', $candidate)->first();
        }
        if ($tenant === null) {
            throw new TenantNotFoundException('Unknown tenant');
        }

        // Inactive looks identical to nonexistent to a client (both 404).
        if (!$tenant->isActive()) {
            throw new TenantNotFoundException('Unknown tenant');
        }

        $userUuid = $request->attributes->get('auth.user.uuid');

        $requireAuthenticated = $profile?->requireAuthenticated
            ?? (bool) \config($context, 'tenancy.enforcement.require_authenticated', true);
        $requireMembership = $profile?->requireMembership ?? true;

        if ($userUuid === null) {
            if ($requireAuthenticated) {
                throw new TenantAccessDeniedException('Authentication is required to select a tenant');
            }

            $tc->setTenant($tenant);
            return;
        }

        if (!$requireMembership) {
            $tc->setTenant($tenant);
            return;
        }

        if ($this->access->canBypass($context, $userUuid)) {
            // Cross-tenant principal — allowed without a membership row.
            $tc->setBypass('forAnyTenant');
        } else {
            $membership = TenantMembership::query($context)
                ->where('tenant_uuid', $tenant->uuid)
                ->where('user_uuid', $userUuid)
                ->where('status', 'active')
                ->first();

            if ($membership === null) {
                throw new TenantAccessDeniedException('Not a member of this tenant');
            }
        }

        $tc->setTenant($tenant);
    }

    /**
     * A pinned request: the route's own candidate and every other selector must name the pinned
     * tenant (or be absent). Nothing is re-resolved and no bypass is ever set.
     *
     * @throws BindingConflictException       a selector names a different tenant
     * @throws TenantContextRequiredException the pin marker is set without a tenant (fail closed)
     */
    private function confirmPin(
        Request $request,
        ApplicationContext $context,
        TenantContext $tc,
        ?ResolutionProfile $profile
    ): void {
        $tenant = $tc->currentTenant();
        if ($tenant === null) {
            throw new TenantContextRequiredException('The request is pinned but has no tenant');
        }

        $candidate = $profile === null
            ? $this->chain->resolve($request, $context)
            : ResolverFactory::chainForNames($profile->resolvers)->resolve($request, $context);
        if ($candidate !== null && !TenantSelectors::names($tenant, $candidate)) {
            throw new BindingConflictException(TenantSelectors::CONFLICT_MESSAGE);
        }
        TenantSelectors::assertAgree($request, $context, $tenant, $profile);

        $tc->setBypass(null);
    }

    private function profileCandidate(
        Request $request,
        ApplicationContext $context,
        ResolutionProfile $profile
    ): ?string {
        if ($profile->conflictReject) {
            $header = ResolverFactory::resolver('header')?->resolve($request, $context);
            $jwt = ResolverFactory::resolver('jwt')?->resolve($request, $context);
            if ($header !== null && $header !== '' && $jwt !== null && $jwt !== '' && $header !== $jwt) {
                throw new TenantAccessDeniedException('Conflicting tenant selectors');
            }
        }

        return ResolverFactory::chainForNames($profile->resolvers)->resolve($request, $context);
    }
}
