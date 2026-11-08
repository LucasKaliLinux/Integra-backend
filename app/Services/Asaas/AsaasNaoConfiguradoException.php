<?php

namespace App\Services\Asaas;

use RuntimeException;

/**
 * Lançada quando o gateway Asaas é usado sem credenciais em .env.
 */
class AsaasNaoConfiguradoException extends RuntimeException {}
