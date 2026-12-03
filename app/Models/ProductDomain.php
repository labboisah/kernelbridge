<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

final class ProductDomain extends Model
{
    protected $fillable = ['uuid', 'product_id', 'name', 'slug', 'description', 'sort_order'];

    protected static function booted(): void
    {
        self::creating(fn (self $domain) => $domain->uuid ??= (string) Str::uuid());
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class, 'domain_plan', 'domain_id', 'plan_id')
            ->withTimestamps()
            ->orderBy('sort_order');
    }
}
