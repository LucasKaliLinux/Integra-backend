<?php

namespace Tests\Concerns;

use App\Models\Deputado;
use App\Models\Gabinete;
use App\Services\Gabinete\ContaFactory;

/**
 * Helper de TESTE (não é produção): antes da Fase F da refatoração da máquina
 * de estados do Gabinete, `DeputadoObserver` criava automaticamente um
 * gabinete `ativo`/`cortesia` para todo `Deputado::create(...)` — inclusive
 * nas fixtures de teste. O observer foi removido de propósito (a invariante
 * "todo Deputado tem gabinete" deixou de ser garantida por efeito colateral
 * implícito); testes fora do módulo de Onboarding que não testam a máquina de
 * estados em si só precisam de UM gabinete ATIVO válido para passar pelos
 * middlewares `client`/`plano` — chamam esta trait em vez de duplicar a
 * criação em cada arquivo.
 *
 * Testes que PRECISAM de um gabinete em outro estado/plano específico (o
 * módulo Onboarding) continuam construindo o Gabinete diretamente.
 */
trait CriaGabineteDeTeste
{
    /**
     * Cria (idempotente) um gabinete ATIVO/cortesia para o deputado — a MESMA
     * fábrica usada em produção pelo fluxo manual do super_admin
     * (ContaFactory::criarContaCortesia).
     */
    protected function criarGabineteCortesia(Deputado $deputado): Gabinete
    {
        return app(ContaFactory::class)->criarContaCortesia($deputado);
    }
}
