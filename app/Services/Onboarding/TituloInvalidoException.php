<?php

namespace App\Services\Onboarding;

use RuntimeException;

/**
 * Lançada quando o título eleitoral informado não corresponde a um deputado
 * (estadual/federal) na base de candidaturas.
 */
class TituloInvalidoException extends RuntimeException {}
