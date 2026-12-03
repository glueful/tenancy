<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Execution\QueryExecutor;
use Glueful\Extensions\Contracts\Tenancy\CurrentTenantResolver;
use Glueful\Extensions\Contracts\Tenancy\TenantEnforcementProbe;
use Glueful\Extensions\Contracts\Tenancy\TenantResolutionProbe;
use Glueful\Extensions\Contracts\Tenancy\TenantRequestMiddleware as TenantRequestMiddlewareContract;
use Glueful\Extensions\Contracts\Tenancy\TenantTableRegistry as TenantTableRegistryContract;
use Glueful\Extensions\Tenancy\Authorization\TenantAccess;
use Glueful\Extensions\Tenancy\Bridge\ContractTableRegistry;
use Glueful\Extensions\Tenancy\Bridge\ContractEnforcementProbe;
use Glueful\Extensions\Tenancy\Bridge\ContractTenantResolutionProbe;
use Glueful\Extensions\Tenancy\Bridge\ContractTenantResolver;
use Glueful\Extensions\Tenancy\Context\CurrentContext;
use Glueful\Extensions\Tenancy\Context\TenantContext;
use Glueful\Extensions\Tenancy\Enforcement\EnforcementState;
use Glueful\Extensions\Tenancy\Http\TenantMiddleware;
use Glueful\Extensions\Tenancy\Models\Tenant;
use Glueful\Extensions\Tenancy\Query\TenantInsertStamper;
use Glueful\Extensions\Tenancy\Query\TenantQueryGuard;
use Glueful\Extensions\Tenancy\Query\TenantTableRegistry;
use Glueful\Extensions\Tenancy\Resolution\ResolverChain;
use Glueful\Extensions\Tenancy\Resolution\ResolverFactory;
use Glueful\Extensions\Tenancy\Resolution\TenantResolutionPipeline;
use Glueful\Extensions\Tenancy\Strategy\RowLevelStrategy;
use Glueful\Extensions\Tenancy\Strategy\TenancyStrategyInterface;

final class TenancyServiceProvider extends \Glueful\Extensions\ServiceProvider
{
    /**
     * Service definitions (array DSL).
     *
     * The `tenant` middleware alias is declared here — as a container alias of
     * TenantMiddleware — because the router resolves string middleware names
     * through the container, and the container compiles before boot(). Declaring
     * the alias in boot() would be too late, so registration must happen here.
     *
     * @return array<string, mixed>
     */
    public static function services(): array
    {
        return [
            // "Is enforcement active?" — marked by boot() once the hooks registered without
            // error. The tenant binding provider (control plane) reads it for isEnforcing().
            EnforcementState::class => [
                'class' => EnforcementState::class,
                'shared' => true,
            ],
            TenantMiddleware::class => [
                'class' => TenantMiddleware::class,
                'shared' => true,
                'autowire' => true,
                'alias' => ['tenant'],
            ],
            TenantRequestMiddlewareContract::class => [
                'factory' => [self::class, 'makeTenantRequestMiddleware'],
                'shared' => true,
            ],
            CurrentTenantResolver::class => [
                'class' => ContractTenantResolver::class,
                'shared' => true,
            ],
            TenantTableRegistryContract::class => [
                'class' => ContractTableRegistry::class,
                'shared' => true,
            ],
            TenantEnforcementProbe::class => [
                'class' => ContractEnforcementProbe::class,
                'shared' => true,
            ],
            TenantResolutionProbe::class => [
                'class' => ContractTenantResolutionProbe::class,
                'shared' => true,
                'autowire' => true,
            ],
            RowLevelStrategy::class => [
                'class' => RowLevelStrategy::class,
                'shared' => true,
                'autowire' => true,
                'alias' => [TenancyStrategyInterface::class],
            ],
            // Bypass decider — plain, dependency-free collaborator the pipeline injects.
            TenantAccess::class => [
                'class' => TenantAccess::class,
                'shared' => true,
                'autowire' => true,
            ],
            // The resolver chain's ORDER is config-driven (config('tenancy.resolvers')),
            // so it must be built at runtime from the resolved context — hence a factory,
            // not plain autowiring. A named (non-closure) factory keeps this DSL spec
            // production-safe; the DSL services() loader rejects closures for production.
            ResolverChain::class => [
                'factory' => [ResolverFactory::class, 'chainFromContainer'],
                'shared' => true,
            ],
            // Autowired from ResolverChain (factory above) + TenantAccess.
            TenantResolutionPipeline::class => [
                'class' => TenantResolutionPipeline::class,
                'shared' => true,
                'autowire' => true,
            ],
        ];
    }

