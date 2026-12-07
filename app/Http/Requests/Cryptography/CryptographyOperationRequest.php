<?php

namespace App\Http\Requests\Cryptography;

use Illuminate\Foundation\Http\FormRequest;

final class CryptographyOperationRequest extends FormRequest
{
    /** Algorithm ids are short (the longest is "aes-256-gcm"). */
    private const MAX_ALGORITHM_LENGTH = 64;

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
            // Unknown ids are echoed in the 404 message, so they are bounded
            // too. "bail": a non-string only gets the type error.
            'algorithm' => ['bail', 'required', 'string', 'max:'.self::MAX_ALGORITHM_LENGTH],
            // "max" counts characters (not bytes) because no numeric rule is
            // present. The API is public: without a limit, only post_max_size
            // would bound it.
            'input' => ['bail', 'present', 'string', 'max:'.config()->integer('app.api_max_input_length')],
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
