<?php

namespace Database\Seeders;

use App\Enums\ProductStatus;
use App\Models\Product;
use Illuminate\Database\Seeder;

final class MediSphereProductSeeder extends Seeder
{
    public function run(): void
    {
        $product = [
            'code' => 'MEDISPHERE',
            'name' => 'MediSphere Server',
            'slug' => 'medisphere-server',
            'tagline' => 'Healthcare operations for connected facilities.',
            'short_description' => 'Facility-based healthcare operations and business insights.',
            'description' => 'MediSphere Server supports clinical, pharmacy, diagnostic and facility workflows with subscription-controlled capabilities.',
            'industry' => 'Healthcare',
            'icon' => 'healthcare',
            'features' => ['Facility operations', 'Pharmacy workflows', 'Clinical and diagnostic workflows', 'Business synchronization'],
            'licensing_mode' => 'hybrid',
            'runtime_type' => 'server',
        ];
        $attributes = [
            ...$product,
            'category' => $product['industry'],
            'sort_order' => 4,
            'is_featured' => true,
            'status' => ProductStatus::Active,
        ];

        $model = Product::query()->where('code', $product['code'])->first();
        if ($model) {
            $attributes['slug'] = $model->slug;
            $model->fill($attributes)->save();
        } else {
            $slugOwner = Product::query()->where('slug', $product['slug'])->first();
            if ($slugOwner) {
                throw new \LogicException('The MediSphere product slug is already assigned to a different product.');
            }
            $model = Product::query()->create($attributes);
        }

        foreach ($product['features'] as $featureIndex => $feature) {
            $model->productFeatures()->updateOrCreate(
                ['name' => $feature],
                ['sort_order' => $featureIndex, 'is_active' => true],
            );
        }
    }
}
