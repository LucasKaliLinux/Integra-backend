<?php

namespace App\Models;

use App\Models\Concerns\MontaIndiceBusca;
use Illuminate\Database\Eloquent\Model;

class Acao extends Model
{
    use MontaIndiceBusca;

    protected $table = 'acoes';

    protected $fillable = [
        'deputado_id',
        'user_id',
        'id_municipio',
        'orgao_governo_id',
        'categoria_investimento_id',
        'tipo_acao_id',
        'status_id',
        'titulo',
        'numero_sei',
        'instrumento_path',
        'valor',
        'ano',
        'observacao',
    ];

    protected $casts = [
        'valor' => 'decimal:2',
        'ano' => 'integer',
    ];

    // Relationships
    public function deputado()
    {
        return $this->belongsTo(Deputado::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function municipio()
    {
        return $this->belongsTo(Municipio::class, 'id_municipio', 'id_municipio');
    }

    public function orgao()
    {
        return $this->belongsTo(OrgaoGoverno::class, 'orgao_governo_id');
    }

    public function categoriaInvestimento()
    {
        return $this->belongsTo(CategoriaInvestimento::class, 'categoria_investimento_id');
    }

    public function tipoAcao()
    {
        return $this->belongsTo(TipoAcao::class, 'tipo_acao_id');
    }

    public function status()
    {
        return $this->belongsTo(StatusAcao::class, 'status_id');
    }

    public function liderancas()
    {
        return $this->belongsToMany(Lideranca::class, 'acao_lideranca')
            ->withTimestamps();
    }

    public function historico()
    {
        return $this->hasMany(AcaoHistorico::class, 'acao_id')->orderBy('created_at');
    }

    /**
     * Fotos da seção "Trabalho" — ordenadas pela DATA DO EVENTO (desc), não pela
     * data de upload. A coluna `ordem` é reservada para ordenação manual futura.
     */
    public function fotos()
    {
        return $this->hasMany(AcaoFoto::class, 'acao_id')
            ->orderByDesc('data')
            ->orderByDesc('id');
    }

    protected static function booted(): void
    {
        // Acao NÃO usa SoftDeletes. O cascadeOnDelete de acao_fotos apagaria as
        // LINHAS no banco, mas sem disparar o evento deleting de cada AcaoFoto —
        // os ARQUIVOS ficariam órfãos no disco privado. Deletamos as fotos via
        // Eloquent para que cada uma dispare seu próprio deleting e limpe o disco.
        static::deleting(function (Acao $acao) {
            $acao->fotos()->get()->each->delete();
        });
    }

    public function scopeForDeputado($query, $deputadoId)
    {
        return $query->where('deputado_id', $deputadoId);
    }

    /**
     * Campos que compõem a coluna `busca` (ver MontaIndiceBusca). Título em
     * dobro para pesar mais que observação/relações no ranking do FULLTEXT. As
     * legendas das fotos (seção "Trabalho") entram no índice para que um match
     * de legenda caia na Ação — funciona nos dois drivers (fulltext/like) sem
     * tocar no BuscaService.
     *
     * @return array<int, string|null>
     */
    protected function camposParaBusca(): array
    {
        $this->loadMissing(['orgao', 'categoriaInvestimento', 'tipoAcao', 'status', 'municipio', 'fotos', 'fotos.participantes']);

        return [
            $this->titulo,
            $this->titulo,
            $this->numero_sei,
            $this->observacao,
            $this->orgao?->sigla,
            $this->orgao?->nome,
            $this->categoriaInvestimento?->nome,
            $this->tipoAcao?->nome,
            $this->status?->nome,
            $this->municipio?->nome,
            ...$this->fotos->pluck('legenda')->filter()->all(),
            // Nomes dos participantes das fotos (seção "Trabalho") entram no índice
            // para que uma busca pelo nome de quem aparece caia na Ação.
            ...$this->fotos->flatMap(fn ($foto) => $foto->participantes->pluck('nome'))->filter()->all(),
        ];
    }

    /**
     * Scope de filtros
     */
    public function scopeFilter($query, array $filters)
    {
        // Município
        if (! empty($filters['municipio'])) {
            $query->where('acoes.id_municipio', $filters['municipio']);
        }

        // ⬇️ MUDANÇA: Status (aceita array ou valor único)
        if (! empty($filters['status'])) {
            if (is_array($filters['status'])) {
                // Múltiplos status: [1, 3, 5]
                $query->whereIn('acoes.status_id', $filters['status']);
            } else {
                // Status único: 1
                $query->where('acoes.status_id', $filters['status']);
            }
        }

        // Ano específico
        if (! empty($filters['ano'])) {
            $query->where('acoes.ano', $filters['ano']);
        }

        // Ano mínimo
        if (! empty($filters['ano_min'])) {
            $query->where('acoes.ano', '>=', $filters['ano_min']);
        }

        // Ano máximo
        if (! empty($filters['ano_max'])) {
            $query->where('acoes.ano', '<=', $filters['ano_max']);
        }

        // Valor mínimo
        if (! empty($filters['valor_min'])) {
            $query->where('acoes.valor', '>=', $filters['valor_min']);
        }

        // Valor máximo
        if (! empty($filters['valor_max'])) {
            $query->where('acoes.valor', '<=', $filters['valor_max']);
        }

        // Órgão
        if (! empty($filters['orgao'])) {
            $query->where('acoes.orgao_governo_id', $filters['orgao']);
        }

        // Categoria
        if (! empty($filters['categoria'])) {
            $query->where('acoes.categoria_investimento_id', $filters['categoria']);
        }

        // Tipo de ação
        if (! empty($filters['tipo_acao'])) {
            $query->where('acoes.tipo_acao_id', $filters['tipo_acao']);
        }

        // Esfera (via relationship)
        if (! empty($filters['esfera'])) {
            $query->whereHas('orgao.tipoOrgao', function ($q) use ($filters) {
                $q->where('esfera_governo_id', $filters['esfera']);
            });
        }

        // Tipo de órgão (via relationship)
        if (! empty($filters['tipo_orgao'])) {
            $query->whereHas('orgao', function ($q) use ($filters) {
                $q->where('tipo_orgao_id', $filters['tipo_orgao']);
            });
        }

        // Busca textual (título ou número SEI)
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('acoes.titulo', 'like', "%{$search}%")
                    ->orWhere('acoes.numero_sei', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    public function scopeSort($query, ?string $sortBy = null, ?string $sortOrder = 'asc')
    {
        // Valida ordem
        $sortOrder = strtolower($sortOrder) === 'desc' ? 'desc' : 'asc';

        // Se não passou sortBy ou é inválido, usa padrão (ID = ordem de inserção)
        if (! $sortBy) {
            return $query->orderBy('id', 'desc'); // Padrão: mais recentes primeiro
        }

        // Ordenações diretas (colunas da própria tabela)
        $directSorts = [
            'titulo' => 'titulo',
            'valor' => 'valor',
            'ano' => 'ano',
        ];

        if (isset($directSorts[$sortBy])) {
            return $query->orderBy($directSorts[$sortBy], $sortOrder);
        }

        // Ordenações via relacionamento
        switch ($sortBy) {
            case 'esfera':
                return $query
                    ->join('orgaos_governo as og', 'acoes.orgao_governo_id', '=', 'og.id')
                    ->join('tipos_orgao as to', 'og.tipo_orgao_id', '=', 'to.id')
                    ->join('esferas_governo as eg', 'to.esfera_governo_id', '=', 'eg.id')
                    ->orderBy('eg.nome', $sortOrder)
                    ->select('acoes.*'); // Evita conflito de colunas

            case 'orgao':
                return $query
                    ->join('orgaos_governo as og', 'acoes.orgao_governo_id', '=', 'og.id')
                    ->orderBy('og.nome', $sortOrder)
                    ->select('acoes.*');

            case 'categoria':
                return $query
                    ->join('categorias_investimento as ci', 'acoes.categoria_investimento_id', '=', 'ci.id')
                    ->orderBy('ci.nome', $sortOrder)
                    ->select('acoes.*');

            case 'municipio':
                return $query
                    ->join('municipios as m', 'acoes.id_municipio', '=', 'm.id_municipio')
                    ->orderBy('m.nome', $sortOrder)
                    ->select('acoes.*');

            case 'status':
                return $query
                    ->join('status_acao as sa', 'acoes.status_id', '=', 'sa.id')
                    ->orderBy('sa.ordem', $sortOrder) // ⬅️ Ordena pela ordem lógica (1,2,3,4,5)
                    ->select('acoes.*');

            default:
                // Se passou algo inválido, usa padrão
                return $query->orderBy('id', 'desc');
        }
    }
}
