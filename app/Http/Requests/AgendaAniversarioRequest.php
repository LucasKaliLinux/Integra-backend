<?php

namespace App\Http\Requests;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class AgendaAniversarioRequest extends FormRequest
{
    // Teto da janela consultada — a expansão de recorrência roda em PHP, então
    // limitamos o intervalo para bounding do trabalho (calendário mostra, no
    // máximo, ~1 ano + folga de meses adjacentes).
    private const MAX_DIAS = 400;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'de' => 'required|date',
            'ate' => 'required|date|after_or_equal:de',
        ];
    }

    public function messages(): array
    {
        return [
            'de.required' => 'A data inicial (de) é obrigatória.',
            'de.date' => 'Data inicial inválida.',
            'ate.required' => 'A data final (ate) é obrigatória.',
            'ate.date' => 'Data final inválida.',
            'ate.after_or_equal' => 'A data final não pode ser anterior à inicial.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $de = Carbon::parse($this->input('de'))->startOfDay();
            $ate = Carbon::parse($this->input('ate'))->startOfDay();

            if ($de->diffInDays($ate) > self::MAX_DIAS) {
                $validator->errors()->add('ate', 'A janela não pode exceder '.self::MAX_DIAS.' dias.');
            }
        });
    }
}
