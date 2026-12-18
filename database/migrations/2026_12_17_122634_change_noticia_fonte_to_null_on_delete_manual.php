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
        // Dropar a FK existente (ON DELETE CASCADE)
        DB::statement('ALTER TABLE noticias DROP FOREIGN KEY noticias_radar_fonte_id_foreign');
        // Tornar a coluna nullable
        DB::statement('ALTER TABLE noticias MODIFY COLUMN radar_fonte_id BIGINT UNSIGNED NULL');
        // Recriar a FK com ON DELETE SET NULL
        DB::statement('ALTER TABLE noticias ADD CONSTRAINT noticias_radar_fonte_id_foreign FOREIGN KEY (radar_fonte_id) REFERENCES radar_fontes(id) ON DELETE SET NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE noticias DROP FOREIGN KEY noticias_radar_fonte_id_foreign');
        DB::statement('ALTER TABLE noticias MODIFY COLUMN radar_fonte_id BIGINT UNSIGNED NOT NULL');
        DB::statement('ALTER TABLE noticias ADD CONSTRAINT noticias_radar_fonte_id_foreign FOREIGN KEY (radar_fonte_id) REFERENCES radar_fontes(id) ON DELETE CASCADE');
    }
};
