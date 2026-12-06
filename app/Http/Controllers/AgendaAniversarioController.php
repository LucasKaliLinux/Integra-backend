<?php

namespace App\Http\Controllers;

use App\Http\Requests\AgendaAniversarioRequest;
use App\Models\Lideranca;
use App\Models\Municipio;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AgendaAniversarioController extends Controller
{
    /**
     * Aniversários (lideranças + municípios) para o calendário da Agenda.
     *
     * Diferente de AniversarioController / AniversarioMunicipioController (que
     * são paginados e por `periodo`), aqui expandimos a recorrência anual em
     * PHP para TODAS as ocorrências dia/mês que caem na janela [de, ate], e
     * devolvemos uma lista achatada de eventos não-editáveis para o calendário.
     *
     * Escopo: lideranças pelo `deputado_id` do usuário; municípios SOMENTE os
     * selecionados em `user_municipios` do deputado (nunca a tabela global).
     */
    public function index(AgendaAniversarioRequest $request)
    {
        $deputadoId = $request->user()->deputado_id;

        $de = Carbon::parse($request->input('de'))->startOfDay();
        $ate = Carbon::parse($request->input('ate'))->startOfDay();

        $eventos = [];

        // --- Lideranças -----------------------------------------------------
        $liderancas = Lideranca::where('deputado_id', $deputadoId)
            ->whereNotNull('data_nascimento')
            ->get(['id', 'nome', 'data_nascimento']);

        foreach ($liderancas as $lideranca) {
            $nascimento = Carbon::parse($lideranca->data_nascimento);

            foreach ($this->ocorrencias($nascimento->month, $nascimento->day, $de, $ate) as $ocorrencia) {
                $data = $ocorrencia->format('Y-m-d');

                $eventos[] = [
                    'id' => "aniv-lideranca-{$lideranca->id}-{$data}",
                    'tipo' => 'aniversario_lideranca',
                    'titulo' => "Aniversário de {$lideranca->nome}",
                    'data' => $data,
                    'editavel' => false,
                    'lideranca' => [
                        'id' => $lideranca->id,
                        'nome' => $lideranca->nome,
                    ],
                    // Idade completada na ocorrência (data_nascimento tem o ano real).
                    'anos' => $ocorrencia->year - $nascimento->year,
                ];
            }
        }

        // --- Municípios (só os de user_municipios do deputado) --------------
        $municipios = Municipio::query()
            ->from('municipios as m')
            ->whereNotNull('m.emancipacao_dia')
            ->whereNotNull('m.emancipacao_mes')
            // whereExists (não join) evita duplicar o município quando mais de
            // um usuário do mesmo deputado selecionou o mesmo município — o
            // UNIQUE de user_municipios é [user_id, id_municipio].
            ->whereExists(function ($sub) use ($deputadoId) {
                $sub->select(DB::raw(1))
                    ->from('user_municipios as um')
                    ->whereColumn('um.id_municipio', 'm.id_municipio')
                    ->where('um.deputado_id', '=', $deputadoId);
            })
            ->get(['m.id_municipio', 'm.nome', 'm.emancipacao_dia', 'm.emancipacao_mes']);

        foreach ($municipios as $municipio) {
            $mes = (int) $municipio->emancipacao_mes;
            $dia = (int) $municipio->emancipacao_dia;

            foreach ($this->ocorrencias($mes, $dia, $de, $ate) as $ocorrencia) {
                $data = $ocorrencia->format('Y-m-d');

                $eventos[] = [
                    'id' => "aniv-municipio-{$municipio->id_municipio}-{$data}",
                    'tipo' => 'aniversario_municipio',
                    'titulo' => "Aniversário de {$municipio->nome}",
                    'data' => $data,
                    'editavel' => false,
                    'municipio' => [
                        'id_municipio' => $municipio->id_municipio,
                        'nome' => $municipio->nome,
                    ],
                ];
            }
        }

        // Ordena por data da ocorrência (lista achatada p/ o calendário).
        usort($eventos, fn ($a, $b) => $a['data'] <=> $b['data']);

        return response()->json(['data' => $eventos]);
    }

    /**
     * Expande a recorrência anual de um aniversário (dia/mês, sem ano fixo)
     * gerando as ocorrências que caem em [de, ate]. Trata a virada de ano
     * (janela pode cobrir mais de um ano) e datas inválidas por ano (29/02 em
     * ano não bissexto é simplesmente ignorado naquele ano).
     *
     * @return array<int, Carbon>
     */
    private function ocorrencias(int $mes, int $dia, Carbon $de, Carbon $ate): array
    {
        $ocorrencias = [];

        for ($ano = $de->year; $ano <= $ate->year; $ano++) {
            if (! checkdate($mes, $dia, $ano)) {
                continue;
            }

            $data = Carbon::create($ano, $mes, $dia)->startOfDay();

            if ($data->gte($de) && $data->lte($ate)) {
                $ocorrencias[] = $data;
            }
        }

        return $ocorrencias;
    }
}
