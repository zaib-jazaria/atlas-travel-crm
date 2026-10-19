<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerateMarketingMaterialRequest;
use App\Services\Marketing\MarketingGenerationException;
use App\Services\Marketing\MarketingMaterialGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MarketingMaterialController extends Controller
{
    public function generate(GenerateMarketingMaterialRequest $request, MarketingMaterialGenerator $generator): JsonResponse
    {
        try {
            $company = $request->attributes->get('atlas.company');
            abort_unless(is_object($company) && isset($company->id), 403);

            return response()->json($generator->generate(
                $request->validated('description'),
                (string) $company->id,
                (string) $request->user()->id,
            ));
        } catch (MarketingGenerationException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->httpStatus);
        }
    }

    public function image(Request $request, string $material): StreamedResponse
    {
        $company = $request->attributes->get('atlas.company');
        abort_unless(is_object($company) && isset($company->id), 403);

        $record = DB::table('atlas_marketing_materials')
            ->where('id', $material)
            ->where('account_book_id', $company->id)
            ->where('status', 'READY')
            ->first(['image_path']);

        abort_if($record === null || ! is_string($record->image_path), 404);
        abort_unless(Storage::disk('local')->exists($record->image_path), 404);

        return Storage::disk('local')->response($record->image_path, 'atlas-travel-campaign.png', [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
