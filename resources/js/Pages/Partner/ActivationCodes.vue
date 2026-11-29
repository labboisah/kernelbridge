<script setup>
import PartnerLayout from '@/Layouts/PartnerLayout.vue';
import Pagination from '@/Components/Partner/Pagination.vue';
import { Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

defineProps({ codes: Object, subscriptions: Array });
const date = value => value ? new Date(value).toLocaleString() : 'Not set';
const processing = ref(null);
const platformLinkProcessingKey = (subscription, link) => `${subscription.uuid}:${link.uuid}`;
const actionLabel = (subscription, platformAccountLink = null) => {
    const processingKey = platformAccountLink ? platformLinkProcessingKey(subscription, platformAccountLink) : subscription.uuid;
    if (processing.value === processingKey) return subscription.licensing_mode === 'legacy' ? 'Sending key...' : 'Generating code...';
    if (subscription.licensing_mode === 'legacy') {
        return subscription.customer_has_email ? 'Email / re-email activation key' : 'Show activation key';
    }
    if (platformAccountLink) {
        if (platformAccountLink.has_issued_activation_code) {
            return subscription.customer_has_email ? 'Generate and re-email activation code' : 'Generate replacement activation code';
        }

        return subscription.customer_has_email ? 'Generate and email activation code' : 'Generate activation code';
    }
    if (subscription.has_issued_activation_code) {
        return subscription.customer_has_email ? 'Generate and re-email code' : 'Generate replacement code';
    }

    return subscription.customer_has_email ? 'Generate and email code' : 'Generate installation code';
};
const generateActivationCode = (subscription, platformAccountLink = null) => {
    const delivery = subscription.customer_has_email ? ' and email it to the client' : '';
    const message = subscription.licensing_mode === 'legacy'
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
const copyCustomerPortalLink = async url => {
    try {
        await navigator.clipboard.writeText(url);
    } catch {
        alert(`Copy and share this customer portal link: ${url}`);
    }
};
</script>

<template>
    <PartnerLayout title="Client activation codes">
        <p class="mb-6 text-slate-600">View code history and send the credential required by each client's licensing flow. Platform-account activation codes are available after the client approves the account link.</p>
        <p v-if="$page.props.flash.success" class="success-message mb-5">{{ $page.props.flash.success }}</p>
        <section v-if="$page.props.flash.activation_code" class="mb-6 rounded-xl border border-emerald-300 bg-emerald-50 p-5">
            <h2 class="font-bold text-emerald-900">
                {{ $page.props.flash.activation_code.type === 'legacy' ? 'Activation key' : ($page.props.flash.activation_code.type === 'platform_account' ? 'Product platform-account activation code' : 'New installation code') }}
            </h2>
            <p class="mt-1 text-sm text-emerald-800">
                {{ $page.props.flash.activation_code.product }} for {{ $page.props.flash.activation_code.customer }}.
                <template v-if="$page.props.flash.activation_code.type === 'legacy'">This reusable key remains valid until the license is deactivated.</template>
                <template v-else>This code is shown once, expires after 24 hours, and replaces any previous unused code.</template>
                {{ $page.props.flash.activation_code.emailed ? 'It was also emailed to the client.' : 'The client has no email address on file; share it securely.' }}
            </p>
            <div class="mt-3 flex flex-wrap items-center gap-3">
                <code class="rounded-lg bg-white px-3 py-2 font-bold ring-1 ring-emerald-300">{{ $page.props.flash.activation_code.code }}</code>
                <button type="button" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white" @click="copy($page.props.flash.activation_code.code)">Copy code</button>
            </div>
            <p v-if="$page.props.flash.activation_code.expires_at" class="mt-2 text-xs text-emerald-800">Expires {{ date($page.props.flash.activation_code.expires_at) }}. Keep this code private and share it securely with the client.</p>
            <p v-else class="mt-2 text-xs text-emerald-800">Keep this reusable key private.</p>
        </section>
        <p v-if="$page.props.errors.activation_code || $page.props.errors.license || $page.props.errors.platform_account_link_uuid" role="alert" class="mb-5 text-red-700">{{ $page.props.errors.activation_code || $page.props.errors.license || $page.props.errors.platform_account_link_uuid }}</p>
        <section class="mb-8">
            <h2 class="mb-3 text-xl font-bold">Active subscriptions</h2>
            <div class="space-y-3">
                <article v-for="subscription in subscriptions" :key="subscription.uuid" class="flex flex-wrap items-center justify-between gap-4 rounded-xl bg-white p-5">
                    <div>
                        <h3 class="font-bold">{{ subscription.customer }} · {{ subscription.product }}</h3>
                        <p class="mt-1 text-sm capitalize text-slate-600">{{ subscription.subscription_number }} · {{ subscription.status.replaceAll('_', ' ') }}</p>
                        <p v-if="!subscription.customer_has_email && (subscription.can_generate_activation_code || subscription.can_email_activation_key)" class="mt-1 text-sm text-amber-700">No client email is on file; the credential will only be shown here.</p>
                        <p v-else-if="subscription.unavailable_reason" class="mt-1 text-sm text-amber-700">{{ subscription.unavailable_reason }}</p>
                        <div v-if="['platform_account', 'hybrid'].includes(subscription.licensing_mode)" class="mt-2 text-sm text-violet-800">
                            <p>Share the customer portal link with the client; they must sign in to approve the product account.</p>
                            <button type="button" class="mt-1 font-semibold underline" @click="copyCustomerPortalLink(subscription.customer_portal_url)">Copy customer portal link</button>
                            <p v-if="!subscription.platform_account_links.length" class="mt-2 text-sm">No product-account link is available yet; the client must connect and approve an account before an activation code can be issued.</p>
                            <ul v-if="subscription.platform_account_links.length" class="mt-2 space-y-2">
                                <li v-for="link in subscription.platform_account_links" :key="link.uuid" class="flex flex-wrap items-center gap-3">
                                    <span>Account {{ link.business_uuid }} · {{ link.status }}</span>
                                    <button v-if="link.can_generate_activation_code" type="button" class="font-bold underline disabled:opacity-50" :disabled="processing === platformLinkProcessingKey(subscription, link)" @click="generateActivationCode(subscription, link)">
                                        {{ actionLabel(subscription, link) }}
                                    </button>
                                    <span v-else-if="link.status === 'pending'" class="text-sm text-slate-600">Waiting for client approval</span>
                                </li>
                            </ul>
                        </div>
                    </div>
                    <button v-if="subscription.can_generate_activation_code || subscription.can_email_activation_key" type="button" class="rounded-lg bg-cyan-700 px-4 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="processing === subscription.uuid" @click="generateActivationCode(subscription)">
                        {{ actionLabel(subscription) }}
                    </button>
                </article>
                <p v-if="!subscriptions.length" class="rounded-xl bg-white p-5 text-slate-600">No active subscriptions were found for your clients.</p>
            </div>
        </section>
        <h2 class="mb-3 text-xl font-bold">Activation code history</h2>
        <div class="space-y-3">
            <article v-for="code in codes.data" :key="code.uuid" class="rounded-xl bg-white p-5">
                <h2 class="font-bold">{{ code.customer }} · {{ code.product }}</h2>
                <p class="mt-2 text-sm capitalize text-slate-600">{{ code.status }}</p>
                <p class="mt-2 text-sm text-slate-600">Issued {{ date(code.created_at) }} · Expires {{ date(code.expires_at) }}</p>
            </article>
            <p v-if="!codes.data.length" class="rounded-xl bg-white p-5 text-slate-600">No client activation codes have been issued.</p>
        </div>
        <Pagination :page="codes" />
    </PartnerLayout>
</template>
