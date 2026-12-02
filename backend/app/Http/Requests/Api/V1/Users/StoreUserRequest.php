<?php

namespace App\Http\Requests\Api\V1\Users;

use Illuminate\Foundation\Http\FormRequest;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['login_window_start', 'login_window_end'] as $k) {
            if (! $this->exists($k)) continue;
            $v = $this->input($k);
            if ($v === '' || $v === null) {
                $this->merge([$k => null]);
                continue;
            }
            if (is_string($v) && preg_match('/^(\d{2}:\d{2})(:\d{2})?$/', trim($v), $m)) {
                $this->merge([$k => $m[1]]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:72'],
            'first_name' => ['nullable', 'string', 'max:120'],
            'last_name' => ['nullable', 'string', 'max:120'],
            'name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'role' => ['nullable', 'string', 'max:50'],
            // Rôle et agence obligatoires à la création : un utilisateur sans
            // rôle n'a aucun droit, sans agence il n'est rattaché à rien.
            'role_ids' => ['required', 'array', 'min:1'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
            'branch_ids' => ['required', 'array', 'min:1'],
            'branch_ids.*' => ['uuid', 'exists:branches,id'],
            'primary_branch_id' => ['sometimes', 'nullable', 'uuid', 'exists:branches,id'],
            'company_id' => ['sometimes', 'uuid'],
            'locale' => ['sometimes', 'string', 'in:fr,en,ar'],
            'status' => ['sometimes', 'string', 'in:active,inactive,suspended'],
            'login_window_start' => ['sometimes', 'nullable', 'date_format:H:i'],
            'login_window_end' => ['sometimes', 'nullable', 'date_format:H:i'],
        ];
    }
}
