<?php

namespace App\Http\Controllers;

use App\Generations\CreateGeneration;
use App\Http\Requests\StoreGenerationRequest;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    /**
     * GET /generate — the form. The price comes from the estimate endpoint.
     */
    public function create(): Response
    {
        return Inertia::render('generations/Create', [
            'sizes' => [
                ['value' => '1024x1024', 'label' => 'Square', 'hint' => '1024 × 1024'],
                ['value' => '1536x1024', 'label' => 'Landscape', 'hint' => '1536 × 1024'],
                ['value' => '1024x1536', 'label' => 'Portrait', 'hint' => '1024 × 1536'],
            ],
            'qualities' => [
                ['value' => 'low', 'label' => 'Low', 'hint' => 'Fast draft'],
                ['value' => 'medium', 'label' => 'Medium', 'hint' => 'Balanced'],
                ['value' => 'high', 'label' => 'High', 'hint' => 'Best detail'],
            ],
            'maxPromptChars' => Generation::MAX_PROMPT_CHARS,
            'maxReferenceImages' => Generation::MAX_REFERENCE_IMAGES,
        ]);
    }

    /**
     * POST /generations — save it, queue it, and get out of the way.
     */
    public function store(StoreGenerationRequest $request, CreateGeneration $create): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        try {
            $create->handle(
                $user,
                $request->string('prompt')->toString(),
                $request->string('size')->toString(),
                $request->string('quality')->toString(),
                $request->referenceImages(),
            );
        } catch (ConnectionException|RequestException) {
            // Only possible if we have never been able to load Pixelforge's prices.
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Pixelforge prices are unavailable right now. Please try again shortly.']);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Queued! You pay the exact cost once it finishes.']);

        return to_route('generations.create');
    }
}
