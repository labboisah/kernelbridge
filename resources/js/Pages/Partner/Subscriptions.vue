<script setup>
import PartnerLayout from '@/Layouts/PartnerLayout.vue';
import Pagination from '@/Components/Partner/Pagination.vue';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({ subscriptions: Object });
const date = value => value ? new Date(value).toLocaleDateString() : 'Not set';
const processing = ref(null);
const activePlanChange = ref(null);
const selectedPlans = ref({});
const generateActivationCode = subscription => {
    const delivery = subscription.customer.email ? ' and email it to the client' : '';
    const message = subscription.has_issued_activation_code
        ? `Generate a fresh code${delivery}? Any unused code will be invalidated.`
        : `Generate an installation activation code${delivery}?`;
    if (!confirm(message)) return;
    processing.value = subscription.uuid;
    router.post(route('partner.subscriptions.activation-code', subscription.uuid), {}, {
        preserveScroll: true,
        onFinish: () => { processing.value = null; },
    });
};
const copy = async code => {
    try {
        await navigator.clipboard.writeText(code);
    } catch {
        alert('Select and copy the activation code manually.');
    }
};
const dateTime = value => value ? new Date(value).toLocaleString() : 'Not set';
const copyCustomerPortalLink = async url => {
    try {
        await navigator.clipboard.writeText(url);
    } catch {
        alert(`Copy and share this customer portal link: ${url}`);
    }
};
const changePlan = subscription => {
    const planUuid = selectedPlans.value[subscription.uuid];
    if (!planUuid || !confirm('Continue with this plan change? Any required invoice will use available account credit first; some changes apply immediately.')) return;
    processing.value = subscription.uuid;
    router.post(route('partner.subscriptions.plan-change', subscription.uuid), { plan_uuid: planUuid }, {
        preserveScroll: true,
        onFinish: () => { processing.value = null; },
    });
};
const cancelPlanChange = subscription => {
    if (!confirm('Cancel this unpaid plan-change invoice? The current plan will remain active.')) return;
    processing.value = subscription.uuid;
    router.post(route('partner.subscriptions.plan-change.cancel', subscription.uuid), {}, {
        preserveScroll: true,
        onFinish: () => { processing.value = null; },
    });
};
</script>

