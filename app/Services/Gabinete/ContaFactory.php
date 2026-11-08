<?php

namespace App\Services\Gabinete;

use App\Enums\GabinetePlano;
use App\Enums\GabineteStatus;
use App\Enums\RevisaoInterna;
use App\Models\Deputado;
use App\Models\Gabinete;

/**
 * Único ponto que cria um Gabinete para um Deputado. Substitui o antigo
 * `DeputadoObserver` (efeito colateral implícito em `Deputado::created`):
 * agora a criação é EXPLÍCITA, no exato momento em que cada fluxo precisa —
 * a invariante "todo Deputado tem gabinete" deixa de ser garantida
 * automaticamente e passa a depender de cada caller chamar o método certo.
 *
 * Isso é intencional (fail-closed): um Deputado sem gabinete não vira acesso
 * liberado por acidente — os middlewares (`EnsureIsClient`, `EnsurePlanoAtivo`)
 * já bloqueiam com 403 quando o gabinete está ausente.
 */
class ContaFactory
{
    /**
     * Fluxo de onboarding público (registro + verificação de e-mail): o
     * gabinete SEMPRE nasce em `email_verificado` — o e-mail já foi
     * confirmado antes da materialização (ver OnboardingService::materializar),
     * então não há estado "pendente de verificação" a representar.
     */
    public function criarContaOnboarding(Deputado $deputado): Gabinete
    {
        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = GabineteStatus::EmailVerificado;
        $gabinete->plano = GabinetePlano::Trial; // intenção default; confirmada em /me/plano
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->save();

        return $gabinete;
    }

    /**
     * Fluxo manual do super_admin (cadastro direto de um usuário admin para
     * um deputado, sem passar pelo onboarding público): o gabinete nasce
     * ATIVO com plano cortesia, imune a billing. Só deve ser chamado por esse
     * caminho manual.
     */
    public function criarContaCortesia(Deputado $deputado): Gabinete
    {
        $gabinete = new Gabinete(['deputado_id' => $deputado->id]);
        $gabinete->status = GabineteStatus::Ativo;
        $gabinete->plano = GabinetePlano::Cortesia;
        $gabinete->revisao_interna = RevisaoInterna::NaoAplicavel;
        $gabinete->save();

        return $gabinete;
    }
}
