<?php

namespace App\Services;

use App\Models\Acao;
use App\Models\Compromisso;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Support\BuscaNormalizador;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Motor da busca universal (/me/search). Consulta a coluna desnormalizada
 * `busca` (mesma coluna nos dois drivers; o driver muda só o WHERE/ORDER) e
 * devolve resultados agrupados por tipo. Tudo ESCOPADO por `deputado_id`
 * (ações/lideranças/compromissos); município é referência global.
 */
class BuscaService
{
    /**
     * @return array<int, array{tipo: string, itens: array<int, array<string, mixed>>}>
     */
    public function buscar(int $deputadoId, string $q): array
    {
        $q = trim($q);
        $grupos = [];

        $acoes = $this->acoes($deputadoId, $q);
        if ($acoes->isNotEmpty()) {
            $grupos[] = ['tipo' => 'acao', 'itens' => $acoes->all()];
        }

        $liderancas = $this->liderancas($deputadoId, $q);
        if ($liderancas->isNotEmpty()) {
            $grupos[] = ['tipo' => 'lideranca', 'itens' => $liderancas->all()];
        }

        $municipios = $this->municipios($q);
        if ($municipios->isNotEmpty()) {
            $grupos[] = ['tipo' => 'municipio', 'itens' => $municipios->all()];
        }

        $compromissos = $this->compromissos($deputadoId, $q);
        if ($compromissos->isNotEmpty()) {
            $grupos[] = ['tipo' => 'compromisso', 'itens' => $compromissos->all()];
        }

        return $grupos;
    }

    /*
    |--------------------------------------------------------------------------
    | Grupos
    |--------------------------------------------------------------------------
    */

    private function acoes(int $deputadoId, string $q): Collection
    {
        $limite = $this->limite();
        $resultados = collect();

        // numero_sei: caminho à parte (não depende do fulltext). Match por
        // prefixo e vai pro TOPO do grupo Ações. Só tenta quando a query tem
        // algum dígito (do contrário o LIKE numérico nunca casa).
        if (preg_match('/\d/', $q)) {
            $sei = Acao::query()
                ->where('deputado_id', $deputadoId)
                ->where('numero_sei', 'like', $this->escapeLike(trim($q)).'%')
                ->select($this->acaoColunas())
                ->with('municipio:id_municipio,nome')
                ->orderByDesc('id')
                ->limit($limite)
                ->get();

            $resultados = $resultados->concat($sei);
        }

        $tokens = BuscaNormalizador::tokenizar($q, $this->ehFulltext());
        if ($tokens !== []) {
            $query = Acao::query()
                ->where('deputado_id', $deputadoId)
                ->select($this->acaoColunas())
                ->with('municipio:id_municipio,nome');

            $this->aplicarTexto($query, 'acoes', 'acoes.titulo', $tokens);

            $resultados = $resultados->concat($query->limit($limite)->get());
        }

        return $resultados
            ->unique('id')
            ->take($limite)
            ->map(fn (Acao $acao) => $this->itemAcao($acao, $q))
            ->values();
    }

    private function liderancas(int $deputadoId, string $q): Collection
    {
        $tokens = BuscaNormalizador::tokenizar($q, $this->ehFulltext());
        if ($tokens === []) {
            return collect();
        }

        $query = Lideranca::query()
            ->where('deputado_id', $deputadoId)
            ->select('liderancas.id', 'liderancas.nome', 'liderancas.id_municipio')
            ->with('municipio:id_municipio,nome');

        $this->aplicarTexto($query, 'liderancas', 'liderancas.nome', $tokens);

        return $query->limit($this->limite())->get()
            ->map(fn (Lideranca $lideranca) => [
                'id' => $lideranca->id,
                'titulo' => $lideranca->nome,
                'subtitulo' => $lideranca->municipio?->nome ?? '',
                'rota' => '/leaders?search='.$this->rotaQuery($q),
            ])
            ->values();
    }

