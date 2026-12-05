<?php

namespace App\Domain\Licensing\Services;

use App\Domain\Audit\Contracts\AuditRecorder;
use App\Domain\Licensing\Exceptions\PlatformAccountLinkException;
use App\Models\ApiClient;
use App\Models\EntitlementCatalogRevision;
use App\Models\EntitlementPlanMapping;
use App\Models\LicenseActivationCode;
use App\Models\LicenseInstallation;
use App\Models\LicensePlatformAccountLink;
use App\Models\Product;
use App\Models\SoftwareLicense;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class PlatformAccountLinkService
{
    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly LicenseInstallationGrantService $licenses,
        private readonly InstallationActivationService $activations,
    ) {}

    /** @return array<string, mixed> */
    public function request(ApiClient $client, string $licenseUuid, string $businessUuid): array
    {
        $this->assertIntegrationScope($client);
        $businessUuid = strtolower($businessUuid);

        return DB::transaction(function () use ($client, $licenseUuid, $businessUuid): array {
            $license = SoftwareLicense::query()
                ->where('uuid', $licenseUuid)
                ->where('product_id', $client->product_id)
                ->lockForUpdate()
                ->first();

            if (! $license || ! $this->licenses->licenseIsActive($license)) {
                throw new PlatformAccountLinkException('license_inactive', 'The license is not active for this product.', 403);
            }

            $product = Product::query()->whereKey($license->product_id)->lockForUpdate()->firstOrFail();
            if (! in_array($product->licensing_mode, ['platform_account', 'hybrid'], true)) {
                throw new PlatformAccountLinkException('licensing_mode_not_supported', 'This product does not accept platform-account links.', 403);
            }

            $existingForLicense = LicensePlatformAccountLink::query()
                ->where('software_license_id', $license->id)
                ->whereIn('status', ['pending', 'approved'])
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($existingForLicense) {
                if ($existingForLicense->business_uuid !== $businessUuid) {
                    throw new PlatformAccountLinkException('license_already_linked', 'This license is already linked or has a pending link to another platform account.', 409);
                }

                if ($existingForLicense->status === 'pending') {
                    $existingForLicense = $this->markApproved($existingForLicense, null);
                }

                return $this->publicLink($existingForLicense);
            }

            $existingForBusiness = LicensePlatformAccountLink::query()
                ->where('product_id', $client->product_id)
                ->where('business_uuid', $businessUuid)
                ->whereIn('status', ['pending', 'approved'])
                ->lockForUpdate()
                ->first();

            if ($existingForBusiness && $existingForBusiness->software_license_id !== $license->id) {
                throw new PlatformAccountLinkException('platform_account_already_linked', 'This platform account is already linked or pending for another license.', 409);
            }

            $link = LicensePlatformAccountLink::query()->create([
                'software_license_id' => $license->id,
                'product_id' => $client->product_id,
                'business_uuid' => strtolower($businessUuid),
                'status' => 'pending',
                'requested_by_api_client_id' => $client->id,
            ]);

            $this->audit->record('license.platform_account_link.requested', null, [
                'link_uuid' => $link->uuid,
                'license_uuid' => $license->uuid,
                'product_uuid' => $product->uuid,
                'business_uuid' => $link->business_uuid,
                'api_client_uuid' => $client->uuid,
            ], $link);

            $link = $this->markApproved($link, null);

            return $this->publicLink($link);
        });
    }

    public function requestWithActivationCode(
        ApiClient $client,
        LicenseService $licenses,
        string $activationCode,
        string $businessUuid,
    ): array {
        $this->assertIntegrationScope($client);

        return DB::transaction(function () use ($client, $licenses, $activationCode, $businessUuid): array {
            $license = $licenses->resolveForPlatformAccountLink($client, $activationCode);

            return $this->request($client, $license->uuid, $businessUuid);
        });
    }

    public function status(ApiClient $client, string $linkUuid): array
    {
        $this->assertIntegrationScope($client);
        $link = LicensePlatformAccountLink::query()
            ->where('product_id', $client->product_id)
            ->where('uuid', $linkUuid)
            ->firstOrFail();

        return $this->publicLink($link);
    }

    /** @return array<string, mixed> */
    public function installations(ApiClient $client, string $linkUuid, int $page): array
    {
        $this->assertIntegrationScope($client);
        $link = LicensePlatformAccountLink::query()
            ->where('product_id', $client->product_id)
            ->where('uuid', $linkUuid)
            ->firstOrFail();
        if ($link->status !== 'approved') {
            throw new PlatformAccountLinkException('platform_account_not_approved', 'The platform account link is not approved.', 403);
        }

        $records = LicenseInstallation::query()
            ->where('license_platform_account_link_id', $link->id)
            ->where('product_id', $client->product_id)
            ->orderByDesc('id')
            ->paginate(25, ['installation_uuid', 'device_name', 'runtime_type', 'status', 'activated_at', 'last_verified_at', 'expires_at'], 'page', $page);

        return [
            'link_uuid' => $link->uuid,
            'business_uuid' => $link->business_uuid,
            'installations' => $records->getCollection()->map(fn (LicenseInstallation $installation): array => [
                'installation_uuid' => $installation->installation_uuid,
                'device_name' => $installation->device_name,
                'runtime_type' => $installation->runtime_type,
                'status' => $installation->status,
                'activated_at' => $installation->activated_at?->toISOString(),
                'last_verified_at' => $installation->last_verified_at?->toISOString(),
                'expires_at' => $installation->expires_at?->toISOString(),
            ])->all(),
            'current_page' => $records->currentPage(),
            'last_page' => $records->lastPage(),
            'total' => $records->total(),
        ];
    }

    /** @return array{uuid: string, license_uuid: string, business_uuid: string, status: string, installations_revoked: int, activation_codes_revoked: int} */
    public function unlink(ApiClient $client, string $linkUuid): array
    {
        $this->assertIntegrationScope($client);
        $link = LicensePlatformAccountLink::query()
            ->where('product_id', $client->product_id)
            ->where('uuid', $linkUuid)
            ->firstOrFail();
        $result = $this->revoke($link, null, $client->uuid);
        $link->refresh();

        return [
            'uuid' => $link->uuid,
            'license_uuid' => $link->license()->value('uuid'),
            'business_uuid' => $link->business_uuid,
            ...$result,
        ];
    }

    public function approve(
        LicensePlatformAccountLink $link,
        User $actor,
        string $authorizationMethod = 'customer_approval',
    ): LicensePlatformAccountLink {
        return $this->markApproved($link, $actor, $authorizationMethod);
    }

    private function markApproved(
        LicensePlatformAccountLink $link,
        ?User $actor,
        string $authorizationMethod = 'customer_approval',
    ): LicensePlatformAccountLink {
        return DB::transaction(function () use ($link, $actor, $authorizationMethod): LicensePlatformAccountLink {
            $license = SoftwareLicense::query()->with('product')->lockForUpdate()->findOrFail($link->software_license_id);
            $product = Product::query()->whereKey($license->product_id)->lockForUpdate()->firstOrFail();
            $link = LicensePlatformAccountLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();

            if ($link->status === 'approved') {
                return $link;
            }
            if ($link->status !== 'pending') {
                throw new PlatformAccountLinkException('link_request_inactive', 'This account-link request is no longer pending.', 409);
            }
            if (! $this->licenses->licenseIsActive($license)) {
                throw new PlatformAccountLinkException('license_inactive', 'The license is not active.', 403);
            }
            if (! in_array($product->licensing_mode, ['platform_account', 'hybrid'], true)) {
                throw new PlatformAccountLinkException('licensing_mode_not_supported', 'This product no longer accepts platform-account links.', 403);
            }

            $licenseLink = LicensePlatformAccountLink::query()
                ->where('software_license_id', $license->id)
                ->where('status', 'approved')
                ->whereKeyNot($link->id)
                ->exists();
            $businessLink = LicensePlatformAccountLink::query()
                ->where('product_id', $license->product_id)
                ->where('business_uuid', $link->business_uuid)
                ->where('status', 'approved')
                ->whereKeyNot($link->id)
                ->exists();
            if ($licenseLink || $businessLink) {
                throw new PlatformAccountLinkException('platform_account_conflict', 'The license or platform account is already linked elsewhere.', 409);
            }

            $link->forceFill([
                'status' => 'approved',
                'approved_by_user_id' => $actor?->id,
                'approved_at' => now(),
                'rejected_at' => null,
            ])->save();
            $this->audit->record('license.platform_account_link.approved', $actor, [
                'link_uuid' => $link->uuid,
                'license_uuid' => $license->uuid,
                'product_uuid' => $product->uuid,
                'business_uuid' => $link->business_uuid,
                'authorization_method' => $actor ? $authorizationMethod : 'trusted_platform_credential',
            ], $link);

            return $link;
        });
    }

    public function reject(LicensePlatformAccountLink $link, User $actor): LicensePlatformAccountLink
    {
        return DB::transaction(function () use ($link, $actor): LicensePlatformAccountLink {
            $link = LicensePlatformAccountLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();
            if ($link->status !== 'pending') {
                throw new PlatformAccountLinkException('link_request_inactive', 'This account-link request is no longer pending.', 409);
            }

            $link->forceFill(['status' => 'rejected', 'rejected_at' => now()])->save();
            $this->audit->record('license.platform_account_link.rejected', $actor, [
                'link_uuid' => $link->uuid,
                'license_uuid' => $link->license()->value('uuid'),
                'business_uuid' => $link->business_uuid,
            ], $link);

            return $link;
        });
    }

    /** @return array{status: string, installations_revoked: int, activation_codes_revoked: int} */
    public function revoke(
        LicensePlatformAccountLink $link,
        ?User $actor,
        ?string $apiClientUuid = null,
        ?string $source = null,
    ): array {
        return DB::transaction(function () use ($link, $actor, $apiClientUuid, $source): array {
            $license = SoftwareLicense::query()->lockForUpdate()->findOrFail($link->software_license_id);
            $product = Product::query()->whereKey($license->product_id)->lockForUpdate()->firstOrFail();
            $link = LicensePlatformAccountLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();

            if ($link->status === 'revoked') {
                return ['status' => 'revoked', 'installations_revoked' => 0, 'activation_codes_revoked' => 0];
            }
            if (! in_array($link->status, ['approved', 'pending', 'rejected'], true)) {
                throw new PlatformAccountLinkException('link_not_active', 'This platform-account link cannot be revoked.', 409);
            }

            $now = now();
            $codes = LicenseActivationCode::query()
                ->where('license_platform_account_link_id', $link->id)
                ->where('status', 'issued')
                ->lockForUpdate()
                ->get();
            foreach ($codes as $code) {
                $code->forceFill(['status' => 'revoked', 'revoked_at' => $now])->save();
            }

            $installations = LicenseInstallation::query()
                ->where('license_platform_account_link_id', $link->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->get();
            foreach ($installations as $installation) {
                $installation->forceFill([
                    'status' => 'revoked',
                    'deactivated_at' => $now,
                    'revoked_at' => $now,
                    'credential_encrypted' => null,
                ])->save();

                $this->audit->record('license.installation.revoked', $actor, [
                    'installation_uuid' => $installation->installation_uuid,
                    'license_uuid' => $license->uuid,
                    'product_uuid' => $product->uuid,
                    'source' => 'platform_account_unlink',
                    'platform_account_link_uuid' => $link->uuid,
                    'seat_released' => true,
                ], $installation);
            }

            $seatsReleased = $installations->filter(
                fn (LicenseInstallation $installation): bool => $installation->expires_at === null || $installation->expires_at->isFuture(),
            )->count() + $codes->filter(fn (LicenseActivationCode $code): bool => $code->expires_at->isFuture())->count();

            $link->forceFill(['status' => 'revoked', 'revoked_at' => $now])->save();
            $this->audit->record('license.platform_account_link.revoked', $actor, [
                'link_uuid' => $link->uuid,
                'license_uuid' => $license->uuid,
                'product_uuid' => $product->uuid,
                'business_uuid' => $link->business_uuid,
                'installations_revoked' => $installations->count(),
                'activation_codes_revoked' => $codes->count(),
                'seats_released' => $seatsReleased,
                'source' => $source ?? ($apiClientUuid ? 'trusted_platform_credential' : 'customer_portal'),
                'api_client_uuid' => $apiClientUuid,
            ], $link);

            return [
                'status' => $link->status,
                'installations_revoked' => $installations->count(),
                'activation_codes_revoked' => $codes->count(),
            ];
        });
    }

    public function issueInstallationCode(ApiClient $client, string $linkUuid, string $installationUuid, ?string $deviceName = null): array
    {
        $this->assertIntegrationScope($client);

        return DB::transaction(function () use ($client, $linkUuid, $installationUuid, $deviceName): array {
            $candidate = LicensePlatformAccountLink::query()
                ->where('product_id', $client->product_id)
                ->where('uuid', $linkUuid)
                ->first();

            if (! $candidate) {
                throw new PlatformAccountLinkException('platform_account_not_approved', 'The platform account link is not approved.', 403);
            }

            $license = SoftwareLicense::query()->lockForUpdate()->findOrFail($candidate->software_license_id);
            $product = Product::query()->whereKey($license->product_id)->lockForUpdate()->firstOrFail();
            $link = LicensePlatformAccountLink::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            if ($link->status !== 'approved') {
                throw new PlatformAccountLinkException('platform_account_not_approved', 'The platform account link is not approved.', 403);
            }
            if (! in_array($product->licensing_mode, ['platform_account', 'hybrid'], true)) {
                throw new PlatformAccountLinkException('licensing_mode_not_supported', 'This product no longer accepts platform-account installation codes.', 403);
            }
            if (LicenseInstallation::query()
                ->where('license_platform_account_link_id', $link->id)
                ->where('installation_uuid', $installationUuid)
                ->where('status', 'active')
                ->exists()) {
                throw new PlatformAccountLinkException('installation_already_active', 'This installation is already active for the linked platform account.', 409);
            }

            $replaceCodeUuid = LicenseActivationCode::query()
                ->where('license_platform_account_link_id', $link->id)
                ->where('bound_installation_uuid', $installationUuid)
                ->where('status', 'issued')
                ->where('expires_at', '>', now())
                ->latest('id')
                ->value('uuid');

            $issued = $this->activations->issueCode(
                $license,
                null,
                $replaceCodeUuid,
                $installationUuid,
                $link,
                $client->uuid,
                $deviceName,
            );

            return [
                'link_uuid' => $link->uuid,
                'installation_uuid' => $installationUuid,
                'activation_code' => $issued['code'],
                'expires_at' => $issued['activation_code']->expires_at->toISOString(),
            ];
        });
    }

    /**
     * Issue an account-bound, single-use enrollment code before the server identity is known.
     *
     * @return array{link_uuid: string, activation_code_uuid: string, activation_code: string, expires_at: string}
     */
    public function issueEnrollmentCode(ApiClient $client, string $linkUuid): array
    {
        $this->assertIntegrationScope($client);

        return DB::transaction(function () use ($client, $linkUuid): array {
            $candidate = LicensePlatformAccountLink::query()
                ->where('product_id', $client->product_id)
                ->where('uuid', $linkUuid)
                ->first();
            if (! $candidate) {
                throw new PlatformAccountLinkException('platform_account_not_approved', 'The platform account link is not approved.', 403);
            }

            $license = SoftwareLicense::query()->lockForUpdate()->findOrFail($candidate->software_license_id);
            $product = Product::query()->whereKey($license->product_id)->lockForUpdate()->firstOrFail();
            $link = LicensePlatformAccountLink::query()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            if ($link->status !== 'approved') {
                throw new PlatformAccountLinkException('platform_account_not_approved', 'The platform account link is not approved.', 403);
            }
            if (! in_array($product->licensing_mode, ['platform_account', 'hybrid'], true)) {
                throw new PlatformAccountLinkException('licensing_mode_not_supported', 'This product no longer accepts platform-account installation codes.', 403);
            }

            $issued = $this->activations->issueCode(
                $license,
                platformLink: $link,
                apiClientUuid: $client->uuid,
                allowUnboundPlatformEnrollment: true,
            );

            return [
                'link_uuid' => $link->uuid,
                'activation_code_uuid' => $issued['activation_code']->uuid,
                'activation_code' => $issued['code'],
                'expires_at' => $issued['activation_code']->expires_at->toISOString(),
            ];
        });
    }

    /**
     * @return array{link_uuid: string, installation_uuid: string, status: string, installations_revoked: int, activation_codes_revoked: int}
     */
    public function revokeInstallation(ApiClient $client, string $linkUuid, string $installationUuid): array
    {
        $this->assertIntegrationScope($client);

        return $this->revokeLinkedInstallation(
            $client->product_id,
            $linkUuid,
            $installationUuid,
            null,
            $client->uuid,
            'platform_account_installation_revocation',
        );
    }

    /**
     * @return array{link_uuid: string, installation_uuid: string, status: string, installations_revoked: int, activation_codes_revoked: int}
     */
    public function revokeInstallationForPartner(
        LicensePlatformAccountLink $link,
        string $installationUuid,
        User $actor,
    ): array {
        return $this->revokeLinkedInstallation(
            $link->product_id,
            $link->uuid,
            $installationUuid,
            $actor,
            null,
            'partner_portal_installation_revocation',
        );
    }

    /**
     * @return array{link_uuid: string, installation_uuid: string, status: string, installations_revoked: int, activation_codes_revoked: int}
     */
    private function revokeLinkedInstallation(
        int $productId,
        string $linkUuid,
        string $installationUuid,
        ?User $actor,
        ?string $apiClientUuid,
        string $source,
    ): array {
        return DB::transaction(function () use ($productId, $linkUuid, $installationUuid, $actor, $apiClientUuid, $source): array {
            $link = LicensePlatformAccountLink::query()
                ->where('product_id', $productId)
                ->where('uuid', $linkUuid)
                ->lockForUpdate()
                ->first();
            if (! $link) {
                throw new PlatformAccountLinkException('platform_account_not_found', 'The platform account link was not found.', 404);
            }

            $license = SoftwareLicense::query()->lockForUpdate()->findOrFail($link->software_license_id);
            $installation = LicenseInstallation::query()
                ->where('license_platform_account_link_id', $link->id)
                ->where('installation_uuid', $installationUuid)
                ->lockForUpdate()
                ->first();
            $codes = LicenseActivationCode::query()
                ->where('license_platform_account_link_id', $link->id)
                ->where('bound_installation_uuid', $installationUuid)
                ->lockForUpdate()
                ->get();
            if (! $installation && $codes->isEmpty()) {
                throw new PlatformAccountLinkException('installation_not_found', 'The installation was not found under this account link.', 404);
            }

            $issuedCodes = $codes->where('status', 'issued');
            foreach ($issuedCodes as $code) {
                $code->forceFill(['status' => 'revoked', 'revoked_at' => now()])->save();
                $this->audit->record('license.activation_code.revoked', $actor, [
                    'activation_code_uuid' => $code->uuid,
                    'installation_uuid' => $installationUuid,
                    'license_uuid' => $license->uuid,
                    'product_uuid' => $license->product()->value('uuid'),
                    'source' => $source,
                    'platform_account_link_uuid' => $link->uuid,
                    'api_client_uuid' => $apiClientUuid,
                ], $code);
            }

            $revoked = 0;
            if ($installation && $installation->status !== 'revoked') {
                $installation->forceFill([
                    'status' => 'revoked',
                    'deactivated_at' => now(),
                    'revoked_at' => now(),
                    'credential_encrypted' => null,
                ])->save();
                $revoked = 1;
                $this->audit->record('license.installation.revoked', $actor, [
                    'installation_uuid' => $installation->installation_uuid,
                    'license_uuid' => $license->uuid,
                    'product_uuid' => $license->product()->value('uuid'),
                    'source' => $source,
                    'platform_account_link_uuid' => $link->uuid,
                    'seats_released' => $installation->expires_at === null || $installation->expires_at->isFuture(),
                    'api_client_uuid' => $apiClientUuid,
                ], $installation);
            }

            return [
                'link_uuid' => $link->uuid,
                'installation_uuid' => $installationUuid,
                'status' => $installation?->fresh()->status ?? 'revoked',
                'installations_revoked' => $revoked,
                'activation_codes_revoked' => $issuedCodes->count(),
            ];
        });
    }

    /** @return array<string, mixed> */
    public function publicLink(LicensePlatformAccountLink $link): array
    {
        $license = $link->license()->with('subscription')->firstOrFail();
        $subscription = $license->subscription;
        $product = $link->product()->firstOrFail();
        $planEntitlements = null;
        $planMappedProducts = array_map('strtoupper', (array) config('entitlement_framework.subscription_plan_products', []));
        if ($subscription
            && $link->status === 'approved'
            && $product->licensing_mode === 'hybrid'
            && $subscription->product_id === $product->id
            && $subscription->plan()->value('product_id') === $product->id
            && in_array(strtoupper((string) $product->code), $planMappedProducts, true)) {
            $mapping = EntitlementPlanMapping::query()
                ->where('plan_id', $subscription->plan_id)
                ->with('catalogRevision')
                ->orderByDesc('source_revision')
                ->first();
            $catalog = $mapping?->catalogRevision;
            if ($mapping && $catalog?->product_id === $product->id) {
                $planEntitlements = [
                    'schema_version' => 1,
                    'source' => 'product_platform',
                    'catalog_revision' => $catalog->catalog_revision,
                    'source_revision' => $mapping->source_revision,
                    'grants' => $mapping->grants,
                ];
            }
        }

        return [
            'uuid' => $link->uuid,
            'license_uuid' => $license->uuid,
            'product_code' => strtoupper((string) $link->product()->value('code')),
            'business_uuid' => $link->business_uuid,
            'status' => $link->status,
            'license_status' => $subscription?->status->value ?? $license->status,
            'subscription_uuid' => $subscription?->uuid,
            'subscription_status' => $subscription?->status->value,
            'plan' => [
                'uuid' => $subscription?->plan()->value('uuid'),
                'name' => $subscription?->plan()->value('name'),
            ],
            'starts_at' => $subscription?->starts_at?->toISOString(),
            'ends_at' => $subscription?->ends_at?->toISOString(),
            'expires_at' => $license->expires_at?->toISOString(),
            'grace_expires_at' => $subscription?->grace_ends_at?->toISOString(),
            'entitlement_revision' => $subscription?->entitlement_revision,
            'entitlements' => $subscription?->entitlements()
                ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', now()))
                ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', now()))
                ->orderBy('feature_key')
                ->get()
                ->map(fn ($entitlement) => [
                    'key' => $entitlement->feature_key,
                    'name' => $entitlement->feature_name,
                    'enabled' => $entitlement->enabled,
                    'limit' => $entitlement->limit_value,
                ])->values()->all() ?? [],
            'entitlement_framework' => $planEntitlements,
            'requested_at' => $link->created_at?->toISOString(),
            'approved_at' => $link->approved_at?->toISOString(),
            'rejected_at' => $link->rejected_at?->toISOString(),
            'revoked_at' => $link->revoked_at?->toISOString(),
        ];
    }

    private function assertIntegrationScope(ApiClient $client): void
    {
        if (! collect($client->scopes ?? [])->contains('licensing:account-link')) {
            throw new PlatformAccountLinkException('insufficient_scope', 'This API credential is not authorized for platform licensing.', 403);
        }
    }
}
