<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReuniaoLiderancaRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'lideranca_id' => [
                'required',
                'integer',
                Rule::exists('liderancas', 'id')->where(
                    fn ($query) => $query->where('deputado_id', $this->user()->deputado_id)
                ),
            ],
            'data' => 'required|date|before_or_equal:today',
            'tipo' => 'required|in:reunião,ligação,encontro_informal,evento',
            'resultado' => 'nullable|in:sucesso,aguardando,sem_resposta,neutro',
            'observacao' => 'nullable|string|max:5000',
        ];
    }

    /**
     * Custom validation messages in Portuguese.
     */
    public function messages(): array
    {
        return [
            'lideranca_id.required' => 'A liderança é obrigatória.',
            'lideranca_id.exists' => 'Liderança inválida ou de outro gabinete.',
            'data.required' => 'A data é obrigatória.',
            'data.date' => 'Data inválida.',
            'data.before_or_equal' => 'A reunião não pode ser futura.',
            'tipo.required' => 'O tipo de contato é obrigatório.',
            'tipo.in' => 'Tipo de contato inválido.',
            'resultado.in' => 'Resultado inválido.',
            'observacao.max' => 'A observação não pode ter mais de 5000 caracteres.',
        ];
    }
}
