<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Licensing\Exceptions\InstallationVerificationException;
use App\Domain\Licensing\Exceptions\PlatformAccountLinkException;
use App\Domain\Licensing\Services\InstallationActivationService;
use App\Domain\Licensing\Services\PlatformAccountLinkService;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InstallationActivationController extends Controller
{
    public function activate(Request $request, InstallationActivationService $activation): JsonResponse
    {
        $data = $request->validate([
            'activation_code' => ['required', 'string', 'max:64'],
            'product_code' => ['required', 'string', 'max:64'],
            'installation_uuid' => ['required', 'uuid'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $result = $activation->exchange($data);
        } catch (InstallationVerificationException $exception) {
            return ApiResponse::error($request, $exception->errorCode, $exception->getMessage(), $exception->status);
        }

        return ApiResponse::success($request, $result, $result['created'] ? 201 : 200);
    }

    public function deactivate(Request $request, InstallationActivationService $activation): JsonResponse
    {
        try {
            $result = $activation->deactivateWithCredential((string) $request->bearerToken());
        } catch (InstallationVerificationException $exception) {
            return ApiResponse::error($request, $exception->errorCode, $exception->getMessage(), $exception->status);
        }

        return ApiResponse::success($request, $result);
    }

    public function unlinkPlatformAccount(
        Request $request,
        InstallationActivationService $activation,
        PlatformAccountLinkService $links,
    ): JsonResponse {
        $installation = $activation->authenticate((string) $request->bearerToken());
        if (! $installation) {
            return ApiResponse::error($request, 'invalid_credential', 'The installation credential is invalid.', 401);
        }

        $link = $installation->platformAccountLink;
        if (! $link
            || (int) $link->software_license_id !== (int) $installation->software_license_id
            || (int) $link->product_id !== (int) $installation->product_id) {
            return ApiResponse::error($request, 'platform_account_not_linked', 'This installation is not linked to a platform account.', 409);
        }

        try {
            $result = $links->revoke($link, null, source: 'installation_owner');
        } catch (PlatformAccountLinkException $exception) {
            return ApiResponse::error($request, $exception->errorCode, $exception->getMessage(), $exception->status);
        }

        return ApiResponse::success($request, [
            'link_uuid' => $link->uuid,
            'business_uuid' => $link->business_uuid,
            ...$result,
        ]);
    }
}
