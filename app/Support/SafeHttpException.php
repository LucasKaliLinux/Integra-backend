<?php

namespace App\Support;

/**
 * Lançada pelo SafeHttpGuard quando uma requisição de saída é recusada por
 * motivo de segurança (URL inválida, destino interno/reservado, redirect
 * inseguro, resposta grande demais, etc.). Estende RuntimeException para que os
 * chamadores existentes (que já capturam \Throwable) continuem funcionando.
 */
class SafeHttpException extends \RuntimeException {}
