<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Exceptions;

/**
 * Thrown when code tries to leave the tenant a request is PINNED to — by a tenant-bound API key,
 * at authentication time — through a looser path: a bypass (`Tenancy::forAnyTenant()`,
 * `Tenancy::runAsSystem()`, the `withoutTenantScope()` / `forAnyTenant()` builder macros), acting
 * as another tenant (`Tenancy::runAsTenant()` with a different tenant), or iterating tenants.
 *
 * A pinned request stays inside its tenant for its whole life. Extends
 * {@see MissingTenantContextException}, so callers that already treat "no tenant context" as a
 * fail-closed error treat this the same way.
 */
final class TenantContextRequiredException extends MissingTenantContextException
{
}
