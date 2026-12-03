<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\ProductSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ProductDomainManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RoleAndPermissionSeeder::class, ProductSeeder::class, PlanSeeder::class]);
    }

    public function test_administrator_can_manage_product_domains(): void
    {
        $admin = $this->administrator();
        $product = Product::query()->where('code', 'EDUNEXA')->firstOrFail();
        $this->withoutVite();

        $this->actingAs($admin)
            ->get(route('admin.products.domains.index', $product))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Products/PlanDomains')
                ->where('product.slug', $product->slug)
                ->has('domains', 1)
                ->where('domains.0.plans_count', 3));

        $this->actingAs($admin)
            ->post(route('admin.products.domains.store', $product), [
                'name' => 'Healthcare',
                'slug' => 'healthcare',
                'description' => 'Healthcare product plans.',
                'sort_order' => 1,
            ])
            ->assertRedirect(route('admin.products.domains.index', $product));

        $domain = $product->domains()->where('slug', 'healthcare')->firstOrFail();
        $this->actingAs($admin)
            ->put(route('admin.products.domains.update', [$product, $domain]), [
                'name' => 'Healthcare Plus',
                'slug' => 'healthcare-plus',
                'description' => 'Updated description.',
                'sort_order' => 2,
            ])
            ->assertRedirect(route('admin.products.domains.index', $product));

        $this->assertDatabaseHas('product_domains', [
            'id' => $domain->id,
            'name' => 'Healthcare Plus',
            'slug' => 'healthcare-plus',
        ]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'product_domain.created', 'actor_id' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'product_domain.updated', 'actor_id' => $admin->id]);

        $this->actingAs($admin)
            ->delete(route('admin.products.domains.destroy', [$product, $domain]))
            ->assertRedirect(route('admin.products.domains.index', $product));
        $this->assertDatabaseMissing('product_domains', ['id' => $domain->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'product_domain.deleted', 'actor_id' => $admin->id]);
    }

    public function test_domain_with_plans_cannot_be_deleted(): void
    {
        $admin = $this->administrator();
        $product = Product::query()->where('code', 'EDUNEXA')->firstOrFail();
        $domain = $product->domains()->where('slug', 'general')->firstOrFail();

        $this->actingAs($admin)
            ->delete(route('admin.products.domains.destroy', [$product, $domain]))
            ->assertSessionHasErrors('domain');

        $this->assertDatabaseHas('product_domains', ['id' => $domain->id]);
    }

    public function test_domain_routes_reject_domains_owned_by_another_product(): void
    {
        $admin = $this->administrator();
        $product = Product::query()->where('code', 'EDUNEXA')->firstOrFail();
        $otherProduct = Product::query()->where('code', 'ALIGNEX')->firstOrFail();
        $otherDomain = $otherProduct->domains()->where('slug', 'general')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.domains.plans.index', [$product, $otherDomain]))
            ->assertNotFound();
    }

    public function test_domain_migration_backfills_existing_plans_into_general_domains(): void
    {
        $product = Product::query()->where('code', 'EDUNEXA')->firstOrFail();
        $plan = $product->subscriptionPlans()->firstOrFail();

        Schema::dropIfExists('domain_plan');
        Schema::dropIfExists('product_domains');
        $migration = require database_path('migrations/2026_12_03_150000_create_product_domains_and_domain_plan_table.php');
        $migration->up();

        $domainId = DB::table('product_domains')
            ->where('product_id', $product->id)
            ->where('slug', 'general')
            ->value('id');

        $this->assertNotNull($domainId);
        $this->assertDatabaseHas('domain_plan', ['domain_id' => $domainId, 'plan_id' => $plan->id]);
        $this->assertSame(1, DB::table('domain_plan')->where('plan_id', $plan->id)->count());
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(UserRole::Admin->value);

        return $user;
    }
}
