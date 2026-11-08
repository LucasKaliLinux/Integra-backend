<?php

namespace App\Services\Gabinete;

/**
 * Lançada quando um gabinete que JÁ consumiu o período de demonstração (trial)
 * tenta obter um novo. Trial é one-shot por gabinete (= por deputado, 1:1).
 *
 * Estende TransicaoInvalidaException para que os catches genéricos existentes
 * continuem tratando como transição inválida (422), mas permite ao caller
 * distinguir este caso e devolver o motivo `trial_ja_utilizado`.
 */
class TrialJaUtilizadoException extends TransicaoInvalidaException {}
