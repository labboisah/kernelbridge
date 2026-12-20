<script setup>
import PartnerLayout from '@/Layouts/PartnerLayout.vue';
import Pagination from '@/Components/Partner/Pagination.vue';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({ subscriptions: Object, canDeleteSubscriptions: Boolean });
const date = value => value ? new Date(value).toLocaleDateString() : 'Not set';
const processing = ref(null);
const activePlanChange = ref(null);
const selectedDomains = ref({});
const selectedPlans = ref({});
const codeTypeFor = subscription => subscription.product.licensing_mode === 'direct'
    || (subscription.product.licensing_mode === 'hybrid' && !subscription.can_email_activation_key)
    ? 'installation'
    : 'activation';
const canGenerateCode = subscription => codeTypeFor(subscription) === 'installation'
    ? subscription.can_generate_activation_code
    : subscription.can_email_activation_key;
const activationActionLabel = subscription => {
    const codeType = codeTypeFor(subscription);
    if (processing.value === subscription.uuid) {
        return codeType === 'activation' && ['hybrid', 'platform_account'].includes(subscription.product.licensing_mode)
            ? 'Sending Platform link code...'
            : codeType === 'activation' ? 'Sending activation key...' : 'Generating installation code...';
    }
    if (codeType === 'installation') {
        return subscription.has_issued_activation_code
            ? (subscription.customer.email ? 'Generate and email replacement code' : 'Generate replacement code')
            : (subscription.customer.email ? 'Generate and email installation code' : 'Generate installation code');
    }

    if (subscription.customer.email) {
        return subscription.product.licensing_mode === 'hybrid'
            ? 'Generate and email Platform link code'
            : (subscription.product.licensing_mode === 'platform_account' ? 'Email / re-email Platform link code' : 'Email / re-email activation key');
    }

    return ['hybrid', 'platform_account'].includes(subscription.product.licensing_mode) ? 'Show Platform link code' : 'Show activation key';
};
const generateActivationCode = (subscription, codeType = codeTypeFor(subscription)) => {
    const delivery = subscription.customer.email ? ' and email it to the client' : '';
    const message = codeType === 'activation'
        ? `Send the product activation code${delivery}?`
        : subscription.has_issued_activation_code
            ? `Generate a fresh installation code${delivery}? Any unused code will be invalidated.`
            : `Generate an installation code${delivery}?`;
    if (!confirm(message)) return;
    processing.value = subscription.uuid;
    router.post(route('partner.subscriptions.activation-code', subscription.uuid), { code_type: codeType }, {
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
const plansForDomain = subscription => subscription.available_plans.filter(plan => plan.domain_uuid === selectedDomains.value[subscription.uuid]);
const selectDomain = (subscription, domainUuid) => {
    selectedDomains.value[subscription.uuid] = domainUuid;
    selectedPlans.value[subscription.uuid] = '';
};
const changePlan = subscription => {
    const planUuid = selectedPlans.value[subscription.uuid];
    const domainUuid = selectedDomains.value[subscription.uuid];
    if (!domainUuid || !planUuid || !confirm('Continue with this plan change? Any required invoice will use available account credit first; some changes apply immediately.')) return;
    processing.value = subscription.uuid;
    router.post(route('partner.subscriptions.plan-change', subscription.uuid), { domain_uuid: domainUuid, plan_uuid: planUuid }, {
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
const managePlatformLink = (subscription, link, action) => {
    const approve = action === 'approve';
    const prompt = approve
        ? `Approve linking platform account ${link.business_uuid}?`
        : `Unlink platform account ${link.business_uuid}? Its active installations and unused activation codes will be revoked.`;
    if (!confirm(prompt)) return;
    processing.value = subscription.uuid;
    router.post(route(`partner.subscriptions.platform-account-links.${action}`, [subscription.uuid, link.uuid]), {}, {
        preserveScroll: true,
        onFinish: () => { processing.value = null; },
    });
};
const revokePlatformInstallation = (subscription, link, installation) => {
    const label = installation.device_name || installation.installation_uuid;
    if (!confirm(`Deactivate installation ${label}? Its seat and any unused code will be released. The account link stays active; the product platform must register a replacement server and issue its bound code.`)) return;
    processing.value = subscription.uuid;
    router.post(route('partner.subscriptions.platform-account-links.installations.revoke', [
        subscription.uuid,
        link.uuid,
        installation.uuid,
    ]), {}, {
        preserveScroll: true,
        onFinish: () => { processing.value = null; },
    });
};
const deleteSubscription = subscription => {
    if (!confirm(`Delete ${subscription.subscription_number}? If financial history exists, this will cancel the subscription and retain its invoices and licensing history.`)) return;
    processing.value = subscription.uuid;
    router.delete(route('partner.subscriptions.destroy', subscription.uuid), {
        preserveScroll: true,
        onFinish: () => { processing.value = null; },
    });
};
</script>

<template>
    <PartnerLayout title="Client subscriptions">
        <p class="mb-6 text-slate-600">Subscriptions for clients you introduced.</p>
        <p class="mb-6 text-sm text-slate-600">Generate installation codes for direct installs or send account activation codes for product-platform subscriptions.</p>
        <Link :href="route('partner.invoices')" class="mb-6 inline-block font-semibold text-cyan-700">Prepare a subscription invoice</Link>
        <p v-if="$page.props.flash.success" class="success-message mb-5">{{ $page.props.flash.success }}</p>
        <section v-if="$page.props.flash.activation_code" class="mb-6 rounded-xl border border-emerald-300 bg-emerald-50 p-5">
            <h2 class="font-bold text-emerald-900">
                {{ $page.props.flash.activation_code.type === 'activation_key' ? 'Product activation code' : 'New installation code' }}
            </h2>
            <p class="mt-1 text-sm text-emerald-800">
                {{ $page.props.flash.activation_code.product }} for {{ $page.props.flash.activation_code.customer }}.
                <template v-if="$page.props.flash.activation_code.type === 'activation_key'">This code is emailed to the client and remains valid until the license is deactivated.</template>
                <template v-else>This code is shown once, expires after 24 hours, and replaces any previous unused code.</template>
            </p>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <code class="rounded-lg bg-white px-3 py-2 font-bold ring-1 ring-emerald-300">{{ $page.props.flash.activation_code.code }}</code>
                <button type="button" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white" @click="copy($page.props.flash.activation_code.code)">Copy code</button>
            </div>
            <p v-if="$page.props.flash.activation_code.expires_at" class="mt-2 text-xs text-emerald-800">Expires {{ dateTime($page.props.flash.activation_code.expires_at) }}. Keep this code private and share it securely with the client.</p>
            <p v-else class="mt-2 text-xs text-emerald-800">Keep this code private.</p>
        </section>
        <p v-if="$page.props.errors.activation_code || $page.props.errors.license || $page.props.errors.code_type || $page.props.errors.platform_account_link" role="alert" class="mb-5 text-red-700">{{ $page.props.errors.activation_code || $page.props.errors.license || $page.props.errors.code_type || $page.props.errors.platform_account_link }}</p>
        <div class="space-y-3">
            <article v-for="subscription in subscriptions.data" :key="subscription.uuid" class="rounded-xl bg-white p-5">
                <h2 class="font-bold">{{ subscription.customer.name }} · {{ subscription.product.name }}</h2>
                <p class="mt-2 text-sm text-slate-600">{{ subscription.subscription_number }} · {{ subscription.plan.name }} · {{ subscription.status }}</p>
                <p class="mt-2 text-sm text-slate-600">Starts {{ date(subscription.starts_at) }} · {{ subscription.billing_cycle === 'lifetime' ? 'Lifetime access with no expiry' : `Ends ${date(subscription.ends_at)}` }}</p>
                <section class="mt-4 rounded-lg border border-slate-200 p-4">
                    <h3 class="font-semibold">Linked platform accounts</h3>
                    <p class="mt-1 text-xs text-slate-600">A new link request must be initiated from the client's product before it can be approved here.</p>
                    <p v-if="['hybrid', 'platform_account'].includes(subscription.product.licensing_mode)" class="mt-1 text-xs text-slate-600">To relink an account, use the Platform link key below, not an installation code.</p>
                    <ul v-if="subscription.platform_account_links.length" class="mt-2 divide-y divide-slate-100">
                        <li v-for="link in subscription.platform_account_links" :key="link.uuid" class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                            <div>
                                <p class="font-mono text-slate-800">{{ link.business_uuid }}</p>
                                <p class="text-xs capitalize text-slate-500">{{ link.status.replaceAll('_', ' ') }}<span v-if="link.approved_at"> · approved {{ date(link.approved_at) }}</span></p>
                                <div v-if="link.installations.length" class="mt-3 space-y-3 border-l-2 border-slate-200 pl-3">
                                    <div v-for="installation in link.installations" :key="installation.uuid" class="text-xs">
                                        <p class="font-semibold text-slate-700">{{ installation.device_name || 'Unnamed server' }} · {{ installation.status }}</p>
                                        <p class="break-all text-slate-500">Installation ID: {{ installation.installation_uuid }}</p>
                                        <p class="text-slate-500">Activated {{ date(installation.activated_at) }} · Last verified {{ date(installation.last_verified_at) }}</p>
                                        <button v-if="installation.can_revoke" type="button" class="mt-1 font-semibold text-red-700 disabled:opacity-50" :disabled="processing === subscription.uuid" @click="revokePlatformInstallation(subscription, link, installation)">Deactivate installation</button>
                                    </div>
                                </div>
                                <p v-else class="mt-2 text-xs text-slate-500">No installations registered.</p>
                            </div>
                            <div class="flex gap-3">
                                <button v-if="subscription.can_manage_platform_links && link.status === 'pending'" type="button" class="font-semibold text-cyan-700 disabled:opacity-50" :disabled="processing === subscription.uuid" @click="managePlatformLink(subscription, link, 'approve')">Approve</button>
                                <button v-if="subscription.can_unlink_platform_account && ['pending', 'approved', 'rejected'].includes(link.status)" type="button" class="font-semibold text-red-700 disabled:opacity-50" :disabled="processing === subscription.uuid" @click="managePlatformLink(subscription, link, 'revoke')">Unlink whole account</button>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="mt-2 text-sm text-slate-500">No platform accounts are linked.</p>
                </section>
                <p v-if="canGenerateCode(subscription) && !subscription.customer.email" class="mt-2 text-sm text-amber-700">No client email is on file; the credential will only be shown here.</p>
                <button v-if="canGenerateCode(subscription)" type="button" class="mt-4 rounded-lg bg-cyan-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="processing === subscription.uuid" @click="generateActivationCode(subscription)">
                    {{ activationActionLabel(subscription) }}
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
                        <label class="min-w-56 flex-1 text-sm font-semibold">Domain
                            <select class="mt-1 w-full rounded-lg border-slate-300" :value="selectedDomains[subscription.uuid] || ''" @change="selectDomain(subscription, $event.target.value)">
                                <option value="">Choose a domain</option>
                                <option v-for="domain in subscription.available_domains" :key="domain.uuid" :value="domain.uuid">{{ domain.name }}</option>
                            </select>
                        </label>
                        <label class="min-w-56 flex-1 text-sm font-semibold">New plan
                            <select v-model="selectedPlans[subscription.uuid]" class="mt-1 w-full rounded-lg border-slate-300" :disabled="!selectedDomains[subscription.uuid]">
                                <option value="">Choose a plan</option>
                                <option v-for="plan in plansForDomain(subscription)" :key="plan.uuid" :value="plan.uuid">{{ plan.name }} · {{ Number(plan.price) > 0 ? `${plan.currency} ${plan.price}` : 'Free' }} / {{ plan.billing_cycle === 'lifetime' ? 'Lifetime' : plan.billing_cycle }}{{ Number(plan.setup_fee) > 0 ? ` + ${plan.currency} ${plan.setup_fee} setup` : '' }}</option>
                            </select>
                        </label>
                        <button type="submit" class="rounded-lg bg-cyan-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="processing === subscription.uuid || !selectedDomains[subscription.uuid] || !selectedPlans[subscription.uuid]">
                            {{ processing === subscription.uuid ? 'Submitting...' : 'Change plan' }}
                        </button>
                    </form>
                </div>
                <button v-if="canDeleteSubscriptions" type="button" class="mt-4 rounded-lg border border-red-300 px-4 py-2 text-sm font-bold text-red-700 disabled:opacity-50" :disabled="processing === subscription.uuid" @click="deleteSubscription(subscription)">
                    {{ processing === subscription.uuid ? 'Processing...' : 'Delete subscription' }}
                </button>
            </article>
            <p v-if="!subscriptions.data.length" class="rounded-xl bg-white p-5 text-slate-600">No client subscriptions yet.</p>
        </div>
        <Pagination :page="subscriptions" />
    </PartnerLayout>
</template>
