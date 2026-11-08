<?php

namespace App\Enums;

/**
 * Revisão administrativa interna do gabinete. Ortogonal ao status: NÃO bloqueia
 * o acesso do PRO (que é liberado por pagamento), roda em 2º plano como controle
 * antifraude/apropriação de título.
 */
enum RevisaoInterna: string
{
    case NaoAplicavel = 'nao_aplicavel';
    case Pendente = 'pendente';
    case Aprovada = 'aprovada';
    case Reprovada = 'reprovada';
}
