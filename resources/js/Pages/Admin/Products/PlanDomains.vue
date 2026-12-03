<script setup>
import PortalLayout from '@/Layouts/PortalLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { reactive, watch } from 'vue';

const props = defineProps({
    product: { type: Object, required: true },
    domains: { type: Array, required: true },
});

const permissions = usePage().props.auth.permissions;
const canManage = permissions.includes('product.update');
const canViewPlans = permissions.includes('plan.view');
const createForm = useForm({ name: '', slug: '', description: '', sort_order: 0 });
const editForms = reactive({});
const deleteForms = reactive({});

watch(() => props.domains, (domains) => {
    domains.forEach((domain) => {
        if (!editForms[domain.uuid]) {
            editForms[domain.uuid] = useForm({
                name: domain.name,
                slug: domain.slug,
                description: domain.description || '',
                sort_order: domain.sort_order,
            });
        }
        if (!deleteForms[domain.uuid]) {
            deleteForms[domain.uuid] = useForm({});
        }
    });
}, { immediate: true });

const create = () => createForm.post(route('admin.products.domains.store', props.product.slug), {
    onSuccess: () => createForm.reset(),
});

const update = (domain) => editForms[domain.uuid].put(
    route('admin.products.domains.update', [props.product.slug, domain.uuid]),
);

const remove = (domain) => {
    if (window.confirm(`Delete the ${domain.name} domain?`)) {
        deleteForms[domain.uuid].delete(route('admin.products.domains.destroy', [props.product.slug, domain.uuid]));
    }
};
</script>

<template>
    <Head :title="`${product.name} domains`" />
    <PortalLayout area="Administration">
        <template #navigation>
            <Link :href="route('admin.dashboard')" class="block rounded-lg px-3 py-2 text-slate-600 hover:bg-slate-50">Overview</Link>
            <Link :href="route('admin.products.index')" class="block rounded-lg bg-cyan-50 px-3 py-2 font-medium text-cyan-800">Products</Link>
        </template>

        <div class="mb-6">
            <Link :href="route('admin.products.show', product.slug)" class="text-sm font-bold text-cyan-700">← {{ product.name }}</Link>
            <h1 class="mt-2 text-3xl font-bold text-slate-900">Domains and plans</h1>
            <p class="mt-2 text-slate-600">Organize {{ product.name }} subscription plans by domain. Each plan belongs to one domain.</p>
        </div>

        <div v-if="$page.props.flash.success" class="success-message mb-5">{{ $page.props.flash.success }}</div>
        <div v-if="canManage" class="mb-8 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-xl font-bold text-slate-900">Create domain</h2>
            <form class="mt-4" @submit.prevent="create">
                <div class="form-grid">
                    <label>Name<input v-model="createForm.name" required maxlength="120" /><span v-if="createForm.errors.name" class="text-sm text-red-600">{{ createForm.errors.name }}</span></label>
                    <label>Slug<input v-model="createForm.slug" required maxlength="120" /><span v-if="createForm.errors.slug" class="text-sm text-red-600">{{ createForm.errors.slug }}</span></label>
                    <label>Sort order<input v-model="createForm.sort_order" type="number" min="0" max="65535" required /><span v-if="createForm.errors.sort_order" class="text-sm text-red-600">{{ createForm.errors.sort_order }}</span></label>
                    <label class="md:col-span-3">Description<textarea v-model="createForm.description" rows="2" maxlength="3000" /><span v-if="createForm.errors.description" class="text-sm text-red-600">{{ createForm.errors.description }}</span></label>
                </div>
                <button class="form-button mt-4" :disabled="createForm.processing">Create domain</button>
            </form>
        </div>

        <div class="space-y-5">
            <article v-for="domain in domains" :key="domain.uuid" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-xl font-bold text-[#0B3D6E]">{{ domain.name }}</h2>
                        <p class="text-sm text-slate-500">{{ domain.plans_count }} {{ domain.plans_count === 1 ? 'plan' : 'plans' }}</p>
                    </div>
                    <Link v-if="canViewPlans" :href="route('admin.domains.plans.index', [product.slug, domain.uuid])" class="rounded-lg border border-cyan-600 px-4 py-2 text-sm font-bold text-cyan-800">Manage plans</Link>
                </div>
                <form v-if="canManage" @submit.prevent="update(domain)">
                    <div class="form-grid">
                        <label>Name<input v-model="editForms[domain.uuid].name" required maxlength="120" /><span v-if="editForms[domain.uuid].errors.name" class="text-sm text-red-600">{{ editForms[domain.uuid].errors.name }}</span></label>
                        <label>Slug<input v-model="editForms[domain.uuid].slug" required maxlength="120" /><span v-if="editForms[domain.uuid].errors.slug" class="text-sm text-red-600">{{ editForms[domain.uuid].errors.slug }}</span></label>
                        <label>Sort order<input v-model="editForms[domain.uuid].sort_order" type="number" min="0" max="65535" required /><span v-if="editForms[domain.uuid].errors.sort_order" class="text-sm text-red-600">{{ editForms[domain.uuid].errors.sort_order }}</span></label>
                        <label class="md:col-span-3">Description<textarea v-model="editForms[domain.uuid].description" rows="2" maxlength="3000" /><span v-if="editForms[domain.uuid].errors.description" class="text-sm text-red-600">{{ editForms[domain.uuid].errors.description }}</span></label>
                    </div>
                    <div class="mt-4 flex flex-wrap items-center gap-3">
                        <button class="form-button" :disabled="editForms[domain.uuid].processing">Save domain</button>
                        <button type="button" class="rounded-xl border border-red-200 px-5 py-3 font-bold text-red-700" :disabled="deleteForms[domain.uuid].processing" @click="remove(domain)">Delete</button>
                        <span v-if="deleteForms[domain.uuid].errors.domain" role="alert" class="text-sm text-red-700">{{ deleteForms[domain.uuid].errors.domain }}</span>
                    </div>
                </form>
                <p v-else-if="domain.description" class="text-sm text-slate-600">{{ domain.description }}</p>
            </article>
            <div v-if="!domains.length" class="rounded-2xl border border-dashed border-slate-300 p-8 text-center text-slate-500">No domains yet. Create a domain to start adding plans.</div>
        </div>
    </PortalLayout>
</template>
