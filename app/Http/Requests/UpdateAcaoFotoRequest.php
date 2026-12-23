<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edição por foto: legenda (salva no blur pelo front), data do evento e a lista
 * de participantes. Só os campos ENVIADOS são alterados — `participantes`
 * ausente preserva o conjunto atual; `participantes: []` limpa todos.
 */
class UpdateAcaoFotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'legenda' => ['nullable', 'string', 'max:255'],
            'data' => ['nullable', 'date'],

            // Lista PLANA de participantes {lideranca_id?: int|null, nome: string}.
            // Quando presente, SUBSTITUI o conjunto atual da foto.
            'participantes' => ['nullable', 'array'],
            'participantes.*' => ['array'],
            'participantes.*.nome' => ['required', 'string', 'max:255'],
            'participantes.*.lideranca_id' => [
                'nullable',
                'integer',
                // IDOR: liderança tem que ser do PRÓPRIO deputado.
                Rule::exists('liderancas', 'id')
                    ->where('deputado_id', $this->user()?->deputado_id),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'legenda.max' => 'A legenda deve ter no máximo 255 caracteres.',
            'data.date' => 'Data inválida.',
            'participantes.array' => 'Formato de participantes inválido.',
            'participantes.*.nome.required' => 'Informe o nome do participante.',
            'participantes.*.nome.max' => 'O nome do participante deve ter no máximo 255 caracteres.',
            'participantes.*.lideranca_id.exists' => 'Liderança inválida.',
        ];
    }
}
