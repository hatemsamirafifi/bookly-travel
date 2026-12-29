<?php

namespace App\Domains\Partner\Requests;

use App\Domains\Partner\Models\PartnerMembership;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePartnerTeamInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('email') && is_string($this->email)) {
            $this->merge([
                'email' => strtolower(trim($this->email)),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255', 'not_regex:/\.\./'],
            'role' => ['required', 'string', Rule::in(PartnerMembership::DELEGATED_ROLES)],
            'expires_in_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'locale' => ['sometimes', 'filled', 'in:en,es,it'],
            'idempotency_key' => ['prohibited'],
        ];
    }
}
