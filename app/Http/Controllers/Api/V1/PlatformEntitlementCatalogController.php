<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Licensing\Services\PlatformEntitlementCatalogService;
use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Models\EntitlementCatalogRevision;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PlatformEntitlementCatalogController extends Controller
{
    private const REQUIRED_SCOPE = 'licensing:entitlement-catalog:write';
    private const READ_SCOPE = 'licensing:account-link';

    public function show(Request $request): JsonResponse
    {
        $client = $request->attributes->get('api_client');
        if (! $client instanceof ApiClient) {
            return ApiResponse::error($request, 'unauthenticated', 'A valid product API credential is required.', 401);
        }
        if (! in_array(self::READ_SCOPE, $client->scopes ?? [], true)) {
            return ApiResponse::error(
                $request,
                'insufficient_scope',
                'This API credential must have the exact account-link scope.',
                403,
                ['required_scopes' => [self::READ_SCOPE]],
            );
        }

        $catalog = EntitlementCatalogRevision::query()
            ->where('product_id', $client->product_id)
            ->orderByDesc('catalog_revision')
            ->first();
        if (! $catalog) {
            return ApiResponse::error($request, 'catalog_not_found', 'No entitlement catalog has been published for this product.', 404);
        }

        return ApiResponse::success($request, [
            'product_code' => $catalog->product()->value('code'),
            'catalog_revision' => $catalog->catalog_revision,
            'catalog_digest' => $catalog->catalog_digest,
            'published_at' => $catalog->published_at?->toISOString(),
            'catalog' => $catalog->catalog,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function publish(Request $request, PlatformEntitlementCatalogService $catalogs): JsonResponse
    {
        $client = $request->attributes->get('api_client');
        if (! $client instanceof ApiClient) {
            return ApiResponse::error($request, 'unauthenticated', 'A valid product API credential is required.', 401);
        }
        if (! in_array(self::REQUIRED_SCOPE, $client->scopes ?? [], true)) {
            return ApiResponse::error(
                $request,
                'insufficient_scope',
                'This API credential must have the exact entitlement catalog scope.',
                403,
                ['required_scopes' => [self::REQUIRED_SCOPE]],
            );
        }

        $result = $catalogs->publish($client, $request->getContent());
        if (! $result['success']) {
            return ApiResponse::error($request, $result['code'], $result['message'], $result['status']);
        }

        return ApiResponse::success($request, $result['data']);
    }
}
