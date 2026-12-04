<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

// A member opens or edits their own ticket: subject and message
class SupportTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $clean = [];
        foreach (['subject', 'message'] as $field) {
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
            'subject' => [$req, 'string', 'max:255'],
            'message' => [$req, 'string', 'max:5000'],
        ];
    }
}
