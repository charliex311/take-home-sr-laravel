<?php

namespace App\Http\Controllers;

use App\Billing\CreditLedger;
use App\Billing\EstimateCalculator;
use App\Http\Requests\EstimateGenerationRequest;
use App\Http\Resources\EstimateResource;
use App\Pixelforge\PricingService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;

/**
 * POST /generations/estimate — the live price range on the generate page.
 * Priced on the server so the browser and the stored estimate can't disagree.
 */
class EstimateController extends Controller
{
    public function __invoke(EstimateGenerationRequest $request, PricingService $pricing, CreditLedger $credits): JsonResponse
    {
        try {
            $current = $pricing->current();
        } catch (ConnectionException|RequestException) {
            return response()->json(['message' => 'Prices are unavailable right now.'], 503);
        }

        $estimate = EstimateCalculator::estimate(
            $request->string('prompt')->toString(),
            $request->string('size')->toString(),
            $request->string('quality')->toString(),
            count($request->referenceImages()),
            $current,
            (int) config('pixelforge.markup_bps'),
        );

        return response()->json([
            ...(new EstimateResource($estimate))->resolve($request),
            // Submitting holds the upper bound, so that's what the balance must cover.
            'affordable' => $credits->balance((int) $request->user()?->id) >= $estimate->maxNano,
        ]);
    }
}
