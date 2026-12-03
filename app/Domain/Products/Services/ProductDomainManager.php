<?php

namespace App\Domain\Products\Services;

use App\Domain\Audit\Contracts\AuditRecorder;
use App\Models\Product;
use App\Models\ProductDomain;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ProductDomainManager
{
    public function __construct(private AuditRecorder $audit) {}

    /** @param array<string, mixed> $data */
    public function create(Product $product, array $data, User $actor): ProductDomain
    {
        return DB::transaction(function () use ($product, $data, $actor): ProductDomain {
            $domain = $product->domains()->create(Arr::only($data, ['name', 'slug', 'description', 'sort_order']));
            $this->audit->record('product_domain.created', $actor, [
                'product_uuid' => $product->uuid,
                'domain_uuid' => $domain->uuid,
                'after' => $domain->toArray(),
            ]);

            return $domain;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(ProductDomain $domain, array $data, User $actor): ProductDomain
    {
        return DB::transaction(function () use ($domain, $data, $actor): ProductDomain {
            $before = $domain->toArray();
            $domain->update(Arr::only($data, ['name', 'slug', 'description', 'sort_order']));
            $this->audit->record('product_domain.updated', $actor, [
                'product_uuid' => $domain->product->uuid,
                'domain_uuid' => $domain->uuid,
                'before' => $before,
                'after' => $domain->fresh()->toArray(),
            ]);

            return $domain;
        });
    }

    public function delete(ProductDomain $domain, User $actor): void
    {
        DB::transaction(function () use ($domain, $actor): void {
            if ($domain->plans()->exists()) {
                throw ValidationException::withMessages([
                    'domain' => 'Move or delete this domain’s plans before deleting the domain.',
                ]);
            }

            $snapshot = $domain->toArray();
            $productUuid = $domain->product->uuid;
            $uuid = $domain->uuid;
            $domain->delete();
            $this->audit->record('product_domain.deleted', $actor, [
                'product_uuid' => $productUuid,
                'domain_uuid' => $uuid,
                'before' => $snapshot,
            ]);
        });
    }
}
