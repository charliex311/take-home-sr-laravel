<?php

namespace App\Http\Requests;

use App\Models\Generation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Mirrors Pixelforge's create-generation rules, so a 422 from Pixelforge
 * should never happen and users get friendly messages instead.
 */
class StoreGenerationRequest extends FormRequest
{
    /**
     * Blank reference fields (added, then left empty) are ignored rather than rejected.
     */
    protected function prepareForValidation(): void
    {
        $references = $this->input('reference_images');

        if (is_array($references)) {
            $this->merge([
                'reference_images' => array_values(array_filter($references, fn ($url) => is_string($url) && trim($url) !== '')),
            ]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Laravel's max for strings counts characters (mb_strlen), like Pixelforge.
            'prompt' => ['required', 'string', 'max:'.Generation::MAX_PROMPT_CHARS],
            'size' => ['required', Rule::in(Generation::SIZES)],
            'quality' => ['required', Rule::in(Generation::QUALITIES)],
            'reference_images' => ['nullable', 'array', 'max:'.Generation::MAX_REFERENCE_IMAGES],
            'reference_images.*' => ['required', 'string', 'max:2048', 'url:http,https'],
        ];
    }

    /**
     * Validated reference URLs (blanks already removed).
     *
     * @return list<string>
     */
    public function referenceImages(): array
    {
        $references = $this->validated('reference_images');

        return is_array($references) ? array_values(array_filter($references, is_string(...))) : [];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'prompt.required' => 'Describe the image you want.',
            'prompt.max' => 'Prompts can be at most :max characters.',
            'size.in' => 'Pick one of the available sizes.',
            'quality.in' => 'Pick low, medium or high quality.',
            'reference_images.max' => 'You can add at most :max reference images.',
            'reference_images.*.url' => 'Reference images must be http(s) links.',
        ];
    }
}
