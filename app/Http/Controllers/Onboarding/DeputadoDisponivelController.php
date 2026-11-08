<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Models\Deputado;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Busca pública de deputados "reivindicáveis" para o cadastro.
 *
 * Anti-enumeração: NÃO lista quem já tem gabinete e NÃO expõe uma flag
 * `ja_cadastrado` enumerável — quem já tem gabinete simplesmente não aparece.
 */
class DeputadoDisponivelController extends Controller
{
    private const CARGOS = ['deputado estadual', 'deputado federal'];

    /**
     * Só candidaturas com registro DEFERIDO (inclui deferimento em recurso) são
     * reivindicáveis. As demais situações do TSE — indeferido, renúncia, cassado,
     * falecido, cancelado, "não conhecimento do pedido" — não são deputados
     * válidos e, além disso, frequentemente vêm sem `titulo_eleitoral`, o que
     * quebraria o cadastro (o título é a chave única do fluxo).
     */
    private const SITUACOES_VALIDAS = ['deferido', 'deferido com recurso'];

    public function index(Request $request)
    {
        $request->validate([
            'query' => 'required|string|min:3',
        ], [
            'query.required' => 'Informe ao menos 3 caracteres para buscar.',
            'query.min' => 'Informe ao menos 3 caracteres para buscar.',
        ]);

        $termo = $request->input('query');

        // Última candidatura DEFERIDA por título (estadual/federal). O MAX(ano) é
        // calculado só sobre candidaturas válidas e com título preenchido.
        $ultimasCandidaturas = DB::table('candidaturas')
            ->select('titulo_eleitoral', DB::raw('MAX(ano) as ano'))
            ->whereIn('cargo', self::CARGOS)
            ->whereIn('situacao', self::SITUACOES_VALIDAS)
            ->whereNotNull('titulo_eleitoral')
            ->where('titulo_eleitoral', '!=', '')
            ->groupBy('titulo_eleitoral');

        $candidatos = DB::table('candidaturas as c')
            ->joinSub($ultimasCandidaturas, 'u', function ($join) {
                $join->on('c.titulo_eleitoral', '=', 'u.titulo_eleitoral')
                    ->on('c.ano', '=', 'u.ano');
            })
            ->select(['c.titulo_eleitoral', 'c.nome', 'c.nome_urna', 'c.sigla_partido', 'c.cargo'])
            ->where(function ($q) use ($termo) {
                $q->where('c.nome', 'like', "%{$termo}%")
                    ->orWhere('c.nome_urna', 'like', "%{$termo}%");
            })
            ->whereIn('c.cargo', self::CARGOS)
            // Reaplica na query externa: no mesmo (título, ano) pode existir uma
            // candidatura indeferida ao lado da deferida — o join por (título,ano)
            // casaria as duas e vazaria a indeferida sem este filtro.
            ->whereIn('c.situacao', self::SITUACOES_VALIDAS)
            ->limit(30) // busca uma margem antes de filtrar os já cadastrados
            ->get();

        // Remove quem já tem gabinete (sem revelar quantos/quais).
        $comGabinete = Deputado::whereIn('titulo_eleitoral', $candidatos->pluck('titulo_eleitoral'))
            ->whereHas('gabinete')
            ->pluck('titulo_eleitoral')
            ->flip();

        $disponiveis = $candidatos
            ->reject(fn ($c) => isset($comGabinete[$c->titulo_eleitoral]))
            ->take(10)
            ->map(fn ($c) => [
                'titulo_eleitoral' => $c->titulo_eleitoral,
                'nome' => $c->nome,
                'nome_urna' => $c->nome_urna,
                'partido' => $c->sigla_partido,
                'cargo' => $c->cargo,
            ])
            ->values();

        return response()->json($disponiveis);
    }
}
