<?php

namespace App\Domains\Partner\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AcceptPublicTeamInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'password' => [
                'required',
                'string',
                'min:8',
                'regex:/[a-z]/',
                'regex:/[A-Z]/',
                'regex:/[0-9]/',
            ],
            'locale' => ['sometimes', 'filled', 'in:en,es,it'],
        ];
    }
}
