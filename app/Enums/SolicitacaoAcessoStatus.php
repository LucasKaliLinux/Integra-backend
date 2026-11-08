<?php

namespace App\Enums;

/**
 * Estado de um pedido de acesso a um gabinete já existente.
 */
enum SolicitacaoAcessoStatus: string
{
    case Pendente = 'pendente';
    case Aprovada = 'aprovada';
    case Recusada = 'recusada';
}
