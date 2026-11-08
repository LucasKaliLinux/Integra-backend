<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Erro tratável na geração de insight (timeout, falha da OpenAI, resposta
 * inválida). O controller converte em resposta HTTP amigável para o frontend.
 */
class InsightGenerationException extends RuntimeException {}
