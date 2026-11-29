<?php

namespace App\Domain\Subscriptions\Services;

use App\Domain\Finance\Services\CustomerCreditService;
use App\Domain\Finance\Services\InvoiceManager;
use App\Domain\Sales\Services\QuotationCalculator;
use App\Enums\BillingCycle;
use App\Models\BillingSetting;
use App\Models\Customer;
use App\Models\CustomerCreditEntry;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionPlanChangeOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class SubscriptionPlanChangeService
{
    public function __construct(
        private SubscriptionProrationService $proration,
        private SubscriptionService $subscriptions,
        private CustomerCreditService $credits,
        private InvoiceManager $invoices,
    ) {}

    public function request(Subscription $subscription, Plan $plan, User $actor): ?Invoice
    {
        return DB::transaction(function () use ($subscription, $plan, $actor): ?Invoice {
            Customer::query()->lockForUpdate()->findOrFail($subscription->customer_id);
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);

            $lifetimeSubscription = $subscription->billing_cycle === BillingCycle::Lifetime;
            $termIsCurrent = $lifetimeSubscription
                ? $subscription->ends_at === null
                : $subscription->ends_at?->isFuture();
            if ($subscription->status->value !== 'active'
                || array_key_exists('selected_packages', $subscription->metadata ?? [])
                || ! $termIsCurrent) {
                throw ValidationException::withMessages(['plan_uuid' => 'Only active, standard subscriptions can change plans.']);
            }
            if ($plan->product_id !== $subscription->product_id || ! $plan->is_active || ! $plan->is_public || $plan->price === null) {
                throw ValidationException::withMessages(['plan_uuid' => 'Choose a published plan for this product.']);
            }
            if ($plan->id === $subscription->plan_id) {
                throw ValidationException::withMessages(['plan_uuid' => 'Choose a different subscription plan.']);
            }
            if ($plan->currency !== $subscription->currency) {
                throw ValidationException::withMessages(['plan_uuid' => 'A plan change must keep the current currency.']);
            }
            if (! $this->isRecurring($plan->billing_cycle) && $plan->billing_cycle !== BillingCycle::Lifetime) {
                throw ValidationException::withMessages(['plan_uuid' => 'Choose a recurring or Lifetime plan.']);
            }
            if (! $lifetimeSubscription
                && $plan->billing_cycle !== BillingCycle::Lifetime
                && $plan->billing_cycle !== $subscription->billing_cycle) {
                throw ValidationException::withMessages(['plan_uuid' => 'A change between recurring plans must keep the current billing period.']);
            }
            if (! $lifetimeSubscription && ! $this->isRecurring($subscription->billing_cycle)) {
                throw ValidationException::withMessages(['plan_uuid' => 'This subscription billing period cannot be changed online.']);
            }
            if ($this->pending($subscription)->exists()) {
                throw ValidationException::withMessages(['plan_uuid' => 'Settle or cancel the pending plan-change invoice first.']);
            }

            $quotedAt = now();
            if ($plan->billing_cycle === BillingCycle::Lifetime) {
                return $this->changeToLifetime($subscription, $plan, $actor, $quotedAt, $lifetimeSubscription);
            }
            if ($lifetimeSubscription) {
                return $this->changeFromLifetime($subscription, $plan, $actor, $quotedAt);
            }

            $amounts = $this->proration->calculate($subscription, $plan, $quotedAt);
            if (CustomerCreditService::minor($amounts['net_amount']) <= 0) {
                $result = $this->subscriptions->changePlan($subscription, $plan, $actor, $quotedAt, $amounts);
                $credit = max(0, -CustomerCreditService::minor($result['net_amount']));
                if ($credit > 0) {
                    $this->recordCredit(
                        $subscription,
                        $actor,
                        $credit,
                        'Unused subscription time after downgrade.',
                    );
                }

                return null;
            }

            $invoice = $this->invoices->create([
                'customer_id' => $subscription->customer_id,
                'issue_date' => today(),
                'due_date' => today()->addDays(7)->min($subscription->ends_at),
                'currency' => $subscription->currency,
                'items' => [[
                    'product_id' => $plan->product_id,
                    'plan_id' => $plan->id,
                    'description' => $plan->product->name.' - prorated plan change to '.$plan->name,
                    'quantity' => 1,
                    'unit_price' => $amounts['net_amount'],
                    'discount' => 0,
                    'tax' => 0,
                ]],
                'notes' => 'Prorated subscription plan change.',
                'terms' => 'The new plan and entitlements take effect after full payment is verified.',
            ], $actor);

            $this->createOrder($subscription, $plan, $invoice, $actor, $amounts);
            $this->invoices->issue($invoice, $actor);

            return $invoice->refresh();
        });
    }

    public function fulfil(SubscriptionPlanChangeOrder $order, User $actor): void
    {
        $order = SubscriptionPlanChangeOrder::query()->lockForUpdate()->findOrFail($order->id);
        if ($order->status !== 'pending') {
            return;
        }

        $subscription = Subscription::query()->lockForUpdate()->findOrFail($order->subscription_id);
        $invoice = Invoice::query()->findOrFail($order->invoice_id);
        $plan = Plan::query()->findOrFail($order->to_plan_id);
        $sourceCycle = BillingCycle::tryFrom($order->snapshot['from_billing_cycle'] ?? $order->snapshot['billing_cycle']);
        $sourceIsCurrent = $sourceCycle === BillingCycle::Lifetime
            ? $subscription->billing_cycle === BillingCycle::Lifetime && $subscription->ends_at === null
            : $subscription->billing_cycle === $sourceCycle && $subscription->ends_at?->isFuture();

        if ($invoice->status->value !== 'paid' || CustomerCreditService::minor($invoice->balance) !== 0
            || $invoice->customer_id !== $subscription->customer_id
            || $subscription->status->value !== 'active'
            || $subscription->plan_id !== $order->from_plan_id
            || ! $sourceIsCurrent
            || ! $plan->is_active
            || $plan->currency !== $order->snapshot['currency']
            || $plan->billing_cycle->value !== $order->snapshot['billing_cycle']
            || $plan->price !== $order->snapshot['to_plan_price']) {
            $this->creditPaidInvoice($order, $invoice, $subscription, $actor);

            return;
        }

        $this->subscriptions->changePlan($subscription, $plan, $actor, now(), [
            'credit' => $order->snapshot['credit'],
            'debit' => $order->snapshot['debit'],
            'net_amount' => $order->snapshot['net_amount'],
        ]);
        $order->update(['status' => 'applied', 'applied_at' => now()]);
    }

    public function cancel(Subscription $subscription, User $actor): void
    {
        DB::transaction(function () use ($subscription, $actor): void {
            Customer::query()->lockForUpdate()->findOrFail($subscription->customer_id);
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            $order = $this->pending($subscription)->lockForUpdate()->firstOrFail();
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($order->invoice_id);
            if (CustomerCreditService::minor($invoice->amount_paid) !== 0) {
                throw ValidationException::withMessages(['plan_uuid' => 'A plan-change invoice with payments cannot be cancelled.']);
            }

            $this->invoices->cancel($invoice, $actor);
            $order->update(['status' => 'cancelled']);
        });
    }

    private function changeToLifetime(
        Subscription $subscription,
        Plan $plan,
        User $actor,
        \Illuminate\Support\Carbon $quotedAt,
        bool $sourceIsLifetime,
    ): ?Invoice {
        $unusedCredit = $sourceIsLifetime ? 0 : $this->unusedTermValue($subscription, $quotedAt);
        $priceIncludingVat = $this->priceIncludingVat($plan);
        $availableCredit = max(0, $this->credits->balance($subscription->customer_id, $subscription->currency)) + $unusedCredit;
        $amounts = [
            'credit' => CustomerCreditService::money($unusedCredit),
            'debit' => CustomerCreditService::money($priceIncludingVat),
            'net_amount' => CustomerCreditService::money($priceIncludingVat - $unusedCredit),
        ];

        if ($unusedCredit > 0) {
            $this->recordCredit($subscription, $actor, $unusedCredit, 'Unused paid subscription value applied to a Lifetime plan change.');
        }

        if ($priceIncludingVat === 0 || $availableCredit >= $priceIncludingVat) {
            if ($priceIncludingVat > 0) {
                $this->recordCredit($subscription, $actor, -$priceIncludingVat, 'Account credit applied to a Lifetime plan change.');
            }
            $this->subscriptions->changePlan($subscription, $plan, $actor, $quotedAt, $amounts);

            return null;
        }

        $invoice = $this->invoices->create([
            'customer_id' => $subscription->customer_id,
            'issue_date' => today(),
            'due_date' => $subscription->ends_at
                ? today()->addDays(7)->min($subscription->ends_at)
                : today()->addDays(7),
            'currency' => $subscription->currency,
            'items' => [[
                'product_id' => $plan->product_id,
                'plan_id' => $plan->id,
                'description' => $plan->product->name.' - one-time Lifetime plan purchase: '.$plan->name,
                'quantity' => 1,
                'unit_price' => $plan->price,
                'discount' => 0,
                'tax' => 0,
            ]],
            'notes' => 'One-time purchase of a Lifetime subscription plan.',
            'terms' => 'Any account credit is applied first. The Lifetime plan and entitlements take effect after the remaining balance is paid and verified.',
        ], $actor);

        $this->createOrder($subscription, $plan, $invoice, $actor, $amounts);
        $this->invoices->issue($invoice, $actor);
        $this->credits->apply($invoice, $actor);

        return $invoice->refresh();
    }

    private function changeFromLifetime(Subscription $subscription, Plan $plan, User $actor, \Illuminate\Support\Carbon $quotedAt): Invoice
    {
        $amounts = [
            'credit' => '0.00',
            'debit' => $plan->price,
            'net_amount' => $plan->price,
        ];
        $invoice = $this->invoices->create([
            'customer_id' => $subscription->customer_id,
            'issue_date' => today(),
            'due_date' => today()->addDays(7),
            'currency' => $subscription->currency,
            'items' => [[
                'product_id' => $plan->product_id,
                'plan_id' => $plan->id,
                'description' => $plan->product->name.' - first full '.$plan->billing_cycle->value.' term on '.$plan->name,
                'quantity' => 1,
                'unit_price' => $plan->price,
                'discount' => 0,
                'tax' => 0,
            ]],
            'notes' => 'First full term after changing from a Lifetime subscription.',
            'terms' => 'Available account credit is applied first. The recurring plan and term start after full payment is verified.',
        ], $actor);

        $this->createOrder($subscription, $plan, $invoice, $actor, $amounts);
        $this->invoices->issue($invoice, $actor);
        $this->credits->apply($invoice, $actor);

        return $invoice->refresh();
    }

    private function createOrder(
        Subscription $subscription,
        Plan $plan,
        Invoice $invoice,
        User $actor,
        array $amounts,
    ): SubscriptionPlanChangeOrder {
        return SubscriptionPlanChangeOrder::query()->create([
            'subscription_id' => $subscription->id,
            'from_plan_id' => $subscription->plan_id,
            'to_plan_id' => $plan->id,
            'invoice_id' => $invoice->id,
            'status' => 'pending',
            'snapshot' => [
                ...$amounts,
                'to_plan_price' => $plan->price,
                'currency' => $plan->currency,
                'billing_cycle' => $plan->billing_cycle->value,
                'from_billing_cycle' => $subscription->billing_cycle->value,
            ],
            'quoted_at' => now(),
            'created_by' => $actor->id,
        ]);
    }

    private function unusedTermValue(Subscription $subscription, \Illuminate\Support\Carbon $effectiveAt): int
    {
        if (! $subscription->starts_at || ! $subscription->ends_at || $effectiveAt->gte($subscription->ends_at)) {
            return 0;
        }

        $totalSeconds = max(1, $subscription->starts_at->diffInSeconds($subscription->ends_at));
        $remainingSeconds = max(0, $effectiveAt->diffInSeconds($subscription->ends_at));
        $vatRate = $subscription->invoice()->value('vat_rate') ?? BillingSetting::vatRate();
        $gross = app(QuotationCalculator::class)->calculate([[
            'quantity' => '1',
            'unit_price' => (string) $subscription->price,
            'discount' => '0.00',
            'tax' => '0.00',
        ]], (string) $vatRate)['total'];

        return (int) round(CustomerCreditService::minor($gross) * ($remainingSeconds / $totalSeconds));
    }

    private function priceIncludingVat(Plan $plan): int
    {
        $total = app(QuotationCalculator::class)->calculate([[
            'quantity' => '1',
            'unit_price' => (string) $plan->price,
            'discount' => '0.00',
            'tax' => '0.00',
        ]], BillingSetting::vatRate())['total'];

        return CustomerCreditService::minor($total);
    }

    private function recordCredit(Subscription $subscription, User $actor, int $amount, string $description): void
    {
        CustomerCreditEntry::query()->create([
            'customer_id' => $subscription->customer_id,
            'subscription_id' => $subscription->id,
            'reference' => 'plan-change-credit-'.Str::uuid(),
            'currency' => $subscription->currency,
            'amount' => CustomerCreditService::money($amount),
            'description' => $description,
            'created_by' => $actor->id,
        ]);
    }

    private function isRecurring(BillingCycle $cycle): bool
    {
        return in_array($cycle, [
            BillingCycle::Monthly,
            BillingCycle::Quarterly,
            BillingCycle::Semiannual,
            BillingCycle::Annual,
        ], true);
    }

    private function pending(Subscription $subscription)
    {
        return SubscriptionPlanChangeOrder::query()->where('subscription_id', $subscription->id)
            ->where('status', 'pending')
            ->whereHas('invoice', fn ($query) => $query->whereNotIn('status', ['cancelled', 'refunded']));
    }

    private function creditPaidInvoice(
        SubscriptionPlanChangeOrder $order,
        Invoice $invoice,
        Subscription $subscription,
        User $actor,
    ): void {
        $paidAmount = CustomerCreditService::minor($invoice->amount_paid);
        if ($paidAmount > 0) {
            CustomerCreditEntry::query()->firstOrCreate([
                'reference' => 'late-plan-change-'.Str::uuid(),
            ], [
                'customer_id' => $subscription->customer_id,
                'subscription_id' => $subscription->id,
                'invoice_id' => $invoice->id,
                'currency' => $invoice->currency,
                'amount' => CustomerCreditService::money($paidAmount),
                'description' => 'Credit for a paid plan-change invoice that could not be applied.',
                'created_by' => $actor->id,
            ]);
        }
        $order->update(['status' => 'credited', 'applied_at' => now()]);
    }
}
