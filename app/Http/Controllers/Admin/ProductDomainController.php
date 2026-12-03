<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Products\Services\ProductDomainManager;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductDomain;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ProductDomainController extends Controller
{
    public function index(Product $product): Response
    {
        $this->authorize('view', $product);

        return Inertia::render('Admin/Products/PlanDomains', [
            'product' => ['name' => $product->name, 'slug' => $product->slug],
            'domains' => $product->domains()
                ->withCount('plans')
                ->orderBy('sort_order')
                ->get()
                ->map(fn (ProductDomain $domain): array => [
                    'uuid' => $domain->uuid,
                    'name' => $domain->name,
                    'slug' => $domain->slug,
                    'description' => $domain->description,
                    'sort_order' => $domain->sort_order,
                    'plans_count' => $domain->plans_count,
                ])
                ->all(),
        ]);
    }

    public function store(Request $request, Product $product, ProductDomainManager $manager): RedirectResponse
    {
        $this->authorize('update', $product);
        $data = $this->validatedDomain($request, $product);
        $manager->create($product, $data, $request->user());

        return redirect()->route('admin.products.domains.index', $product)->with('success', 'Product domain created successfully.');
    }

    public function update(Request $request, Product $product, ProductDomain $domain, ProductDomainManager $manager): RedirectResponse
    {
        $this->authorize('update', $product);
        $this->assertBelongsToProduct($product, $domain);
        $data = $this->validatedDomain($request, $product, $domain);
        $manager->update($domain, $data, $request->user());

        return redirect()->route('admin.products.domains.index', $product)->with('success', 'Product domain updated successfully.');
    }

    public function destroy(Request $request, Product $product, ProductDomain $domain, ProductDomainManager $manager): RedirectResponse
    {
        $this->authorize('update', $product);
        $this->assertBelongsToProduct($product, $domain);
        $manager->delete($domain, $request->user());

        return redirect()->route('admin.products.domains.index', $product)->with('success', 'Product domain deleted successfully.');
    }

    /** @return array<string, mixed> */
    private function validatedDomain(Request $request, Product $product, ?ProductDomain $domain = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'alpha_dash', 'max:120', Rule::unique('product_domains', 'slug')
                ->where('product_id', $product->id)
                ->ignore($domain?->id)],
            'description' => ['nullable', 'string', 'max:3000'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:65535'],
        ]);
    }

    private function assertBelongsToProduct(Product $product, ProductDomain $domain): void
    {
        abort_unless((int) $domain->product_id === (int) $product->id, 404);
    }
}
