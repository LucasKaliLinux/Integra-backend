<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FASE A (reversível) da remoção do campo `alinhamento` das lideranças.
 *
 * Sem alinhamento, toda liderança é "parceiro" — o conceito de oposição deixa
 * de existir no sistema. Esta migration apenas torna a coluna NULLABLE para que
 * inserts que não enviam mais o campo não quebrem (o enum original era NOT NULL
 * sem default). A coluna NÃO é dropada aqui — o drop é a Fase B.
 *
 * Usa SQL cru (MODIFY) porque o schema builder não altera enums de forma
 * confiável entre versões do MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE `liderancas` MODIFY `alinhamento` ENUM('aliado', 'oposicao') NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE `liderancas` MODIFY `alinhamento` ENUM('aliado', 'oposicao') NOT NULL");
    }
};
