<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Tests\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Tenancy\Queue\PropagatesTenant;
use Glueful\Queue\Job;

/** A job that captures the current tenant when constructed (inside a request). */
final class TenantPropagatingJob extends Job
{
    use PropagatesTenant;

    /** @param array<string, mixed> $data */
    public function __construct(array $data = [], ?ApplicationContext $context = null)
    {
        parent::__construct($data, $context);
        $this->captureTenantContext($context);
    }

    public function handle(): void
    {
    }
}
