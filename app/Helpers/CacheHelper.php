<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Cache;

class CacheHelper
{
    /**
     * Invalida cache de um município específico
     */
    public static function invalidarMunicipio(int $idMunicipio, int $userId): void
    {
        $keys = [
            "municipio_detalhes_{$idMunicipio}_{$userId}",
            "municipio_overview_{$idMunicipio}_{$userId}",
            "municipio_eleitoral_{$idMunicipio}_{$userId}",
            "municipio_estrutura_{$idMunicipio}_{$userId}",
            "municipio_historico_{$idMunicipio}_{$userId}",
            "municipio_resumo_mapa_{$idMunicipio}_{$userId}",
        ];

        foreach ($keys as $key) {
            Cache::forget($key);
        }

        // Invalida dashboard também
        self::invalidarDashboard($userId);

        // ⬇️ NOVO: Invalida metadados de ações
        self::invalidarMetadados($userId);
    }

    /**
     * Invalida cache do dashboard do usuário
     */
    public static function invalidarDashboard(int $userId): void
    {
        Cache::forget("dashboard_{$userId}");
    }

    /**
     * ⬇️ NOVO: Invalida metadados de ações (min/max ano e valor)
     */
    public static function invalidarMetadados(int $userId): void
    {
        Cache::forget("acoes_metadata_{$userId}");
    }

    /**
     * ⬇️ NOVO: Invalida cache de importação Excel
     */
    public static function invalidarExcelTemplate(int $userId): void
    {
        Cache::forget("excel_template_data_{$userId}");
    }

    /**
     * Invalida o cache de scores de engajamento das lideranças de um deputado.
     * Chamado quando uma reunião é criada/deletada (CompromissoObserver) ou
     * quando o vínculo acao_lideranca muda (AcaoController@store/update).
     */
    public static function invalidarScoresLideranca(int $deputadoId): void
    {
        Cache::forget("lideranca_scores_{$deputadoId}");
    }

    /**
     * Invalida o cache do mapa estratégico (lote, por deputado) — chave
     * diferente das demais porque é agregada por deputado, não por usuário
     * (EstrategiaController::mapa() é a mesma resposta para todo usuário do
     * mesmo gabinete).
     */
    public static function invalidarMapaEstrategico(int $deputadoId): void
    {
        Cache::forget("mapa_estrategico_{$deputadoId}");
    }

    /**
     * Invalida o cache do mapa de calor de lideranças (agregação por município,
     * por deputado). Mesma lógica de agregação por deputado do mapa estratégico:
     * a resposta é a mesma para todo usuário do mesmo gabinete. Chamado quando
     * uma liderança é criada/editada/removida (muda total/destaques do município).
     */
    public static function invalidarMapaLiderancas(int $deputadoId): void
    {
        Cache::forget("mapa_liderancas_{$deputadoId}");
    }

    /**
     * Invalida TUDO relacionado ao usuário
     * (Útil quando faz mudanças grandes tipo sync de municípios ou importação em massa)
     */
    public static function invalidarTudo(int $userId): void
    {
        // Invalida dashboard
        self::invalidarDashboard($userId);

        // ⬇️ NOVO: Invalida metadados
        self::invalidarMetadados($userId);

        // ⬇️ NOVO: Invalida dados do template Excel
        self::invalidarExcelTemplate($userId);

        // Invalida ano base (pega deputado_id do user)
        $user = \App\Models\User::find($userId);
        if ($user && $user->deputado) {
            Cache::forget("ano_base_{$user->deputado->titulo_eleitoral}");
        }

        // Nota: Cache::forget não suporta wildcards com file driver
        // Se usar Redis, poderia fazer: Cache::tags(['user_'.$userId])->flush();
    }
}
