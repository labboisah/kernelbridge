<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Domain\Finance\Services\InvoiceManager;
use App\Models\Customer;
use App\Models\CustomerCreditEntry;
use App\Models\Invoice;
use App\Models\LicenseActivationCode;
use App\Models\LicenseInstallation;
use App\Models\LicensePlatformAccountLink;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Product;
use App\Models\SoftwareLicense;
use App\Models\Subscription;
use App\Models\SubscriptionPlanChangeOrder;
use App\Models\SubscriptionEntitlement;
use App\Models\SupportTicket;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class CustomerPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleAndPermissionSeeder::class, ProductSeeder::class, PlanSeeder::class]);
    }

    public function test_customer_portal_returns_only_linked_commercial_records(): void
    {
        [$user, $customer] = $this->account('customer@example.com', 'KBT-CUS-000001');
        [, $other] = $this->account('other@example.com', 'KBT-CUS-000002');
        $plan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $customer->products()->attach($plan->product_id);
        $invoice = $this->invoice($customer, $user, 'KBT-INV-2026-000001');
        $this->invoice($other, $user, 'KBT-INV-2026-000002');
        $subscription = Subscription::factory()->create(['customer_id' => $customer->id, 'product_id' => $plan->product_id, 'plan_id' => $plan->id, 'invoice_id' => $invoice->id, 'status' => 'active', 'created_by' => $user->id]);
        $this->artisan('licenses:issue', ['subscription' => $subscription->uuid])->assertSuccessful();
        SupportTicket::factory()->create(['customer_id' => $customer->id, 'product_id' => $plan->product_id, 'opened_by' => $user->id, 'status' => 'open']);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Customer/Dashboard')
            ->where('summary.active_subscriptions', 1)
            ->where('summary.active_licenses', 1)
            ->where('summary.open_tickets', 1)
            ->has('invoices', 1)
            ->where('invoices.0.number', 'KBT-INV-2026-000001')
            ->has('subscriptions', 1)
            ->has('licenses', 1));
    }

    public function test_verified_login_can_be_linked_with_the_controlled_operator_command(): void
    {
        $user = User::factory()->create(['email' => 'verified@example.com']);
        $customer = Customer::factory()->create(['customer_number' => 'KBT-CUS-000010']);

        $this->artisan('customer:link-user', ['customer' => $customer->customer_number, 'email' => $user->email, '--primary' => true])->assertSuccessful();

        $this->assertTrue($user->fresh()->hasRole(UserRole::Customer->value));
        $this->assertDatabaseHas('customer_user', ['customer_id' => $customer->id, 'user_id' => $user->id, 'is_primary' => true]);
    }

    public function test_customer_account_sections_only_return_linked_records(): void
    {
        [$user, $customer] = $this->account('portal@example.com', 'KBT-CUS-000020');
        [, $other] = $this->account('outsider@example.com', 'KBT-CUS-000021');
        $plan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $invoice = $this->invoice($customer, $user, 'KBT-INV-2026-000020');
        $this->invoice($other, $user, 'KBT-INV-2026-000021');
        Subscription::factory()->create(['customer_id' => $customer->id, 'product_id' => $plan->product_id, 'plan_id' => $plan->id, 'invoice_id' => $invoice->id, 'status' => 'active', 'created_by' => $user->id]);

        $this->actingAs($user)->get(route('portal.services.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Customer/Services/Index')->has('services', 1));
        $this->get(route('portal.invoices.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Customer/Invoices/Index')->has('invoices', 1)->where('invoices.0.number', 'KBT-INV-2026-000020'));
        $this->get(route('portal.payments.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Customer/Payments/Index')->has('payments', 0));
    }

    public function test_customer_subscription_screen_shows_only_linked_subscription_information_and_change_action(): void
    {
        [$user, $customer] = $this->account('subscription@example.com', 'KBT-CUS-000023');
        [, $other] = $this->account('subscription-outsider@example.com', 'KBT-CUS-000024');
        $plan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'product_id' => $plan->product_id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        Subscription::factory()->create([
            'customer_id' => $other->id,
            'product_id' => $plan->product_id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)->get(route('portal.subscriptions.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Customer/Subscriptions/Index')
            ->has('subscriptions', 1)
            ->where('subscriptions.0.uuid', $subscription->uuid)
            ->where('subscriptions.0.product', $plan->product->name)
            ->where('subscriptions.0.plan', $plan->name)
            ->where('subscriptions.0.change_url', route('portal.services.edit', $subscription))
            ->missing('subscriptions.1'));
    }

    public function test_customer_organization_screen_shows_only_linked_account_details(): void
    {
        [$user, $customer] = $this->account('organization@example.com', 'KBT-CUS-000025');
        [, $other] = $this->account('organization-outsider@example.com', 'KBT-CUS-000026');
        $customer->update([
            'type' => 'organization',
            'name' => 'Example Hospital',
            'website' => 'https://hospital.example',
            'tax_id' => 'TAX-123',
            'billing_address' => '12 Health Avenue',
            'city' => 'Lagos',
            'state' => 'Lagos',
            'country' => 'NG',
        ]);
        $customer->contacts()->create([
            'name' => 'Primary Contact',
            'job_title' => 'Administrator',
            'email' => 'contact@hospital.example',
            'phone' => '+2348000000000',
            'is_primary' => true,
        ]);

        $this->actingAs($user)->get(route('portal.organization.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Customer/Organization/Index')
            ->has('organizations', 1)
            ->where('organizations.0.name', 'Example Hospital')
            ->where('organizations.0.type', 'organization')
            ->where('organizations.0.website', 'https://hospital.example')
            ->where('organizations.0.tax_id', 'TAX-123')
            ->where('organizations.0.contacts.0.name', 'Primary Contact')
            ->where('organizations.0.contacts.0.email', 'contact@hospital.example')
            ->missing('organizations.1'))
            ->assertDontSee($other->name);
    }

    public function test_customer_services_do_not_expose_client_app_setup_values(): void
    {
        [$user, $customer] = $this->account('setup@example.com', 'KBT-CUS-000022');
        $plan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $invoice = $this->invoice($customer, $user, 'KBT-INV-2026-000022');
        $subscription = Subscription::factory()->create(['customer_id' => $customer->id, 'product_id' => $plan->product_id, 'plan_id' => $plan->id, 'invoice_id' => $invoice->id, 'status' => 'active', 'created_by' => $user->id]);
        $this->artisan('licenses:issue', ['subscription' => $subscription->uuid])->assertSuccessful();

        $this->actingAs($user)->get(route('portal.services.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Customer/Services/Index')
            ->missing('services.0.client_setup'));
    }

    public function test_direct_license_issues_a_one_time_installation_code_without_showing_the_legacy_key(): void
    {
        [$user, $customer] = $this->account('activation@example.com', 'KBT-CUS-000050');
        $plan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $product = Product::query()->findOrFail($plan->product_id);
        $product->forceFill(['licensing_mode' => 'direct'])->save();
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'created_by' => $user->id,
        ]);
        $license = app(\App\Domain\Licensing\Services\LicenseService::class)->issue($subscription)['license'];
        SubscriptionEntitlement::query()->create([
            'subscription_id' => $subscription->id,
            'feature_key' => 'max_server_installations',
            'feature_name' => 'Installations',
            'enabled' => true,
            'limit_value' => '2',
            'source_plan_id' => $plan->id,
            'effective_from' => now()->subDay(),
        ]);
        $expiredCode = LicenseActivationCode::query()->create([
            'software_license_id' => $license->id,
            'product_id' => $product->id,
            'code_lookup' => hash_hmac('sha256', 'EXPIRED-CODE', (string) config('app.key')),
            'code_hash' => Hash::make('EXPIRED-CODE'),
            'status' => 'issued',
            'expires_at' => now()->subHour(),
        ]);

        $this->actingAs($user)->get(route('portal.licenses.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Customer/Licenses/Index')
            ->where('licenses.0.licensing_mode', 'direct')
            ->where('licenses.0.license_key', null)
            ->where('licenses.0.uuid', $license->uuid)
            ->where('licenses.0.activation_codes.0.status', 'expired'));

        $response = $this->from(route('portal.licenses.index'))->post(route('portal.licenses.activation-codes.issue', $license->uuid), [
            'replace_code_uuid' => $expiredCode->uuid,
        ]);
        $response->assertRedirect(route('portal.licenses.index'));
        $activationCode = session('activation_code');

        $this->assertIsArray($activationCode);
        $this->assertSame($license->uuid, $activationCode['license_uuid']);
        $this->assertStringStartsWith('KBI-', $activationCode['code']);
        $storedCode = LicenseActivationCode::query()
            ->where('code_lookup', hash_hmac('sha256', $activationCode['code'], (string) config('app.key')))
            ->firstOrFail();
        $this->assertSame('issued', $storedCode->status);
        $this->assertTrue(Hash::check($activationCode['code'], $storedCode->code_hash));
        $this->assertSame($user->id, $storedCode->issued_by);
        $this->assertSame('revoked', $expiredCode->fresh()->status);
        $this->assertSame($storedCode->id, $expiredCode->fresh()->replaced_by_id);
        $this->get(route('portal.licenses.index'))->assertInertia(fn (Assert $page) => $page
            ->where('flash.activation_code.code', $activationCode['code'])
            ->where('flash.activation_code.license_uuid', $license->uuid)
            ->has('flash.activation_code.expires_at'));
        $this->get(route('portal.licenses.index'))->assertInertia(fn (Assert $page) => $page
            ->where('flash.activation_code', null));
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'license.activation_code.issued',
            'actor_id' => $user->id,
        ]);
    }

    public function test_customer_can_submit_payment_evidence_for_own_account(): void
    {
        Storage::fake('public');
        [$user, $customer] = $this->account('payer@example.com', 'KBT-CUS-000030');

        $this->actingAs($user)->post(route('portal.payments.store'), [
            'customer_uuid' => $customer->uuid, 'amount' => '1250.00', 'currency' => 'ngn',
            'payment_method' => 'bank_transfer', 'transaction_reference' => 'CUST-BANK-001',
            'payment_date' => today()->toDateString(), 'proof_of_payment' => UploadedFile::fake()->image('receipt.jpg'),
        ])->assertRedirect(route('portal.payments.index'));

        $payment = Payment::query()->where('transaction_reference', 'CUST-BANK-001')->firstOrFail();
        $this->assertSame($customer->id, $payment->customer_id);
        $this->assertSame('pending', $payment->status->value);
        Storage::disk('public')->assertExists($payment->proof_of_payment);
    }

    public function test_customer_can_revoke_its_unified_installation_and_release_the_seat(): void
    {
        [$user, $customer] = $this->account('installation-owner@example.com', 'KBT-CUS-000031');
        $product = Product::factory()->create(['code' => 'DIRECT']);
        $plan = Plan::factory()->create(['product_id' => $product->id, 'slug' => 'installation-revocation']);
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        $license = SoftwareLicense::factory()->create([
            'subscription_id' => $subscription->id,
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'status' => 'active',
        ]);
        $installation = LicenseInstallation::query()->create([
            'software_license_id' => $license->id,
            'product_id' => $product->id,
            'installation_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'credential_hash' => hash('sha256', 'installation-secret'),
            'status' => 'active',
            'activated_at' => now(),
        ]);

        $this->actingAs($user)
            ->post(route('portal.licenses.installations.revoke', $installation->uuid))
            ->assertRedirect();

        $this->assertSame('revoked', $installation->fresh()->status);
        $this->assertNotNull($installation->fresh()->revoked_at);
        $this->assertSame(0, app(\App\Domain\Licensing\Services\InstallationSeatAllocator::class)->used($license));
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'license.installation.revoked',
            'actor_id' => $user->id,
            'entity_type' => LicenseInstallation::class,
        ]);

        [$otherUser] = $this->account('other-installation-owner@example.com', 'KBT-CUS-000032');
        $this->actingAs($otherUser)
            ->post(route('portal.licenses.installations.revoke', $installation->uuid))
            ->assertForbidden();
    }

    public function test_primary_customer_can_unlink_a_platform_account_and_revoke_its_installations(): void
    {
        [$user, $customer] = $this->account('platform-link-owner@example.com', 'KBT-CUS-000033');
        $product = Product::factory()->create(['code' => 'PLATFORM']);
        $plan = Plan::factory()->create(['product_id' => $product->id, 'slug' => 'platform-link-revocation']);
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'created_by' => $user->id,
        ]);
        $license = SoftwareLicense::factory()->create([
            'subscription_id' => $subscription->id,
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'status' => 'active',
        ]);
        $link = LicensePlatformAccountLink::query()->create([
            'software_license_id' => $license->id,
            'product_id' => $product->id,
            'business_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'status' => 'approved',
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
        ]);
        $installation = LicenseInstallation::query()->create([
            'software_license_id' => $license->id,
            'product_id' => $product->id,
            'license_platform_account_link_id' => $link->id,
            'installation_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'business_uuid' => $link->business_uuid,
            'credential_hash' => hash('sha256', 'linked-installation-secret'),
            'credential_encrypted' => encrypt('linked-installation-secret'),
            'status' => 'active',
            'activated_at' => now(),
        ]);
        $code = LicenseActivationCode::query()->create([
            'software_license_id' => $license->id,
            'product_id' => $product->id,
            'license_platform_account_link_id' => $link->id,
            'bound_installation_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'code_lookup' => hash('sha256', 'unused-platform-code'),
            'code_hash' => hash('sha256', 'unused-platform-code'),
            'status' => 'issued',
            'expires_at' => now()->addHours(12),
        ]);

        $nonPrimaryUser = User::factory()->create(['email' => 'platform-link-member@example.com']);
        $nonPrimaryUser->assignRole(UserRole::Customer->value);
        $customer->users()->attach($nonPrimaryUser->id, ['is_primary' => false]);

        $this->actingAs($nonPrimaryUser)
            ->post(route('portal.platform-account-links.revoke', $link->uuid))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('portal.platform-account-links.revoke', $link->uuid))
            ->assertRedirect();

        $this->assertSame('revoked', $link->fresh()->status);
        $this->assertNotNull($link->fresh()->revoked_at);
        $this->assertSame('revoked', $installation->fresh()->status);
        $this->assertNotNull($installation->fresh()->revoked_at);
        $this->assertNull($installation->fresh()->credential_encrypted);
        $this->assertSame('revoked', $code->fresh()->status);
        $this->assertNotNull($code->fresh()->revoked_at);
        $this->assertSame(0, app(\App\Domain\Licensing\Services\InstallationSeatAllocator::class)->used($license));
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'license.platform_account_link.revoked',
            'actor_id' => $user->id,
            'entity_type' => LicensePlatformAccountLink::class,
        ]);
    }

    public function test_customer_can_create_update_suspend_and_cancel_services_without_hard_deletion(): void
    {
        [$user, $customer] = $this->account('services@example.com', 'KBT-CUS-000035');
        $plan = Plan::query()->where('slug', 'basic')->where('is_public', true)->firstOrFail();

        $this->actingAs($user)->post(route('portal.services.store'), [
            'product_uuid' => $plan->product->uuid, 'plan_uuid' => $plan->uuid, 'auto_renew' => true,
        ])->assertRedirect();
        $subscription = Subscription::query()->where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame('pending', $subscription->status->value);

        $this->put(route('portal.services.update', $subscription), ['plan_uuid' => $plan->uuid, 'auto_renew' => false])->assertRedirect();
        $this->assertFalse($subscription->fresh()->auto_renew);

        $this->post(route('portal.services.suspend', $subscription), ['reason' => 'Temporarily pausing deployment'])->assertRedirect(route('portal.services.index'));
        $this->assertSame('suspended', $subscription->fresh()->status->value);

        $this->delete(route('portal.services.destroy', $subscription), ['reason' => 'No longer require this service'])->assertRedirect(route('portal.services.index'));
        $this->assertSame('cancelled', $subscription->fresh()->status->value);
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('subscription_changes', ['subscription_id' => $subscription->id, 'change_type' => 'cancelled']);
    }

    public function test_customer_plan_change_waits_for_payment_and_downgrade_records_credit(): void
    {
        [$user, $customer] = $this->account('plan-change@example.com', 'KBT-CUS-000044');
        $currentPlan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $upgradePlan = Plan::factory()->create([
            'product_id' => $currentPlan->product_id,
            'price' => number_format((float) $currentPlan->price + 10000, 2, '.', ''),
            'currency' => $currentPlan->currency,
            'billing_cycle' => $currentPlan->billing_cycle,
        ]);
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'product_id' => $currentPlan->product_id,
            'plan_id' => $currentPlan->id,
            'status' => 'active',
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->addDays(20),
            'price' => $currentPlan->price,
            'currency' => $currentPlan->currency,
            'billing_cycle' => $currentPlan->billing_cycle,
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)->put(route('portal.services.update', $subscription), [
            'plan_uuid' => $upgradePlan->uuid,
            'auto_renew' => true,
        ])->assertRedirect();
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $order = SubscriptionPlanChangeOrder::query()->sole();
        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('pending', $order->status);

        $this->get(route('portal.services.edit', $subscription))->assertInertia(fn (Assert $page) => $page
            ->where('service.can_change_plan', false)
            ->where('service.pending_plan_change.invoice_uuid', $invoice->uuid)
            ->where('service.pending_plan_change.can_cancel', true));

        app(InvoiceManager::class)->payment($invoice, [
            'amount' => $invoice->balance,
            'method' => 'bank_transfer',
            'reference' => 'CUSTOMER-PLAN-CHANGE-PAYMENT',
            'paid_at' => now(),
        ], $user);
        $this->assertSame($upgradePlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('applied', $order->fresh()->status);

        $invoiceCount = Invoice::query()->count();
        $this->put(route('portal.services.update', $subscription), [
            'plan_uuid' => $currentPlan->uuid,
            'auto_renew' => false,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertSame($invoiceCount, Invoice::query()->count());
        $this->assertGreaterThan(0, (float) CustomerCreditEntry::query()
            ->where('subscription_id', $subscription->id)->sum('amount'));
    }

    public function test_flutterwave_payment_applies_a_pending_customer_plan_change(): void
    {
        config(['services.flutterwave.secret_key' => 'FLWSECK_TEST-safe', 'services.flutterwave.base_url' => 'https://api.flutterwave.com/v3']);
        [$user, $customer] = $this->account('online-plan-change@example.com', 'KBT-CUS-000047');
        $currentPlan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $upgradePlan = Plan::factory()->create([
            'product_id' => $currentPlan->product_id,
            'price' => number_format((float) $currentPlan->price + 10000, 2, '.', ''),
            'currency' => $currentPlan->currency,
            'billing_cycle' => $currentPlan->billing_cycle,
        ]);
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'product_id' => $currentPlan->product_id,
            'plan_id' => $currentPlan->id,
            'status' => 'active',
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->addDays(20),
            'price' => $currentPlan->price,
            'currency' => $currentPlan->currency,
            'billing_cycle' => $currentPlan->billing_cycle,
            'created_by' => $user->id,
        ]);
        $this->actingAs($user)->put(route('portal.services.update', $subscription), [
            'plan_uuid' => $upgradePlan->uuid,
            'auto_renew' => true,
        ])->assertRedirect();
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $order = SubscriptionPlanChangeOrder::query()->sole();

        Http::fake([
            'https://api.flutterwave.com/v3/payments' => Http::response([
                'status' => 'success',
                'data' => ['link' => 'https://checkout.flutterwave.test/plan-change'],
            ]),
        ]);
        $this->post(route('portal.invoices.pay-online', $invoice))->assertRedirect('https://checkout.flutterwave.test/plan-change');
        $reference = Payment::query()->where('provider', 'flutterwave')->value('transaction_reference');
        Http::fake([
            'https://api.flutterwave.com/v3/transactions/98766/verify' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 98766,
                    'status' => 'successful',
                    'amount' => $invoice->balance,
                    'currency' => $invoice->currency,
                    'tx_ref' => $reference,
                    'payment_type' => 'card',
                ],
            ]),
        ]);

        $this->get(route('payments.flutterwave.callback', [
            'status' => 'successful',
            'tx_ref' => $reference,
            'transaction_id' => '98766',
        ]))->assertRedirect(route('portal.invoices.show', $invoice));

        $this->assertSame($upgradePlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('applied', $order->fresh()->status);
        $this->assertSame('paid', $invoice->fresh()->status->value);

        $order->update(['status' => 'pending', 'applied_at' => null]);
        $subscription->update(['plan_id' => $currentPlan->id, 'price' => $currentPlan->price]);
        $this->get(route('payments.flutterwave.callback', [
            'status' => 'successful',
            'tx_ref' => $reference,
            'transaction_id' => '98766',
        ]))->assertRedirect(route('portal.invoices.show', $invoice));
        $this->assertSame($upgradePlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('applied', $order->fresh()->status);
    }

    public function test_customer_can_buy_a_free_lifetime_plan_with_a_one_time_setup_invoice(): void
    {
        [$user, $customer] = $this->account('free-plan@example.com', 'KBT-CUS-000045');
        $cataloguePlan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $freePlan = Plan::factory()->create([
            'product_id' => $cataloguePlan->product_id,
            'billing_cycle' => 'lifetime',
            'price' => '0.00',
            'setup_fee' => '1250.00',
            'trial_days' => 0,
            'currency' => $cataloguePlan->currency,
        ]);

        $this->actingAs($user)->post(route('portal.services.store'), [
            'product_uuid' => $cataloguePlan->product->uuid,
            'plan_uuid' => $freePlan->uuid,
            'auto_renew' => true,
        ])->assertRedirect();

        $subscription = Subscription::query()->where('customer_id', $customer->id)->sole();
        $invoice = Invoice::query()->sole();
        $this->assertSame('pending', $subscription->status->value);
        $this->assertSame('lifetime', $subscription->billing_cycle->value);
        $this->assertFalse($subscription->auto_renew);
        $this->assertNull($subscription->ends_at);
        $this->assertSame('1250.00', $invoice->subtotal);
        $this->assertSame('1250.00', $invoice->items()->where('description', 'One-time setup and installation')->value('unit_price'));

        app(InvoiceManager::class)->payment($invoice, [
            'amount' => $invoice->balance,
            'method' => 'bank_transfer',
            'reference' => 'CUSTOMER-FREE-PLAN-SETUP',
            'paid_at' => now(),
        ], $user);

        $this->assertSame('active', $subscription->fresh()->status->value);
        $this->assertNull($subscription->fresh()->ends_at);
        $this->assertSame('paid', $invoice->fresh()->status->value);
    }

    public function test_customer_lifetime_upgrade_uses_unused_value_and_account_credit_before_invoicing(): void
    {
        [$user, $customer] = $this->account('lifetime-upgrade@example.com', 'KBT-CUS-000046');
        $currentPlan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $lifetimePlan = Plan::factory()->create([
            'product_id' => $currentPlan->product_id,
            'billing_cycle' => 'lifetime',
            'price' => '7500.00',
            'setup_fee' => '9000.00',
            'trial_days' => 0,
            'currency' => $currentPlan->currency,
        ]);
        $paidInvoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'paid',
            'vat_rate' => '0.00',
            'total' => '10000.00',
            'balance' => '0.00',
            'amount_paid' => '10000.00',
            'created_by' => $user->id,
        ]);
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'product_id' => $currentPlan->product_id,
            'plan_id' => $currentPlan->id,
            'invoice_id' => $paidInvoice->id,
            'status' => 'active',
            'starts_at' => now()->subDays(15),
            'ends_at' => now()->addDays(15),
            'price' => '10000.00',
            'currency' => $currentPlan->currency,
            'billing_cycle' => 'monthly',
            'created_by' => $user->id,
        ]);
        CustomerCreditEntry::query()->create([
            'customer_id' => $customer->id,
            'reference' => 'existing-lifetime-credit',
            'currency' => $currentPlan->currency,
            'amount' => '1000.00',
            'description' => 'Existing account credit.',
            'created_by' => $user->id,
        ]);
        $expectedLifetimeTotal = app(\App\Domain\Sales\Services\QuotationCalculator::class)->calculate([[
            'quantity' => '1',
            'unit_price' => $lifetimePlan->price,
            'discount' => '0.00',
            'tax' => '0.00',
        ]], \App\Models\BillingSetting::vatRate())['total'];

        $this->actingAs($user)->put(route('portal.services.update', $subscription), [
            'plan_uuid' => $lifetimePlan->uuid,
            'auto_renew' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $changeInvoice = Invoice::query()->latest('id')->firstOrFail();
        $order = SubscriptionPlanChangeOrder::query()->sole();
        $this->assertSame('7500.00', $changeInvoice->subtotal);
        $this->assertSame($expectedLifetimeTotal, $changeInvoice->total);
        $this->assertGreaterThan(0, (float) $changeInvoice->balance);
        $this->assertSame('partially_paid', $changeInvoice->status->value);
        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('pending', $order->status);

        app(InvoiceManager::class)->payment($changeInvoice, [
            'amount' => $changeInvoice->balance,
            'method' => 'bank_transfer',
            'reference' => 'CUSTOMER-LIFETIME-UPGRADE',
            'paid_at' => now(),
        ], $user);

        $this->assertSame($lifetimePlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('lifetime', $subscription->fresh()->billing_cycle->value);
        $this->assertNull($subscription->fresh()->ends_at);
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertSame('applied', $order->fresh()->status);
    }

    public function test_customer_can_switch_to_free_immediately_and_keep_unused_term_as_credit(): void
    {
        [$user, $customer] = $this->account('free-switch@example.com', 'KBT-CUS-000047');
        $currentPlan = Plan::factory()->create(['price' => '1000.00', 'billing_cycle' => 'monthly']);
        $freePlan = Plan::factory()->create([
            'product_id' => $currentPlan->product_id,
            'billing_cycle' => 'lifetime',
            'price' => '0.00',
            'setup_fee' => '5000.00',
            'trial_days' => 0,
            'currency' => $currentPlan->currency,
        ]);
        $paidInvoice = Invoice::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'paid',
            'vat_rate' => '0.00',
            'total' => '1000.00',
            'balance' => '0.00',
            'amount_paid' => '1000.00',
            'created_by' => $user->id,
        ]);
        $subscription = Subscription::factory()->create([
            'customer_id' => $customer->id,
            'product_id' => $currentPlan->product_id,
            'plan_id' => $currentPlan->id,
            'invoice_id' => $paidInvoice->id,
            'status' => 'active',
            'starts_at' => now()->subDays(15),
            'ends_at' => now()->addDays(15),
            'price' => '1000.00',
            'currency' => $currentPlan->currency,
            'billing_cycle' => 'monthly',
            'created_by' => $user->id,
        ]);
        $invoiceCount = Invoice::query()->count();

        $this->actingAs($user)->put(route('portal.services.update', $subscription), [
            'plan_uuid' => $freePlan->uuid,
            'auto_renew' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($invoiceCount, Invoice::query()->count());
        $this->assertSame($freePlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('lifetime', $subscription->fresh()->billing_cycle->value);
        $this->assertNull($subscription->fresh()->ends_at);
        $this->assertFalse($subscription->fresh()->auto_renew);
        $this->assertGreaterThan(0, (float) CustomerCreditEntry::query()
            ->where('subscription_id', $subscription->id)->sum('amount'));
    }

    public function test_service_form_separates_products_and_plans_and_exposes_database_features(): void
    {
        [$user, $customer] = $this->account('selector@example.com', 'KBT-CUS-000038');

        $this->actingAs($user)->get(route('portal.services.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Customer/Services/Create')
            ->where('customer.uuid', $customer->uuid)
            ->has('products', 4)
            ->has('plans', 8)
            ->has('plans.0.features')
            ->missing('accounts'));
    }

    public function test_verified_flutterwave_payment_pays_invoice_records_payment_and_activates_service(): void
    {
        config(['services.flutterwave.secret_key' => 'FLWSECK_TEST-safe', 'services.flutterwave.base_url' => 'https://api.flutterwave.com/v3']);
        [$user] = $this->account('online-payer@example.com', 'KBT-CUS-000039');
        $plan = Plan::query()->where('slug', 'basic')->firstOrFail();
        Http::fake(['https://api.flutterwave.com/v3/payments' => Http::response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.test/pay/123']])]);

        $this->actingAs($user)->withHeader('X-Inertia', 'true')
            ->post(route('portal.services.store'), ['product_uuid' => $plan->product->uuid, 'plan_uuid' => $plan->uuid, 'auto_renew' => true])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://checkout.flutterwave.test/pay/123');
        $invoice = Invoice::query()->firstOrFail();
        $subscription = Subscription::query()->firstOrFail();

        $reference = Payment::query()->where('provider', 'flutterwave')->value('transaction_reference');
        Http::fake(['https://api.flutterwave.com/v3/transactions/98765/verify' => Http::response(['status' => 'success', 'data' => ['id' => 98765, 'status' => 'successful', 'amount' => $invoice->total, 'currency' => $plan->currency, 'tx_ref' => $reference, 'payment_type' => 'card']])]);
        $this->flushHeaders()->get(route('payments.flutterwave.callback', ['status' => 'successful', 'tx_ref' => $reference, 'transaction_id' => '98765']))->assertRedirect(route('portal.invoices.show', $invoice));
        $this->get(route('payments.flutterwave.callback', ['status' => 'successful', 'tx_ref' => $reference, 'transaction_id' => '98765']))->assertRedirect(route('portal.invoices.show', $invoice));

        $this->assertSame('paid', $invoice->fresh()->status->value);
        $this->assertSame('active', $subscription->fresh()->status->value);
        $this->assertDatabaseCount('software_licenses', 1);
        $license = SoftwareLicense::query()->where('subscription_id', $subscription->id)->firstOrFail();
        $this->assertNotNull(data_get($license->metadata, 'encrypted_license_key'));
        $this->assertDatabaseHas('payments', ['transaction_reference' => $reference, 'provider' => 'flutterwave', 'status' => 'verified']);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertDatabaseCount('software_licenses', 1);
    }

    public function test_inertia_online_payment_request_receives_an_external_location_response(): void
    {
        config(['services.flutterwave.secret_key' => 'FLWSECK_TEST-safe', 'services.flutterwave.base_url' => 'https://api.flutterwave.com/v3']);
        [$user, $customer] = $this->account('inertia-payer@example.com', 'KBT-CUS-000042');
        $invoice = $this->invoice($customer, $user, 'KBT-INV-2026-000042');
        Http::fake(['https://api.flutterwave.com/v3/payments' => Http::response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.test/pay/inertia']])]);

        $this->actingAs($user)->withHeader('X-Inertia', 'true')->post(route('portal.invoices.pay-online', $invoice))
            ->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://checkout.flutterwave.test/pay/inertia');
    }

    public function test_customer_cannot_manage_another_customers_service(): void
    {
        [$user] = $this->account('service-owner@example.com', 'KBT-CUS-000036');
        [$otherUser, $otherCustomer] = $this->account('service-other@example.com', 'KBT-CUS-000037');
        $plan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $subscription = Subscription::factory()->create(['customer_id' => $otherCustomer->id, 'product_id' => $plan->product_id, 'plan_id' => $plan->id, 'status' => 'active', 'created_by' => $otherUser->id]);

        $this->actingAs($user)->get(route('portal.services.edit', $subscription))->assertForbidden();
        $this->post(route('portal.services.suspend', $subscription), ['reason' => 'Unauthorized suspension'])->assertForbidden();
        $this->assertSame('active', $subscription->fresh()->status->value);
    }

    public function test_support_form_lists_products_from_customer_services(): void
    {
        [$user, $customer] = $this->account('support-products@example.com', 'KBT-CUS-000043');
        $plan = Plan::query()->where('slug', 'basic')->firstOrFail();
        Subscription::factory()->create(['customer_id' => $customer->id, 'product_id' => $plan->product_id, 'plan_id' => $plan->id, 'status' => 'active', 'created_by' => $user->id]);

        $this->actingAs($user)->get(route('support.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Customer/Support/Create')->has('products', 1)->where('products.0.uuid', $plan->product->uuid));
    }

    public function test_customer_cannot_deactivate_another_customers_installation(): void
    {
        [$user] = $this->account('owner@example.com', 'KBT-CUS-000040');
        [$otherUser, $otherCustomer] = $this->account('other-owner@example.com', 'KBT-CUS-000041');
        $plan = Plan::query()->where('slug', 'basic')->firstOrFail();
        $subscription = Subscription::factory()->create(['customer_id' => $otherCustomer->id, 'product_id' => $plan->product_id, 'plan_id' => $plan->id, 'status' => 'active', 'created_by' => $otherUser->id]);
        $this->artisan('licenses:issue', ['subscription' => $subscription->uuid])->assertSuccessful();
        $license = SoftwareLicense::query()->where('subscription_id', $subscription->id)->firstOrFail();
        $activation = $license->activations()->create(['device_fingerprint' => hash('sha256', 'device'), 'device_name' => 'Office PC', 'status' => 'active', 'activated_at' => now()]);

        $this->actingAs($user)->post(route('portal.licenses.activations.deactivate', $activation))->assertForbidden();
        $this->assertSame('active', $activation->fresh()->status);
    }

    private function account(string $email, string $number): array
    {
        $user = User::factory()->create(['email' => $email]);
        $user->assignRole(UserRole::Customer->value);
        $customer = Customer::factory()->create(['email' => $email, 'customer_number' => $number]);
        $customer->users()->attach($user->id, ['is_primary' => true]);

        return [$user, $customer];
    }

    private function invoice(Customer $customer, User $actor, string $number): Invoice
    {
        return Invoice::factory()->create(['customer_id' => $customer->id, 'invoice_number' => $number, 'status' => 'issued', 'total' => 1000, 'balance' => 1000, 'amount_paid' => 0, 'created_by' => $actor->id]);
    }
}
