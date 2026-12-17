<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Dropar o índice (não a FK, que não foi criada)
        DB::statement('ALTER TABLE noticias DROP INDEX noticias_radar_fonte_id_foreign');
        // Modificar a coluna para NULL
        DB::statement('ALTER TABLE noticias MODIFY COLUMN radar_fonte_id BIGINT UNSIGNED NULL');
        // Criar a FK com ON DELETE SET NULL
        DB::statement('ALTER TABLE noticias ADD CONSTRAINT noticias_radar_fonte_id_foreign FOREIGN KEY (radar_fonte_id) REFERENCES radar_fontes(id) ON DELETE SET NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE noticias DROP FOREIGN KEY noticias_radar_fonte_id_foreign');
        DB::statement('ALTER TABLE noticias MODIFY COLUMN radar_fonte_id BIGINT UNSIGNED NOT NULL');
        // Recriar apenas o índice (a FK CASCADE original nunca foi criada)
        DB::statement('ALTER TABLE noticias ADD KEY noticias_radar_fonte_id_foreign (radar_fonte_id)');
    }
};
