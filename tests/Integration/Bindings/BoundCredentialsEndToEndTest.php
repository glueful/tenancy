<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Tests\Integration\Bindings;

use Glueful\Api\Webhooks\Webhook;
use Glueful\Api\Webhooks\WebhookDelivery;
use Glueful\Api\Webhooks\WebhookDispatcher;
use Glueful\Api\Webhooks\WebhookSubscription;
use Glueful\Auth\ApiKey\ApiKeyService;
use Glueful\Auth\ApiKeyAuthenticationProvider;
use Glueful\Auth\AuthenticationManager;
use Glueful\Auth\Contracts\UserProviderInterface;
use Glueful\Auth\UserIdentity;
use Glueful\Bindings\Binding;
use Glueful\Bindings\BindingRegistry;
use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Container\Container;
use Glueful\Database\Connection;
use Glueful\Events\QueueContextHolder;
use Glueful\Extensions\Tenancy\Authorization\TenantAccess;
use Glueful\Extensions\Tenancy\Bindings\TenancyBindingProvider;
use Glueful\Extensions\Tenancy\Context\CurrentContext;
use Glueful\Extensions\Tenancy\Context\TenantContext;
use Glueful\Extensions\Tenancy\Credentials\TenantCredentials;
use Glueful\Extensions\Tenancy\Enforcement\EnforcementState;
use Glueful\Extensions\Tenancy\Exceptions\TenantAccessDeniedException;
use Glueful\Extensions\Tenancy\Exceptions\TenantNotFoundException;
use Glueful\Extensions\Tenancy\Models\Tenant;
use Glueful\Extensions\Tenancy\Models\TenantMembership;
use Glueful\Extensions\Tenancy\Tests\Support\TenantPropagatingJob;
use Glueful\Extensions\Tenancy\Tests\Support\StubTenantAccess;
use Glueful\Framework;
use Glueful\Helpers\Utils;
use Glueful\Migrations\AddApiKeyBinding;
use Glueful\Migrations\CreateApiKeysTable;
use Glueful\Migrations\CreateReleasedHostsTable;
use Glueful\Migrations\CreateTenantDomainsTable;
use Glueful\Migrations\CreateTenantMembershipsTable;
use Glueful\Migrations\CreateTenantsTable;
use Glueful\Migrations\Queue\CreateQueueSystemTables;
use Glueful\Migrations\Webhooks\AddWebhookSubscriptionBinding;
use Glueful\Migrations\Webhooks\CreateWebhookTables;
use Glueful\Routing\Middleware\AuthMiddleware;
use Glueful\Routing\RouteManifest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tenant-bound API keys and webhook subscriptions through the real framework (design 2026-12-03
 * §6 items 1, 2, 5, 5a, 5b, 6, 8, 9): a booted application, the framework's ApiKeyService /
 * ApiKeyAuthenticationProvider / AuthMiddleware / WebhookDispatcher, and tenancy's
 * TenancyBindingProvider registered in its BindingRegistry.
 */
final class BoundCredentialsEndToEndTest extends TestCase
{
    private const MEMBER = 'u-member0001';
    private const OUTSIDER = 'u-outsider01';

    private string $appPath;
    private ApplicationContext $context;
    private EnforcementState $enforcement;
    private Tenant $a;
    private Tenant $b;

    protected function setUp(): void
    {
        parent::setUp();
        RouteManifest::reset();
        $this->bootFramework();
        $this->migrate();

        $this->a = $this->makeTenant('acme');
        $this->b = $this->makeTenant('globex');
        $this->makeMembership($this->a->uuid, self::MEMBER);

        $this->enforcement = new EnforcementState();
        $this->enforcement->markActive();
        $provider = new TenancyBindingProvider();
        $container = $this->context->getContainer();
        self::assertInstanceOf(Container::class, $container);
        $this->context->setContainer($container->with([
            BindingRegistry::class => new BindingRegistry([$provider]),
            TenancyBindingProvider::class => $provider,
            EnforcementState::class => $this->enforcement,
            TenantAccess::class => new StubTenantAccess(false),
        ]));

        Webhook::reset();
        Webhook::setContext($this->context);
    }

    protected function tearDown(): void
    {
        Webhook::reset();
        CurrentContext::clear();
        RouteManifest::reset();
        if (isset($this->appPath) && is_dir($this->appPath)) {
            exec('rm -rf ' . escapeshellarg($this->appPath));
        }
        parent::tearDown();
    }

    // ── API keys ──

    public function test_a_bound_key_with_no_selector_runs_pinned_to_its_tenant(): void
    {
        $plain = $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::MEMBER, 'k')['plain'];
        $request = $this->requestWith($plain);

