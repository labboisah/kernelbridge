<script setup>
import PortalLayout from '@/Layouts/PortalLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';

defineProps({ products: { type: Array, required: true } });

const remove = (product) => {
    if (window.confirm(`Delete ${product.name}? This cannot be undone.`)) {
        router.delete(route('admin.products.destroy', product.slug));
    }
};
</script>

<template>
    <Head title="Manage products" />
    <PortalLayout area="Administration">
        <template #navigation>
            <Link :href="route('admin.dashboard')" class="block rounded-lg px-3 py-2 text-slate-600 hover:bg-slate-50">Overview</Link>
            <Link :href="route('admin.products.index')" class="block rounded-lg bg-cyan-50 px-3 py-2 font-medium text-cyan-800">Products</Link>
        </template>

        <section>
            <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 class="text-3xl font-bold text-slate-900">Products</h1>
                    <p class="mt-2 text-slate-600">Manage the commercial catalogue shared by the website and demo process.</p>
                </div>
                <Link :href="route('admin.products.create')" class="form-button text-center">Create product</Link>
            </div>

            <div v-if="$page.props.flash.success" class="success-message mb-5">{{ $page.props.flash.success }}</div>
            <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div v-for="product in products" :key="product.id" class="flex flex-col gap-4 border-b border-slate-100 p-5 last:border-0 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <div class="flex items-center gap-3">
                            <h2 class="text-lg font-bold text-[#0B3D6E]">{{ product.name }}</h2>
                            <span class="rounded-full px-2.5 py-1 text-xs font-bold" :class="product.status === 'active' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'">{{ product.status }}</span>
                        </div>
                        <p class="mt-1 text-sm text-slate-500">{{ product.category }} · {{ product.code }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Link :href="route('admin.products.domains.index', product.slug)" class="rounded-lg border border-cyan-600 px-4 py-2 text-sm font-bold text-cyan-800">Manage domains &amp; plans</Link>
                        <Link :href="route('admin.products.show', product.slug)" class="rounded-lg border border-slate-300 px-4 py-2 text-center text-sm font-bold text-slate-700">View</Link>
                        <Link :href="route('admin.products.edit', product.slug)" class="rounded-lg border border-slate-300 px-4 py-2 text-center text-sm font-bold text-slate-700 hover:border-[#0797A5] hover:text-[#0797A5]">Edit</Link>
                        <button type="button" class="rounded-lg border border-red-200 px-4 py-2 text-sm font-bold text-red-700 hover:bg-red-50" @click="remove(product)">Delete</button>
                    </div>
                </div>
                <div v-if="!products.length" class="p-8 text-center text-slate-500">No products have been created.</div>
            </div>
        </section>
    </PortalLayout>
</template>
