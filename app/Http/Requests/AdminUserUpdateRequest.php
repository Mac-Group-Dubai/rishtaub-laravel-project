<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminUserUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route is already limited to admins
    }

    public function rules(): array
    {
        return [
            'role' => ['sometimes', Rule::in(['user', 'admin'])],
            'email_verified' => ['sometimes', 'boolean'],
        ];
    }
}
