<?php

namespace App\Http\Controllers;

use App\Models\Acao;
use App\Models\Compromisso;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\NoticiaRelevancia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ResumoHojeController extends Controller
{
    /**
     * Resumo do dia para a linha do hero da Sala de Situação. Devolve um objeto
     * achatado de contadores inteiros (sem Resource/envelope — não é recurso de
     * domínio, é um painel de números do dia). Sem cache: são contadores vivos.
     *
     * Escopo SEMPRE por `deputado_id` do usuário autenticado (anti-IDOR); os
     * aniversários de município respeitam `user_municipios` (nunca a tabela
     * global). "Hoje" é o dia corrente no timezone da app (`now()`).
     */
    public function index(Request $request): JsonResponse
    {
        $deputadoId = $request->user()->deputado_id;

        $hoje = now();
        $dataHoje = $hoje->toDateString();
        $dia = $hoje->day;
        $mes = $hoje->month;

        return response()->json([
            'compromissos' => $this->compromissos($deputadoId, $dataHoje),
            'aniversarios' => $this->aniversarios($deputadoId, $dia, $mes),
            'citacoes_nome' => $this->citacoesNome($deputadoId, $dataHoje),
            'processos' => $this->processos($deputadoId, $dataHoje),
        ]);
    }

    /**
     * Compromissos do deputado com data = hoje (qualquer status).
     */
    private function compromissos(int $deputadoId, string $dataHoje): int
    {
        return Compromisso::where('deputado_id', $deputadoId)
            ->whereDate('data', $dataHoje)
            ->count();
    }

    /**
     * Aniversários de HOJE: lideranças do deputado + municípios de
     * `user_municipios` do deputado cujo dia/mês de aniversário é hoje.
     * Mesma regra de escopo do AgendaAniversarioController, restrita ao dia.
     *
     * 29/02: tratado naturalmente — só casa quando "hoje" é de fato 29/02
     * (ano bissexto), consistente com a expansão por data do calendário.
     */
    private function aniversarios(int $deputadoId, int $dia, int $mes): int
    {
        $liderancas = Lideranca::where('deputado_id', $deputadoId)
            ->whereNotNull('data_nascimento')
            ->whereMonth('data_nascimento', $mes)
            ->whereDay('data_nascimento', $dia)
            ->count();

        $municipios = Municipio::query()
            ->from('municipios as m')
            ->where('m.emancipacao_dia', $dia)
            ->where('m.emancipacao_mes', $mes)
            // whereExists (não join) evita contar o município em dobro quando mais
            // de um usuário do mesmo deputado o selecionou — o UNIQUE de
            // user_municipios é [user_id, id_municipio].
            ->whereExists(function ($sub) use ($deputadoId) {
                $sub->select(DB::raw(1))
                    ->from('user_municipios as um')
                    ->whereColumn('um.id_municipio', 'm.id_municipio')
                    ->where('um.deputado_id', '=', $deputadoId);
            })
            ->count();

        return $liderancas + $municipios;
    }

    /**
     * Notícias de HOJE que citam o NOME do deputado. Conta direto em
     * noticia_relevancias (tipo_match = 'nome'): o UNIQUE
     * [noticia_id, deputado_id, tipo_match] garante no máximo uma relevância de
     * nome por notícia/gabinete, então a contagem já é por notícia distinta.
     *
     * Descarta 'descartada' (como o Radar) e usa `publicado_em` (denormalizado
     * da notícia) como a noção de "hoje" — a mesma data que o Radar ordena/filtra.
     */
    private function citacoesNome(int $deputadoId, string $dataHoje): int
    {
        return NoticiaRelevancia::where('deputado_id', $deputadoId)
            ->where('tipo_match', 'nome')
            ->where('status', '!=', 'descartada')
            ->whereDate('publicado_em', $dataHoje)
            ->count();
    }

    /**
     * Ações do deputado movimentadas hoje (`updated_at` = hoje). Ação criada
     * hoje também conta, pois `updated_at` >= `created_at`.
     */
    private function processos(int $deputadoId, string $dataHoje): int
    {
        return Acao::where('deputado_id', $deputadoId)
            ->whereDate('updated_at', $dataHoje)
            ->count();
    }
}