<template>
    <PartnerLayout title="Client subscriptions">
        <p class="mb-6 text-slate-600">Subscriptions for clients you introduced.</p>
        <p class="mb-6 text-sm text-slate-600">Active direct or hybrid subscriptions with an active license can generate a fresh 24-hour installation code here. Reissuing a code invalidates any unused previous code.</p>
        <Link :href="route('partner.invoices')" class="mb-6 inline-block font-semibold text-cyan-700">Prepare a subscription invoice</Link>
        <p v-if="$page.props.flash.success" class="success-message mb-5">{{ $page.props.flash.success }}</p>
        <section v-if="$page.props.flash.activation_code" class="mb-6 rounded-xl border border-emerald-300 bg-emerald-50 p-5">
            <h2 class="font-bold text-emerald-900">New installation activation code</h2>
            <p class="mt-1 text-sm text-emerald-800">
                {{ $page.props.flash.activation_code.product }} for {{ $page.props.flash.activation_code.customer }}.
                This code is shown once, expires after 24 hours, and replaces any previous unused code.
            </p>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <code class="rounded-lg bg-white px-3 py-2 font-bold ring-1 ring-emerald-300">{{ $page.props.flash.activation_code.code }}</code>
                <button type="button" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white" @click="copy($page.props.flash.activation_code.code)">Copy code</button>
            </div>
            <p class="mt-2 text-xs text-emerald-800">Expires {{ dateTime($page.props.flash.activation_code.expires_at) }}. Keep this code private and share it securely with the client for installation.</p>
        </section>
        <p v-if="$page.props.errors.activation_code || $page.props.errors.license" role="alert" class="mb-5 text-red-700">{{ $page.props.errors.activation_code || $page.props.errors.license }}</p>
        <div class="space-y-3">
            <article v-for="subscription in subscriptions.data" :key="subscription.uuid" class="rounded-xl bg-white p-5">
                <h2 class="font-bold">{{ subscription.customer.name }} · {{ subscription.product.name }}</h2>
                <p class="mt-2 text-sm text-slate-600">{{ subscription.subscription_number }} · {{ subscription.plan.name }} · {{ subscription.status }}</p>
                <p class="mt-2 text-sm text-slate-600">Starts {{ date(subscription.starts_at) }} · {{ subscription.billing_cycle === 'lifetime' ? 'Lifetime access with no expiry' : `Ends ${date(subscription.ends_at)}` }}</p>
                <p v-if="subscription.can_generate_activation_code && !subscription.customer.email" class="mt-2 text-sm text-amber-700">No client email is on file; the generated code will only be shown here.</p>
                <div v-if="subscription.product.licensing_mode === 'platform_account'" class="mt-3 text-sm text-violet-800">
                    <p>Share the customer portal link with the client; they must sign in to approve the product account.</p>
                    <button type="button" class="mt-1 font-semibold underline" @click="copyCustomerPortalLink(subscription.customer_portal_url)">Copy customer portal link</button>
                </div>
                <button v-if="subscription.can_generate_activation_code" type="button" class="mt-4 rounded-lg bg-cyan-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="processing === subscription.uuid" @click="generateActivationCode(subscription)">
                    {{ processing === subscription.uuid ? 'Generating code...' : (subscription.has_issued_activation_code ? (subscription.customer.email ? 'Generate and re-email code' : 'Generate replacement code') : (subscription.customer.email ? 'Generate and email code' : 'Generate installation code')) }}
                </button>
                <section v-if="subscription.pending_plan_change" class="mt-4 rounded-lg bg-amber-50 p-4 text-sm">
                    <p>Pending plan change · invoice {{ subscription.pending_plan_change.invoice_number }} · balance {{ subscription.pending_plan_change.currency }} {{ subscription.pending_plan_change.balance }}</p>
                    <div class="mt-2 flex flex-wrap gap-4">
                        <Link :href="route('partner.invoices.show', subscription.pending_plan_change.invoice_uuid)" class="font-bold text-cyan-800 underline">View invoice</Link>
                        <button v-if="subscription.pending_plan_change.can_cancel" type="button" class="font-bold text-red-700 underline disabled:opacity-50" :disabled="processing === subscription.uuid" @click="cancelPlanChange(subscription)">Cancel unpaid change</button>
                    </div>
                </section>
                <div v-else-if="subscription.can_change_plan && subscription.available_plans.length" class="mt-4">
                    <button type="button" class="rounded-lg border border-cyan-700 px-4 py-2 text-sm font-bold text-cyan-800" @click="activePlanChange = activePlanChange === subscription.uuid ? null : subscription.uuid">Change plan</button>
                    <form v-if="activePlanChange === subscription.uuid" class="mt-3 flex flex-wrap items-end gap-3" @submit.prevent="changePlan(subscription)">
                        <label class="min-w-56 flex-1 text-sm font-semibold">New plan
                            <select v-model="selectedPlans[subscription.uuid]" class="mt-1 w-full rounded-lg border-slate-300">
                                <option value="">Choose a plan</option>
                                <option v-for="plan in subscription.available_plans" :key="plan.uuid" :value="plan.uuid">{{ plan.name }} · {{ Number(plan.price) > 0 ? `${plan.currency} ${plan.price}` : 'Free' }} / {{ plan.billing_cycle === 'lifetime' ? 'Lifetime' : plan.billing_cycle }}{{ Number(plan.setup_fee) > 0 ? ` + ${plan.currency} ${plan.setup_fee} setup` : '' }}</option>
                            </select>
                        </label>
                        <button type="submit" class="rounded-lg bg-cyan-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="processing === subscription.uuid || !selectedPlans[subscription.uuid]">
                            {{ processing === subscription.uuid ? 'Submitting...' : 'Change plan' }}
                        </button>
                    </form>
                </div>
            </article>
            <p v-if="!subscriptions.data.length" class="rounded-xl bg-white p-5 text-slate-600">No client subscriptions yet.</p>
        </div>
        <Pagination :page="subscriptions" />
    </PartnerLayout>
</template>
