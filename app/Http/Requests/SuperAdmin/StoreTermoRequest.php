<?php

namespace App\Http\Requests\SuperAdmin;

use Illuminate\Foundation\Http\FormRequest;

class StoreTermoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'versao' => 'required|string|max:50|unique:termos,versao',
            'conteudo' => 'required_without:arquivo_url|nullable|string',
            'arquivo_url' => 'required_without:conteudo|nullable|url|max:2048',
            'vigente' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'versao.required' => 'A versão do termo é obrigatória.',
            'versao.unique' => 'Já existe um termo com esta versão.',
            'conteudo.required_without' => 'Informe o conteúdo ou uma URL de arquivo.',
            'arquivo_url.required_without' => 'Informe o conteúdo ou uma URL de arquivo.',
        ];
    }
}
