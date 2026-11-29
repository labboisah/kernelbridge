<?php

namespace App\Domain\Subscriptions\Services;

use App\Domain\Finance\Services\CustomerCreditService;
use App\Domain\Finance\Services\InvoiceManager;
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
        private InvoiceManager $invoices,
    ) {}

    public function request(Subscription $subscription, Plan $plan, User $actor): ?Invoice
    {
        return DB::transaction(function () use ($subscription, $plan, $actor): ?Invoice {
            Customer::query()->lockForUpdate()->findOrFail($subscription->customer_id);
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);

            if ($subscription->status->value !== 'active'
                || array_key_exists('selected_packages', $subscription->metadata ?? [])
                || ! $subscription->ends_at?->isFuture()) {
                throw ValidationException::withMessages(['plan_uuid' => 'Only active, standard subscriptions can change plans.']);
            }
            if ($plan->product_id !== $subscription->product_id || ! $plan->is_active || ! $plan->is_public || $plan->price === null) {
                throw ValidationException::withMessages(['plan_uuid' => 'Choose a published plan for this product.']);
            }
            if ($plan->id === $subscription->plan_id) {
                throw ValidationException::withMessages(['plan_uuid' => 'Choose a different subscription plan.']);
            }
            if ($plan->currency !== $subscription->currency || $plan->billing_cycle !== $subscription->billing_cycle) {
                throw ValidationException::withMessages(['plan_uuid' => 'A plan change must keep the current currency and billing period.']);
            }
            if ($this->pending($subscription)->exists()) {
                throw ValidationException::withMessages(['plan_uuid' => 'Settle or cancel the pending plan-change invoice first.']);
            }

            $quotedAt = now();
            $amounts = $this->proration->calculate($subscription, $plan, $quotedAt);
            if (CustomerCreditService::minor($amounts['net_amount']) <= 0) {
                $result = $this->subscriptions->changePlan($subscription, $plan, $actor, $quotedAt, $amounts);
                $credit = max(0, -CustomerCreditService::minor($result['net_amount']));
                if ($credit > 0) {
                    CustomerCreditEntry::query()->create([
                        'customer_id' => $subscription->customer_id,
                        'subscription_id' => $subscription->id,
                        'reference' => 'plan-change-credit-'.Str::uuid(),
                        'currency' => $subscription->currency,
                        'amount' => CustomerCreditService::money($credit),
                        'description' => 'Unused subscription time after downgrade.',
                        'created_by' => $actor->id,
                    ]);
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

            $order = SubscriptionPlanChangeOrder::query()->create([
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
                ],
                'quoted_at' => $quotedAt,
                'created_by' => $actor->id,
            ]);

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
        if ($invoice->status->value !== 'paid' || CustomerCreditService::minor($invoice->balance) !== 0
            || $invoice->customer_id !== $subscription->customer_id
            || $subscription->status->value !== 'active'
            || $subscription->plan_id !== $order->from_plan_id
            || ! $subscription->ends_at?->isFuture()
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
