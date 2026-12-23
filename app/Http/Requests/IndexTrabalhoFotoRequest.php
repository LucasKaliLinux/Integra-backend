<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validação dos filtros da galeria agregada (GET /me/trabalho/fotos).
 * Todos opcionais; valor inválido → 422.
 */
class IndexTrabalhoFotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'min:2', 'max:100'],
            'municipio' => ['nullable', 'integer', Rule::exists('municipios', 'id_municipio')],
            'acao' => ['nullable', 'integer'],
            'data_inicio' => ['nullable', 'date'],
            'data_fim' => ['nullable', 'date', 'after_or_equal:data_inicio'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:60'],
        ];
    }

    public function messages(): array
    {
        return [
            'q.min' => 'Digite ao menos 2 caracteres para buscar.',
            'q.max' => 'A busca deve ter no máximo 100 caracteres.',
            'municipio.integer' => 'Município inválido.',
            'municipio.exists' => 'Município não encontrado.',
            'acao.integer' => 'Ação inválida.',
            'data_inicio.date' => 'Data inicial inválida.',
            'data_fim.date' => 'Data final inválida.',
            'data_fim.after_or_equal' => 'A data final não pode ser anterior à inicial.',
            'per_page.integer' => 'Paginação inválida.',
            'per_page.max' => 'O limite por página é 60.',
        ];
    }
}
