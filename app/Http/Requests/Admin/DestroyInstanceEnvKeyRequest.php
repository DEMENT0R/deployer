<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class DestroyInstanceEnvKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * `delete_from_env` приходит телом DELETE-запроса; отсутствие флага означает
     * «только перестать управлять ключом», значение в файле остаётся.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'delete_from_env' => ['sometimes', 'boolean'],
        ];
    }
}
