<?php

namespace App\Domain\Subscriptions\Services;

use App\Domain\Audit\Contracts\AuditRecorder;
use App\Models\Plan;
use App\Models\ProductDomain;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class PlanManager
{
    public function __construct(
        private AuditRecorder $audit,
        private EntitlementService $entitlements,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(ProductDomain $domain, array $data, User $actor): Plan
    {
        return DB::transaction(function () use ($domain, $data, $actor): Plan {
            $product = $domain->product;
            $plan = $product->subscriptionPlans()->create(Arr::except($data, ['features', 'limits', 'domain_id']));
            $plan->products()->syncWithoutDetaching([$product->id]);
            $plan->domains()->sync([$domain->id]);
            $this->synchronizeEntitlements($plan, $data);
            $this->audit->record('plan.created', $actor, [
                'plan_uuid' => $plan->uuid,
                'product_uuid' => $product->uuid,
                'domain_uuid' => $domain->uuid,
                'after' => $this->snapshot($plan),
            ]);

            return $plan;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(Plan $plan, array $data, User $actor): Plan
    {
        return DB::transaction(function () use ($plan, $data, $actor): Plan {
            $before = $this->snapshot($plan);
            $plan->update(Arr::except($data, ['features', 'limits', 'domain_id']));
            $plan->products()->syncWithoutDetaching([$plan->product_id]);
            if (isset($data['domain_id'])) {
                $domain = ProductDomain::query()
                    ->where('product_id', $plan->product_id)
                    ->findOrFail($data['domain_id']);
                $plan->domains()->sync([$domain->id]);
            }
            $this->synchronizeEntitlements($plan, $data);
            $this->refreshExistingSubscriptions($plan);
            $this->audit->record('plan.updated', $actor, [
                'plan_uuid' => $plan->uuid,
                'product_uuid' => $plan->product->uuid,
                'domain_uuids' => $plan->domains()->pluck('product_domains.uuid')->all(),
                'before' => $before,
                'after' => $this->snapshot($plan),
            ]);

            return $plan;
        });
    }

    public function delete(Plan $plan, User $actor): void
    {
        DB::transaction(function () use ($plan, $actor): void {
            $snapshot = $this->snapshot($plan);
            $uuid = $plan->uuid;
            $productUuid = $plan->product->uuid;
            $plan->delete();
            $this->audit->record('plan.deleted', $actor, ['plan_uuid' => $uuid, 'product_uuid' => $productUuid, 'before' => $snapshot]);
        });
    }

    /** @param array<string, mixed> $data */
    private function synchronizeEntitlements(Plan $plan, array $data): void
    {
        if ($plan->product->code === 'MEDIFLOW' && array_key_exists($plan->slug, config('mediflow.packages'))) {
            $enabled = collect($data['features'] ?? [])->where('enabled', true)->pluck('feature_key')->all();
            if (array_diff(['core', 'access_control'], $enabled)) {
                throw ValidationException::withMessages(['features' => 'MediFlow packages must include enabled core and access_control features.']);
            }
        }
        $plan->features()->delete();
        foreach (array_values($data['features'] ?? []) as $index => $feature) {
            $plan->features()->create([...$feature, 'sort_order' => $index]);
        }

        $plan->limits()->delete();
        foreach (array_values($data['limits'] ?? []) as $limit) {
            $plan->limits()->create($limit);
        }
    }

    private function refreshExistingSubscriptions(Plan $plan): void
    {
        $plan->subscriptions()
            ->whereIn('status', ['trial', 'active', 'grace'])
            ->get()
            ->each(function (Subscription $subscription) use ($plan): void {
                $metadata = $subscription->metadata ?? [];
                if (array_key_exists('licensed_entitlements', $metadata)) {
                    return;
                }

                $this->entitlements->snapshot($subscription, $plan);
            });
    }

    /** @return array<string, mixed> */
    private function snapshot(Plan $plan): array
    {
        return $plan->fresh()->load(['features', 'limits', 'domains'])->toArray();
    }
}
