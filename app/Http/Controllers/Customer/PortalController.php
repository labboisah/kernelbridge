<?php

namespace App\Http\Controllers\Customer;

use App\Domain\Documents\DocumentAssets;
use App\Domain\Finance\Services\CustomerCreditService;
use App\Domain\Finance\Services\FlutterwavePaymentService;
use App\Domain\Finance\Services\InvoiceManager;
use App\Domain\Finance\Services\PaymentManager;
use App\Domain\Licensing\Exceptions\PlatformAccountLinkException;
use App\Domain\Licensing\Services\InstallationActivationService;
use App\Domain\Licensing\Services\LicenseService;
use App\Domain\Licensing\Services\PackageCatalog;
use App\Domain\Licensing\Services\PackageChangeService;
use App\Domain\Licensing\Services\PackagePurchaseService;
use App\Domain\Licensing\Services\PlatformAccountLinkService;
use App\Domain\Security\Contracts\FileScanner;
use App\Domain\Subscriptions\Services\SubscriptionService;
use App\Domain\Subscriptions\Services\SubscriptionPlanChangeService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\StorePaymentRequest;
use App\Http\Requests\Customer\StoreServiceRequest;
use App\Http\Requests\Customer\TransitionServiceRequest;
use App\Http\Requests\Customer\UpdateServiceRequest;
use App\Models\BillingSetting;
use App\Models\ClientSetupBundle;
use App\Models\Customer;
use App\Models\CustomerCreditEntry;
use App\Models\Invoice;
use App\Models\LicenseActivation;
use App\Models\LicenseInstallation;
use App\Models\LicensePlatformAccountLink;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\SoftwareLicense;
use App\Models\Subscription;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class PortalController extends Controller
{
    public function services(Request $request): Response
    {
        $ids = $this->customerIds($request);
        $services = Subscription::query()->whereIn('customer_id', $ids)
            ->with(['customer:id,uuid,name', 'product:id,uuid,name,code,slug,logo', 'plan:id,uuid,name', 'invoice:id,uuid,invoice_number,status,total,balance,currency,due_date', 'license'])
            ->latest()->get();

        return Inertia::render('Customer/Services/Index', ['services' => $services->map(fn (Subscription $item) => [
            'uuid' => $item->uuid, 'number' => $item->subscription_number, 'status' => $item->status->value,
            'customer' => $item->customer->name, 'product' => $item->product?->name, 'product_slug' => $item->product?->slug,
            'plan' => $item->plan?->name, 'price' => $item->price, 'currency' => $item->currency,
            'billing_cycle' => $item->billing_cycle->value, 'starts_at' => $item->starts_at?->toDateString(),
            'ends_at' => $item->ends_at?->toDateString(), 'auto_renew' => $item->auto_renew,
            'invoice' => $item->invoice ? ['uuid' => $item->invoice->uuid, 'number' => $item->invoice->invoice_number, 'status' => $item->invoice->status->value, 'total' => $item->invoice->total, 'balance' => $item->invoice->balance, 'currency' => $item->invoice->currency, 'due_date' => $item->invoice->due_date->toDateString()] : null,
        ])]);
    }

    public function subscriptions(Request $request): Response
    {
        $subscriptions = Subscription::query()->whereIn('customer_id', $this->customerIds($request))
            ->with(['product:id,name,code', 'plan:id,name', 'customer:id,name'])
            ->latest()->get();

        return Inertia::render('Customer/Subscriptions/Index', [
            'subscriptions' => $subscriptions->map(fn (Subscription $subscription): array => [
                'uuid' => $subscription->uuid,
                'number' => $subscription->subscription_number,
                'status' => $subscription->status->value,
                'product' => $subscription->product?->name,
                'product_code' => $subscription->product?->code,
                'plan' => $subscription->plan?->name,
                'packages' => data_get($subscription->metadata, 'package_names', []),
                'price' => $subscription->price,
                'currency' => $subscription->currency,
                'billing_cycle' => $subscription->billing_cycle->value,
                'starts_at' => $subscription->starts_at?->toDateString(),
                'ends_at' => $subscription->ends_at?->toDateString(),
                'auto_renew' => $subscription->auto_renew,
                'change_url' => $subscription->product?->code === 'MEDIFLOW'
                    ? route('portal.licenses.index').'#packages-'.$subscription->uuid
                    : route('portal.services.edit', $subscription),
            ]),
        ]);
    }

    public function organization(Request $request): Response
    {
        $organizations = $request->user()->customers()->with('contacts')->get();

        return Inertia::render('Customer/Organization/Index', [
            'organizations' => $organizations->map(fn (Customer $customer): array => [
                'uuid' => $customer->uuid,
                'customer_number' => $customer->customer_number,
                'type' => $customer->type->value,
                'name' => $customer->name,
                'email' => $customer->email,
                'phone' => $customer->phone,
                'website' => $customer->website,
                'tax_id' => $customer->tax_id,
                'billing_address' => $customer->billing_address,
                'city' => $customer->city,
                'state' => $customer->state,
                'country' => $customer->country,
                'status' => $customer->status->value,
                'contacts' => $customer->contacts->map(fn ($contact): array => [
                    'name' => $contact->name,
                    'job_title' => $contact->job_title,
                    'email' => $contact->email,
                    'phone' => $contact->phone,
                    'is_primary' => $contact->is_primary,
                ]),
            ]),
        ]);
    }

    public function createService(Request $request): Response
    {
        $plans = Plan::query()->publiclyAvailable()->whereNotNull('price')
            ->with(['product:id,uuid,name,code', 'features', 'limits'])->get();

        return Inertia::render('Customer/Services/Create', [
            'customer' => $this->primaryCustomer($request)->only(['uuid', 'name', 'customer_number']),
            'products' => $plans->pluck('product')->filter()->unique('uuid')->values()->map->only(['uuid', 'name', 'code']),
            'plans' => $plans->map(fn (Plan $plan) => $this->planData($plan)),
        ]);
    }

    public function storeService(StoreServiceRequest $request, SubscriptionService $service, InvoiceManager $invoices, FlutterwavePaymentService $payments): \Symfony\Component\HttpFoundation\Response
    {
        $customer = $this->primaryCustomer($request);
        $plan = Plan::query()->publiclyAvailable()->whereNotNull('price')->with('product')->where('uuid', $request->validated('plan_uuid'))
            ->whereHas('product', fn ($query) => $query->where('uuid', $request->validated('product_uuid')))->firstOrFail();
        if ($plan->product->code === 'MEDIFLOW') {
            $invoice = app(PackagePurchaseService::class)->purchase($customer, [$plan->uuid], $request->user());

            return $this->startOnlinePayment($request, $invoice, $payments);
        }
        $duplicate = Subscription::query()->where('customer_id', $customer->id)->where('product_id', $plan->product_id)
            ->whereIn('status', ['pending', 'trial', 'active', 'grace', 'suspended'])->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['plan_uuid' => 'This account already has a current service for that product. Manage the existing service instead.']);
        }
        [$subscription, $invoice] = DB::transaction(function () use ($customer, $plan, $request, $service, $invoices): array {
            $items = [[
                'product_id' => $plan->product_id,
                'plan_id' => $plan->id,
                'description' => $plan->product->name.' - '.$plan->name.' plan',
                'quantity' => 1,
                'unit_price' => $plan->price,
                'discount' => 0,
                'tax' => 0,
            ]];
            if ((float) $plan->setup_fee > 0) {
                $items[] = [
                    'product_id' => $plan->product_id,
                    'plan_id' => $plan->id,
                    'description' => 'One-time setup and installation',
                    'quantity' => 1,
                    'unit_price' => $plan->setup_fee,
                    'discount' => 0,
                    'tax' => 0,
                ];
            }
            $invoice = $invoices->create([
                'customer_id' => $customer->id, 'issue_date' => today(), 'due_date' => today()->addDays(7), 'currency' => $plan->currency,
                'notes' => 'Automatically generated for a new '.$plan->product->name.' service.', 'terms' => 'Service activation occurs after full payment is verified.',
                'items' => $items,
            ], $request->user());

            return [$service->create($customer, $plan, $invoice, $request->user(), [
                'auto_renew' => $request->boolean('auto_renew'),
                'metadata' => ['checkout' => true],
            ]), $invoice];
        });
        $invoices->issue($invoice, $request->user());

        return $this->startOnlinePayment($request, $invoice, $payments);
    }

    private function startOnlinePayment(Request $request, Invoice $invoice, FlutterwavePaymentService $payments): \Symfony\Component\HttpFoundation\Response
    {
        $invoiceUrl = route('portal.invoices.show', $invoice);
        if (! filled(config('services.flutterwave.secret_key'))) {
            return redirect($invoiceUrl)->with('error', 'Your invoice was created, but online payment is not configured. You can still view the invoice and submit payment proof.');
        }

        try {
            $checkoutUrl = $payments->initialize($invoice, $request->user());
        } catch (ConnectionException|RequestException $exception) {
            report($exception);

            return redirect($invoiceUrl)->with('error', 'Your invoice was created, but online checkout could not be started. Open the invoice to retry or submit payment proof.');
        }

        return $request->header('X-Inertia')
            ? Inertia::location($checkoutUrl)
            : redirect()->away($checkoutUrl);
    }

    public function editService(Request $request, Subscription $subscription): Response
    {
        $this->ownedSubscription($request, $subscription);
        $subscription->load(['customer:id,name', 'product:id,name,code', 'plan:id,uuid,name']);
        $plans = Plan::query()->publiclyAvailable()
            ->where('product_id', $subscription->product_id)
            ->whereNotNull('price')
            ->where('currency', $subscription->currency)
            ->whereIn('billing_cycle', ['monthly', 'quarterly', 'semiannual', 'annual', 'lifetime'])
            ->with(['product:id,uuid,name,code', 'features', 'limits'])
            ->get();
        $pendingPlanChange = $subscription->planChangeOrders()
            ->where('status', 'pending')
            ->whereHas('invoice', fn ($query) => $query->whereNotIn('status', ['cancelled', 'refunded']))
            ->with('invoice:id,uuid,invoice_number,status,amount_paid,balance,currency')
            ->first();

        return Inertia::render('Customer/Services/Edit', [
            'service' => [
                ...$this->serviceData($subscription),
                'customer' => $subscription->customer->name,
                'can_change_plan' => $subscription->status->value === 'active'
                    && $subscription->product->code !== 'MEDIFLOW'
                    && ! array_key_exists('selected_packages', $subscription->metadata ?? [])
                    && $pendingPlanChange === null,
                'pending_plan_change' => $pendingPlanChange ? [
                    'invoice_uuid' => $pendingPlanChange->invoice->uuid,
                    'invoice_number' => $pendingPlanChange->invoice->invoice_number,
                    'status' => $pendingPlanChange->invoice->status->value,
                    'balance' => $pendingPlanChange->invoice->balance,
                    'currency' => $pendingPlanChange->invoice->currency,
                    'can_cancel' => (float) $pendingPlanChange->invoice->amount_paid === 0.0,
                ] : null,
            ],
            'plans' => $plans->map(fn (Plan $plan) => $this->planData($plan)),
        ]);
    }

    public function updateService(UpdateServiceRequest $request, Subscription $subscription, SubscriptionPlanChangeService $changes): RedirectResponse
    {
        $this->ownedSubscription($request, $subscription);
        $plan = Plan::query()->publiclyAvailable()->where('product_id', $subscription->product_id)->whereNotNull('price')->where('uuid', $request->validated('plan_uuid'))->firstOrFail();
        if ($plan->id === $subscription->plan_id) {
            $subscription->update(['auto_renew' => $plan->billing_cycle->value === 'lifetime' ? false : $request->boolean('auto_renew')]);

            return back()->with('success', 'Service preferences updated.');
        }

        $invoice = $changes->request($subscription, $plan, $request->user());
        if (! $invoice && $plan->billing_cycle->value !== 'lifetime') {
            $subscription->update(['auto_renew' => $request->boolean('auto_renew')]);
        }

        return $invoice
            ? redirect()->route('portal.invoices.show', $invoice)->with('success', 'Plan-change invoice prepared. The new plan takes effect after full payment is verified.')
            : back()->with('success', 'Plan changed. Any eligible unused-term credit has been added to your account.');
    }

    public function cancelServicePlanChange(Request $request, Subscription $subscription, SubscriptionPlanChangeService $changes): RedirectResponse
    {
        $this->ownedSubscription($request, $subscription);
        $changes->cancel($subscription, $request->user());

        return back()->with('success', 'Unpaid plan-change invoice cancelled. Your current plan remains active.');
    }

    public function approvePlatformAccountLink(Request $request, LicensePlatformAccountLink $link, PlatformAccountLinkService $links): RedirectResponse
    {
        abort_unless($request->user()->customers()
            ->whereKey($link->license()->value('customer_id'))
            ->wherePivot('is_primary', true)
            ->exists(), 403);

        try {
            $links->approve($link, $request->user());
        } catch (PlatformAccountLinkException $exception) {
            throw ValidationException::withMessages(['platform_account_link' => $exception->getMessage()]);
        }

        return back()->with('success', 'Product platform account linked to this license.');
    }

    public function rejectPlatformAccountLink(Request $request, LicensePlatformAccountLink $link, PlatformAccountLinkService $links): RedirectResponse
    {
        abort_unless($request->user()->customers()
            ->whereKey($link->license()->value('customer_id'))
            ->wherePivot('is_primary', true)
            ->exists(), 403);

        try {
            $links->reject($link, $request->user());
        } catch (PlatformAccountLinkException $exception) {
            throw ValidationException::withMessages(['platform_account_link' => $exception->getMessage()]);
        }

        return back()->with('success', 'Product platform account-link request rejected.');
    }

    public function revokePlatformAccountLink(Request $request, LicensePlatformAccountLink $link, PlatformAccountLinkService $links): RedirectResponse
    {
        abort_unless($request->user()->customers()
            ->whereKey($link->license()->value('customer_id'))
            ->wherePivot('is_primary', true)
            ->exists(), 403);

        try {
            $result = $links->revoke($link, $request->user());
        } catch (PlatformAccountLinkException $exception) {
            throw ValidationException::withMessages(['platform_account_link' => $exception->getMessage()]);
        }

        $message = $result['installations_revoked'] > 0
            ? 'Platform account unlinked. Its installations were revoked and their seats released.'
            : 'Platform account unlinked. Any unused activation codes were revoked.';

        return back()->with('success', $message);
    }

    public function suspendService(TransitionServiceRequest $request, Subscription $subscription, SubscriptionService $service): RedirectResponse
    {
        $this->ownedSubscription($request, $subscription);
        $service->suspend($subscription, $request->user(), $request->validated('reason'));

        return redirect()->route('portal.services.index')->with('success', 'Service suspended. Contact support when you are ready to resume it.');
    }

    public function destroyService(TransitionServiceRequest $request, Subscription $subscription, SubscriptionService $service): RedirectResponse
    {
        $this->ownedSubscription($request, $subscription);
        $service->cancel($subscription, $request->user(), $request->validated('reason'));

        return redirect()->route('portal.services.index')->with('success', 'Service cancelled. Its commercial history has been retained.');
    }

    public function licenses(Request $request, LicenseService $service): Response
    {
        $licenses = SoftwareLicense::query()->whereIn('customer_id', $this->customerIds($request))
            ->with([
                'subscription.product:id,name,code,licensing_mode,installation_guide_markdown',
                'subscription.invoice:id,status',
                'activations' => fn ($query) => $query->latest('activated_at'),
                'activationCodes' => fn ($query) => $query->latest(),
                'installations' => fn ($query) => $query->latest('activated_at'),
                'platformAccountLinks' => fn ($query) => $query->latest(),
            ])->latest()->get();

        $edunexaPlans = Plan::query()->publiclyAvailable()->with('features')
            ->whereHas('product', fn ($q) => $q->where('code', 'EDUNEXA'))
            ->whereIn('slug', ['basic', 'professional', 'enterprise'])->orderBy('sort_order')->get()
            ->map(function (Plan $plan): array {
                $planFeatures = $plan->features->keyBy('feature_key');
                $modules = collect(config('edunexa.modules', []))->filter(function (array $module) use ($planFeatures): bool {
                    $key = 'module_'.Str::snake($module['key']);

                    return (bool) $planFeatures->get($key)?->enabled;
                })->map(function (array $module) use ($planFeatures): array {
                    return [
                        'code' => $module['key'], 'name' => $module['name'], 'description' => $module['description'],
                        'features' => collect($module['features'])->map(function (array $feature) use ($module, $planFeatures): array {
                            $key = Str::snake($module['key'].'_'.$feature['name']);

                            return ['key' => $key, 'name' => $feature['name'], 'description' => $feature['description'],
                                'enabled' => (bool) $planFeatures->get($key)?->enabled, 'ready' => $feature['status'] === 'ready'];
                        })->values(),
                    ];
                })->values();

                return ['uuid' => $plan->uuid, 'slug' => $plan->slug, 'name' => $plan->name,
                    'description' => $plan->description, 'price' => $plan->price, 'setup_fee' => $plan->setup_fee,
                    'currency' => $plan->currency, 'billing_cycle' => $plan->billing_cycle->value,
                    'purchasable' => $plan->price !== null
                        && ((float) $plan->price > 0
                            || ($plan->billing_cycle->value === 'lifetime' && (float) $plan->setup_fee > 0)),
                    'modules' => $modules];
            });
        $edunexaOrder = Subscription::query()->whereIn('customer_id', $this->customerIds($request))
            ->whereHas('product', fn ($q) => $q->where('code', 'EDUNEXA'))
            ->with('invoice')->latest()->first();
        $edunexaOrder = $edunexaOrder ? [
            'uuid' => $edunexaOrder->uuid, 'status' => $edunexaOrder->status->value,
            'modules' => data_get($edunexaOrder->metadata, 'package_names', []),
            'invoice' => $edunexaOrder->invoice ? ['uuid' => $edunexaOrder->invoice->uuid, 'number' => $edunexaOrder->invoice->invoice_number,
                'status' => $edunexaOrder->invoice->status->value, 'balance' => $edunexaOrder->invoice->balance, 'currency' => $edunexaOrder->invoice->currency] : null,
        ] : null;
        $packages = Plan::query()->publiclyAvailable()->whereIn('slug', array_keys(config('mediflow.packages')))
            ->whereHas('product', fn ($q) => $q->published()->where('code', 'MEDIFLOW'))->get()
            ->map(fn (Plan $plan) => app(PackageCatalog::class)->plan($plan));
        $orders = Subscription::query()->whereIn('customer_id', $this->customerIds($request))
            ->whereHas('product', fn ($q) => $q->where('code', 'MEDIFLOW'))->with('invoice')->latest()->get()
            ->map(function (Subscription $s): array {
                $pending = app(PackageChangeService::class)->pending($s)->with('invoice')->first();

                return ['uuid' => $s->uuid, 'status' => $s->status->value,
                    'packages' => data_get($s->metadata, 'package_names', []),
                    'package_uuids' => array_column(data_get($s->metadata, 'package_prices', []), 'uuid'),
                    'ends_at' => $s->ends_at?->toISOString(), 'currency' => $s->currency,
                    'billing_cycle' => $s->billing_cycle->value,
                    'can_change' => $s->status->value === 'active' && $s->ends_at?->isFuture() && ! $pending,
                    'can_renew' => in_array($s->status->value, ['active', 'grace', 'expired'], true) && $s->ends_at?->isPast() && ! $pending,
                    'configuration' => app(PackageCatalog::class)->configuration($s),
                    'pending_order' => $pending ? ['uuid' => $pending->uuid, 'kind' => $pending->kind,
                        'invoice_uuid' => $pending->invoice->uuid, 'balance' => $pending->invoice->balance,
                        'can_cancel' => (float) $pending->invoice->amount_paid === 0.0] : null,
                    'invoice' => $s->invoice ? ['uuid' => $s->invoice->uuid, 'number' => $s->invoice->invoice_number,
                        'status' => $s->invoice->status->value, 'balance' => $s->invoice->balance, 'currency' => $s->invoice->currency] : null];
            });
        $credits = $request->user()->customers()->get()->flatMap(function ($customer) {
            return CustomerCreditEntry::query()->where('customer_id', $customer->id)->distinct()->pluck('currency')
                ->map(fn ($currency) => ['customer' => $customer->name, 'currency' => $currency,
                    'balance' => CustomerCreditService::money(app(CustomerCreditService::class)->balance($customer->id, $currency))]);
        })->values();
        $creditHistory = CustomerCreditEntry::query()->whereIn('customer_id', $this->customerIds($request))->latest()->limit(30)->get()
            ->map(fn ($entry) => $entry->only(['uuid', 'description', 'amount', 'currency', 'created_at']));

        return Inertia::render('Customer/Licenses/Index', ['credits' => $credits, 'creditHistory' => $creditHistory, 'packages' => $packages, 'orders' => $orders, 'edunexaPlans' => $edunexaPlans, 'edunexaOrder' => $edunexaOrder, 'vatRate' => BillingSetting::vatRate(), 'licenses' => $licenses->map(fn (SoftwareLicense $license) => [
            'uuid' => $license->uuid, 'identifier' => 'KBT-LIC-'.strtoupper(substr(str_replace('-', '', $license->uuid), 0, 12)),
            'licensing_mode' => $license->subscription?->product?->licensing_mode ?? 'legacy',
            'license_key' => $license->subscription?->product?->licensing_mode === 'legacy' ? $service->key($license) : null,
            'packages' => data_get($license->subscription?->metadata, 'package_names', []),
            'device_bound' => (bool) data_get($license->subscription?->metadata, 'device_bound', false),
            'setup_url' => $license->subscription && ClientSetupBundle::where('subscription_id', $license->subscription->id)->exists() ? route('portal.services.environment', $license->subscription) : null,
            'guide_url' => $license->subscription?->invoice?->status->value === 'paid' && filled($license->subscription->product?->installation_guide_markdown) ? route('portal.services.installation-guide', $license->subscription) : null,
            'status' => $license->status, 'product' => $license->subscription?->product?->name,
            'expires_at' => $license->expires_at?->toDateString(), 'max_activations' => $license->max_activations,
            'activation_codes' => $license->activationCodes->map(fn ($code) => [
                'uuid' => $code->uuid,
                'status' => $code->status === 'issued' && $code->expires_at->isPast() ? 'expired' : $code->status,
                'expires_at' => $code->expires_at?->toIso8601String(),
            ]),
            'installations' => $license->installations->map(fn ($installation) => [
                'uuid' => $installation->uuid, 'device_name' => $installation->device_name ?: 'Unnamed installation',
                'status' => $installation->status, 'activated_at' => $installation->activated_at?->toIso8601String(),
                'last_verified_at' => $installation->last_verified_at?->toIso8601String(),
                'can_revoke' => $installation->status === 'active',
            ]),
            'activations' => $license->activations->map(fn (LicenseActivation $activation) => [
                'uuid' => $activation->uuid, 'device_name' => $activation->device_name ?: 'Unnamed installation',
                'status' => $activation->status, 'activated_at' => $activation->activated_at?->toIso8601String(),
                'last_verified_at' => $activation->last_verified_at?->toIso8601String(),
                'ip_address' => $activation->ip_address,
                'device_info' => data_get($activation->metadata, 'device_info', []),
            ]),
            'platform_account_links' => $license->platformAccountLinks->map(fn (LicensePlatformAccountLink $link) => [
                'uuid' => $link->uuid,
                'business_uuid' => $link->business_uuid,
                'status' => $link->status,
                'requested_at' => $link->created_at?->toIso8601String(),
                'approved_at' => $link->approved_at?->toIso8601String(),
            ]),
        ])]);
    }

    public function issueActivationCode(Request $request, SoftwareLicense $license, InstallationActivationService $activation): RedirectResponse
    {
        abort_unless($request->user()->customers()->whereKey($license->customer_id)->exists(), 403);
        $data = $request->validate(['replace_code_uuid' => ['nullable', 'uuid']]);
        $issued = $activation->issueCode($license, $request->user(), $data['replace_code_uuid'] ?? null);

        return back()->with('activation_code', [
            'license_uuid' => $license->uuid,
            'code' => $issued['code'],
            'expires_at' => $issued['activation_code']->expires_at->toIso8601String(),
        ]);
    }

    public function deactivate(Request $request, LicenseActivation $activation): RedirectResponse
    {
        $activation->loadMissing('license');
        abort_unless($request->user()->customers()->whereKey($activation->license->customer_id)->exists(), 403);
        if ($activation->status !== 'active') {
            throw ValidationException::withMessages(['activation' => 'This installation is already inactive.']);
        }
        $activation->update(['status' => 'deactivated', 'deactivated_at' => now()]);

        return back()->with('success', 'Installation deactivated successfully.');
    }

    public function revokeInstallation(Request $request, LicenseInstallation $installation, InstallationActivationService $activation): RedirectResponse
    {
        $installation->loadMissing('license');
        abort_unless($request->user()->customers()->whereKey($installation->license->customer_id)->exists(), 403);

        $result = $activation->revokeForCustomer($installation, $request->user());
        $message = $result['status'] === 'revoked'
            ? 'Installation revoked. Its seat is now available for another installation.'
            : 'This installation is already inactive.';

        return back()->with('success', $message);
    }

    public function invoices(Request $request): Response
    {
        $invoices = Invoice::query()->whereIn('customer_id', $this->customerIds($request))->with('customer:id,name')->latest()->get();

        return Inertia::render('Customer/Invoices/Index', ['invoices' => $invoices->map(fn (Invoice $invoice) => [
            'uuid' => $invoice->uuid, 'number' => $invoice->invoice_number, 'customer' => $invoice->customer->name,
            'status' => $invoice->status->value, 'issue_date' => $invoice->issue_date->toDateString(), 'due_date' => $invoice->due_date->toDateString(),
            'total' => $invoice->total, 'paid' => $invoice->amount_paid, 'balance' => $invoice->balance, 'currency' => $invoice->currency,
        ])]);
    }

    public function showInvoice(Request $request, Invoice $invoice, DocumentAssets $assets): Response
    {
        abort_unless($request->user()->customers()->whereKey($invoice->customer_id)->exists(), 403);
        $invoice->load(['customer', 'items', 'payments']);
        $paidSubscription = Subscription::query()->where('invoice_id', $invoice->id)->whereHas('license')->with(['product', 'productRelease'])->first();
        $clientSetup = $paidSubscription
            && ClientSetupBundle::where('subscription_id', $paidSubscription->id)->exists()
            && $invoice->status->value === 'paid'
                ? array_merge([
                    'archive' => $paidSubscription->productRelease?->status === 'ready'
                        ? [
                            'url' => route('portal.services.release.download', $paidSubscription->uuid),
                            'product_name' => $paidSubscription->product?->name,
                            'version' => $paidSubscription->productRelease->version,
                            'sha256' => $paidSubscription->productRelease->sha256,
                        ]
                        : null,
                    'guide_url' => filled($paidSubscription->product?->installation_guide_markdown)
                        ? route('portal.services.installation-guide', $paidSubscription->uuid)
                        : null,
                    'environment_url' => route('portal.services.environment', $paidSubscription->uuid),
                ], in_array($paidSubscription->product?->licensing_mode, ['direct', 'hybrid'], true)
                    ? ['activation_ready' => true]
                    : ['license_key' => app(LicenseService::class)->key($paidSubscription->license)])
                : null;

        return Inertia::render('Invoices/CustomerView', [
            'invoice' => $invoice,
            'documentAssets' => $assets->images(),
            'clientSetup' => $clientSetup,
            'availableCredit' => CustomerCreditService::money(app(CustomerCreditService::class)->balance($invoice->customer_id, $invoice->currency)),
            'canPayOnline' => filled(config('services.flutterwave.secret_key'))
                && in_array($invoice->status->value, ['issued', 'partially_paid', 'overdue'], true)
                && (float) $invoice->balance > 0,
            'portal' => true,
        ]);
    }

    public function installationGuide(Request $request, Subscription $subscription): Response
    {
        abort_unless($request->user()->customers()->whereKey($subscription->customer_id)->exists(), 403);
        $subscription->loadMissing(['invoice', 'product', 'productRelease']);
        abort_unless(
            $subscription->invoice?->status->value === 'paid'
                && filled($subscription->product?->installation_guide_markdown),
            404,
        );

        return Inertia::render('Customer/Products/InstallationGuide', [
            'product' => [
                'name' => $subscription->product->name,
                'version' => $subscription->productRelease?->version,
            ],
            'guideHtml' => Str::markdown($subscription->product->installation_guide_markdown, [
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
            ]),
            'invoiceUrl' => route('portal.invoices.show', $subscription->invoice),
        ]);
    }

    public function payments(Request $request): Response
    {
        $payments = Payment::query()->whereIn('customer_id', $this->customerIds($request))->with(['customer:id,name', 'allocations.invoice:id,uuid,invoice_number'])->latest('payment_date')->get();

        return Inertia::render('Customer/Payments/Index', ['payments' => $payments->map(fn (Payment $payment) => [
            'uuid' => $payment->uuid, 'number' => $payment->payment_number, 'customer' => $payment->customer->name,
            'amount' => $payment->amount, 'currency' => $payment->currency, 'method' => $payment->payment_method->value,
            'reference' => $payment->transaction_reference, 'date' => $payment->payment_date->toDateString(), 'status' => $payment->status->value,
            'invoices' => $payment->allocations->map(fn ($allocation) => $allocation->invoice?->invoice_number)->filter()->values(),
        ])]);
    }

    public function createPayment(Request $request): Response
    {
        return Inertia::render('Customer/Payments/Create', ['accounts' => $request->user()->customers()->get(['uuid', 'name', 'customer_number'])]);
    }

    public function storePayment(StorePaymentRequest $request, PaymentManager $manager, FileScanner $scanner): RedirectResponse
    {
        $customer = $request->user()->customers()->where('uuid', $request->validated('customer_uuid'))->firstOrFail();
        $scanner->assertClean($request->file('proof_of_payment'));
        $data = $request->safe()->except('customer_uuid', 'proof_of_payment');
        $data['customer_id'] = $customer->id;
        $data['currency'] = strtoupper($data['currency']);
        $data['proof_of_payment'] = $request->file('proof_of_payment')->store('payment-proofs', 'public');
        $manager->create($data, $request->user());

        return redirect()->route('portal.payments.index')->with('success', 'Payment submitted for finance verification.');
    }

    /** @return Collection<int, int> */
    private function customerIds(Request $request): Collection
    {
        return $request->user()->customers()->pluck('customers.id');
    }

    private function ownedSubscription(Request $request, Subscription $subscription): void
    {
        abort_unless($request->user()->customers()->whereKey($subscription->customer_id)->exists(), 403);
    }

    private function primaryCustomer(Request $request): Customer
    {
        return $request->user()->customers()->orderByDesc('customer_user.is_primary')->orderBy('customers.id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function planData(Plan $plan): array
    {
        return ['uuid' => $plan->uuid, 'name' => $plan->name, 'product_uuid' => $plan->product?->uuid, 'product' => $plan->product?->name, 'product_code' => $plan->product?->code,
            'price' => $plan->price, 'setup_fee' => $plan->setup_fee, 'currency' => $plan->currency, 'billing_cycle' => $plan->billing_cycle->value,
            'trial_days' => $plan->trial_days, 'description' => $plan->description,
            'features' => $plan->features->map(fn ($feature) => ['key' => $feature->feature_key, 'name' => $feature->feature_name, 'enabled' => $feature->enabled, 'limit' => $feature->limit_value]),
            'limits' => $plan->limits->map(fn ($limit) => ['key' => $limit->limit_key, 'name' => $limit->limit_name, 'value' => $limit->limit_value])];
    }

    /** @return array<string, mixed> */
    private function serviceData(Subscription $item): array
    {
        return ['uuid' => $item->uuid, 'number' => $item->subscription_number, 'status' => $item->status->value,
            'product' => $item->product?->name, 'product_code' => $item->product?->code, 'plan_uuid' => $item->plan?->uuid, 'plan' => $item->plan?->name,
            'price' => $item->price, 'currency' => $item->currency, 'billing_cycle' => $item->billing_cycle->value,
            'auto_renew' => $item->auto_renew];
    }
}
