<?php

namespace App\Http\Controllers;

use App\Http\Resources\AniversarioMunicipioResource;
use App\Models\Lideranca;
use App\Models\Municipio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AniversarioMunicipioController extends Controller
{
    public function index(Request $request)
    {
        $deputadoId = $request->user()->deputado_id;

        // Efeméride municipal (emancipação político-administrativa) — só
        // dia/mês, sem ano (decisão de produto: não inventar/obter os anos
        // reais de emancipação). Próxima data de aniversário (este ano ou o
        // que vem) e dias restantes até lá, com fronteira ESTRITA `<` — no
        // próprio dia do aniversário o próximo aniversário continua sendo
        // "este ano", nunca soma um ano a mais.
        $dataEsteAnoSql = "STR_TO_DATE(CONCAT(YEAR(CURDATE()), '-', m.emancipacao_mes, '-', m.emancipacao_dia), '%Y-%m-%d')";
        $proximaDataSql = "DATE_ADD({$dataEsteAnoSql}, INTERVAL IF({$dataEsteAnoSql} < CURDATE(), 1, 0) YEAR)";
        $diasAteAniversarioSql = "DATEDIFF({$proximaDataSql}, CURDATE())";

        // `municipios` é tabela global compartilhada entre deputados — a
        // contagem de lideranças por município PRECISA ser escopada pelo
        // deputado autenticado, senão vaza dado entre gabinetes diferentes.
        $subLiderancas = Lideranca::query()
            ->select('id_municipio', DB::raw('COUNT(*) as total_liderancas'))
            ->where('deputado_id', $deputadoId)
            ->groupBy('id_municipio');

        $baseQuery = function () use ($deputadoId, $request) {
            $query = Municipio::query()
                ->from('municipios as m')
                ->whereNotNull('m.emancipacao_dia')
                ->whereNotNull('m.emancipacao_mes')
                ->filter($request->all());

            if ($request->input('escopo') === 'estrategia') {
                // whereExists (em vez de join) evita duplicar a linha do
                // município quando mais de um usuário do mesmo deputado
                // selecionou o mesmo município (o UNIQUE de user_municipios
                // é [user_id, id_municipio], não [deputado_id, id_municipio]).
                $query->whereExists(function ($sub) use ($deputadoId) {
                    $sub->select(DB::raw(1))
                        ->from('user_municipios as um')
                        ->whereColumn('um.id_municipio', 'm.id_municipio')
                        ->where('um.deputado_id', '=', $deputadoId);
                });
            }

            return $query;
        };

        $periodoSql = match ($request->input('periodo')) {
            'hoje' => "{$diasAteAniversarioSql} = 0",
            '7_dias' => "{$diasAteAniversarioSql} BETWEEN 0 AND 7",
            '30_dias' => "{$diasAteAniversarioSql} BETWEEN 0 AND 30",
            '90_dias' => "{$diasAteAniversarioSql} BETWEEN 0 AND 90",
            default => null,
        };

        $query = $baseQuery()
            ->leftJoinSub($subLiderancas, 'l', 'l.id_municipio', '=', 'm.id_municipio')
            ->select([
                'm.id_municipio',
                'm.nome',
                'm.populacao',
                'm.emancipacao_dia',
                'm.emancipacao_mes',
            ])
            ->selectRaw("{$proximaDataSql} as proxima_data_aniversario, {$diasAteAniversarioSql} as dias_ate_aniversario, IFNULL(l.total_liderancas, 0) as total_liderancas")
            ->when($periodoSql, fn ($q) => $q->whereRaw($periodoSql))
            ->orderByRaw("{$diasAteAniversarioSql} asc");

        $perPage = min($request->input('per_page', 12), 16);

        $paginado = $query->paginate($perPage)->withQueryString();

        $resumo = [
            'hoje' => $baseQuery()
                ->whereRaw('m.emancipacao_mes = MONTH(CURDATE()) AND m.emancipacao_dia = DAY(CURDATE())')
                ->count(),

            'este_mes' => $baseQuery()
                ->whereRaw('m.emancipacao_mes = MONTH(CURDATE())')
                ->count(),

            'proximos_30_dias' => $baseQuery()
                ->whereRaw("{$diasAteAniversarioSql} BETWEEN 0 AND 30")
                ->count(),

            'total_considerado' => $baseQuery()->count(),
        ];

        return AniversarioMunicipioResource::collection($paginado)->additional(['resumo' => $resumo]);
    }
}
