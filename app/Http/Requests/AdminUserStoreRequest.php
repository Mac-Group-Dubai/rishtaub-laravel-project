<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// Creates another admin account: { "email": "...", "password": "..." }
class AdminUserStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route is already limited to admins
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return ['email.unique' => 'This email is already registered.'];
    }
}
