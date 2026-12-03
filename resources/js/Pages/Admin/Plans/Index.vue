<script setup>
import PortalLayout from '@/Layouts/PortalLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

const props = defineProps({
    product: { type: Object, required: true },
    domain: { type: Object, required: true },
    plans: { type: Array, required: true },
});
const canMapEntitlements = ['direct', 'hybrid'].includes(props.product.licensing_mode);
</script>

<template>
    <Head :title="`${domain.name} plans`" />
    <PortalLayout area="Administration">
        <template #navigation>
            <Link :href="route('admin.dashboard')" class="block rounded-lg px-3 py-2 text-slate-600">Overview</Link>
            <Link :href="route('admin.products.index')" class="block rounded-lg bg-cyan-50 px-3 py-2 font-medium text-cyan-800">Products</Link>
        </template>

        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <Link :href="route('admin.products.domains.index', product.slug)" class="text-sm font-bold text-cyan-700">← {{ product.name }} domains</Link>
                <h1 class="mt-2 text-3xl font-bold">{{ domain.name }} plans</h1>
                <p class="mt-2 text-slate-600">Manage pricing, billing cycles, features, and limits. Plans without a price cannot be purchased; set a price to display the amount to customers.</p>
            </div>
            <Link :href="route('admin.domains.plans.create', [product.slug, domain.uuid])" class="form-button text-center">Create plan</Link>
        </div>

        <div v-if="!canMapEntitlements" role="status" class="mb-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            Stable entitlement mapping requires Direct or Hybrid licensing. This product is currently {{ product.licensing_mode || 'legacy' }}.
            <Link :href="route('admin.products.edit', product.slug)" class="ml-1 font-bold underline">Review product licensing settings</Link>
        </div>

        <div v-if="$page.props.flash.success" class="success-message mb-5">{{ $page.props.flash.success }}</div>
        <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div v-for="plan in plans" :key="plan.id" class="flex flex-col gap-4 border-b border-slate-100 p-5 last:border-0 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <div class="flex items-center gap-3">
                        <h2 class="text-lg font-bold text-[#0B3D6E]">{{ plan.name }}</h2>
                        <span class="rounded-full px-2 py-1 text-xs font-bold" :class="plan.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'">{{ plan.is_active ? 'active' : 'inactive' }}</span>
                    </div>
                    <p class="mt-1 text-sm text-slate-500">{{ plan.billing_cycle.replace('_', ' ') }} · {{ plan.currency }} {{ plan.price == null ? 'Price not set' : Number(plan.price).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }} · {{ plan.features.length }} features</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link v-if="canMapEntitlements" :href="route('admin.plans.entitlements', plan.id)" class="rounded-lg border border-cyan-600 px-4 py-2 text-sm font-bold text-cyan-800">Map stable entitlements</Link>
                    <Link :href="route('admin.plans.show', plan.id)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-bold">View</Link>
                    <Link :href="route('admin.plans.edit', plan.id)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-bold">Edit price &amp; features</Link>
                </div>
            </div>
            <div v-if="!plans.length" class="p-8 text-center text-slate-500">No plans have been created for this domain.</div>
        </div>
    </PortalLayout>
</template>
