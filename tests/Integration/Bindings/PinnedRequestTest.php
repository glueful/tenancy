<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Tests\Integration\Bindings;

use Glueful\Auth\UserIdentity;
use Glueful\Bindings\Binding;
use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Extensions\Contracts\Tenancy\FullTenantResolutionReadiness;
use Glueful\Extensions\Tenancy\Bindings\TenancyBindingProvider;
use Glueful\Extensions\Tenancy\Bridge\ContractTenantRunner;
use Glueful\Extensions\Tenancy\Bypass\Tenancy;
use Glueful\Extensions\Tenancy\Context\CurrentContext;
use Glueful\Extensions\Tenancy\Context\TenantContext;
use Glueful\Extensions\Tenancy\Exceptions\TenantContextRequiredException;
use Glueful\Extensions\Tenancy\Http\TenantMiddleware;
use Glueful\Extensions\Tenancy\Models\Tenant;
use Glueful\Extensions\Tenancy\Query\TenantTableRegistry;
use Glueful\Extensions\Tenancy\Resolution\ResolutionProfile;
use Glueful\Extensions\Tenancy\Resolution\ResolverFactory;
use Glueful\Extensions\Tenancy\Resolution\TenantResolutionPipeline;
use Glueful\Extensions\Tenancy\Scheduling\ForEachTenant;
use Glueful\Extensions\Tenancy\TenancyServiceProvider;
use Glueful\Extensions\Tenancy\Tests\Support\Project;
use Glueful\Extensions\Tenancy\Tests\Support\StubTenantAccess;
use Glueful\Extensions\Tenancy\Tests\Support\TenancyTestCase;
use Glueful\Helpers\Utils;
use Glueful\Http\Response;
use Symfony\Component\HttpFoundation\Request;

/**
 * A request pinned to tenant A by a tenant-bound API key (design 2026-12-03 §5, §6 items 1, 3
 * and 4): confined to A on every route kind, never in bypass mode, and unable to leave A.
 *
 * The pinning user here holds the bypass permission throughout, so every test also proves the
 * pin wins over a privileged principal.
 */
final class PinnedRequestTest extends TenancyTestCase
{
    private const ADMIN = 'u-admin00001';

    private Tenant $a;
    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection()->getSchemaBuilder()->createTable('projects', function ($table) {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->string('uuid', 12);
            $table->string('tenant_uuid', 12);
            $table->string('name', 255);
        });

        $this->a = $this->makeActiveTenant('acme');
        $this->b = $this->makeActiveTenant('globex');
        foreach ([$this->a, $this->b] as $tenant) {
            $this->connection()->table('projects')->insert([
                'uuid' => Utils::generateNanoID(12),
                'tenant_uuid' => $tenant->uuid,
                'name' => $tenant->slug . '-project',
            ]);
        }

