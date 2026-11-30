<?php

namespace App\Http\Requests;

use App\Models\Generation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Same form, priced while the user is still typing: an empty prompt or a
 * half-typed link is fine here. Only the number of references matters.
 */
class EstimateGenerationRequest extends StoreGenerationRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['nullable', 'string', 'max:'.Generation::MAX_PROMPT_CHARS],
            'size' => ['required', Rule::in(Generation::SIZES)],
            'quality' => ['required', Rule::in(Generation::QUALITIES)],
            'reference_images' => ['nullable', 'array', 'max:'.Generation::MAX_REFERENCE_IMAGES],
            'reference_images.*' => ['string'],
        ];
    }
}
