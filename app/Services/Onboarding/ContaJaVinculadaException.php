<?php

namespace App\Services\Onboarding;

use RuntimeException;

/**
 * Lançada quando uma SolicitacaoAcesso pública (sem user_id) tenta ser
 * aprovada sobre uma conta já existente que NÃO está "vazia" (já pertence a
 * outro gabinete e/ou já possui algum papel, inclusive super_admin). Aprovar
 * neste caso reatribuiria/rebaixaria uma conta alheia — o caller deve
 * recusar a aprovação sem alterar a conta encontrada.
 */
class ContaJaVinculadaException extends RuntimeException {}
