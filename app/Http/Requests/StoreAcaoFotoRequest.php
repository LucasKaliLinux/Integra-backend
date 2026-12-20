<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Upload MÚLTIPLO de fotos de uma ação (1..10 por request).
 *
 * Validação ATÔMICA: todos os arquivos são validados ANTES de qualquer
 * gravação — se qualquer um falhar (MIME/tamanho), o 422 aborta a request
 * inteira e nada é gravado. Validação DUPLA de MIME (regra `mimes` + finfo
 * real), espelhando AcaoController::validateInstrumento / LiderancaController.
 *
 * O teto de 30 fotos por ação (existentes + novas) é checado no controller,
 * onde a ação já está carregada e escopada por deputado.
 */
class StoreAcaoFotoRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Escopo (deputado_id) + Policy aplicados no controller — mesmo padrão
        // de StoreAcaoRequest.
        return true;
    }

    public function rules(): array
    {
        return [
            'fotos' => ['required', 'array', 'min:1', 'max:10'],
            'fotos.*' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,webp',
                'max:5120',
                function ($attribute, $value, $fail) {
                    $permitidos = ['image/jpeg', 'image/png', 'image/webp'];

                    if (! in_array($value->getMimeType(), $permitidos, true)) {
                        $fail('O tipo de arquivo não é permitido.');
                    }

                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $realMime = finfo_file($finfo, $value->getRealPath());
                    finfo_close($finfo);

                    if (! in_array($realMime, $permitidos, true)) {
                        $fail('O arquivo possui conteúdo inválido.');
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'fotos.required' => 'Envie ao menos uma imagem.',
            'fotos.array' => 'Formato de envio inválido.',
            'fotos.min' => 'Envie ao menos uma imagem.',
            'fotos.max' => 'Envie no máximo 10 fotos por vez.',
            'fotos.*.required' => 'Arquivo de imagem inválido.',
            'fotos.*.file' => 'O arquivo enviado é inválido.',
            'fotos.*.mimes' => 'As imagens devem ser JPG, PNG ou WEBP.',
            'fotos.*.max' => 'Cada imagem deve ter no máximo 5MB.',
        ];
    }
}
