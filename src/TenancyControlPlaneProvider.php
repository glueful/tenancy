<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy;

use Glueful\Bindings\Contracts\BindingProvider;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\RequestLifecycle;
use Psr\Container\ContainerInterface;
use Glueful\Extensions\Contracts\Tenancy\TenantAdministration;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Glueful\Extensions\Contracts\Tenancy\TenantDomainAdministration;
use Glueful\Extensions\Contracts\Tenancy\TenantProvisioner;
use Glueful\Extensions\Contracts\Tenancy\TenantProvisioningRunner;
use Glueful\Extensions\ServiceProvider;
use Glueful\Extensions\Tenancy\Bindings\TenancyBindingProvider;
use Glueful\Extensions\Tenancy\Bridge\ContractTenantAdministration;
use Glueful\Extensions\Tenancy\Bridge\ContractTenantDomainAdministration;
use Glueful\Extensions\Tenancy\Bridge\ContractTenantProvisioner;
use Glueful\Extensions\Tenancy\Bridge\ContractTenantProvisioningRunner;
use Glueful\Extensions\Tenancy\Bridge\ContractTenantRunner;
use Glueful\Extensions\Tenancy\Cooldown\ReleasedHostRepository;
use Glueful\Extensions\Tenancy\Credentials\TenantCredentials;
use Glueful\Extensions\Tenancy\Membership\AdvisoryMembershipRoleLock;
use Glueful\Extensions\Tenancy\Membership\ConfigRoleAuthority;
use Glueful\Extensions\Tenancy\Membership\MembershipRoleAuthority;
use Glueful\Extensions\Tenancy\Membership\MembershipRoleLock;

/** Always-on tenancy identity, lifecycle, and administration services. */
final class TenancyControlPlaneProvider extends ServiceProvider
{
    /** @return array<string, mixed> */
    public static function services(): array
    {
        return [
            TenantProvisioner::class => [
                'class' => ContractTenantProvisioner::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantProvisioningRunner::class => [
                'class' => ContractTenantProvisioningRunner::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantAdministration::class => [
                'class' => ContractTenantAdministration::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantDomainAdministration::class => [
                'class' => ContractTenantDomainAdministration::class,
                'shared' => true,
                'autowire' => true,
            ],
            TenantContextRunner::class => [
                'class' => ContractTenantRunner::class,
                'shared' => true,
                'autowire' => true,
            ],
            ReleasedHostRepository::class => [
                'class' => ReleasedHostRepository::class,
                'shared' => true,
                'autowire' => true,
            ],
            MembershipRoleAuthority::class => [
                'factory' => [self::class, 'makeMembershipRoleAuthority'],
                'shared' => true,
            ],
            MembershipRoleLock::class => [
                'class' => AdvisoryMembershipRoleLock::class,
                'shared' => true,
                'autowire' => true,
            ],
            // Owns the `tenant` binding type (tenant-bound API keys / webhook subscriptions).
            // Registered here so it stays registered when enforcement is off; it only enforces
            // once the enforcement provider has booted (EnforcementState).
            TenancyBindingProvider::class => [
                'factory' => [self::class, 'makeBindingProvider'],
                'shared' => true,
                'tags' => [BindingProvider::CONTAINER_TAG],
            ],
            TenantCredentials::class => [
                'class' => TenantCredentials::class,
                'shared' => true,
            ],
        ];
    }

    public function register(ApplicationContext $context): void
    {
        $this->mergeConfig('tenancy', require __DIR__ . '/../config/tenancy.php');
    }

    public static function makeMembershipRoleAuthority(ContainerInterface $container): MembershipRoleAuthority
    {
        $context = $container->get(ApplicationContext::class);
        $configured = config(
            $context,
            'tenancy.membership.role_authority',
            ConfigRoleAuthority::class,
        );
        if (is_string($configured) && $configured !== ConfigRoleAuthority::class && $container->has($configured)) {
            $authority = $container->get($configured);
            if ($authority instanceof MembershipRoleAuthority) {
                return $authority;
            }
        }
        return new ConfigRoleAuthority();
    }

    /**
     * No constructor collaborators: the provider resolves TenantAccess lazily from the container
     * (it is registered by the enforcement provider, which may not be loaded).
     */
    public static function makeBindingProvider(ContainerInterface $container): TenancyBindingProvider
    {
        return new TenancyBindingProvider();
    }

    public function boot(ApplicationContext $context): void
    {
        $this->registerRequestCleanup($context);

        // Migrations are declared by the composer manifest (extra.glueful.migrations):
        // core mode at the 'platform' priority (-50, byte-identical to the old DEFAULT - 50) —
        // control-plane tables provision with every install. Generic extensions:enable refuses
        // tenancy (protected); the descriptor exists for provision/readiness/adoption, not for
        // the generic enable flow. Enforcement stays in the host's protected state machine.

        $this->discoverCommands(
            'Glueful\\Extensions\\Tenancy\\Console',
            __DIR__ . '/Console'
        );
    }

    /**
     * Release tenancy request state at both request boundaries ({@see RequestLifecycle}), here in
     * the always-on provider so it runs whether or not enforcement is loaded. Authentication can
     * pin a tenant on routes with no tenant middleware, so cleanup can't depend on that
     * middleware.
     */
    private function registerRequestCleanup(ApplicationContext $context): void
    {
        if (!$context->hasContainer()) {
            return;
        }
        $container = $context->getContainer();
        if (!$container->has(RequestLifecycle::class) || !$container->has(TenancyBindingProvider::class)) {
            return;
        }
        $lifecycle = $container->get(RequestLifecycle::class);
        $provider = $container->get(TenancyBindingProvider::class);
        if ($lifecycle instanceof RequestLifecycle && $provider instanceof TenancyBindingProvider) {
            $provider->registerRequestCleanup($lifecycle);
        }
    }
}
