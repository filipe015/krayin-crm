<?php

namespace Webkul\Admin\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Webkul\Automations\Support\RuleValidator;

class WebhookRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules()
    {
        return [
            'name' => 'required|string|max:255',
            'entity_type' => 'required|string|max:255',
            'description' => 'nullable|string|max:255',
            'method' => 'required|string|max:255',
            'end_point' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) {
                // The destination must be a public http(s) address (no localhost / private network).
                // Placeholders ({%entity.attribute%}) are allowed in the path or query, not in the host.
                if (! RuleValidator::safeUrl(preg_replace('/\{%\s*[\w.]+\s*%\}/', 'x', (string) $value))) {
                    $fail(trans('validation.url', ['attribute' => $attribute]));
                }
            }],
            'query_params' => 'nullable',
            'headers' => 'nullable',
            'payload_type' => [
                'required',
                'string',
                'max:255',
                Rule::in(['default', 'x-www-form-urlencoded', 'raw']),
            ],
            'raw_payload_type' => [
                'string',
                'max:255',
                Rule::in(['json', 'text']),
            ],
            'payload' => 'nullable',
        ];
    }
}
