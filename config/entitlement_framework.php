<?php

return [
    'shadow_enabled' => (bool) env('ENTITLEMENT_FRAMEWORK_SHADOW_ENABLED', false),
    'snapshot_enabled' => (bool) env('ENTITLEMENT_FRAMEWORK_SNAPSHOT_ENABLED', false),
    'subscription_plan_products' => array_values(array_filter(array_map(
        'strtoupper',
        explode(',', (string) env('ENTITLEMENT_FRAMEWORK_SUBSCRIPTION_PLAN_PRODUCTS', 'MEDISPHERE')),
    ))),
];
