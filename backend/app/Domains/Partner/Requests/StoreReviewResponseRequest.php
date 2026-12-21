<?php

namespace App\Domains\Partner\Requests;

use App\Domains\Partner\Support\ReviewResponderAccess;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

class StoreReviewResponseRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return ReviewResponderAccess::allows(
            $this->user(),
            $this->attributes->get('partner_context'),
        );
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, Rule|array|string>
     */
    public function rules(): array
    {
        return [
            'response_text' => 'required|string|max:1000',
        ];
    }
}