        $userData = $this->authProvider()->authenticate($request);

        self::assertNotNull($userData);
        self::assertSame(['type' => 'tenant', 'id' => $this->a->uuid], $request->attributes->get('api_key_binding'));
        $tc = new TenantContext($this->context);
        self::assertSame($this->a->uuid, $tc->currentTenantUuid());
        self::assertSame('api_key', $tc->pinnedBy());
        self::assertTrue(
            BindingRegistry::fromContext($this->context)->current($this->context)?->equals(
                new Binding('tenant', $this->a->uuid)
            ) ?? false
        );
    }

    public function test_a_bound_key_with_a_selector_for_another_tenant_is_a_403_and_reads_nothing(): void
    {
        $plain = $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::MEMBER, 'k')['plain'];
        $request = $this->requestWith($plain);
        $request->headers->set('X-Tenant-Id', $this->b->uuid);

        try {
            $this->authProvider()->authenticate($request);
            self::fail('a conflicting selector must not authenticate');
        } catch (BindingConflictException $e) {
            self::assertSame(403, $e->getStatusCode());
            self::assertSame('Conflicting tenant selectors', $e->getMessage());
        }
        self::assertFalse($request->attributes->has('authenticated'));
        self::assertNull((new TenantContext($this->context))->currentTenant(), 'no B (or A) context was set');
    }

    public function test_a_conflict_survives_auth_middleware_as_a_403(): void
    {
        $plain = $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::MEMBER, 'k')['plain'];
        $provider = $this->authProvider();
        $manager = new AuthenticationManager($provider);
        $manager->registerProvider('api_key', $provider);
        $middleware = new AuthMiddleware($manager, null, ['api_key'], [], $this->context);
        $request = $this->requestWith($plain);
        $request->headers->set('Authorization', 'Bearer ' . $plain);
        $request->headers->set('X-Tenant-Id', 'globex');

        try {
            $middleware->handle($request, static fn(): Response => new Response('reached'));
            self::fail('the middleware must not swallow a binding conflict');
        } catch (BindingConflictException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function test_revoking_membership_refuses_the_key_like_an_invalid_one(): void
    {
        $plain = $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::MEMBER, 'k')['plain'];
        $this->db()->table('tenant_memberships')
            ->where('tenant_uuid', $this->a->uuid)
            ->where('user_uuid', self::MEMBER)
            ->update(['status' => 'removed']);

        $provider = $this->authProvider();
        $request = $this->requestWith($plain);

        self::assertNull($provider->authenticate($request));
        self::assertSame('Invalid API key', $provider->getError());
        self::assertFalse($request->attributes->has('authenticated'));
        self::assertNull((new TenantContext($this->context))->currentTenant());
    }

    public function test_an_inactive_tenant_refuses_its_keys_like_an_invalid_one(): void
    {
        $plain = $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::MEMBER, 'k')['plain'];
        $this->db()->table('tenants')->where('uuid', $this->a->uuid)->update(['status' => 'suspended']);
        $provider = $this->authProvider();

        self::assertNull($provider->authenticate($this->requestWith($plain)));
        self::assertSame('Invalid API key', $provider->getError());
    }

    public function test_with_enforcement_off_bound_keys_are_refused_and_cannot_be_created(): void
    {
        $plain = $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::MEMBER, 'k')['plain'];
        $unbound = ApiKeyService::create($this->context, ['user_uuid' => self::MEMBER, 'name' => 'u'])['plain'];
        $this->switchEnforcementOff();
        $provider = $this->authProvider();

        self::assertNull($provider->authenticate($this->requestWith($plain)));
        self::assertSame('Invalid API key', $provider->getError());
        self::assertNotNull(
            $this->authProvider()->authenticate($this->requestWith($unbound)),
            'unbound keys still work'
        );

        try {
            $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::MEMBER, 'k2');
            self::fail('no tenant-bound key may be created while enforcement is off');
        } catch (BindingRefusedException) {
        }
        $this->expectException(BindingRefusedException::class);
        $this->credentials()->subscribeWebhook($this->context, $this->a->uuid, 'https://a.example/hook', 'order.*');
    }

    public function test_a_raw_binding_to_an_unknown_or_inactive_tenant_cannot_be_created(): void
    {
        // The framework's own routes call Webhook::subscribe() / ApiKeyService::create() with the
        // binding straight from the request body, skipping TenantCredentials' checks.
        $sub = Webhook::subscribe('order.*', 'https://a.example/hook', [], new Binding('tenant', $this->a->uuid));
        self::assertSame($this->a->uuid, $sub->getBinding()?->id);

        $this->db()->table('tenants')->where('uuid', $this->b->uuid)->update(['status' => 'suspended']);
        foreach (['nope00000000', $this->b->uuid] as $id) {
            try {
                Webhook::subscribe('order.*', 'https://x.example/hook', [], new Binding('tenant', $id));
                self::fail("a subscription bound to {$id} must be refused");
            } catch (BindingRefusedException) {
            }
            try {
                ApiKeyService::create($this->context, [
                    'user_uuid' => self::MEMBER,
                    'name' => 'raw',
                    'binding' => new Binding('tenant', $id),
                ]);
                self::fail("a key bound to {$id} must be refused");
            } catch (BindingRefusedException) {
            }
        }
        self::assertSame(1, (int) $this->db()->table('webhook_subscriptions')->count());
    }

    public function test_rotating_a_tenant_bound_key_keeps_its_tenant(): void
    {
        $key = $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::MEMBER, 'k')['key'];

        $rotation = ApiKeyService::rotate($this->context, $key);

        $successor = ApiKeyService::verify($this->context, $rotation['new_plain'], '127.0.0.1');
        self::assertTrue($successor->getBinding()?->equals(new Binding('tenant', $this->a->uuid)) ?? false);
    }

    // ── Helpers ──

    public function test_issue_api_key_requires_an_active_tenant_and_an_active_member(): void
    {
        try {
            $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::OUTSIDER, 'k');
            self::fail('a non-member gets no key');
        } catch (TenantAccessDeniedException) {
        }

        $this->db()->table('tenants')->where('uuid', $this->b->uuid)->update(['status' => 'suspended']);
        $this->expectException(TenantNotFoundException::class);
        $this->credentials()->subscribeWebhook($this->context, $this->b->uuid, 'https://b.example/hook', 'order.*');
    }

    // ── Webhooks ──

    public function test_an_event_raised_in_a_tenant_reaches_its_and_unbound_subscriptions_only(): void
    {
        [$forA, $forB, $unbound] = $this->subscribeThree();

        (new TenantContext($this->context))->setTenant($this->a);
        $deliveries = (new WebhookDispatcher(null, $this->context))->dispatch('order.placed', ['id' => 1]);

        self::assertEqualsCanonicalizing([$forA->id, $unbound->id], $this->subscriptionIds($deliveries));
        self::assertNotContains($forB->id, $this->subscriptionIds($deliveries));
    }

    public function test_an_event_raised_in_a_bound_key_request_is_confined_to_its_tenant(): void
    {
        [$forA, , $unbound] = $this->subscribeThree();
        $plain = $this->credentials()->issueApiKey($this->context, $this->a->uuid, self::MEMBER, 'k')['plain'];
        self::assertNotNull($this->authProvider()->authenticate($this->requestWith($plain)));

        $deliveries = (new WebhookDispatcher(null, $this->context))->dispatch('order.placed', ['id' => 1]);

        self::assertEqualsCanonicalizing([$forA->id, $unbound->id], $this->subscriptionIds($deliveries));
    }

    public function test_an_event_raised_outside_any_tenant_reaches_unbound_subscriptions_only(): void
    {
        [, , $unbound] = $this->subscribeThree();

        $deliveries = (new WebhookDispatcher(null, $this->context))->dispatch('order.placed', ['id' => 1]);

        self::assertSame([$unbound->id], $this->subscriptionIds($deliveries));
    }

    public function test_an_event_raised_in_a_queued_job_with_the_tenant_propagated_behaves_the_same(): void
    {
        [$forA, $forB, $unbound] = $this->subscribeThree();

        // Captured inside an A request...
        (new TenantContext($this->context))->setTenant($this->a);
        $job = new TenantPropagatingJob([], $this->context);
        (new TenantContext($this->context))->clear();

        // ...restored on the worker, where the event is raised.
        QueueContextHolder::setContext($this->context);
        $deliveries = $job->runInTenantContext(
            fn(): array => (new WebhookDispatcher(null, $this->context))->dispatch('order.placed', ['id' => 1])
        );

        self::assertEqualsCanonicalizing([$forA->id, $unbound->id], $this->subscriptionIds($deliveries));
        self::assertNotContains($forB->id, $this->subscriptionIds($deliveries));
    }

    // ── Harness ──

    /** @return array{0: WebhookSubscription, 1: WebhookSubscription, 2: WebhookSubscription} */
    private function subscribeThree(): array
    {
        return [
            $this->credentials()->subscribeWebhook($this->context, $this->a->uuid, 'https://a.example/hook', 'order.*'),
            $this->credentials()->subscribeWebhook($this->context, $this->b->uuid, 'https://b.example/hook', 'order.*'),
            Webhook::subscribe('order.*', 'https://platform.example/hook'),
        ];
    }

    /**
     * @param array<WebhookDelivery> $deliveries
     * @return list<int>
     */
    private function subscriptionIds(array $deliveries): array
    {
        return array_values(array_map(static fn(WebhookDelivery $d): int => (int) $d->subscription_id, $deliveries));
    }

    private function switchEnforcementOff(): void
    {
        $container = $this->context->getContainer();
        self::assertInstanceOf(Container::class, $container);
        $this->context->setContainer($container->with([EnforcementState::class => new EnforcementState()]));
    }

    private function credentials(): TenantCredentials
    {
        return new TenantCredentials();
    }

    private function authProvider(): ApiKeyAuthenticationProvider
    {
        $provider = new ApiKeyAuthenticationProvider($this->context);
        $provider->setUserProvider(new class implements UserProviderInterface {
            public function findByUuid(string $uuid): ?UserIdentity
            {
                return new UserIdentity($uuid, status: 'active');
            }

            public function findByLogin(string $identifier): ?UserIdentity
            {
                return null;
            }

            public function verifyCredentials(string $identifier, string $password): ?UserIdentity
            {
                return null;
            }
        });

        return $provider;
    }

    private function requestWith(string $plain): Request
    {
        $request = Request::create('/x', 'GET');
        $request->headers->set('X-API-Key', $plain);

        return $request;
    }

    private function makeTenant(string $slug): Tenant
    {
        return Tenant::create($this->context, [
            'uuid' => Utils::generateNanoID(12),
            'slug' => $slug,
            'name' => ucfirst($slug),
        ]);
    }

    private function makeMembership(string $tenantUuid, string $userUuid): void
    {
        TenantMembership::create($this->context, [
            'uuid' => Utils::generateNanoID(12),
            'tenant_uuid' => $tenantUuid,
            'user_uuid' => $userUuid,
        ]);
    }

    private function db(): Connection
    {
        return Connection::fromContext($this->context);
    }

    private function bootFramework(): void
    {
        $this->appPath = sys_get_temp_dir() . '/tenancy-bound-credentials-' . uniqid('', true);
        $cfg = $this->appPath . '/config';
        mkdir($cfg, 0755, true);
        $files = [
            'app' => "['name' => 'T', 'version_full' => '1.0.0', 'env' => 'testing', 'debug' => true, "
                . "'key' => 'test-key']",
            'database' => "['engine' => 'sqlite', 'sqlite' => ['primary' => '" . $this->appPath . "/t.sqlite'], "
                . "'pooling' => ['enabled' => false]]",
            'cache' => "['enabled' => true, 'default' => 'array', 'stores' => ['array' => ['driver' => 'array']]]",
            'security' => "['csrf' => ['enabled' => false]]",
            'session' => "['jwt_key' => 'test']",
            'queue' => "['default' => 'database', 'connections' => ['database' => ['driver' => 'database', "
                . "'table' => 'queue_jobs', 'queue' => 'default']]]",
            'api' => "['webhooks' => ['enabled' => true, 'require_https' => true]]",
        ];
        foreach ($files as $name => $body) {
            file_put_contents("{$cfg}/{$name}.php", "<?php\nreturn {$body};\n");
        }

        $app = Framework::create($this->appPath)->withEnvironment('testing')->boot(allowReboot: true);
        $this->context = $app->getContext();
    }

    private function migrate(): void
    {
        $framework = dirname(__DIR__, 3) . '/vendor/glueful/framework';
        require_once $framework . '/migrations/auth/003_CreateApiKeysTable.php';
        require_once $framework . '/migrations/auth/004_AddApiKeyBinding.php';
        require_once $framework . '/migrations/webhooks/001_CreateWebhookTables.php';
        require_once $framework . '/migrations/webhooks/002_AddWebhookSubscriptionBinding.php';
        require_once $framework . '/migrations/queue/001_CreateQueueSystemTables.php';

        $schema = $this->db()->getSchemaBuilder();
        (new CreateTenantsTable())->up($schema);
        (new CreateTenantMembershipsTable())->up($schema);
        (new CreateTenantDomainsTable())->up($schema);
        (new CreateReleasedHostsTable())->up($schema);
        (new CreateApiKeysTable())->up($schema);
        (new AddApiKeyBinding())->up($schema);
        (new CreateWebhookTables())->up($schema);
        (new AddWebhookSubscriptionBinding())->up($schema);
        (new CreateQueueSystemTables())->up($schema);
    }
}