        // Bypass holder, member of nothing: allowed in only because bypass skips membership.
        (new TenancyBindingProvider(new StubTenantAccess(true)))->enforce(
            $this->appContext(),
            Request::create('/x'),
            new Binding('tenant', $this->a->uuid),
            new UserIdentity(self::ADMIN)
        );
    }

    protected function tearDown(): void
    {
        Connection::clearTableHooks();
        CurrentContext::clear();
        TenantTableRegistry::clear();
        parent::tearDown();
    }

    // ── Data confinement (item 3) ──

    public function test_a_pinned_bypass_holder_reads_only_the_pinned_tenants_rows(): void
    {
        $rows = Project::query($this->appContext())->get();

        self::assertSame(['acme-project'], array_values(array_map(
            static fn(Project $p): string => $p->name,
            $rows->all()
        )));
    }

    public function test_a_bypass_mode_written_into_a_pinned_request_is_ignored(): void
    {
        TenantTableRegistry::register('projects');
        TenancyServiceProvider::registerTableHook();
        $this->appContext()->setRequestState('tenancy.bypass', 'forAnyTenant');

        self::assertCount(1, Project::query($this->appContext())->get());
        self::assertCount(1, $this->connection()->table('projects')->get(), 'the table hook still scopes');
    }

    public function test_without_tenant_scope_throws_in_a_pinned_request(): void
    {
        $this->expectException(TenantContextRequiredException::class);
        Project::withoutTenantScope($this->appContext())->get();
    }

    public function test_the_for_any_tenant_builder_macro_throws_in_a_pinned_request(): void
    {
        $this->expectException(TenantContextRequiredException::class);
        Project::query($this->appContext())->forAnyTenant()->get();
    }

    public function test_tenancy_for_any_tenant_throws_even_for_a_bypass_holder(): void
    {
        $this->appContext()->setRequestState('tenancy.user_uuid', self::ADMIN);

        $this->expectException(TenantContextRequiredException::class);
        Tenancy::forAnyTenant(static fn() => null, true, new StubTenantAccess(true));
    }

    public function test_tenancy_run_as_system_runs_as_the_pinned_tenant(): void
    {
        $seen = Tenancy::runAsSystem(fn() => [
            $this->tc()->currentTenantUuid(),
            $this->tc()->bypassMode(),
            array_column(Project::query($this->appContext())->get()->toArray(), 'tenant_uuid'),
        ]);

        self::assertSame([$this->a->uuid, null, [$this->a->uuid]], $seen);
        $this->assertStillPinnedToA();
    }

    public function test_run_as_system_through_the_contract_runner_stays_on_the_pinned_tenant(): void
    {
        $runner = new ContractTenantRunner($this->appContext());

        $count = $runner->runAsSystem(fn() => count(Project::query($this->appContext())->get()));

        self::assertSame(1, $count, 'only the pinned tenant\'s row is visible');
        $this->assertStillPinnedToA();
    }

    public function test_run_as_system_in_a_pinned_request_cannot_be_widened_from_inside(): void
    {
        $this->expectException(TenantContextRequiredException::class);
        Tenancy::runAsSystem(static fn() => Tenancy::forAnyTenant(static fn() => null, false));
    }

    public function test_run_as_tenant_is_allowed_for_the_pinned_tenant_only(): void
    {
        $seen = Tenancy::runAsTenant($this->a->uuid, fn() => $this->tc()->currentTenantUuid());
        self::assertSame($this->a->uuid, $seen);
        self::assertTrue((new TenantContext($this->appContext()))->isPinned(), 'still pinned afterwards');

        $this->expectException(TenantContextRequiredException::class);
        Tenancy::runAsTenant($this->b, static fn() => null);
    }

    public function test_the_contract_runner_and_tenant_iteration_cannot_leave_the_pin(): void
    {
        $runner = new ContractTenantRunner($this->appContext());

        try {
            $runner->runAsTenant($this->b->uuid, static fn() => null);
            self::fail('runAsTenant(other) must throw in a pinned request');
        } catch (TenantContextRequiredException) {
        }

        $this->expectException(TenantContextRequiredException::class);
        ForEachTenant::run($this->appContext(), static fn() => null);
    }

    // ── Every route kind (item 4) ──

    public function test_a_route_with_no_tenant_middleware_runs_as_the_pinned_tenant(): void
    {
        // Authentication alone pinned it: nothing else ran.
        self::assertSame($this->a->uuid, $this->tc()->currentTenantUuid());
        self::assertSame($this->appContext(), CurrentContext::get());
    }

    public function test_a_required_route_without_a_selector_keeps_the_pin(): void
    {
        $seen = $this->runMiddleware(Request::create('/x'), []);

        self::assertSame([$this->a->uuid, null], $seen);
        $this->assertStillPinnedToA();
    }

    public function test_a_route_with_a_matching_selector_runs_as_the_pinned_tenant(): void
    {
        $request = Request::create('/x');
        $request->headers->set('X-Tenant-Id', 'acme');

        self::assertSame([$this->a->uuid, null], $this->runMiddleware($request, []));
    }

    /**
     * @return iterable<string, array{0: list<string>}>
     */
    public static function routeKinds(): iterable
    {
        yield 'required' => [[]];
        yield 'soft' => [['soft']];
        yield 'optional (central)' => [['optional']];
    }

    /**
     * @dataProvider routeKinds
     * @param list<string> $params
     */
    public function test_a_conflicting_selector_is_a_403_on_every_route_kind(array $params): void
    {
        $request = Request::create('/x');
        $request->headers->set('X-Tenant-Id', $this->b->uuid);
        $ran = false;

        try {
            $this->middleware()->handle($request, function () use (&$ran): Response {
                $ran = true;
                return Response::success();
            }, ...$params);
            self::fail('a conflicting selector must not be cleared-and-continued or ignored');
        } catch (BindingConflictException $e) {
            self::assertSame(403, $e->getStatusCode());
            self::assertSame('Conflicting tenant selectors', $e->getMessage());
        }

        self::assertFalse($ran);
        $this->assertStillPinnedToA();
    }

    public function test_an_optional_route_keeps_the_pin_instead_of_running_tenant_less(): void
    {
        self::assertSame([$this->a->uuid, null], $this->runMiddleware(Request::create('/x'), ['optional']));
        $this->assertStillPinnedToA();
    }

    public function test_a_soft_route_keeps_the_pin(): void
    {
        self::assertSame([$this->a->uuid, null], $this->runMiddleware(Request::create('/x'), ['soft']));
        $this->assertStillPinnedToA();
    }

    public function test_a_membership_waiving_profile_stays_pinned(): void
    {
        $this->appContext()->mergeConfigDefaults('tenancy', ['profiles' => ['public' => [
            'resolvers' => ['header'],
            'require_membership' => false,
            'require_authenticated' => false,
        ]]]);
        $this->bindService(FullTenantResolutionReadiness::class, new class implements FullTenantResolutionReadiness {
            public function isReady(ApplicationContext $context): bool
            {
                return true;
            }
        });

        self::assertSame([$this->a->uuid, null], $this->runMiddleware(Request::create('/x'), ['public']));

        $request = Request::create('/x');
        $request->headers->set('X-Tenant-Id', $this->b->uuid);
        $this->expectException(BindingConflictException::class);
        $this->runMiddleware($request, ['public']);
    }

    public function test_the_pipeline_never_sets_bypass_for_a_pinned_bypass_holder(): void
    {
        $request = Request::create('/x');
        $request->attributes->set('auth.user.uuid', self::ADMIN);
        $profile = new ResolutionProfile('p', ['header'], false, false, false, false);

        foreach ([null, $profile] as $prof) {
            $this->pipeline()->resolve($request, $this->appContext(), true, $prof);
            self::assertNull($this->tc()->bypassMode());
            self::assertSame($this->a->uuid, $this->tc()->currentTenantUuid());
        }
    }

    // ── Harness ──

    private function tc(): TenantContext
    {
        return new TenantContext($this->appContext());
    }

    private function pipeline(): TenantResolutionPipeline
    {
        return new TenantResolutionPipeline(ResolverFactory::chain($this->appContext()), new StubTenantAccess(true));
    }

    private function middleware(): TenantMiddleware
    {
        return new TenantMiddleware($this->pipeline(), $this->appContext());
    }

    /**
     * Run the middleware as an admin; returns [tenant uuid, bypass mode] seen by the handler.
     *
     * @param list<string> $params
     * @return array{0: ?string, 1: ?string}
     */
    private function runMiddleware(Request $request, array $params): array
    {
        $request->attributes->set('auth.user.uuid', self::ADMIN);
        $seen = [null, null];
        $this->middleware()->handle($request, function () use (&$seen): Response {
            $seen = [$this->tc()->currentTenantUuid(), $this->tc()->bypassMode()];
            return Response::success();
        }, ...$params);

        return $seen;
    }

    private function assertStillPinnedToA(): void
    {
        self::assertSame($this->a->uuid, $this->tc()->currentTenantUuid());
        self::assertSame('api_key', $this->tc()->pinnedBy());
        self::assertNull($this->tc()->bypassMode());
        self::assertSame($this->appContext(), CurrentContext::get());
    }
}
