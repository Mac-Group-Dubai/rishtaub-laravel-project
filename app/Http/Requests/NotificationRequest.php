<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// Admin announcement. target: who gets it (all members, a plan, or a gender)
class NotificationRequest extends FormRequest
{
    public const TARGETS = ['all', 'free', 'premium', 'male', 'female'];

    public function authorize(): bool
    {
        return true; // the route is already limited to admins
    }

    protected function prepareForValidation(): void
    {
        $clean = [];
        foreach (['title', 'body'] as $field) {
            if (is_string($this->input($field))) {
                $clean[$field] = trim(strip_tags($this->input($field)));
            }
        }
        $this->merge($clean);
    }

    public function rules(): array
    {
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'title' => [$req, 'string', 'max:255'],
            'body' => [$req, 'string', 'max:5000'],
            'target' => ['sometimes', Rule::in(self::TARGETS)],
        ];
    }
}
