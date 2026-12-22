<?php

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * The same rules as the website's register page. The app asks for the password once and
 * shows it on request, so there is no confirmation field.
 */
class RegisterRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'string', Password::defaults()],
            'terms' => ['accepted'],
            'device_name' => ['required', 'string', 'max:60'],
        ];
    }

    public function messages(): array
    {
        return ['terms.accepted' => __('Please confirm you are 18 or older and accept the Terms of Service.')];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
    }
}
