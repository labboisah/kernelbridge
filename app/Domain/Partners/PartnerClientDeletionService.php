<?php

namespace App\Domain\Partners;

use App\Domain\Audit\Contracts\AuditRecorder;
use App\Domain\Customers\Services\CustomerManager;
use App\Domain\Licensing\Services\InstallationActivationService;
use App\Domain\Licensing\Services\PlatformAccountLinkService;
use App\Domain\Subscriptions\Services\SubscriptionService;
use App\Enums\CustomerStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Customer;
use App\Models\CustomerCreditEntry;
use App\Models\Invoice;
use App\Models\LicenseActivationCode;
use App\Models\LicenseInstallation;
use App\Models\LicensePlatformAccountLink;
use App\Models\SoftwareLicense;
use App\Models\Subscription;
use App\Models\SubscriptionPackageOrder;
use App\Models\SubscriptionPlanChangeOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final readonly class PartnerClientDeletionService
{
    public function __construct(
        private AuditRecorder $audit,
        private CustomerManager $customers,
        private InstallationActivationService $activations,
        private PlatformAccountLinkService $platformLinks,
        private SubscriptionService $subscriptions,
    ) {}

    public function deleteClient(Customer $customer, User $actor): string
    {
        $result = DB::transaction(function () use ($customer, $actor): array {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $subscriptions = Subscription::query()->where('customer_id', $customer->id)->lockForUpdate()->get();

            if ($this->hasCustomerFinancialHistory($customer)
                || $subscriptions->contains(fn (Subscription $subscription): bool => $this->hasSubscriptionFinancialHistory($subscription))) {
                foreach ($subscriptions as $subscription) {
                    $this->cancelIfActive($subscription, $actor, 'Client archived by partner.');
                }
                if ($customer->status !== CustomerStatus::Inactive) {
                    $customer->forceFill(['status' => CustomerStatus::Inactive])->save();
                }
                $this->audit->record('partner.client_archived', $actor, [
                    'customer_uuid' => $customer->uuid,
                    'reason' => 'financial_history_retained',
                ], $customer);

                return ['status' => 'archived', 'attachments' => []];
            }

            foreach ($subscriptions as $subscription) {
                $this->deleteUnbilledSubscription($subscription, $actor);
            }

            $quotationIds = DB::table('quotations')->where('customer_id', $customer->id)->pluck('id');
            DB::table('quotation_items')->whereIn('quotation_id', $quotationIds)->delete();
            DB::table('quotations')->whereIn('id', $quotationIds)->delete();

            $ticketIds = DB::table('support_tickets')->where('customer_id', $customer->id)->pluck('id');
            $messageIds = DB::table('support_messages')->whereIn('support_ticket_id', $ticketIds)->pluck('id');
            $attachments = DB::table('support_attachments')
                ->whereIn('support_message_id', $messageIds)
                ->get(['disk', 'path'])
                ->map(fn (object $attachment): array => ['disk' => $attachment->disk, 'path' => $attachment->path])
                ->all();
            DB::table('support_attachments')->whereIn('support_message_id', $messageIds)->delete();
            DB::table('support_messages')->whereIn('id', $messageIds)->delete();
            DB::table('support_tickets')->whereIn('id', $ticketIds)->delete();

            $this->audit->record('partner.client_deleted', $actor, [
                'customer_uuid' => $customer->uuid,
                'subscriptions_deleted' => $subscriptions->count(),
            ], $customer);
            $this->customers->delete($customer, $actor);

            return ['status' => 'deleted', 'attachments' => $attachments];
        });

        foreach ($result['attachments'] as $attachment) {
            $disk = Storage::disk($attachment['disk']);
            if ($disk->exists($attachment['path']) && ! $disk->delete($attachment['path'])) {
                throw new RuntimeException('A client support attachment could not be deleted.');
            }
        }

        return $result['status'];
    }

    public function deleteOrCancelSubscription(Subscription $subscription, User $actor): string
    {
        return DB::transaction(function () use ($subscription, $actor): string {
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            if ($this->hasSubscriptionFinancialHistory($subscription)) {
                $this->cancelIfActive($subscription, $actor, 'Subscription cancelled by partner.');
                $this->audit->record('partner.subscription_retained', $actor, [
                    'subscription_uuid' => $subscription->uuid,
                    'reason' => 'financial_history_retained',
                ], $subscription);

                return 'cancelled';
            }

            $this->deleteUnbilledSubscription($subscription, $actor);

            return 'deleted';
        });
    }

    private function hasCustomerFinancialHistory(Customer $customer): bool
    {
        return Invoice::query()->where('customer_id', $customer->id)->exists()
            || DB::table('payments')->where('customer_id', $customer->id)->exists()
            || CustomerCreditEntry::query()->where('customer_id', $customer->id)->exists();
    }

    private function hasSubscriptionFinancialHistory(Subscription $subscription): bool
    {
        return $subscription->invoice_id !== null
            || SubscriptionPackageOrder::query()->where('subscription_id', $subscription->id)->whereNotNull('invoice_id')->exists()
            || SubscriptionPlanChangeOrder::query()->where('subscription_id', $subscription->id)->exists()
            || CustomerCreditEntry::query()->where('subscription_id', $subscription->id)->exists();
    }

    private function cancelIfActive(Subscription $subscription, User $actor, string $reason): void
    {
        if (! in_array($subscription->status, [SubscriptionStatus::Cancelled, SubscriptionStatus::Expired], true)) {
            $this->subscriptions->cancel($subscription, $actor, $reason);
        }
    }

    private function deleteUnbilledSubscription(Subscription $subscription, User $actor): void
    {
        $licenses = SoftwareLicense::query()->where('subscription_id', $subscription->id)->get();
        foreach ($licenses as $license) {
            foreach ($license->platformAccountLinks()->where('status', '!=', 'revoked')->get() as $link) {
                $this->platformLinks->revoke($link, $actor, source: 'partner_portal');
            }

            $license->installations()->where('status', 'active')->get()->each(
                fn (LicenseInstallation $installation) => $this->activations->revokeForAdmin($installation, $actor),
            );
            $license->activationCodes()->where('status', 'issued')->where('expires_at', '>', now())->get()->each(
                fn (LicenseActivationCode $code) => $this->activations->revokeCodeForAdmin($code, $actor),
            );
        }

        $licenseIds = $licenses->modelKeys();
        $linkIds = LicensePlatformAccountLink::query()->whereIn('software_license_id', $licenseIds)->pluck('id');
        DB::table('entitlement_source_grants')->whereIn('software_license_id', $licenseIds)->delete();
        LicenseActivationCode::query()->whereIn('software_license_id', $licenseIds)->delete();
        LicenseInstallation::query()->whereIn('software_license_id', $licenseIds)->delete();
        DB::table('license_activations')->whereIn('software_license_id', $licenseIds)->delete();
        LicensePlatformAccountLink::query()->whereIn('id', $linkIds)->delete();
        SoftwareLicense::query()->whereIn('id', $licenseIds)->get()->each->delete();

        DB::table('api_clients')->where('subscription_id', $subscription->id)->update(['subscription_id' => null]);
        DB::table('subscription_package_orders')->where('subscription_id', $subscription->id)->delete();
        DB::table('subscription_changes')->where('subscription_id', $subscription->id)->delete();
        DB::table('subscription_entitlements')->where('subscription_id', $subscription->id)->delete();

        $this->audit->record('partner.subscription_deleted', $actor, [
            'subscription_uuid' => $subscription->uuid,
            'customer_uuid' => $subscription->customer()->value('uuid'),
        ], $subscription);
        $subscription->delete();
    }
}
