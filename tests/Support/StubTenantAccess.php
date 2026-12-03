<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Tenancy\Authorization\TenantAccess;

/** A TenantAccess that grants (or denies) bypass regardless of the user. */
final class StubTenantAccess extends TenantAccess
{
    public function __construct(private readonly bool $grant)
    {
    }

    public function canBypass(ApplicationContext $context, ?string $userUuid): bool
    {
        return $this->grant && $userUuid !== null;
    }
}
