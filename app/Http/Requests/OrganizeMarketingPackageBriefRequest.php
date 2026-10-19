<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class OrganizeMarketingPackageBriefRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->attributes->has('atlas.company');
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'description' => ['required', 'string', 'min:20', 'max:6000'],
        ];
    }
}
