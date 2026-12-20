<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Normalização de imagens via GD (extensão já presente no ambiente — evita
 * adicionar dependência). Produz sempre um JPEG quadrado, recortado "cover"
 * (centralizado) e reamostrado, descartando metadados do arquivo original.
 *
 * Usado pelo upload manual de foto de liderança e pela importação de fotos do TSE.
 */
class ImagemService
{
    /** Lado padrão da miniatura quadrada (px). */
    public const TAMANHO_PADRAO = 400;

    /** Qualidade do JPEG de saída. */
    private const QUALIDADE = 85;

    /**
     * Processa um arquivo enviado (upload) e devolve o binário JPEG normalizado.
     */
    public function processarArquivo(UploadedFile $file, int $tamanho = self::TAMANHO_PADRAO): string
    {
        $conteudo = file_get_contents($file->getRealPath());

        if ($conteudo === false) {
            throw new RuntimeException('Não foi possível ler o arquivo enviado.');
        }

        return $this->processarBinario($conteudo, $tamanho);
    }

    /**
     * Processa bytes crus de imagem (jpg/png/webp) e devolve o binário JPEG
     * quadrado, reamostrado para {tamanho}x{tamanho} (recorte "cover" central).
     */
    public function processarBinario(string $binario, int $tamanho = self::TAMANHO_PADRAO): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new RuntimeException('A extensão GD não está disponível.');
        }

        $origem = @imagecreatefromstring($binario);
        if ($origem === false) {
            throw new RuntimeException('Conteúdo de imagem inválido ou não suportado.');
        }

        try {
            $largura = imagesx($origem);
            $altura = imagesy($origem);

            if ($largura < 1 || $altura < 1) {
                throw new RuntimeException('Dimensões de imagem inválidas.');
            }

            // Recorte quadrado "cover": pega o maior quadrado centralizado.
            $lado = min($largura, $altura);
            $origemX = (int) (($largura - $lado) / 2);
            $origemY = (int) (($altura - $lado) / 2);

            $destino = imagecreatetruecolor($tamanho, $tamanho);

            // Fundo branco (saída JPEG não tem alfa; evita fundo preto em PNG/WEBP transparente).
            $branco = imagecolorallocate($destino, 255, 255, 255);
            imagefilledrectangle($destino, 0, 0, $tamanho, $tamanho, $branco);

            imagecopyresampled(
                $destino, $origem,
                0, 0, $origemX, $origemY,
                $tamanho, $tamanho, $lado, $lado
            );

            ob_start();
            imagejpeg($destino, null, self::QUALIDADE);
            $saida = ob_get_clean();

            imagedestroy($destino);

            if ($saida === false) {
                throw new RuntimeException('Falha ao codificar a imagem.');
            }

            return $saida;
        } finally {
            imagedestroy($origem);
        }
    }
}
