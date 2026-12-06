<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Tests\Integration\Bindings;

use Glueful\Auth\UserIdentity;
use Glueful\Bindings\Binding;
use Glueful\Bindings\BindingRegistry;
use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Database\Connection;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Extensions\Tenancy\Bindings\TenancyBindingProvider;
use Glueful\Extensions\Tenancy\Context\CurrentContext;
use Glueful\Extensions\Tenancy\Context\TenantContext;
use Glueful\Extensions\Tenancy\Enforcement\EnforcementState;
use Glueful\Extensions\Tenancy\Models\Tenant;
use Glueful\Extensions\Tenancy\Query\TenantTableRegistry;
use Glueful\Extensions\Tenancy\TenancyServiceProvider;
use Glueful\Extensions\Tenancy\Tests\Support\StubTenantAccess;
use Glueful\Extensions\Tenancy\Tests\Support\TenancyTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The `tenant` binding provider (design 2026-12-03 §5): readiness, enforce()'s ordered,
 * all-or-nothing checks, release() and current().
 */
final class TenancyBindingProviderTest extends TenancyTestCase
{
    private const USER = 'u-member0001';

    private Tenant $a;
    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeActiveTenant('acme');
        $this->b = $this->makeActiveTenant('globex');
        $this->makeMembership($this->a->uuid, self::USER);
    }

    protected function tearDown(): void
    {
        Connection::clearInsertHooks();
        Connection::clearTableHooks();
        QueryExecutor::clearQueryInterceptors();
        TenantTableRegistry::clear();
        CurrentContext::clear();
        parent::tearDown();
    }

    // ── Readiness ──

    public function test_type_is_tenant(): void
    {
        self::assertSame('tenant', (new TenancyBindingProvider())->type());
    }

    public function test_not_enforcing_when_the_enforcement_provider_is_not_loaded(): void
    {
        $provider = new TenancyBindingProvider();
        $registry = new BindingRegistry([$provider]);

        self::assertFalse($provider->isEnforcing($this->appContext()));
        self::assertFalse($registry->enforcing($this->appContext(), 'tenant'));
    }

    public function test_not_enforcing_until_the_enforcement_provider_has_booted(): void
    {
        $ctx = $this->appContext();
        $this->bindService(EnforcementState::class, new EnforcementState());
        $provider = new TenancyBindingProvider();

        self::assertFalse($provider->isEnforcing($ctx), 'registered, not yet booted');

        (new TenancyServiceProvider($ctx->getContainer()))->boot($ctx);

        self::assertTrue($provider->isEnforcing($ctx));
    }

    public function test_a_failed_enforcement_boot_leaves_it_not_enforcing(): void
    {
        $ctx = $this->appContext();
        $ctx->mergeConfigDefaults('tenancy', ['tables' => ['invoices', 123]]);
        $this->bindService(EnforcementState::class, new EnforcementState());

        try {
            (new TenancyServiceProvider($ctx->getContainer()))->boot($ctx);
            self::fail('a bad tenancy.tables config must fail the boot outside production');
        } catch (\InvalidArgumentException) {
        }

        self::assertFalse((new TenancyBindingProvider())->isEnforcing($ctx));
    }

    // ── enforce(): success ──

    public function test_a_member_is_pinned_to_the_bound_tenant(): void
    {
        $ctx = $this->appContext();

        $this->provider()->enforce($ctx, Request::create('/x'), $this->bindingFor($this->a), $this->user());

        $tc = new TenantContext($ctx);
        self::assertSame($this->a->uuid, $tc->currentTenantUuid());
        self::assertSame('api_key', $ctx->getRequestState('tenancy.pinned_by'));
        self::assertNull($tc->bypassMode());
        self::assertSame($ctx, CurrentContext::get(), 'DB-layer hooks see the pinned tenant');
        self::assertTrue($this->provider()->current($ctx)?->equals($this->bindingFor($this->a)) ?? false);
    }

    public function test_the_membership_check_uses_the_given_identity_not_a_request_attribute(): void
    {
        $ctx = $this->appContext();
        // A stray auth attribute naming a non-member must not matter: the identity is what counts.
        $request = Request::create('/x');
        $request->attributes->set('auth.user.uuid', 'u-stranger001');

        $this->provider()->enforce($ctx, $request, $this->bindingFor($this->a), $this->user());
        self::assertSame($this->a->uuid, (new TenantContext($ctx))->currentTenantUuid());

        (new TenantContext($ctx))->release();
        $request->attributes->set('auth.user.uuid', self::USER);
        $this->expectException(BindingRefusedException::class);
        $this->provider()->enforce($ctx, $request, $this->bindingFor($this->a), new UserIdentity('u-stranger001'));
    }

    public function test_selectors_naming_the_same_tenant_are_accepted(): void
    {
        $ctx = $this->appContext();
        $request = Request::create('/t/acme/orders');
        $request->headers->set('X-Tenant-Id', $this->a->uuid);
        $request->attributes->set('jwt.claims', ['tenant_id' => 'acme']);

        $this->provider()->enforce($ctx, $request, $this->bindingFor($this->a), $this->user());

        self::assertSame($this->a->uuid, (new TenantContext($ctx))->currentTenantUuid());
    }

    public function test_a_bypass_holder_skips_only_the_membership_check_and_gets_no_bypass_mode(): void
    {
        $ctx = $this->appContext();
        $admin = new UserIdentity('u-admin00001');
        $provider = new TenancyBindingProvider(new StubTenantAccess(true));

        $provider->enforce($ctx, Request::create('/x'), $this->bindingFor($this->b), $admin);

        $tc = new TenantContext($ctx);
        self::assertSame($this->b->uuid, $tc->currentTenantUuid());
        self::assertNull($tc->bypassMode(), 'a pinned bypass holder is never put in bypass mode');
        self::assertTrue($tc->isPinned());
    }

    // ── accepts(): who may own a new bound key or subscription ──

    public function test_accepts_only_an_existing_active_tenant(): void
    {
        $provider = new TenancyBindingProvider();
        $ctx = $this->appContext();

        self::assertTrue($provider->accepts($ctx, $this->bindingFor($this->a)));
        self::assertFalse($provider->accepts($ctx, new Binding('tenant', 'nope00000000')), 'unknown');
        self::assertFalse($provider->accepts($ctx, new Binding('seller', $this->a->uuid)), 'another type');

        $this->connection()->table('tenants')->where('uuid', $this->a->uuid)->update(['status' => 'suspended']);
        self::assertFalse($provider->accepts($ctx, $this->bindingFor($this->a)), 'inactive');
    }

    // ── enforce(): refusals and conflicts, nothing written ──

    public function test_an_unknown_tenant_is_refused(): void
    {
        $this->assertRefusedWithoutState(new Binding('tenant', 'nope00000000'), $this->user());
    }

    public function test_an_inactive_tenant_is_refused(): void
    {
        $this->connection()->table('tenants')->where('uuid', $this->a->uuid)->update(['status' => 'suspended']);

        $this->assertRefusedWithoutState($this->bindingFor($this->a), $this->user());
    }

    public function test_a_non_member_is_refused(): void
    {
        $this->assertRefusedWithoutState($this->bindingFor($this->b), $this->user());
    }

    public function test_a_revoked_membership_is_refused(): void
    {
        $this->connection()->table('tenant_memberships')
            ->where('tenant_uuid', $this->a->uuid)
            ->where('user_uuid', self::USER)
            ->update(['status' => 'removed']);

        $this->assertRefusedWithoutState($this->bindingFor($this->a), $this->user());
    }

    public function test_another_binding_type_is_refused(): void
    {
        $this->assertRefusedWithoutState(new Binding('seller', $this->a->uuid), $this->user());
    }

    /**
     * @return iterable<string, array{0: callable(Request): void}>
     */
    public static function conflictingSelectors(): iterable
    {
        yield 'header' => [static fn(Request $r) => $r->headers->set('X-Tenant-Id', 'globex')];
        yield 'jwt claim' => [static fn(Request $r) => $r->attributes->set('jwt.claims', ['tenant_id' => 'globex'])];
        yield 'query' => [static fn(Request $r) => $r->query->set('tenant_id', 'globex')];
        yield 'unknown tenant' => [static fn(Request $r) => $r->headers->set('X-Tenant-Id', 'nobody')];
    }

    /**
     * @dataProvider conflictingSelectors
     * @param callable(Request): void $select
     */
    public function test_a_selector_naming_another_tenant_is_a_conflict(callable $select): void
    {
        $ctx = $this->appContext();
        $request = Request::create('/x');
        $select($request);

        try {
            $this->provider()->enforce($ctx, $request, $this->bindingFor($this->a), $this->user());
            self::fail('expected a conflict');
        } catch (BindingConflictException $e) {
            self::assertSame(403, $e->getStatusCode());
            self::assertSame('Conflicting tenant selectors', $e->getMessage());
        }
        $this->assertNoTenancyState();
    }

    public function test_a_path_selector_naming_another_tenant_is_a_conflict(): void
    {
        $this->expectException(BindingConflictException::class);
        $this->provider()->enforce(
            $this->appContext(),
            Request::create('/t/globex/orders'),
            $this->bindingFor($this->a),
            $this->user()
        );
    }

    public function test_a_subdomain_selector_naming_another_tenant_is_a_conflict(): void
    {
        $this->appContext()->mergeConfigDefaults('tenancy', ['public_origin' => ['base_domain' => 'app.test']]);

        $this->expectException(BindingConflictException::class);
        $this->provider()->enforce(
            $this->appContext(),
            Request::create('https://globex.app.test/orders'),
            $this->bindingFor($this->a),
            $this->user()
        );
    }

    // ── release() / current() ──

    public function test_release_clears_only_tenancy_state_and_is_idempotent(): void
    {
        $ctx = $this->appContext();
        $ctx->setRequestState('other.key', 'kept');
        $provider = $this->provider();
        $provider->enforce($ctx, Request::create('/x'), $this->bindingFor($this->a), $this->user());

        $provider->release($ctx);
        $provider->release($ctx);

        $this->assertNoTenancyState();
        self::assertNull(CurrentContext::get());
        self::assertSame('kept', $ctx->getRequestState('other.key'));
    }

    public function test_current_reports_an_unpinned_tenant_context_too(): void
    {
        $ctx = $this->appContext();
        self::assertNull($this->provider()->current($ctx));

        (new TenantContext($ctx))->setTenant($this->b);

        self::assertTrue($this->provider()->current($ctx)?->equals($this->bindingFor($this->b)) ?? false);
    }

    // ── Harness ──

    private function provider(): TenancyBindingProvider
    {
        return new TenancyBindingProvider(new StubTenantAccess(false));
    }

    private function user(): UserIdentity
    {
        return new UserIdentity(self::USER);
    }

    private function bindingFor(Tenant $tenant): Binding
    {
        return new Binding('tenant', $tenant->uuid);
    }

    private function assertRefusedWithoutState(Binding $binding, UserIdentity $user): void
    {
        try {
            $this->provider()->enforce($this->appContext(), Request::create('/x'), $binding, $user);
            self::fail('expected a refusal');
        } catch (BindingRefusedException) {
        }
        $this->assertNoTenancyState();
    }

    private function assertNoTenancyState(): void
    {
        $ctx = $this->appContext();
        self::assertNull($ctx->getRequestState('tenancy.tenant'));
        self::assertNull($ctx->getRequestState('tenancy.bypass'));
        self::assertNull($ctx->getRequestState('tenancy.pinned_by'));
        self::assertNull($this->provider()->current($ctx));
    }
}
