<?php

namespace App\Services\Onboarding;

use RuntimeException;

/**
 * Lançada quando o deputado reivindicado já possui um gabinete. O caller deve
 * direcionar o solicitante para o fluxo de "solicitar acesso".
 */
class GabineteJaExisteException extends RuntimeException {}
