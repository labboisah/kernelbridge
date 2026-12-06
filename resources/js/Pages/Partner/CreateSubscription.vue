<script setup>
import PartnerLayout from '@/Layouts/PartnerLayout.vue';
import FormErrors from '@/Components/Partner/FormErrors.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps({ customer: Object, products: Array });
const showAll = ref(props.customer.interested_product_ids.length === 0);
const visibleProducts = computed(() => showAll.value
    ? props.products
    : props.products.filter(product => props.customer.interested_product_ids.includes(product.id)));
const form = useForm({ customer_uuid: props.customer.uuid, product_uuid: '', domain_uuid: '', plan_uuid: '' });
const selectedProduct = computed(() => visibleProducts.value.find(product => product.uuid === form.product_uuid));
const visibleDomains = computed(() => selectedProduct.value?.domains || []);
const selectedDomain = computed(() => visibleDomains.value.find(domain => domain.uuid === form.domain_uuid));
const visiblePlans = computed(() => selectedDomain.value?.plans || []);
watch(() => form.product_uuid, () => {
    form.domain_uuid = '';
    form.plan_uuid = '';
});
watch(() => form.domain_uuid, () => {
    form.plan_uuid = '';
});
watch(showAll, () => {
    if (!visibleProducts.value.some(product => product.uuid === form.product_uuid)) {
        form.product_uuid = '';
    }
});
const submit = () => form.post(route('partner.invoices.store'));
</script>

<template>
    <PartnerLayout title="Add subscription">
        <Link :href="route('partner.customers')" class="mb-5 inline-block font-semibold text-cyan-700">Back to clients</Link>
        <form class="form-card" @submit.prevent="submit">
            <h2 class="text-xl font-bold">Add subscription for {{ customer.name }}</h2>
            <p class="text-sm text-slate-600">Choose one plan to prepare an invoice. Payment must be verified before the subscription activates.</p>
            <FormErrors :errors="form.errors" />
            <label v-if="customer.interested_product_ids.length" class="!flex items-center gap-2">
                <input v-model="showAll" type="checkbox" class="!mt-0" />
                <span>Show all products instead of only the client's products of interest</span>
            </label>
            <label>Product
                <select v-model="form.product_uuid" required>
                    <option value="">Choose a product</option>
                    <option v-for="product in visibleProducts" :key="product.id" :value="product.uuid">{{ product.name }}</option>
                </select>
            </label>
            <label>Domain
                <select v-model="form.domain_uuid" :disabled="!visibleDomains.length" required>
                    <option value="">Choose a domain</option>
                    <option v-for="domain in visibleDomains" :key="domain.uuid" :value="domain.uuid">{{ domain.name }}</option>
                </select>
            </label>
            <label>Subscription plan
                <select v-model="form.plan_uuid" :disabled="!visiblePlans.length" required>
                    <option value="">Choose a plan</option>
                    <option v-for="plan in visiblePlans" :key="plan.uuid" :value="plan.uuid">
                        {{ plan.name }} - {{ Number(plan.price) > 0 ? `${plan.currency} ${plan.price}` : 'Free' }} / {{ plan.billing_cycle === 'lifetime' ? 'Lifetime' : plan.billing_cycle }}{{ Number(plan.setup_fee) > 0 ? ` + ${plan.currency} ${plan.setup_fee} setup` : '' }}
                    </option>
                </select>
            </label>
            <p v-if="!visibleProducts.length" class="text-sm text-slate-600">No products with available subscription plans were found. Show all products or contact the administration team.</p>
            <p v-else-if="selectedDomain && !visiblePlans.length" class="text-sm text-slate-600">No available subscription plans for this domain. Contact the administration team.</p>
            <p class="text-sm text-slate-500">Catalogue prices exclude VAT. VAT of {{ Number($page.props.billing.vat_rate) }}% is added to the invoice and shown separately.</p>
            <button class="form-button" :disabled="form.processing || !visiblePlans.length">Create invoice</button>
        </form>
    </PartnerLayout>
</template>
