<?php

namespace App\Http\Controllers;

use App\Generations\RefreshGeneration;
use App\Models\Generation;
use App\Pixelforge\PixelforgeException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * POST /generations/{generation}/refresh — the "Refresh status" button.
 */
class RefreshGenerationController extends Controller
{
    public function __invoke(Request $request, Generation $generation, RefreshGeneration $refresh): RedirectResponse
    {
        // Someone else's generation looks exactly like a missing one.
        abort_unless($generation->user_id === $request->user()?->id, 404);

        try {
            $refresh->handle($generation);
        } catch (PixelforgeException|ConnectionException) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Could not reach Pixelforge. Please try again in a moment.']);
        }

        return back();
    }
}
