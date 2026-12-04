<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Body of "send interest": { "receiver_id": "<profile id>" }
class InterestStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'receiver_id' => [
                'required', 'uuid',
                Rule::exists('profiles', 'id')->where('is_active', true),
                Rule::notIn([$this->user()->id]),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'receiver_id.exists' => 'That profile was not found.',
            'receiver_id.not_in' => 'You cannot send an interest to yourself.',
        ];
    }
}
