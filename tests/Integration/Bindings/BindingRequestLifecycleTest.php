<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Tests\Integration\Bindings;

use Glueful\Auth\UserIdentity;
use Glueful\Bindings\Binding;
use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Bootstrap\RequestLifecycle;
use Glueful\Extensions\Tenancy\Bindings\TenancyBindingProvider;
use Glueful\Extensions\Tenancy\Context\CurrentContext;
use Glueful\Extensions\Tenancy\Models\Tenant;
use Glueful\Extensions\Tenancy\TenancyControlPlaneProvider;
use Glueful\Extensions\Tenancy\Tests\Support\StubTenantAccess;
use Glueful\Extensions\Tenancy\Tests\Support\TenancyTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Request-boundary cleanup (design 2026-12-03 §5, §6 item 5c): after a bound request, the next
 * request on the same worker starts with no tenant state — whether the bound request succeeded,
 * threw, was refused at authentication, or never reached terminate(). The worker is simulated by
 * driving one RequestLifecycle's begin/end callbacks around each "request".
 */
final class BindingRequestLifecycleTest extends TenancyTestCase
{
    private const USER = 'u-member0001';

    private Tenant $a;
    private TenancyBindingProvider $provider;
    private RequestLifecycle $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeActiveTenant('acme');
        $this->makeMembership($this->a->uuid, self::USER);

        $this->provider = new TenancyBindingProvider(new StubTenantAccess(false));
        $this->lifecycle = new RequestLifecycle($this->appContext());
        $this->bindService(TenancyBindingProvider::class, $this->provider);
        $this->bindService(RequestLifecycle::class, $this->lifecycle);

        // The always-on control plane registers the cleanup (so it runs with enforcement off).
        (new TenancyControlPlaneProvider($this->appContext()->getContainer()))->boot($this->appContext());
    }

    protected function tearDown(): void
    {
        CurrentContext::clear();
        parent::tearDown();
    }

    public function test_a_successful_bound_request_leaves_nothing_for_the_next_one(): void
    {
        $this->lifecycle->beginRequest();
        $this->pin(Request::create('/x'));
        self::assertNotNull($this->provider->current($this->appContext()));
        $this->lifecycle->endRequest();
        self::assertNull(CurrentContext::get(), 'the end-of-request release drops the DB-hook pointer');

        $this->assertNextRequestStartsClean();
    }

    public function test_a_bound_request_that_threw_leaves_nothing_behind(): void
    {
        $this->lifecycle->beginRequest();
        $this->pin(Request::create('/x'));
        try {
            throw new \RuntimeException('500 in a controller');
        } catch (\RuntimeException) {
            // Application::handle() turns it into a response; the request then ends normally.
        }
        $this->lifecycle->endRequest();

        $this->assertNextRequestStartsClean();
    }

    public function test_a_conflicting_request_leaves_nothing_behind(): void
    {
        $this->lifecycle->beginRequest();
        $request = Request::create('/x');
        $request->headers->set('X-Tenant-Id', 'globex');
        try {
            $this->pin($request);
            self::fail('expected a conflict');
        } catch (BindingConflictException) {
        }
        $this->assertNoTenancyState();
        $this->lifecycle->endRequest();

        $this->assertNextRequestStartsClean();
    }

    public function test_a_request_refused_at_authentication_leaves_nothing_behind(): void
    {
        $this->lifecycle->beginRequest();
        try {
            $this->provider->enforce(
                $this->appContext(),
                Request::create('/x'),
                new Binding('tenant', $this->a->uuid),
                new UserIdentity('u-stranger001')
            );
            self::fail('expected a refusal');
        } catch (BindingRefusedException) {
        }
        $this->assertNoTenancyState();
        $this->lifecycle->endRequest();

        $this->assertNextRequestStartsClean();
    }

    public function test_a_request_that_never_reached_terminate_is_cleaned_at_the_next_begin(): void
    {
        $this->lifecycle->beginRequest();
        $this->pin(Request::create('/x'));
        // No endRequest(): a fatal error, or a host that skips terminate().

        $this->assertNextRequestStartsClean();
    }

    // ── Harness ──

    private function pin(Request $request): void
    {
        $this->provider->enforce(
            $this->appContext(),
            $request,
            new Binding('tenant', $this->a->uuid),
            new UserIdentity(self::USER)
        );
    }

    private function assertNextRequestStartsClean(): void
    {
        $this->lifecycle->beginRequest();
        $this->assertNoTenancyState();
        self::assertNull(CurrentContext::get());
    }

    private function assertNoTenancyState(): void
    {
        $ctx = $this->appContext();
        self::assertNull($ctx->getRequestState('tenancy.tenant'));
        self::assertNull($ctx->getRequestState('tenancy.bypass'));
        self::assertNull($ctx->getRequestState('tenancy.pinned_by'));
        self::assertNull($this->provider->current($ctx));
    }
}
