<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Apple only gives the app the person's name on the first sign-in, so the app sends it along.
 */
class AppleSignInRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'identity_token' => ['required', 'string', 'max:4096'],
            'nonce' => ['required', 'string', 'min:16', 'max:128'],
            'given_name' => ['nullable', 'string', 'max:100'],
            'family_name' => ['nullable', 'string', 'max:100'],
            'device_name' => ['required', 'string', 'max:60'],
        ];
    }

    public function fullName(): ?string
    {
        return trim($this->input('given_name', '').' '.$this->input('family_name', '')) ?: null;
    }
}
