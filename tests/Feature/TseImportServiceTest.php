<?php

namespace Tests\Feature;

use App\Services\Tse\TseImportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TseImportServiceTest extends TestCase
{
    use DatabaseTransactions;

    /** Ano sentinela improvável de existir nos dados reais. */
    private const ANO = 1998;

    private TseImportService $service;

    private int $municipioValido;

    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(TseImportService::class);

        // Usa um município IBGE real já presente na tabela de referência.
        $this->municipioValido = (int) DB::table('municipios')->value('id_municipio');

        $this->tmpDir = sys_get_temp_dir().'/tse_test_'.uniqid();
        mkdir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tmpDir.'/*') ?: []);
        @rmdir($this->tmpDir);

        parent::tearDown();
    }

    private function escrever(string $nome, string $conteudo): string
    {
        $caminho = $this->tmpDir.'/'.$nome;
        file_put_contents($caminho, $conteudo);

        return $caminho;
    }

    public function test_importa_votacao_e_pula_uf_e_municipio_invalidos(): void
    {
        $muni = $this->municipioValido;

        $csv = "ano,turno,id_eleicao,tipo_eleicao,data_eleicao,sigla_uf,id_municipio,id_municipio_tse,cargo,numero_partido,sigla_partido,titulo_eleitoral_candidato,sequencial_candidato,numero_candidato,resultado,votos\n";
        // válida
        $csv .= "1998,1,999,eleicao ordinaria,1998-10-04,BA,{$muni},1,deputado estadual,12,PDT,\"ABC, DEF\",50001,12120,suplente,14\n";
        // outra UF -> pula
        $csv .= "1998,1,999,eleicao ordinaria,1998-10-04,SP,{$muni},1,deputado estadual,12,PDT,ABC,50002,13,eleito,99\n";
        // município inexistente -> pula
        $csv .= "1998,1,999,eleicao ordinaria,1998-10-04,BA,9,1,deputado estadual,12,PDT,ABC,50003,14,suplente,7\n";

        $arquivo = $this->escrever('votacao.csv', $csv);

        $resumo = $this->service->importVotacao($arquivo, self::ANO);

        $this->assertSame(1, $resumo['inseridos']);
        $this->assertSame(1, $resumo['uf_invalida']);
        $this->assertSame(1, $resumo['municipio_invalido']);

        $linha = DB::table('votacao')->where('ano', self::ANO)->first();
        $this->assertNotNull($linha);
        $this->assertSame($muni, (int) $linha->id_municipio);
        // Campo com vírgula entre aspas preservado pelo fgetcsv.
        $this->assertSame('ABC, DEF', $linha->titulo_eleitoral_candidato);
        $this->assertSame(14, (int) $linha->votos);
    }

    public function test_importa_votacao_e_idempotente_por_escopo_de_ano(): void
    {
        $muni = $this->municipioValido;
        $csv = "ano,turno,id_eleicao,tipo_eleicao,data_eleicao,sigla_uf,id_municipio,id_municipio_tse,cargo,numero_partido,sigla_partido,titulo_eleitoral_candidato,sequencial_candidato,numero_candidato,resultado,votos\n";
        $csv .= "1998,1,999,eleicao ordinaria,1998-10-04,BA,{$muni},1,deputado estadual,12,PDT,ABC,50001,12120,suplente,14\n";
        $arquivo = $this->escrever('votacao.csv', $csv);

        $this->service->importVotacao($arquivo, self::ANO);
        $this->service->importVotacao($arquivo, self::ANO);

        $this->assertSame(1, DB::table('votacao')->where('ano', self::ANO)->count());
    }

    public function test_importa_candidaturas_mapeia_unidade_eleitoral_para_null_e_e_idempotente(): void
    {
        $muni = $this->municipioValido;
        // Linha 1: federal com unidade eleitoral (5101837, não é IBGE) -> id_municipio deve virar NULL.
        // Linha 2: municipal com IBGE real -> mantém.
        // Linha 3: outra UF -> pula.
        $csv = "ano,id_eleicao,tipo_eleicao,data_eleicao,sigla_uf,id_municipio,id_municipio_tse,titulo_eleitoral,cpf,sequencial,numero,nome,nome_urna,numero_partido,sigla_partido,cargo,situacao,data_nascimento,idade,genero,instrucao,ocupacao,estado_civil,nacionalidade,sigla_uf_nascimento,municipio_nascimento,email,raca\n";
        $csv .= "1998,999,eleicao ordinaria,1998-10-04,BA,5101837,,0276,123,50099,3622,\"Magda, A Voz\",Magda,12,PDT,deputado federal,deferido,1958-03-10,40,feminino,,,,,,,,\n";
        $csv .= "1998,999,eleicao ordinaria,1998-10-04,BA,{$muni},,0277,124,50100,99,Prefeito X,Prefeito X,12,PDT,prefeito,deferido,1960-01-01,38,masculino,,,,,,,,\n";
        $csv .= "1998,999,eleicao ordinaria,1998-10-04,RJ,5101837,,0278,125,50101,99,Outro,Outro,12,PDT,deputado federal,deferido,1960-01-01,38,masculino,,,,,,,,\n";
        $arquivo = $this->escrever('cand.csv', $csv);

        $r1 = $this->service->importCandidaturas($arquivo, self::ANO);
        $this->assertSame(2, $r1['inseridos']);
        $this->assertSame(1, $r1['uf_invalida']);
        $this->assertSame(1, $r1['municipio_para_null']);

        // Re-roda: não duplica (upsert em ano,id_eleicao,sequencial — não quebra com id_municipio NULL).
        $r2 = $this->service->importCandidaturas($arquivo, self::ANO);
        $this->assertSame(0, $r2['inseridos']);
        $this->assertSame(2, $r2['atualizados']);

        $this->assertSame(2, DB::table('candidaturas')->where('ano', self::ANO)->count());
        $federal = DB::table('candidaturas')->where('ano', self::ANO)->where('sequencial', '50099')->first();
        $this->assertSame('Magda, A Voz', $federal->nome);
        $this->assertNull($federal->id_municipio);
        $municipal = DB::table('candidaturas')->where('ano', self::ANO)->where('sequencial', '50100')->first();
        $this->assertSame($muni, (int) $municipal->id_municipio);
    }

    public function test_importa_eleitores_com_upsert_na_pk_composta(): void
    {
        $muni = $this->municipioValido;
        $csv = "ano,sigla_uf,id_municipio,id_municipio_tse,total_eleitores\n";
        $csv .= "1998,BA,{$muni},1,81309\n";
        $arquivo = $this->escrever('elei.csv', $csv);

        $this->service->importEleitores($arquivo, self::ANO);
        // Segundo run atualiza o total.
        $csv2 = "ano,sigla_uf,id_municipio,id_municipio_tse,total_eleitores\n";
        $csv2 .= "1998,BA,{$muni},1,90000\n";
        $arquivo2 = $this->escrever('elei2.csv', $csv2);
        $this->service->importEleitores($arquivo2, self::ANO);

        $this->assertSame(1, DB::table('eleitores')->where('ano', self::ANO)->where('id_municipio', $muni)->count());
        $this->assertSame(
            90000,
            (int) DB::table('eleitores')->where('ano', self::ANO)->where('id_municipio', $muni)->value('total_eleitores')
        );
    }
}
