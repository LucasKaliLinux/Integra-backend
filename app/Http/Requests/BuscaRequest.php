<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BuscaRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Autorização de acesso é feita pelos middlewares da rota
        // (auth:sanctum + active + client + plano). Sem regra de recurso aqui.
        return true;
    }

    /**
     * `q` é obrigatório. O piso de 3 caracteres NÃO é validação dura (422): o
     * controller devolve `{ "resultados": [] }` para `q` curto, como o dropdown
     * do frontend espera enquanto o usuário digita.
     */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'max:255'],
        ];
    }
}
