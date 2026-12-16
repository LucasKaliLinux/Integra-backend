<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreLiderancaPoliticaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'id_municipio' => 'required|integer|exists:municipios,id_municipio',
            // Sem alinhamento, toda liderança é parceiro: lista ÚNICA de
            // sequenciais de candidatos, sem recorte de lado (aliado/oposição).
            'liderancas' => 'required|array|min:1',
            'liderancas.*' => 'integer',
        ];
    }

    public function messages(): array
    {
        return [
            'id_municipio.required' => 'O município é obrigatório.',
            'id_municipio.exists' => 'Município inválido.',
            'liderancas.required' => 'Selecione pelo menos um candidato.',
            'liderancas.array' => 'O campo lideranças deve ser um array.',
            'liderancas.min' => 'Selecione pelo menos um candidato.',
            'liderancas.*.integer' => 'ID de candidato inválido.',
        ];
    }
}
