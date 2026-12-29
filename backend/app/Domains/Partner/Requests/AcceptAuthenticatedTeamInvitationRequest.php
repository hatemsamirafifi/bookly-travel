<?php

namespace App\Domains\Partner\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AcceptAuthenticatedTeamInvitationRequest extends FormRequest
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
            'token' => ['required', 'string', 'min:1', 'max:255'],
        ];
    }
}
