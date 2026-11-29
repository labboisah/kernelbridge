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
const platformLinkProcessingKey = (subscription, link) => `${subscription.uuid}:${link.uuid}`;
const generateActivationCode = (subscription, platformAccountLink = null) => {
    const delivery = subscription.customer.email ? ' and email it to the client' : '';
    const message = subscription.product.licensing_mode === 'legacy'
        ? `Email the reusable activation key${delivery}?`
        : platformAccountLink
            ? `Generate a fresh activation code for approved product account ${platformAccountLink.business_uuid}${delivery}? Any unused code for this account will be invalidated.`
            : subscription.has_issued_activation_code
                ? `Generate a fresh installation code${delivery}? Any unused code will be invalidated.`
                : `Generate an installation code${delivery}?`;
    if (!confirm(message)) return;
    const processingKey = platformAccountLink ? platformLinkProcessingKey(subscription, platformAccountLink) : subscription.uuid;
    processing.value = processingKey;
    router.post(route('partner.subscriptions.activation-code', subscription.uuid), platformAccountLink
        ? { platform_account_link_uuid: platformAccountLink.uuid }
        : {}, {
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
        <p class="mb-6 text-sm text-slate-600">Issue the code that matches each product's licensing flow: installation codes for direct installs, account activation codes for approved product accounts, and reusable activation keys for legacy products.</p>
        <Link :href="route('partner.invoices')" class="mb-6 inline-block font-semibold text-cyan-700">Prepare a subscription invoice</Link>
        <p v-if="$page.props.flash.success" class="success-message mb-5">{{ $page.props.flash.success }}</p>
        <section v-if="$page.props.flash.activation_code" class="mb-6 rounded-xl border border-emerald-300 bg-emerald-50 p-5">
            <h2 class="font-bold text-emerald-900">
                {{ $page.props.flash.activation_code.type === 'legacy' ? 'Activation key' : ($page.props.flash.activation_code.type === 'platform_account' ? 'Product platform-account activation code' : 'New installation code') }}
            </h2>
            <p class="mt-1 text-sm text-emerald-800">
                {{ $page.props.flash.activation_code.product }} for {{ $page.props.flash.activation_code.customer }}.
                <template v-if="$page.props.flash.activation_code.type === 'legacy'">This reusable key is emailed to the client and remains valid until the license is deactivated.</template>
                <template v-else>This code is shown once, expires after 24 hours, and replaces any previous unused code.</template>
            </p>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <code class="rounded-lg bg-white px-3 py-2 font-bold ring-1 ring-emerald-300">{{ $page.props.flash.activation_code.code }}</code>
                <button type="button" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white" @click="copy($page.props.flash.activation_code.code)">Copy code</button>
            </div>
            <p v-if="$page.props.flash.activation_code.expires_at" class="mt-2 text-xs text-emerald-800">Expires {{ dateTime($page.props.flash.activation_code.expires_at) }}. Keep this code private and share it securely with the client.</p>
            <p v-else class="mt-2 text-xs text-emerald-800">Keep this reusable key private.</p>
        </section>
        <p v-if="$page.props.errors.activation_code || $page.props.errors.license || $page.props.errors.platform_account_link_uuid" role="alert" class="mb-5 text-red-700">{{ $page.props.errors.activation_code || $page.props.errors.license || $page.props.errors.platform_account_link_uuid }}</p>
        <div class="space-y-3">
            <article v-for="subscription in subscriptions.data" :key="subscription.uuid" class="rounded-xl bg-white p-5">
                <h2 class="font-bold">{{ subscription.customer.name }} · {{ subscription.product.name }}</h2>
                <p class="mt-2 text-sm text-slate-600">{{ subscription.subscription_number }} · {{ subscription.plan.name }} · {{ subscription.status }}</p>
                <p class="mt-2 text-sm text-slate-600">Starts {{ date(subscription.starts_at) }} · {{ subscription.billing_cycle === 'lifetime' ? 'Lifetime access with no expiry' : `Ends ${date(subscription.ends_at)}` }}</p>
                <p v-if="(subscription.can_generate_activation_code || subscription.can_email_activation_key) && !subscription.customer.email" class="mt-2 text-sm text-amber-700">No client email is on file; the credential will only be shown here.</p>
                <div v-if="['platform_account', 'hybrid'].includes(subscription.product.licensing_mode)" class="mt-3 text-sm text-violet-800">
                    <p>Share the customer portal link with the client; they must sign in to approve the product account.</p>
                    <button type="button" class="mt-1 font-semibold underline" @click="copyCustomerPortalLink(subscription.customer_portal_url)">Copy customer portal link</button>
                    <p v-if="!subscription.platform_account_links.length" class="mt-2 text-sm">No product-account link is available yet; the client must connect and approve an account before an activation code can be issued.</p>
                    <ul v-if="subscription.platform_account_links.length" class="mt-2 space-y-2">
                        <li v-for="link in subscription.platform_account_links" :key="link.uuid" class="flex flex-wrap items-center gap-3">
                            <span>Account {{ link.business_uuid }} · {{ link.status }}</span>
                            <button v-if="link.can_generate_activation_code" type="button" class="font-bold underline disabled:opacity-50" :disabled="processing === platformLinkProcessingKey(subscription, link)" @click="generateActivationCode(subscription, link)">
                                {{ processing === platformLinkProcessingKey(subscription, link) ? 'Generating...' : (link.has_issued_activation_code ? (subscription.customer.email ? 'Generate and re-email activation code' : 'Generate replacement activation code') : (subscription.customer.email ? 'Generate and email activation code' : 'Generate activation code')) }}
                            </button>
                            <span v-else-if="link.status === 'pending'" class="text-sm text-slate-600">Waiting for client approval</span>
                        </li>
                    </ul>
                </div>
                <button v-if="subscription.can_generate_activation_code" type="button" class="mt-4 rounded-lg bg-cyan-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="processing === subscription.uuid" @click="generateActivationCode(subscription)">
                    {{ processing === subscription.uuid ? 'Generating code...' : (subscription.has_issued_activation_code ? (subscription.customer.email ? 'Generate and re-email code' : 'Generate replacement code') : (subscription.customer.email ? 'Generate and email code' : 'Generate installation code')) }}
                </button>
                <button v-if="subscription.can_email_activation_key" type="button" class="mt-4 rounded-lg bg-cyan-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="processing === subscription.uuid" @click="generateActivationCode(subscription)">
                    {{ processing === subscription.uuid ? 'Sending key...' : (subscription.customer.email ? 'Email / re-email activation key' : 'Show activation key') }}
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
