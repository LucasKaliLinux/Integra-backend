<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCompromissoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'titulo' => 'required|string|max:255',
            'tipo' => 'nullable|string|max:100',
            'data' => 'required|date',
            'hora_inicio' => 'nullable|date_format:H:i',
            'status' => 'nullable|in:confirmado,aguardando,concluido,cancelado',
            'id_municipio' => 'nullable|exists:municipios,id_municipio',
            'local' => 'nullable|string|max:255',
            'responsavel_user_id' => 'nullable|integer',
            'responsavel_nome' => 'nullable|string|max:255',
            'participantes' => 'nullable|array|max:50',
            'participantes.*' => 'string|max:255',
            'observacao' => 'nullable|string|max:5000',

            // Ações vinculadas (base do briefing). Anti-IDOR: só aceita ações
            // do PRÓPRIO deputado — o Rule::exists filtra por deputado_id, então
            // um id de ação de outro gabinete falha a validação (não vaza/vincula).
            'acoes' => 'nullable|array',
            'acoes.*' => [
                'integer',
                Rule::exists('acoes', 'id')->where(
                    fn ($query) => $query->where('deputado_id', $this->user()->deputado_id)
                ),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'titulo.required' => 'O título é obrigatório.',
            'titulo.max' => 'O título não pode ter mais de 255 caracteres.',
            'data.required' => 'A data é obrigatória.',
            'data.date' => 'Data inválida.',
            'hora_inicio.date_format' => 'Hora de início inválida (use HH:MM).',
            'status.in' => 'Status inválido.',
            'id_municipio.exists' => 'Município inválido.',
            'acoes.array' => 'As ações devem ser uma lista.',
            'acoes.*.integer' => 'Ação inválida.',
            'acoes.*.exists' => 'Ação inválida ou de outro gabinete.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            // Responsável que é usuário do gabinete precisa pertencer ao MESMO
            // deputado — evita atribuir compromisso a usuário de outro gabinete.
            // Na CRIAÇÃO exige membro ativo; na EDIÇÃO não reexige `ativo` para
            // não travar o compromisso cujo responsável foi desativado depois.
            $responsavelId = $this->input('responsavel_user_id');
            if ($responsavelId) {
                $query = User::where('id', $responsavelId)
                    ->where('deputado_id', $this->user()->deputado_id);

                if (! $this->route('compromisso')) {
                    $query->where('ativo', true);
                }

                if (! $query->exists()) {
                    $validator->errors()->add('responsavel_user_id', 'Responsável inválido.');
                }
            }
        });
    }
}