    public static function makeTenantRequestMiddleware(
        \Psr\Container\ContainerInterface $container
    ): TenantRequestMiddlewareContract {
        return $container->get(TenantMiddleware::class);
    }

    public function boot(ApplicationContext $context): void
    {
        try {
            TenantTableRegistry::loadFromConfig($context);
            self::registerTableHook();
            QueryExecutor::addQueryInterceptor(new TenantQueryGuard());
            Connection::addInsertHook(TenantInsertStamper::hook());
            self::markEnforcementActive($context);
        } catch (\Throwable $e) {
            error_log('[Tenancy] Failed to register tenant enforcement: ' . $e->getMessage());
            if ($context->getEnvironment() !== 'production') {
                throw $e;
            }
        }
    }

    /**
     * Record that enforcement is active (see {@see EnforcementState}). Only reached once every
     * hook registered without throwing; a boot that failed (and was swallowed in production)
     * leaves enforcement inactive, so tenant-bound API keys and webhooks are refused.
     */
    private static function markEnforcementActive(ApplicationContext $context): void
    {
        if (!$context->hasContainer()) {
            return;
        }
        $container = $context->getContainer();
        if (!$container->has(EnforcementState::class)) {
            return;
        }
        $state = $container->get(EnforcementState::class);
        if ($state instanceof EnforcementState) {
            $state->markActive();
        }
    }

    /**
     * Register the process-level Connection table hook that auto-injects the current
     * tenant's `tenant_uuid` predicate into every query against a tenant-owned table.
     *
     * The hook receives only ($qb, $table, $conn) — no ApplicationContext — so it reaches
     * the current request's context (and thus the active tenant) through the
     * {@see CurrentContext} holder. It is intentionally conservative: it adds a predicate
     * ONLY when there is a current context, no explicit bypass, and a concrete current
     * tenant. The "no tenant / fail-closed" decision is left to the ORM scope and the
     * Phase-6 query guard — this hook never blocks a query, it only narrows it.
     *
     * Registered via the CHAINABLE addTableHook() so host/other-extension hooks still run.
     */
    public static function registerTableHook(): void
    {
        Connection::addTableHook(static function ($qb, string $table, $conn): void {
            // Accept aliased primary-table references ("posts as p" / "posts p"): resolve the REAL
            // owned table for the ownership check, but qualify the predicate by the ALIAS the query
            // actually uses. Injecting `posts.tenant_uuid` when the FROM clause aliases the table as
            // `p` is an invalid reference; and without alias-parsing the ownership check would miss
            // the table entirely, leaving the read unscoped for the guard to fail-close.
            [$realTable, $alias] = self::splitTableAlias($table);

            if (!TenantTableRegistry::isTenantOwned($realTable)) {
                return;
            }

            $ctx = CurrentContext::get();
            if ($ctx === null) {
                return;
            }

            // Explicit bypass (runAsSystem / runAsTenant / forAnyTenant): no predicate. Never
            // honored in a request pinned to its tenant (a tenant-bound API key).
            if (TenantContext::bypassActiveIn($ctx)) {
                return;
            }

            // No current tenant: leave the query untouched for the guard/ORM to decide.
            $tenant = $ctx->getRequestState('tenancy.tenant');
            if (!$tenant instanceof Tenant) {
                return;
            }

            // Qualify the primary-table predicate by the alias (defaults to the table name) so joined
            // reads against another table carrying tenant_uuid do not become ambiguous, and aliased
            // FROM clauses remain valid SQL.
            $qb->where($alias . '.tenant_uuid', $tenant->uuid);
        });
    }

    /**
     * Split a builder table reference into its real table name and the alias the query uses.
     * "posts as p" and "posts p" both yield ['posts', 'p']; a bare "posts" yields ['posts', 'posts'].
     * A reference that is not a simple `<table> [as] <alias>` pair is returned unchanged as its own
     * alias, so the ownership check simply no-ops on it.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitTableAlias(string $table): array
    {
        $trimmed = trim($table);
        if (preg_match('/^(\S+)\s+(?:as\s+)?(\S+)$/i', $trimmed, $matches) === 1) {
            return [$matches[1], $matches[2]];
        }

        return [$trimmed, $trimmed];
    }

    /**
     * Docs/tests-only helper. NOT the registration path — the `tenant` alias is
     * registered via the container in services().
     *
     * @return array<string, class-string>
     */
    public static function middlewareAliases(): array
    {
        return ['tenant' => TenantMiddleware::class];
    }
}
