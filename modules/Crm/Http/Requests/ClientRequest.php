<?php

namespace Modules\Crm\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Ability;

/** Create (POST) and partial update (PATCH) of a client. */
class ClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->canIn($this->route('company'), Ability::CrmManage);
    }

    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';
        $company = $this->route('company');

        return [
            'name' => [$required, 'string', 'max:200'],
            'is_vic' => ['sometimes', 'boolean'],
            'owner_id' => ['nullable', Rule::exists('company_user', 'user_id')->where('company_id', $company->id)],
            'contact_name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:30'],
            'trade_licence_no' => ['nullable', 'string', 'max:50'],
            'trade_licence_expires_on' => ['nullable', 'date'],
            'passport_expires_on' => ['nullable', 'date'],
            'emirates_id_expires_on' => ['nullable', 'date'],
            'services' => ['nullable', 'array', 'max:20'],
            'services.*' => ['string', 'max:50'],
            'engagement_started_on' => ['nullable', 'date'],
            // A reference to a password-manager entry, never a password (see the sheet's data policy).
            'access_method' => ['nullable', 'string', 'max:255'],
            'risk_tier' => ['nullable', Rule::in(['low', 'medium', 'high'])],
            'client_group' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
