<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminInterestUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // the route is already limited to admins
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['pending', 'accepted', 'rejected', 'withdrawn'])],
        ];
    }
}
