<script setup>
defineProps({
    name: { type: String, required: true },
});
</script>

<template>
    <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <template v-if="name === 'overview'"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></template>
        <template v-else-if="name === 'leads'"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="m16 11 2 2 4-4"/></template>
        <template v-else-if="name === 'pcr'"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8" cy="10" r="2"/><path d="M5 16c.6-1.3 1.6-2 3-2s2.4.7 3 2M13 9h5M13 13h5"/></template>
        <template v-else-if="name === 'customers'"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></template>
        <template v-else-if="name === 'staff'"><circle cx="9" cy="7" r="4"/><path d="M3 21v-2a6 6 0 0 1 12 0v2M16 11h6M19 8v6"/></template>
        <template v-else-if="name === 'access-control'"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3M12 14v3"/></template>
        <template v-else-if="name === 'access-roles'"><circle cx="8" cy="8" r="3"/><path d="M2.5 19a5.5 5.5 0 0 1 11 0M16 8h5M18.5 5.5v5"/></template>
        <template v-else-if="name === 'access-permissions'"><path d="M4 10V7a4 4 0 0 1 8 0v3"/><rect x="2" y="10" width="12" height="10" rx="2"/><path d="M18 7v10m-3.5-3.5h7"/></template>
        <template v-else-if="name === 'role-permissions'"><path d="M4 6h16M4 12h16M4 18h16"/><circle cx="9" cy="6" r="2" fill="currentColor"/><circle cx="15" cy="12" r="2" fill="currentColor"/><circle cx="7" cy="18" r="2" fill="currentColor"/></template>
        <template v-else-if="name === 'user-roles'"><circle cx="8" cy="8" r="3"/><path d="M2.5 20a5.5 5.5 0 0 1 11 0M16 6h5M16 10h5M16 14h5"/></template>
        <template v-else-if="name === 'user-permissions'"><circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/></template>
        <template v-else-if="name === 'quotations'"><path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6M9 13h8M9 17h6"/></template>
        <template v-else-if="name === 'invoices'"><path d="M5 2h14v20l-3-2-4 2-4-2-3 2z"/><path d="M9 8h6M9 12h6M9 16h4"/></template>
        <template v-else-if="name === 'payments'"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h2"/></template>
        <template v-else-if="name === 'commission' || name === 'nrs-commission'"><circle cx="12" cy="12" r="9"/><path d="M16 8.5c-.7-.8-1.8-1.2-3.1-1.2-1.7 0-2.9.9-2.9 2.2 0 3.5 6 1.4 6 4.7 0 1.4-1.3 2.5-3.2 2.5-1.4 0-2.7-.5-3.5-1.5M12 5.5v13"/></template>
        <template v-else-if="name === 'effort-points'"><path d="m12 3 2.7 5.5 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z"/></template>
        <template v-else-if="name === 'support'"><path d="M4 14a8 8 0 0 1 16 0"/><path d="M18 19c0 1.7-1.3 3-3 3h-3"/><rect x="2" y="13" width="4" height="6" rx="2"/><rect x="18" y="13" width="4" height="6" rx="2"/></template>
        <template v-else-if="name === 'operations'"><path d="M4 21v-7m0-4V3m8 18v-9m0-4V3m8 18v-5m0-4V3M2 14h4m4-6h4m4 8h4"/></template>
        <template v-else-if="name === 'notifications'"><path d="M18 8a6 6 0 0 0-12 0c0 7-2 7-2 9h16c0-2-2-2-2-9M10 21h4"/></template>
        <template v-else-if="name === 'support-teams'"><circle cx="8" cy="8" r="3"/><circle cx="17" cy="9" r="2.5"/><path d="M2 21a6 6 0 0 1 12 0M13 17a5 5 0 0 1 9 3"/></template>
        <template v-else-if="name === 'demo-mode'"><path d="M8 3h8l1 4H7z"/><rect x="4" y="7" width="16" height="14" rx="2"/><path d="m10 12 5 3-5 3z"/></template>
        <template v-else-if="name === 'mcp'"><path d="M12 3v4"/><path d="M12 17v4"/><path d="M3 12h4"/><path d="M17 12h4"/><rect x="7" y="7" width="10" height="10" rx="2"/><path d="M9 10h6M9 14h6"/></template>
        <template v-else-if="name === 'products'"><path d="m12 2 9 5-9 5-9-5z"/><path d="m3 12 9 5 9-5M3 17l9 5 9-5"/></template>
        <template v-else-if="name === 'domains'"><circle cx="6" cy="6" r="3"/><circle cx="18" cy="6" r="3"/><circle cx="12" cy="18" r="3"/><path d="M8.5 7.5 10.5 15M15.5 7.5 13.5 15M9 6h6"/></template>
        <template v-else-if="name === 'plans'"><path d="M4 5h16M4 12h16M4 19h16"/><circle cx="8" cy="5" r="2" fill="currentColor" stroke="none"/><circle cx="16" cy="12" r="2" fill="currentColor" stroke="none"/><circle cx="10" cy="19" r="2" fill="currentColor" stroke="none"/></template>
        <template v-else-if="name === 'services'"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M8 4V2M16 4V2M8 10h8M8 14h5"/></template>
        <template v-else-if="name === 'licenses' || name === 'installations'"><circle cx="8" cy="15" r="4"/><path d="m11 12 8-8 2 2-2 2 1.5 1.5-2 2L17 10l-3 3"/></template>
        <template v-else-if="name === 'subscriptions'"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 8h10M7 12h10M7 16h6"/></template>
        <template v-else-if="name === 'organization'"><path d="M3 21h18M5 21V7l7-4 7 4v14M9 10h.01M15 10h.01M9 14h.01M15 14h.01M10 21v-3h4v3"/></template>
        <template v-else-if="name === 'profile'"><circle cx="12" cy="8" r="4"/><path d="M4 22a8 8 0 0 1 16 0"/></template>
        <template v-else><circle cx="12" cy="12" r="9"/><path d="M9 12h6"/></template>
    </svg>
</template>
