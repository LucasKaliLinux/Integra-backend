<?php

namespace App\Services\Gabinete;

/**
 * Conflito de concorrência: o status do gabinete mudou entre a leitura e a
 * gravação (o compare-and-set atômico afetou 0 linhas). Estende
 * TransicaoInvalidaException para que quem já trata transição inválida
 * (retornando 422) continue funcionando, mas permite tratamento específico.
 */
class ConflitoDeEstadoException extends TransicaoInvalidaException {}