    private function compromissos(int $deputadoId, string $q): Collection
    {
        $tokens = BuscaNormalizador::tokenizar($q, $this->ehFulltext());
        if ($tokens === []) {
            return collect();
        }

        $query = Compromisso::query()
            ->where('deputado_id', $deputadoId)
            ->select('compromissos.id', 'compromissos.titulo', 'compromissos.data', 'compromissos.local', 'compromissos.id_municipio')
            ->with('municipio:id_municipio,nome');

        $this->aplicarTexto($query, 'compromissos', 'compromissos.titulo', $tokens);

        return $query->limit($this->limite())->get()
            ->map(function (Compromisso $compromisso) {
                $partes = [];
                if ($compromisso->data !== null) {
                    $partes[] = $compromisso->data->format('d/m');
                }
                if ($compromisso->local) {
                    $partes[] = $compromisso->local;
                }

                return [
                    'id' => $compromisso->id,
                    'titulo' => $compromisso->titulo,
                    'subtitulo' => implode(' · ', $partes),
                    'rota' => '/agenda',
                ];
            })
            ->values();
    }

    /**
     * Municípios: tabela de REFERÊNCIA global (~417), NÃO escopada por deputado
     * e sem coluna `busca`/fulltext — LIKE simples por `nome`. A collation
     * utf8mb4_unicode_ci já resolve acento/caixa no banco.
     */
    private function municipios(string $q): Collection
    {
        $termo = trim($q);

        return Municipio::query()
            ->select('id_municipio', 'nome')
            ->where('nome', 'like', '%'.$this->escapeLike($termo).'%')
            ->orderBy('nome')
            ->limit($this->limite())
            ->get()
            ->map(fn (Municipio $municipio) => [
                'id' => $municipio->id_municipio,
                'titulo' => $municipio->nome,
                'subtitulo' => 'Município',
                'rota' => '/cities/'.$municipio->id_municipio,
            ])
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | Texto: fulltext vs like (mesma coluna `busca`)
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<int, string>  $tokens
     */
    private function aplicarTexto(Builder $query, string $tabela, string $tituloCol, array $tokens): void
    {
        if ($this->ehFulltext()) {
            // `+tok*` por token: todos exigidos (AND), com prefixo. O ranking do
            // MATCH já privilegia o título porque a coluna `busca` repete o
            // título (×2) na indexação.
            $expr = implode(' ', array_map(fn ($t) => '+'.$t.'*', $tokens));

            $query
                ->whereRaw("MATCH({$tabela}.busca) AGAINST(? IN BOOLEAN MODE)", [$expr])
                ->orderByRaw("MATCH({$tabela}.busca) AGAINST(? IN BOOLEAN MODE) DESC", [$expr])
                ->orderByDesc("{$tabela}.id");

            return;
        }

        // driver `like`: AND de LIKE por token na mesma coluna `busca`.
        foreach ($tokens as $token) {
            $query->where("{$tabela}.busca", 'like', '%'.$this->escapeLike($token).'%');
        }

        // Ranking pobre (sem score): reforça título > resto via CASE no 1º token.
        $query
            ->orderByRaw("CASE WHEN {$tituloCol} LIKE ? THEN 0 ELSE 1 END", ['%'.$this->escapeLike($tokens[0]).'%'])
            ->orderByDesc("{$tabela}.id");
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function itemAcao(Acao $acao, string $q): array
    {
        $partes = [];
        if ($acao->numero_sei) {
            $partes[] = 'SEI '.$acao->numero_sei;
        }
        if ($acao->municipio?->nome) {
            $partes[] = $acao->municipio->nome;
        }

        return [
            'id' => $acao->id,
            'titulo' => $acao->titulo,
            'subtitulo' => implode(' · ', $partes),
            'rota' => '/actions?search='.$this->rotaQuery($q),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function acaoColunas(): array
    {
        // Sem `busca` (MEDIUMTEXT pesado): o ORDER BY referencia a coluna sem
        // precisar trazê-la no SELECT.
        return ['acoes.id', 'acoes.titulo', 'acoes.numero_sei', 'acoes.id_municipio'];
    }

    private function ehFulltext(): bool
    {
        return $this->driver() === 'fulltext';
    }

    private function driver(): string
    {
        return (string) config('busca.driver', 'fulltext');
    }

    private function limite(): int
    {
        return (int) config('busca.limite_por_grupo', 5);
    }

    private function rotaQuery(string $q): string
    {
        return urlencode(trim($q));
    }

    /**
     * Escapa os curingas do LIKE (% _ \) para que entrem como literais.
     */
    private function escapeLike(string $valor): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $valor);
    }
}
