<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Enforcement;

/**
 * Whether tenant enforcement is ACTIVE in this application, as opposed to merely installed.
 *
 * Registered (as a shared container service) only by the enforcement-gated
 * {@see \Glueful\Extensions\Tenancy\TenancyServiceProvider}, and marked active by its boot() only
 * after the table hook, query guard and insert stamper have registered without error. So:
 *
 *  - enforcement provider not loaded  → no service in the container → not enforcing;
 *  - loaded, but its boot() failed    → service present, never marked → not enforcing;
 *  - loaded and booted                → active.
 *
 * Instance state on a container-owned service (not a static), so every booted application gets
 * its own answer and tests that boot many contexts don't leak it between them.
 */
final class EnforcementState
{
    private bool $active = false;

    public function markActive(): void
    {
        $this->active = true;
    }

    public function isActive(): bool
    {
        return $this->active;
    }
}
