<?php

namespace App\Domains\Partner\Requests;

use App\Domains\Partner\Models\PartnerMembership;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePartnerTeamMemberRoleRequest extends FormRequest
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
            'role' => ['required', 'string', Rule::in(PartnerMembership::DELEGATED_ROLES)],
        ];
    }
}
