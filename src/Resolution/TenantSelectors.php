<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Resolution;

use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Tenancy\Models\Tenant;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads EVERY tenant selector a request carries (not just the first one the chain would pick),
 * so a request pinned to a tenant can be checked against all of them.
 *
 * The selectors are the application's own resolvers ({@see ResolverFactory::selectorNames()}:
 * the configured chain plus every profile's resolvers) — the same code that resolves a tenant
 * on a normal request reads the candidates here, so the two can never disagree about what a
 * request selects.
 */
final class TenantSelectors
{
    public const CONFLICT_MESSAGE = 'Conflicting tenant selectors';

    /**
     * Every non-empty candidate the request carries, keyed by selector name.
     *
     * @return array<string, string>
     */
    public static function read(
        Request $request,
        ApplicationContext $context,
        ?ResolutionProfile $profile = null
    ): array {
        $candidates = [];
        foreach (ResolverFactory::selectorNames($context, $profile) as $name) {
            $candidate = ResolverFactory::resolver($name)?->resolve($request, $context);
            if ($candidate !== null && $candidate !== '') {
                $candidates[$name] = $candidate;
            }
        }

        return $candidates;
    }

    /**
     * Whether a candidate (a uuid or slug, as selectors carry) names `$tenant`.
     */
    public static function names(Tenant $tenant, string $candidate): bool
    {
        return $candidate === $tenant->uuid || $candidate === $tenant->slug;
    }

    /**
     * Throw unless every selector the request carries names `$tenant` (or it carries none).
     *
     * @throws BindingConflictException a selector names a different (or unknown) tenant — a 403
     */
    public static function assertAgree(
        Request $request,
        ApplicationContext $context,
        Tenant $tenant,
        ?ResolutionProfile $profile = null
    ): void {
        foreach (self::read($request, $context, $profile) as $candidate) {
            if (!self::names($tenant, $candidate)) {
                throw new BindingConflictException(self::CONFLICT_MESSAGE);
            }
        }
    }
}
