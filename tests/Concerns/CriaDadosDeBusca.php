<?php

namespace Tests\Concerns;

use App\Models\Acao;
use App\Models\CargoLideranca;
use App\Models\CategoriaInvestimento;
use App\Models\Compromisso;
use App\Models\Deputado;
use App\Models\Lideranca;
use App\Models\Municipio;
use App\Models\OrgaoGoverno;
use App\Models\StatusAcao;
use App\Models\TipoAcao;
use App\Models\User;

/**
 * Fábricas compartilhadas pelos testes da busca universal. Depende dos lookups
 * seedados (órgãos, categorias, tipos, status, cargos, municípios) e de
 * CriaGabineteDeTeste para o gabinete ATIVO exigido pelos middlewares.
 */
trait CriaDadosDeBusca
{
    use CriaGabineteDeTeste;

    protected function criarDeputadoComUser(string $nome): array
    {
        $deputado = Deputado::create([
            'titulo_eleitoral' => fake()->unique()->numerify('##########'),
            'nome' => $nome.' '.uniqid(),
            'partido' => 'AAA',
            'cargo' => 'deputado estadual',
            'ativo' => true,
        ]);

        $this->criarGabineteCortesia($deputado);

        $user = User::factory()->create(['deputado_id' => $deputado->id, 'ativo' => true]);

        return [$deputado, $user];
    }

    protected function orgaoSesabId(): int
    {
        return (int) OrgaoGoverno::where('sigla', 'SESAB')->value('id');
    }

    protected function novaAcao(Deputado $deputado, User $user, array $atributos = []): Acao
    {
        return Acao::create(array_merge([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => Municipio::query()->value('id_municipio'),
            'orgao_governo_id' => OrgaoGoverno::query()->value('id'),
            'categoria_investimento_id' => CategoriaInvestimento::query()->value('id'),
            'tipo_acao_id' => TipoAcao::query()->value('id'),
            'status_id' => StatusAcao::query()->value('id'),
            'titulo' => 'Ação de teste',
            'valor' => 1000,
            'ano' => 2027,
        ], $atributos));
    }

    protected function novaLideranca(Deputado $deputado, User $user, array $atributos = []): Lideranca
    {
        $cargo = CargoLideranca::query()->first();

        return Lideranca::create(array_merge([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'id_municipio' => Municipio::query()->value('id_municipio'),
            'classificacao_id' => $cargo->classificacao_id,
            'funcao_id' => $cargo->id,
            'nome' => 'Liderança de teste',
            'telefone' => '71999990000',
            'alinhamento' => 'aliado',
        ], $atributos));
    }

    protected function novoCompromisso(Deputado $deputado, User $user, array $atributos = []): Compromisso
    {
        return Compromisso::create(array_merge([
            'deputado_id' => $deputado->id,
            'user_id' => $user->id,
            'titulo' => 'Compromisso de teste',
            'data' => now()->toDateString(),
            'status' => 'confirmado',
        ], $atributos));
    }
}
