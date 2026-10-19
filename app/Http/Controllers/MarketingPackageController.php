<?php

namespace App\Http\Controllers;

use App\Http\Requests\OrganizeMarketingPackageBriefRequest;
use App\Services\Marketing\PackageBriefParser;
use App\Services\Marketing\PackageBriefUnavailable;
use Illuminate\Http\JsonResponse;

final class MarketingPackageController extends Controller
{
    public function organize(OrganizeMarketingPackageBriefRequest $request, PackageBriefParser $parser): JsonResponse
    {
        try {
            return response()->json(['package' => $parser->organize($request->validated('description'))]);
        } catch (PackageBriefUnavailable $exception) {
            $status = str_contains($exception->getMessage(), 'not configured') ? 503 : 502;

            return response()->json(['message' => $exception->getMessage()], $status);
        }
    }
}
