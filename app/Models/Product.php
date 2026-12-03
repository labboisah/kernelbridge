<?php

namespace App\Models;

use App\Enums\ProductStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class Product extends Model
{
    use HasFactory;

    protected $fillable = ['uuid', 'public_id', 'code', 'name', 'slug', 'tagline', 'hero_description', 'short_description', 'description', 'category', 'seo_title', 'seo_description', 'industry', 'icon', 'logo', 'cover_image', 'features', 'benefits', 'workflow', 'platform_components', 'screenshots', 'plans', 'demo_url', 'website_url', 'is_featured', 'metadata', 'sort_order', 'status', 'licensing_mode', 'runtime_type', 'licensing_policy_revision', 'licensing_mode_changed_at', 'repository_url', 'repository_visibility', 'github_installation_id', 'stable_release_version', 'stable_release_tag', 'installation_guide_markdown'];

    protected static function booted(): void
    {
        self::creating(function (self $product): void {
            $product->uuid ??= (string) Str::uuid();
            $product->public_id ??= (string) str()->ulid();
        });
    }

    protected function casts(): array
    {
        return ['vat_commission_rate' => 'decimal:2', 'developer_commission_rate' => 'decimal:2', 'platform_commission_rate' => 'decimal:2', 'staff_commission_rate' => 'decimal:2', 'partner_commission_rate' => 'decimal:2', 'organization_partner_commission_rate' => 'decimal:2', 'features' => 'array', 'benefits' => 'array', 'workflow' => 'array', 'platform_components' => 'array', 'screenshots' => 'array', 'plans' => 'array', 'metadata' => 'array', 'is_featured' => 'boolean', 'status' => ProductStatus::class, 'licensing_mode_changed_at' => 'datetime'];
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', ProductStatus::Active->value)->orderBy('sort_order');
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->published()->where('is_featured', true);
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function productFeatures(): HasMany
    {
        return $this->hasMany(ProductFeature::class)->orderBy('sort_order');
    }

    public function media(): HasMany
    {
        return $this->hasMany(ProductMedia::class)->orderBy('sort_order');
    }

    public function links(): HasMany
    {
        return $this->hasMany(ProductLink::class)->orderBy('sort_order');
    }

    public function domains(): HasMany
    {
        return $this->hasMany(ProductDomain::class)->orderBy('sort_order');
    }

    public function subscriptionPlans(): HasMany
    {
        return $this->hasMany(Plan::class)->orderBy('sort_order');
    }

    public function associatedPlans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class, 'product_plan')->withTimestamps();
    }

    public function releases(): HasMany
    {
        return $this->hasMany(ProductRelease::class);
    }
}
