<?php

namespace App\Http\Requests\Cryptography;

use Illuminate\Foundation\Http\FormRequest;

final class CryptographyOperationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'algorithm' => ['required', 'string'],
            // Counted in characters, as "string" comes first. The API is
            // public: without a limit, only post_max_size would bound it.
            'input' => ['present', 'string', 'max:'.config()->integer('app.api_max_input_length')],
            'options' => ['array'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        // The "array" rule above guarantees the type; this only narrows it.
        /** @var array<string, mixed> $options */
        $options = $this->input('options', []);

        return $options;
    }
}
