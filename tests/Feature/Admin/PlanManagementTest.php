<?php

namespace Tests\Feature\Admin;

use App\Domain\Subscriptions\Services\EntitlementService;
use App\Domain\Subscriptions\Services\PlanEntitlementService;
use App\Enums\UserRole;
use App\Models\EntitlementCatalogRevision;
use App\Models\EntitlementPlanMapping;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Support\CanonicalJson;
use Database\Seeders\PlanSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class PlanManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleAndPermissionSeeder::class, ProductSeeder::class, PlanSeeder::class]);
    }

    public function test_alignex_plans_and_entitlements_are_seeded(): void
    {
        $professional = Plan::query()->where('slug', 'professional')->firstOrFail();
        $service = app(PlanEntitlementService::class);

        $this->assertSame(3, Plan::query()->whereBelongsTo($professional->product)->count());
        $this->assertTrue($service->contains($professional, 'sms_enabled'));
        $this->assertFalse($service->contains($professional, 'inventory_enabled'));
        $this->assertSame(25, $service->limit($professional, 'max_users'));
        $this->assertNull($service->limit($professional, 'missing_limit'));
        $this->assertDatabaseHas('product_plan', ['product_id' => $professional->product_id, 'plan_id' => $professional->id]);
    }

    public function test_edunexa_tier_plans_use_only_their_configured_modules_and_features(): void
    {
        $product = Product::query()->where('code', 'EDUNEXA')->firstOrFail();
        $professional = $product->subscriptionPlans()->where('slug', 'professional')->firstOrFail();
        $featureKeys = $professional->features()->pluck('feature_key')->all();
        $enabledKeys = $professional->features()->where('enabled', true)->pluck('feature_key')->all();

        $this->assertContains('max_users', $enabledKeys);
        $this->assertContains('module_core-school-operations', $enabledKeys);
        $this->assertContains('module_admission-and-enrollment', $enabledKeys);
        $this->assertContains('module_academic-records-and-results', $enabledKeys);
        $this->assertContains('module_finance-and-fees', $enabledKeys);
        $this->assertNotContains('module_inventory-and-stock-control', $enabledKeys);
        $this->assertNotContains('academic_administration', $featureKeys);
        $this->assertNotContains('learner_engagement', $featureKeys);
        $this->assertSame('25', $professional->features()->where('feature_key', 'max_users')->value('limit_value'));
    }

    public function test_administrator_can_manage_plans_with_features_limits_and_audit_logs(): void
    {
        $admin = $this->administrator();
        $product = Product::query()->where('code', 'EDUNEXA')->firstOrFail();
        $domain = $product->domains()->where('slug', 'general')->firstOrFail();

        $this->actingAs($admin)->get(route('admin.domains.plans.create', [$product, $domain]))->assertOk();
        $this->actingAs($admin)->post(route('admin.domains.plans.store', [$product, $domain]), $this->payload())->assertRedirect();
        $plan = Plan::query()->where('product_id', $product->id)->where('slug', 'growth')->firstOrFail();
        $this->assertTrue($plan->domains()->whereKey($domain->id)->exists());
        $this->assertCount(2, $plan->features);
        $this->assertCount(1, $plan->limits);
        $this->assertDatabaseHas('audit_logs', ['event' => 'plan.created', 'actor_id' => $admin->id]);

        $this->actingAs($admin)->post(route('admin.products.domains.store', $product), [
            'name' => 'Operations',
            'slug' => 'operations',
            'description' => null,
            'sort_order' => 1,
        ])->assertRedirect();
        $targetDomain = $product->domains()->where('slug', 'operations')->firstOrFail();

        $payload = $this->payload();
        $payload['name'] = 'Growth Plus';
        $payload['limits'][0]['limit_value'] = '20';
        $payload['domain_id'] = $targetDomain->id;
        $this->actingAs($admin)->put(route('admin.plans.update', $plan), $payload)->assertRedirect(route('admin.plans.show', $plan));
        $this->assertDatabaseHas('plans', ['id' => $plan->id, 'name' => 'Growth Plus']);
        $this->assertSame([$targetDomain->id], $plan->fresh()->domains()->pluck('product_domains.id')->all());
        $this->assertDatabaseHas('plan_limits', ['plan_id' => $plan->id, 'limit_key' => 'max_branches', 'limit_value' => '20']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'plan.updated', 'actor_id' => $admin->id]);

        $this->actingAs($admin)->delete(route('admin.plans.destroy', $plan))->assertRedirect(route('admin.domains.plans.index', [$product, $targetDomain]));
        $this->assertDatabaseMissing('plans', ['id' => $plan->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'plan.deleted', 'actor_id' => $admin->id]);
    }

    public function test_plan_entitlement_edits_refresh_existing_active_subscription_snapshots(): void
    {
        $admin = $this->administrator();
        $product = Product::query()->where('code', 'EDUNEXA')->firstOrFail();
        $plan = $product->subscriptionPlans()->where('slug', 'professional')->firstOrFail();
        $subscription = Subscription::factory()->create([
            'product_id' => $product->id,
            'plan_id' => $plan->id,
            'created_by' => $admin->id,
            'metadata' => null,
        ]);
        app(EntitlementService::class)->snapshot($subscription, $plan);
        $previousRevision = $subscription->fresh()->entitlement_revision;
        $payload = $this->payload();
        $payload['name'] = $plan->name;
        $payload['slug'] = $plan->slug;
        $payload['features'] = [];
        $payload['limits'] = [
            ['limit_key' => 'max_facilities', 'limit_name' => 'Facilities', 'limit_value' => '4', 'metadata' => []],
            ['limit_key' => 'max_servers', 'limit_name' => 'Servers', 'limit_value' => '2', 'metadata' => []],
        ];

        $this->actingAs($admin)
            ->put(route('admin.plans.update', $plan), $payload)
            ->assertRedirect(route('admin.plans.show', $plan));

        $activeEntitlements = $subscription->fresh()->entitlements()
            ->whereNull('effective_until')
            ->pluck('limit_value', 'feature_key');
        $this->assertSame('4', $activeEntitlements->get('max_facilities'));
        $this->assertSame('2', $activeEntitlements->get('max_servers'));
        $this->assertGreaterThan($previousRevision, $subscription->fresh()->entitlement_revision);
    }

    public function test_public_pricing_page_only_displays_active_public_database_plans(): void
    {
        $product = Product::query()->where('code', 'ALIGNEX')->firstOrFail();
        Plan::query()->where('slug', 'basic')->update(['is_public' => false]);
        Plan::query()->where('slug', 'professional')->update(['is_active' => false]);

        $this->get(route('products.pricing', $product))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Public/Products/Pricing')
            ->has('plans', 1)
            ->where('plans.0.name', 'Enterprise')
            ->has('plans.0.features', 3));
    }

    public function test_customers_cannot_manage_plans(): void
    {
        $customer = User::factory()->create();
        $customer->assignRole(UserRole::Customer->value);
        $product = Product::query()->where('code', 'ALIGNEX')->firstOrFail();
        $plan = $product->subscriptionPlans()->firstOrFail();

        $this->actingAs($customer)->get(route('admin.products.plans.index', $product))->assertForbidden();
        $this->actingAs($customer)->post(route('admin.products.plans.store', $product), $this->payload())->assertForbidden();
        $this->actingAs($customer)->put(route('admin.plans.update', $plan), $this->payload())->assertForbidden();
        $this->actingAs($customer)->delete(route('admin.plans.destroy', $plan))->assertForbidden();
    }

    public function test_administrator_can_map_a_direct_plan_through_catalog_hierarchy(): void
    {
        $admin = $this->administrator();
        $product = Product::query()->where('code', 'MEDIFLOW')->firstOrFail();
        $product->forceFill(['licensing_mode' => 'direct'])->save();
        $plan = $product->subscriptionPlans()->firstOrFail();
        $domain = $plan->domains()->firstOrFail();
        $this->actingAs($admin)
            ->get(route('admin.domains.plans.index', [$product, $domain]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Plans/Index')
                ->where('product.licensing_mode', 'direct')
            );
        $catalog = EntitlementCatalogRevision::query()->create([
            'product_id' => $product->id,
            'schema_version' => 1,
            'catalog_revision' => 1,
            'catalog' => [
                'schema_version' => 1,
                'product_code' => $product->code,
                'catalog_revision' => 1,
                'packages' => [[
                    'key' => 'clinical',
                    'modules' => [[
                        'key' => 'pharmacy',
                        'capabilities' => [
                            ['key' => 'mediflow.module.pharmacy', 'type' => 'capability', 'description' => 'Pharmacy access'],
                            ['key' => 'mediflow.branches.max', 'type' => 'limit', 'unit' => 'branches', 'scope' => 'business'],
                        ],
                    ]],
                ]],
                'plans' => [],
            ],
            'catalog_digest' => str_repeat('a', 64),
            'published_at' => now(),
        ]);
        $grants = [
            'mediflow.module.pharmacy' => ['type' => 'capability', 'enabled' => true],
            'mediflow.branches.max' => [
                'type' => 'limit',
                'state' => 'finite',
                'value' => 3,
                'unit' => 'branches',
                'scope' => 'business',
            ],
        ];

        $this->withoutVite();
        $this->actingAs($admin)
            ->get(route('admin.plans.entitlements', $plan))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Plans/Entitlements')
                ->where('catalog.revision', 1)
                ->where('catalog.groups.0.key', 'clinical')
                ->where('catalog.groups.0.modules.0.key', 'pharmacy')
                ->where('catalog.groups.0.modules.0.capabilities.0.key', 'mediflow.module.pharmacy'));

        $this->actingAs($admin)
            ->put(route('admin.plans.entitlements.publish', $plan), ['grants' => $grants])
            ->assertRedirect(route('admin.plans.entitlements', $plan));

        $mapping = EntitlementPlanMapping::query()->where('plan_id', $plan->id)->firstOrFail();
        $this->assertSame(1, $mapping->source_revision);
        $this->assertSame($catalog->id, $mapping->entitlement_catalog_revision_id);
        $this->assertSame($grants, $mapping->grants);
        $this->assertSame(CanonicalJson::digest(json_decode(json_encode($grants), false)), $mapping->mapping_digest);
    }

    public function test_direct_plan_mapping_rejects_grants_outside_the_published_catalog(): void
    {
        $admin = $this->administrator();
        $product = Product::query()->where('code', 'MEDIFLOW')->firstOrFail();
        $product->forceFill(['licensing_mode' => 'direct'])->save();
        $plan = $product->subscriptionPlans()->firstOrFail();
        EntitlementCatalogRevision::query()->create([
            'product_id' => $product->id,
            'schema_version' => 1,
            'catalog_revision' => 1,
            'catalog' => [
                'schema_version' => 1,
                'product_code' => $product->code,
                'catalog_revision' => 1,
                'packages' => [[
                    'key' => 'clinical',
                    'modules' => [[
                        'key' => 'pharmacy',
                        'capabilities' => [['key' => 'mediflow.module.pharmacy', 'type' => 'capability']],
                    ]],
                ]],
                'plans' => [],
            ],
            'catalog_digest' => str_repeat('a', 64),
            'published_at' => now(),
        ]);

        $this->actingAs($admin)
            ->put(route('admin.plans.entitlements.publish', $plan), [
                'grants' => ['unknown.grant' => ['type' => 'capability', 'enabled' => true]],
            ])
            ->assertSessionHasErrors('grants');

        $this->assertDatabaseCount('entitlement_plan_mappings', 0);
    }

    public function test_platform_account_plans_do_not_expose_direct_entitlement_mapping(): void
    {
        $admin = $this->administrator();
        $product = Product::query()->where('code', 'MEDIFLOW')->firstOrFail();
        $product->forceFill(['licensing_mode' => 'platform_account'])->save();
        $plan = $product->subscriptionPlans()->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.plans.entitlements', $plan))
            ->assertNotFound();
    }

    public function test_plan_input_requires_supported_billing_and_unique_feature_keys(): void
    {
        $payload = $this->payload();
        $payload['billing_cycle'] = 'weekly';
        $payload['features'][] = $payload['features'][0];
        $product = Product::query()->where('code', 'EDUNEXA')->firstOrFail();
        $domain = $product->domains()->where('slug', 'general')->firstOrFail();

        $this->actingAs($this->administrator())
            ->post(route('admin.domains.plans.store', [$product, $domain]), $payload)
            ->assertSessionHasErrors(['billing_cycle', 'features.0.feature_key', 'features.2.feature_key']);
    }

    public function test_free_plan_requires_lifetime_billing_and_a_paid_setup_fee(): void
    {
        $admin = $this->administrator();
        $product = Product::query()->where('code', 'EDUNEXA')->firstOrFail();
        $domain = $product->domains()->where('slug', 'general')->firstOrFail();
        $payload = $this->payload();
        $payload['billing_cycle'] = 'lifetime';
        $payload['price'] = '0.00';
        $payload['setup_fee'] = '0.00';
        $payload['trial_days'] = 0;

        $this->actingAs($admin)->post(route('admin.domains.plans.store', [$product, $domain]), $payload)
            ->assertSessionHasErrors('setup_fee');

        $payload['setup_fee'] = '2500.00';
        $this->post(route('admin.domains.plans.store', [$product, $domain]), $payload)->assertRedirect();
        $plan = Plan::query()->where('product_id', $product->id)->where('slug', 'growth')->firstOrFail();
        $this->assertSame('lifetime', $plan->billing_cycle->value);
        $this->assertSame('0.00', $plan->price);
        $this->assertSame('2500.00', $plan->setup_fee);
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(UserRole::Admin->value);

        return $user;
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'name' => 'Growth', 'slug' => 'growth', 'description' => 'For growing education organisations.',
            'billing_cycle' => 'monthly', 'price' => 50000, 'currency' => 'NGN', 'setup_fee' => 10000,
            'trial_days' => 14, 'grace_period_days' => 7, 'is_active' => true, 'is_public' => true, 'sort_order' => 2,
            'metadata' => ['recommended' => true],
            'features' => [
                ['feature_key' => 'finance_enabled', 'feature_name' => 'Finance management', 'enabled' => true, 'limit_value' => null],
                ['feature_key' => 'max_students', 'feature_name' => 'Students', 'enabled' => true, 'limit_value' => '5000'],
            ],
            'limits' => [['limit_key' => 'max_branches', 'limit_name' => 'Branches', 'limit_value' => '10', 'metadata' => []]],
        ];
    }
}
