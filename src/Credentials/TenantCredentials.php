<?php

declare(strict_types=1);

namespace Glueful\Extensions\Tenancy\Credentials;

use Glueful\Api\Webhooks\Webhook;
use Glueful\Api\Webhooks\WebhookSubscription;
use Glueful\Auth\ApiKey\ApiKey;
use Glueful\Auth\ApiKey\ApiKeyService;
use Glueful\Bindings\Binding;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Tenancy\Bindings\TenancyBindingProvider;
use Glueful\Extensions\Tenancy\Exceptions\TenantAccessDeniedException;
use Glueful\Extensions\Tenancy\Exceptions\TenantNotFoundException;
use Glueful\Extensions\Tenancy\Models\Tenant;
use Glueful\Extensions\Tenancy\Models\TenantMembership;

/**
 * Issue tenant-bound credentials: API keys that act as their user ONLY inside one tenant, and
 * webhook subscriptions that receive only that tenant's events. These are the calls an app's
 * business-facing UI makes (with its own authorization, e.g. an owner role, in front of them).
 *
 * Tenancy-owned rather than methods on the contracts' TenantAdministration, so the shared
 * glueful/extension-contracts interface is unchanged.
 *
 * The framework refuses a tenant binding (BindingRefusedException) unless tenant enforcement is
 * active, so neither helper can mint a credential that would silently act unconfined.
 */
final class TenantCredentials
{
    /**
     * Create an API key for `$userUuid`, bound to `$tenantUuid`. The tenant must be active and the
     * user an active member of it. Returns the plaintext key ONCE (never stored).
     *
     * @param array<int, string>|null $scopes
     * @param array<int, string>|null $allowedIps
     * @return array{plain: string, key: ApiKey}
     * @throws TenantNotFoundException     unknown or inactive tenant
     * @throws TenantAccessDeniedException the user is not an active member
     * @throws BindingRefusedException     tenant enforcement is not active
     */
    public function issueApiKey(
        ApplicationContext $c,
        string $tenantUuid,
        string $userUuid,
        string $name,
        ?array $scopes = null,
        ?array $allowedIps = null,
        ?string $expiresAt = null,
    ): array {
        $tenant = $this->activeTenant($c, $tenantUuid);

        $member = TenantMembership::query($c)
            ->where('tenant_uuid', $tenant->uuid)
            ->where('user_uuid', $userUuid)
            ->where('status', 'active')
            ->first();
        if ($member === null) {
            throw new TenantAccessDeniedException('Not a member of this tenant');
        }

        return ApiKeyService::create($c, [
            'user_uuid' => $userUuid,
            'name' => $name,
            'scopes' => $scopes,
            'allowed_ips' => $allowedIps,
            'expires_at' => $expiresAt,
            'binding' => new Binding(TenancyBindingProvider::TYPE, $tenant->uuid),
        ]);
    }

    /**
     * Subscribe `$url` to `$events` raised inside `$tenantUuid` only. The tenant must be active.
     * The binding is permanent: moving it to another tenant means a new subscription.
     *
     * @param array<string>|string $events
     * @param array<string, mixed> $metadata
     * @throws TenantNotFoundException unknown or inactive tenant
     * @throws BindingRefusedException tenant enforcement is not active
     */
    public function subscribeWebhook(
        ApplicationContext $c,
        string $tenantUuid,
        string $url,
        array|string $events,
        array $metadata = [],
    ): WebhookSubscription {
        $tenant = $this->activeTenant($c, $tenantUuid);

        // The facade creates through its own context; point it at the caller's (the framework
        // sets the same application context at boot).
        Webhook::setContext($c);

        return Webhook::subscribe(
            $events,
            $url,
            $metadata,
            new Binding(TenancyBindingProvider::TYPE, $tenant->uuid)
        );
    }

    private function activeTenant(ApplicationContext $c, string $tenantUuid): Tenant
    {
        $tenant = Tenant::query($c)->where('uuid', $tenantUuid)->first();
        if (!$tenant instanceof Tenant || !$tenant->isActive()) {
            throw new TenantNotFoundException('Unknown tenant');
        }

        return $tenant;
    }
}
