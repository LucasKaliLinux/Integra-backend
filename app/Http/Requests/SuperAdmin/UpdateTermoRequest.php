<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTermoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'versao' => ['sometimes', 'string', 'max:50', Rule::unique('termos', 'versao')->ignore($id)],
            'conteudo' => 'sometimes|nullable|string',
            'arquivo_url' => 'sometimes|nullable|url|max:2048',
            'vigente' => 'sometimes|boolean',
        ];
    }
}
