<?php

namespace App\Http\Requests;

use App\Models\RadarFonte;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRadarFonteRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Gate real é o middleware `super_admin` da rota.
        return true;
    }

    public function rules(): array
    {
        return [
            'url_site' => 'sometimes|url:http,https|max:255',
            'url_feed' => 'nullable|url:http,https|max:600',
            'nome' => 'sometimes|string|max:255',
            'categoria' => 'nullable|string|max:255',
            'abrangencia' => ['nullable', Rule::in(RadarFonte::ABRANGENCIAS)],
            'ativo' => 'sometimes|boolean',
            'bloqueada' => 'sometimes|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'url_site.url' => 'A URL do site é inválida. Use um endereço http ou https.',
            'url_site.max' => 'A URL do site não pode ter mais de 255 caracteres.',
            'url_feed.url' => 'A URL do feed é inválida. Use um endereço http ou https.',
            'url_feed.max' => 'A URL do feed não pode ter mais de 600 caracteres.',
            'nome.max' => 'O nome não pode ter mais de 255 caracteres.',
            'categoria.max' => 'A categoria não pode ter mais de 255 caracteres.',
            'abrangencia.in' => 'Abrangência inválida. Use: municipal, regional, estadual ou nacional.',
            'ativo.boolean' => 'O campo ativo deve ser verdadeiro ou falso.',
            'bloqueada.boolean' => 'O campo bloqueada deve ser verdadeiro ou falso.',
        ];
    }
}
