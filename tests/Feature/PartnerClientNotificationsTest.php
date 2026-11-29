<?php

namespace Tests\Feature;

use App\Domain\Finance\Services\InvoiceManager;
use App\Domain\Finance\Services\PaymentManager;
use App\Domain\Licensing\Services\LicenseService;
use App\Models\Customer;
use App\Models\CustomerCreditEntry;
use App\Models\Invoice;
use App\Models\LicenseActivationCode;
use App\Models\LicensePlatformAccountLink;
use App\Models\PartnerApplication;
use App\Models\PartnerClientInvitation;
use App\Models\Plan;
use App\Models\SoftwareLicense;
use App\Models\SubscriptionPlanChangeOrder;
use App\Models\User;
use App\Notifications\PartnerClientMilestone;
use App\Notifications\PartnerClientRegistered;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PartnerClientNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RoleAndPermissionSeeder::class);
        Notification::fake();
    }

    private function partner(): User
    {
        $user = User::factory()->create();
        $user->assignRole(['partner', 'agent']);
        (new PartnerApplication)->forceFill(['user_id' => $user->id, 'type' => 'sales_agent', 'status' => 'approved'])->save();

        return $user;
    }

    private function registerClient(User $partner, string $email = 'client@example.test'): array
    {
        $this->actingAs($partner)->post('/partner/clients', [
            'name' => 'Example Client', 'type' => 'organization', 'email' => $email,
        ])->assertSessionHasNoErrors();
        $client = Customer::where('email', $email)->firstOrFail();
        $invitation = null;
        Notification::assertSentOnDemand(PartnerClientRegistered::class, function ($notification, $channels, $notifiable) use ($email, &$invitation) {
            if (($notifiable->routes['mail'] ?? null) === $email) {
                $invitation = $notification;

                return true;
            }

            return false;
        });
        Notification::assertSentTo($partner, PartnerClientRegistered::class);

        return [$client, basename(parse_url($invitation->url, PHP_URL_PATH))];
    }

    public function test_registration_invites_client_and_token_creates_verified_linked_account_once(): void
    {
        $partner = $this->partner();
        [$client, $token] = $this->registerClient($partner);
        $this->assertDatabaseHas('partner_client_invitations', ['customer_id' => $client->id, 'token_hash' => hash('sha256', $token)]);
        $this->assertDatabaseMissing('partner_client_invitations', ['token_hash' => $token]);
        auth()->logout();
        $url = route('client-invitations.show', $token);
        $this->get($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page->component('Auth/ClientInvitation')->where('existingAccount', false));
        $this->post(route('client-invitations.accept', $token), [
            'name' => 'Client User', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertRedirect(route('login.two-factor'));
        $user = User::where('email', 'client@example.test')->firstOrFail();
        $this->verifyLoginCode($user)->assertRedirect(route('portal.services.index'));
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue(Hash::check('password123', $user->password));
        $this->assertTrue($user->hasRole('customer'));
        $this->assertTrue($user->customers()->whereKey($client->id)->exists());
        $this->get($url)->assertNotFound();
        $this->post(route('client-invitations.accept', $token))->assertNotFound();
    }

    public function test_invitation_existing_account_requires_matching_verified_sign_in(): void
    {
        $existing = User::factory()->create(['email' => 'client@example.test']);
        [$client, $token] = $this->registerClient($this->partner());
        auth()->logout();
        $url = route('client-invitations.show', $token);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('existingAccount', true)->where('signedIn', false));
        $this->post(route('client-invitations.accept', $token), [
            'name' => 'Other', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertSessionHasErrors('email');
        $other = User::factory()->create();
        $this->actingAs($other)->post(route('client-invitations.accept', $token))->assertForbidden();
        $existing->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($existing)->post(route('client-invitations.accept', $token))->assertForbidden();
        $existing->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($existing)->post(route('client-invitations.accept', $token))->assertRedirect(route('portal.services.index'));
        $this->assertTrue($existing->customers()->whereKey($client->id)->exists());
    }

    public function test_invitation_expires_and_resend_revokes_previous_link(): void
    {
        $partner = $this->partner();
        [$client, $token] = $this->registerClient($partner);
        $this->actingAs($partner)->post(route('partner.customers.invitation', $client->uuid))->assertSessionHasNoErrors();
        $this->assertNotSame(hash('sha256', $token), PartnerClientInvitation::where('customer_id', $client->id)->firstOrFail()->token_hash);
        $this->get(route('client-invitations.show', $token))->assertNotFound();
        $newToken = null;
        Notification::assertSentOnDemand(PartnerClientRegistered::class, function ($notification, $channels, $notifiable) use ($token, &$newToken) {
            $candidate = basename(parse_url($notification->url, PHP_URL_PATH));
            if (($notifiable->routes['mail'] ?? null) === 'client@example.test' && $candidate !== $token) {
                $newToken = $candidate;

                return true;
            }

            return false;
        });
        $this->travel(8)->days();
        $this->get(route('client-invitations.show', $newToken))->assertNotFound();
        $other = $this->partner();
        $this->actingAs($other)->post(route('partner.customers.invitation', $client->uuid))->assertNotFound();
    }

    public function test_invoice_and_payment_notifications_follow_verified_payment_and_provisioning(): void
    {
        $partner = $this->partner();
        [$client, $token] = $this->registerClient($partner);
        $plan = Plan::factory()->create(['price' => '10000.00']);
        $plan->product->update(['installation_guide_markdown' => '# Installation instructions']);
        Notification::fake();
        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid, 'plan_uuid' => $plan->uuid,
        ])->assertSessionHasNoErrors();
        $invoice = Invoice::firstOrFail();
        Notification::assertSentTo($partner, PartnerClientMilestone::class, fn ($n) =>
            str_contains($n->subject, $invoice->invoice_number) && $n->url === route('partner.invoices.show', $invoice->uuid));
        $manager = app(PaymentManager::class);
        $payment = $manager->create([
            'customer_id' => $client->id, 'amount' => $invoice->balance, 'currency' => $invoice->currency,
            'payment_method' => 'cash', 'transaction_reference' => 'TEST-PAYMENT', 'payment_date' => today(),
        ], $partner);
        $this->assertCount(1, Notification::sent($partner, PartnerClientMilestone::class));
        $manager->verify($payment, [['invoice_id' => $invoice->id, 'amount' => $invoice->balance]], $partner);
        $messages = Notification::sent($partner, PartnerClientMilestone::class);
        $this->assertCount(3, $messages);
        $this->assertTrue($messages->contains(fn ($n) => str_contains($n->subject, 'Payment confirmed')));
        $this->assertTrue($messages->contains(fn ($n) => str_contains($n->subject, 'Installation and activation')));
        Notification::assertSentOnDemand(PartnerClientMilestone::class, fn ($n, $channels, AnonymousNotifiable $recipient) =>
            ($recipient->routes['mail'] ?? null) === $client->email && str_contains($n->subject, 'Payment confirmed'));
        Notification::assertSentOnDemand(PartnerClientMilestone::class, fn ($n, $channels, AnonymousNotifiable $recipient) =>
            ($recipient->routes['mail'] ?? null) === $client->email && str_contains($n->subject, 'Installation and activation') && $n->url === route('portal.licenses.index'));
        auth()->logout();
        $this->post(route('client-invitations.accept', $token), [
            'name' => 'Client User', 'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertRedirect(route('login.two-factor'));
        $user = User::where('email', $client->email)->firstOrFail();
        $this->verifyLoginCode($user)->assertRedirect(route('portal.services.index'));
        $subscription = $client->subscriptions()->firstOrFail();
        $this->get(route('portal.licenses.index'))->assertInertia(fn (Assert $page) => $page
            ->where('licenses.0.guide_url', route('portal.services.installation-guide', $subscription)));
        $this->get(route('portal.services.installation-guide', $subscription))->assertOk();
    }

    public function test_partial_payment_notifies_without_installation_and_repeat_verification_does_not_notify(): void
    {
        $partner = $this->partner();
        [$client] = $this->registerClient($partner);
        $plan = Plan::factory()->create(['price' => '10000.00']);
        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid, 'plan_uuid' => $plan->uuid,
        ])->assertSessionHasNoErrors();
        $invoice = Invoice::firstOrFail();
        $manager = app(PaymentManager::class);
        $payment = $manager->create([
            'customer_id' => $client->id, 'amount' => '1000.00', 'currency' => $invoice->currency,
            'payment_method' => 'cash', 'transaction_reference' => 'PARTIAL-TEST', 'payment_date' => today(),
        ], $partner);
        Notification::fake();
        $manager->verify($payment, [['invoice_id' => $invoice->id, 'amount' => '1000.00']], $partner);
        $this->assertCount(1, Notification::sent($partner, PartnerClientMilestone::class));
        $this->assertStringContainsString('Payment confirmed', Notification::sent($partner, PartnerClientMilestone::class)->first()->subject);
        try {
            $manager->verify($payment, [['invoice_id' => $invoice->id, 'amount' => '1000.00']], $partner);
            $this->fail('A verified payment should not be verified twice.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertCount(1, Notification::sent($partner, PartnerClientMilestone::class));
        $this->assertDatabaseCount('software_licenses', 0);
    }

    public function test_direct_invoice_payment_also_sends_payment_and_installation_notifications(): void
    {
        $partner = $this->partner();
        [$client] = $this->registerClient($partner);
        $plan = Plan::factory()->create(['price' => '10000.00']);
        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid, 'plan_uuid' => $plan->uuid,
        ])->assertSessionHasNoErrors();
        $invoice = Invoice::firstOrFail();
        Notification::fake();
        app(InvoiceManager::class)->payment($invoice, [
            'amount' => $invoice->balance, 'method' => 'cash', 'reference' => 'LEGACY-TEST', 'paid_at' => now(),
        ], $partner);
        $messages = Notification::sent($partner, PartnerClientMilestone::class);
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('Payment confirmed', $messages[0]->subject);
        $this->assertStringContainsString('Installation and activation', $messages[1]->subject);
    }

    public function test_paid_partner_subscription_issues_initial_installation_code_for_direct_products(): void
    {
        $partner = $this->partner();
        [$client] = $this->registerClient($partner);
        $plan = Plan::factory()->create(['price' => '10000.00']);
        $plan->product->forceFill(['licensing_mode' => 'direct'])->save();
        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid, 'plan_uuid' => $plan->uuid,
        ])->assertSessionHasNoErrors();
        $invoice = Invoice::firstOrFail();
        $payment = app(PaymentManager::class)->create([
            'customer_id' => $client->id, 'amount' => $invoice->balance, 'currency' => $invoice->currency,
            'payment_method' => 'cash', 'transaction_reference' => 'DIRECT-CLIENT-PAYMENT', 'payment_date' => today(),
        ], $partner);

        app(PaymentManager::class)->verify($payment, [['invoice_id' => $invoice->id, 'amount' => $invoice->balance]], $partner);

        $license = SoftwareLicense::query()->where('customer_id', $client->id)->sole();
        $code = LicenseActivationCode::query()->where('software_license_id', $license->id)->sole();
        $this->assertSame('issued', $code->status);
        $this->assertSame($plan->product_id, $code->product_id);
        $this->assertNotNull($code->expires_at);
        $this->assertDatabaseHas('client_setup_bundles', ['subscription_id' => $license->subscription_id]);

        $clientCode = null;
        Notification::assertSentOnDemand(PartnerClientMilestone::class, function ($notification, $channels, AnonymousNotifiable $recipient) use ($client, &$clientCode) {
            if (($recipient->routes['mail'] ?? null) !== $client->email || ! str_contains($notification->subject, 'Installation and activation')) {
                return false;
            }
            preg_match('/KBI-[A-Z0-9]{8}-[A-Z0-9]{8}-[A-Z0-9]{8}/', $notification->message, $matches);
            $clientCode = $matches[0] ?? null;

            return $clientCode !== null;
        });
        $this->assertNotNull($clientCode);
        $this->assertTrue(password_verify($clientCode, $code->code_hash));
        Notification::assertSentTo($partner, PartnerClientMilestone::class, fn ($notification) =>
            str_contains($notification->subject, 'Installation and activation')
            && ! str_contains($notification->message, $clientCode));
    }

    public function test_partner_can_regenerate_and_email_code_for_paid_client_subscription(): void
    {
        $partner = $this->partner();
        [$client] = $this->registerClient($partner);
        $plan = Plan::factory()->create(['price' => '10000.00']);
        $plan->product->forceFill(['licensing_mode' => 'direct'])->save();
        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid, 'plan_uuid' => $plan->uuid,
        ])->assertSessionHasNoErrors();
        $invoice = Invoice::firstOrFail();
        $payment = app(PaymentManager::class)->create([
            'customer_id' => $client->id, 'amount' => $invoice->balance, 'currency' => $invoice->currency,
            'payment_method' => 'cash', 'transaction_reference' => 'DIRECT-RESEND-PAYMENT', 'payment_date' => today(),
        ], $partner);
        app(PaymentManager::class)->verify($payment, [['invoice_id' => $invoice->id, 'amount' => $invoice->balance]], $partner);
        $subscription = $client->subscriptions()->sole();
        $firstCode = LicenseActivationCode::query()->sole();

        $this->actingAs($partner)->get(route('partner.subscriptions'))->assertInertia(fn (Assert $page) => $page
            ->where('subscriptions.data.0.can_generate_activation_code', true)
            ->where('subscriptions.data.0.has_issued_activation_code', true));
        $this->get(route('partner.activation-codes'))->assertInertia(fn (Assert $page) => $page
            ->has('subscriptions', 1)
            ->where('subscriptions.0.uuid', $subscription->uuid)
            ->where('subscriptions.0.has_issued_activation_code', true));
        $this->from(route('partner.activation-codes'))
            ->post(route('partner.subscriptions.activation-code', $subscription->uuid))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success')
            ->assertSessionHas('activation_code.code');

        $firstCode->refresh();
        $newCode = LicenseActivationCode::query()->where('status', 'issued')->sole();
        $this->assertSame('revoked', $firstCode->status);
        $this->assertSame($firstCode->id, $newCode->replacement_of_id);

        $emailedCode = null;
        Notification::assertSentOnDemand(PartnerClientMilestone::class, function ($notification, $channels, AnonymousNotifiable $recipient) use ($client, &$emailedCode) {
            if (($recipient->routes['mail'] ?? null) !== $client->email || ! str_contains($notification->subject, 'New installation activation code')) {
                return false;
            }
            preg_match('/KBI-[A-Z0-9]{8}-[A-Z0-9]{8}-[A-Z0-9]{8}/', $notification->message, $matches);
            $emailedCode = $matches[0] ?? null;

            return $emailedCode !== null;
        });
        $this->assertNotNull($emailedCode);
        $this->assertTrue(password_verify($emailedCode, $newCode->code_hash));
        $this->assertSame($emailedCode, session('activation_code.code'));
        $this->get(route('partner.activation-codes'))->assertInertia(fn (Assert $page) => $page
            ->where('flash.activation_code.code', $emailedCode)
            ->where('flash.activation_code.customer', $client->name)
            ->where('flash.activation_code.product', $plan->product->name)
            ->has('flash.activation_code.expires_at')
            ->has('codes.data', 2));

        $otherPartner = $this->partner();
        $this->actingAs($otherPartner)->post(route('partner.subscriptions.activation-code', $subscription->uuid))->assertNotFound();
    }

    public function test_partner_can_generate_code_for_any_active_direct_subscription(): void
    {
        $partner = $this->partner();
        [$client] = $this->registerClient($partner);
        $plan = Plan::factory()->create(['price' => '10000.00']);
        $plan->product->forceFill(['licensing_mode' => 'direct'])->save();
        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid,
            'plan_uuid' => $plan->uuid,
        ])->assertSessionHasNoErrors();

        $subscription = $client->subscriptions()->sole();
        $subscription->forceFill(['status' => 'active'])->save();
        $license = SoftwareLicense::factory()->create(['subscription_id' => $subscription->id]);
        $invoice = $subscription->invoice()->firstOrFail();
        $this->assertSame('issued', $invoice->status->value);

        $this->actingAs($partner)->get(route('partner.activation-codes'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('subscriptions', 1)
                ->where('subscriptions.0.uuid', $subscription->uuid)
                ->where('subscriptions.0.can_generate_activation_code', true));
        $this->get(route('partner.subscriptions'))->assertInertia(fn (Assert $page) => $page
            ->where('subscriptions.data.0.can_generate_activation_code', true));

        $this->from(route('partner.activation-codes'))
            ->post(route('partner.subscriptions.activation-code', $subscription->uuid))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('activation_code.code');

        $code = LicenseActivationCode::query()->where('software_license_id', $license->id)->sole();
        $this->assertTrue(password_verify(session('activation_code.code'), $code->code_hash));
    }

    public function test_partner_plan_change_applies_only_after_prorated_invoice_is_paid(): void
    {
        $partner = $this->partner();
        [$client] = $this->registerClient($partner);
        $currentPlan = Plan::factory()->create(['price' => '10000.00']);
        $currentPlan->product->forceFill(['licensing_mode' => 'direct'])->save();
        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid,
            'plan_uuid' => $currentPlan->uuid,
        ])->assertSessionHasNoErrors();

        $initialInvoice = Invoice::query()->latest('id')->firstOrFail();
        $payment = app(PaymentManager::class)->create([
            'customer_id' => $client->id,
            'amount' => $initialInvoice->balance,
            'currency' => $initialInvoice->currency,
            'payment_method' => 'cash',
            'transaction_reference' => 'INITIAL-SUBSCRIPTION-PAYMENT',
            'payment_date' => today(),
        ], $partner);
        app(PaymentManager::class)->verify($payment, [[
            'invoice_id' => $initialInvoice->id,
            'amount' => $initialInvoice->balance,
        ]], $partner);

        $subscription = $client->subscriptions()->sole();
        $newPlan = Plan::factory()->create([
            'product_id' => $currentPlan->product_id,
            'price' => '30000.00',
            'billing_cycle' => $currentPlan->billing_cycle,
            'currency' => $currentPlan->currency,
        ]);
        $this->actingAs($partner)->post(route('partner.subscriptions.plan-change', $subscription->uuid), [
            'plan_uuid' => $newPlan->uuid,
        ])->assertRedirect(route('partner.invoices.show', Invoice::query()->latest('id')->value('uuid')))
            ->assertSessionHasNoErrors();

        $changeInvoice = Invoice::query()->latest('id')->firstOrFail();
        $order = SubscriptionPlanChangeOrder::query()->sole();
        $this->assertSame($currentPlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('pending', $order->status);
        $this->assertGreaterThan(0, (float) $changeInvoice->balance);

        $payment = app(PaymentManager::class)->create([
            'customer_id' => $client->id,
            'amount' => $changeInvoice->balance,
            'currency' => $changeInvoice->currency,
            'payment_method' => 'cash',
            'transaction_reference' => 'PLAN-CHANGE-PAYMENT',
            'payment_date' => today(),
        ], $partner);
        app(PaymentManager::class)->verify($payment, [[
            'invoice_id' => $changeInvoice->id,
            'amount' => $changeInvoice->balance,
        ]], $partner);

        $this->assertSame($newPlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('applied', $order->fresh()->status);

        $downgradePlan = Plan::factory()->create([
            'product_id' => $currentPlan->product_id,
            'price' => '10000.00',
            'billing_cycle' => $currentPlan->billing_cycle,
            'currency' => $currentPlan->currency,
        ]);
        $invoiceCount = Invoice::query()->count();
        $this->actingAs($partner)->post(route('partner.subscriptions.plan-change', $subscription->uuid), [
            'plan_uuid' => $downgradePlan->uuid,
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame($downgradePlan->id, $subscription->fresh()->plan_id);
        $this->assertSame($invoiceCount, Invoice::query()->count());
        $this->assertGreaterThan(0, (float) CustomerCreditEntry::query()
            ->where('subscription_id', $subscription->id)->sum('amount'));
    }

    public function test_partner_can_sell_free_lifetime_then_bill_a_full_recurring_term_using_account_credit(): void
    {
        $partner = $this->partner();
        [$client] = $this->registerClient($partner, 'free-lifetime-client@example.test');
        $freePlan = Plan::factory()->create([
            'billing_cycle' => 'lifetime',
            'price' => '0.00',
            'setup_fee' => '1250.00',
            'trial_days' => 0,
        ]);

        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid,
            'plan_uuid' => $freePlan->uuid,
        ])->assertSessionHasNoErrors();

        $setupInvoice = Invoice::query()->latest('id')->firstOrFail();
        $subscription = $client->subscriptions()->sole();
        $this->assertSame('1250.00', $setupInvoice->subtotal);
        $this->assertSame('pending', $subscription->status->value);
        $this->assertSame('lifetime', $subscription->billing_cycle->value);
        $this->assertFalse($subscription->auto_renew);
        $payment = app(PaymentManager::class)->create([
            'customer_id' => $client->id,
            'amount' => $setupInvoice->balance,
            'currency' => $setupInvoice->currency,
            'payment_method' => 'cash',
            'transaction_reference' => 'PARTNER-FREE-SETUP-PAYMENT',
            'payment_date' => today(),
        ], $partner);
        app(PaymentManager::class)->verify($payment, [[
            'invoice_id' => $setupInvoice->id,
            'amount' => $setupInvoice->balance,
        ]], $partner);

        $this->assertSame('active', $subscription->fresh()->status->value);
        $this->assertNull($subscription->fresh()->ends_at);

        CustomerCreditEntry::query()->create([
            'customer_id' => $client->id,
            'reference' => 'partner-client-credit',
            'currency' => $freePlan->currency,
            'amount' => '500.00',
            'description' => 'Existing account credit.',
            'created_by' => $partner->id,
        ]);
        $recurringPlan = Plan::factory()->create([
            'product_id' => $freePlan->product_id,
            'billing_cycle' => 'monthly',
            'price' => '10000.00',
            'currency' => $freePlan->currency,
        ]);

        $this->actingAs($partner)->post(route('partner.subscriptions.plan-change', $subscription->uuid), [
            'plan_uuid' => $recurringPlan->uuid,
        ])->assertSessionHasNoErrors();

        $recurringInvoice = Invoice::query()->latest('id')->firstOrFail();
        $order = SubscriptionPlanChangeOrder::query()->sole();
        $this->assertSame('500.00', $recurringInvoice->amount_paid);
        $this->assertGreaterThan(0, (float) $recurringInvoice->balance);
        $this->assertSame('lifetime', $subscription->fresh()->billing_cycle->value);
        $this->assertSame('pending', $order->status);

        $payment = app(PaymentManager::class)->create([
            'customer_id' => $client->id,
            'amount' => $recurringInvoice->balance,
            'currency' => $recurringInvoice->currency,
            'payment_method' => 'cash',
            'transaction_reference' => 'PARTNER-FULL-TERM-PAYMENT',
            'payment_date' => today(),
        ], $partner);
        app(PaymentManager::class)->verify($payment, [[
            'invoice_id' => $recurringInvoice->id,
            'amount' => $recurringInvoice->balance,
        ]], $partner);

        $this->assertSame($recurringPlan->id, $subscription->fresh()->plan_id);
        $this->assertSame('monthly', $subscription->fresh()->billing_cycle->value);
        $this->assertNotNull($subscription->fresh()->ends_at);
        $this->assertSame('applied', $order->fresh()->status);
    }

    public function test_platform_account_subscription_keeps_code_generation_in_approved_flow(): void
    {
        $partner = $this->partner();
        [$client] = $this->registerClient($partner);
        $plan = Plan::factory()->create(['price' => '10000.00']);
        $plan->product->forceFill(['licensing_mode' => 'platform_account'])->save();
        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid,
            'plan_uuid' => $plan->uuid,
        ])->assertSessionHasNoErrors();
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $payment = app(PaymentManager::class)->create([
            'customer_id' => $client->id,
            'amount' => $invoice->balance,
            'currency' => $invoice->currency,
            'payment_method' => 'cash',
            'transaction_reference' => 'PLATFORM-SUBSCRIPTION-PAYMENT',
            'payment_date' => today(),
        ], $partner);
        app(PaymentManager::class)->verify($payment, [[
            'invoice_id' => $invoice->id,
            'amount' => $invoice->balance,
        ]], $partner);

        $subscription = $client->subscriptions()->sole();
        $this->actingAs($partner)->get(route('partner.activation-codes'))->assertInertia(fn (Assert $page) => $page
            ->where('subscriptions.0.licensing_mode', 'platform_account')
            ->where('subscriptions.0.can_generate_activation_code', false)
            ->where('subscriptions.0.customer_portal_url', route('portal.licenses.index'))
            ->has('subscriptions.0.platform_account_links', 0));

        $link = LicensePlatformAccountLink::query()->create([
            'software_license_id' => $subscription->license->id,
            'product_id' => $plan->product_id,
            'business_uuid' => (string) Str::uuid(),
            'status' => 'pending',
        ]);
        $this->actingAs($partner)->get(route('partner.activation-codes'))->assertInertia(fn (Assert $page) => $page
            ->where('subscriptions.0.platform_account_links.0.status', 'pending')
            ->where('subscriptions.0.platform_account_links.0.can_generate_activation_code', false));
        $this->post(route('partner.subscriptions.activation-code', $subscription->uuid), [
            'platform_account_link_uuid' => $link->uuid,
        ])->assertSessionHasErrors('platform_account_link_uuid');

        $link->forceFill(['status' => 'approved', 'approved_by_user_id' => $partner->id, 'approved_at' => now()])->save();
        $this->actingAs($partner)->get(route('partner.activation-codes'))->assertInertia(fn (Assert $page) => $page
            ->where('subscriptions.0.platform_account_links.0.status', 'approved')
            ->where('subscriptions.0.platform_account_links.0.can_generate_activation_code', true));
        $this->get(route('partner.subscriptions'))->assertInertia(fn (Assert $page) => $page
            ->where('subscriptions.data.0.platform_account_links.0.can_generate_activation_code', true));

        Notification::fake();
        $this->from(route('partner.activation-codes'))
            ->post(route('partner.subscriptions.activation-code', $subscription->uuid), [
                'platform_account_link_uuid' => $link->uuid,
            ])->assertSessionHasNoErrors()
            ->assertSessionHas('activation_code.type', 'platform_account')
            ->assertSessionHas('activation_code.code');

        $firstCode = LicenseActivationCode::query()->sole();
        $this->assertSame('product_platform', $firstCode->entitlement_source);
        $this->assertSame($link->id, $firstCode->license_platform_account_link_id);
        $this->assertNull($firstCode->bound_installation_uuid);
        $emailedCode = session('activation_code.code');
        Notification::assertSentOnDemand(PartnerClientMilestone::class, function ($notification, $channels, AnonymousNotifiable $recipient) use ($client, $emailedCode) {
            return ($recipient->routes['mail'] ?? null) === $client->email
                && str_contains($notification->subject, 'platform-account activation code')
                && str_contains($notification->message, $emailedCode);
        });

        $this->post(route('partner.subscriptions.activation-code', $subscription->uuid), [
            'platform_account_link_uuid' => $link->uuid,
        ])->assertSessionHasNoErrors();
        $firstCode->refresh();
        $replacement = LicenseActivationCode::query()->where('status', 'issued')->sole();
        $this->assertSame('revoked', $firstCode->status);
        $this->assertSame($firstCode->id, $replacement->replacement_of_id);
        $this->assertSame($link->id, $replacement->license_platform_account_link_id);
    }

    public function test_partner_can_email_the_existing_legacy_activation_key(): void
    {
        $partner = $this->partner();
        [$client] = $this->registerClient($partner, 'legacy-key-client@example.test');
        $plan = Plan::factory()->create(['price' => '10000.00']);
        $plan->product->forceFill(['licensing_mode' => 'legacy'])->save();
        $this->actingAs($partner)->post(route('partner.invoices.store'), [
            'customer_uuid' => $client->uuid,
            'plan_uuid' => $plan->uuid,
        ])->assertSessionHasNoErrors();

        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $payment = app(PaymentManager::class)->create([
            'customer_id' => $client->id,
            'amount' => $invoice->balance,
            'currency' => $invoice->currency,
            'payment_method' => 'cash',
            'transaction_reference' => 'LEGACY-ACTIVATION-KEY',
            'payment_date' => today(),
        ], $partner);
        app(PaymentManager::class)->verify($payment, [[
            'invoice_id' => $invoice->id,
            'amount' => $invoice->balance,
        ]], $partner);
        $subscription = $client->subscriptions()->sole();
        $licenseKey = app(LicenseService::class)->key($subscription->license);

        Notification::fake();
        $this->actingAs($partner)->get(route('partner.activation-codes'))->assertInertia(fn (Assert $page) => $page
            ->where('subscriptions.0.can_email_activation_key', true)
            ->where('subscriptions.0.can_generate_activation_code', false));
        $this->from(route('partner.activation-codes'))
            ->post(route('partner.subscriptions.activation-code', $subscription->uuid))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('activation_code.type', 'legacy')
            ->assertSessionHas('activation_code.code', $licenseKey);

        Notification::assertSentOnDemand(PartnerClientMilestone::class, fn ($notification, $channels, AnonymousNotifiable $recipient) =>
            ($recipient->routes['mail'] ?? null) === $client->email
            && str_contains($notification->subject, 'Activation key')
            && str_contains($notification->message, $licenseKey));
        $this->assertDatabaseCount('license_activation_codes', 0);
    }
}
