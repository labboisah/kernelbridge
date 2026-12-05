<script setup>
import { computed, watch } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import FormErrors from '@/Components/Partner/FormErrors.vue';
import Pagination from '@/Components/Partner/Pagination.vue';
import PartnerLayout from '@/Layouts/PartnerLayout.vue';

const props = defineProps({
    invoices: Object,
    customers: Array,
    products: Array,
});
const form = useForm({
    customer_uuid: '',
    product_uuid: '',
    domain_uuid: '',
    plan_uuid: '',
});
const selectedProduct = computed(() => props.products.find((product) => product.uuid === form.product_uuid));
const domains = computed(() => selectedProduct.value?.domains || []);
const selectedDomain = computed(() => domains.value.find((domain) => domain.uuid === form.domain_uuid));
const plans = computed(() => selectedDomain.value?.plans || []);

watch(() => form.product_uuid, () => {
    form.domain_uuid = '';
    form.plan_uuid = '';
});
watch(() => form.domain_uuid, () => {
    form.plan_uuid = '';
});
</script>
<template>
    <PartnerLayout title="Client invoices">
        <form class="form-card mb-6" @submit.prevent="form.post(route('partner.invoices.store'))">
            <h2 class="text-xl font-bold">Prepare a subscription invoice</h2>
            <FormErrors :errors="form.errors" />

            <label>
                Client
                <select v-model="form.customer_uuid" required>
                    <option value="">Choose client</option>
                    <option v-for="client in customers" :key="client.uuid" :value="client.uuid">{{ client.name }}</option>
                </select>
            </label>

            <label>
                Product
                <select v-model="form.product_uuid" required>
                    <option value="">Choose a product</option>
                    <option v-for="product in products" :key="product.uuid" :value="product.uuid">{{ product.name }}</option>
                </select>
            </label>

            <label>
                Domain
                <select v-model="form.domain_uuid" :disabled="!domains.length" required>
                    <option value="">Choose a domain</option>
                    <option v-for="domain in domains" :key="domain.uuid" :value="domain.uuid">{{ domain.name }}</option>
                </select>
            </label>

            <label>
                Plan
                <select v-model="form.plan_uuid" :disabled="!plans.length" required>
                    <option value="">Choose a plan</option>
                    <option v-for="plan in plans" :key="plan.uuid" :value="plan.uuid">
                        {{ plan.name }} | {{ Number(plan.price) > 0 ? `${plan.currency} ${plan.price}` : 'Free' }}
                        / {{ plan.billing_cycle === 'lifetime' ? 'Lifetime' : plan.billing_cycle }}
                        {{ Number(plan.setup_fee) > 0 ? ` + ${plan.currency} ${plan.setup_fee} setup` : '' }}
                    </option>
                </select>
            </label>

            <p class="text-sm text-slate-500">
                Catalogue prices exclude VAT. VAT of {{ Number($page.props.billing.vat_rate) }}% is added to the invoice and shown separately.
                New subscriptions include any published setup fee; payment must be verified before activation.
            </p>
            <button class="form-button" :disabled="form.processing || !customers.length || !plans.length">Create invoice</button>
        </form>

        <div class="space-y-3">
            <Link
                v-for="invoice in invoices.data"
                :key="invoice.uuid"
                :href="route('partner.invoices.show', invoice.uuid)"
                class="block rounded-xl bg-white p-5"
            >
                <strong>{{ invoice.invoice_number }} | {{ invoice.customer.name }}</strong>
                <p class="mt-2 text-sm">{{ invoice.status }} | {{ invoice.currency }} {{ invoice.total }} | Balance {{ invoice.balance }}</p>
            </Link>
            <p v-if="!invoices.data.length">No invoices yet.</p>
        </div>
        <Pagination :page="invoices" />
    </PartnerLayout>
</template>
