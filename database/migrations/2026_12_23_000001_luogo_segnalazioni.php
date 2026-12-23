<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 1.0.33: segnalazioni fuori dagli edifici censiti (id_plesso = 0), con posizione propria. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('segnalazioni', function (Blueprint $table) {
            $table->decimal('luogo_lat', 10, 7)->nullable();
            $table->decimal('luogo_lng', 10, 7)->nullable();
            $table->string('luogo', 200)->nullable();
            $table->index(['luogo_lat', 'luogo_lng'], 'segnalazioni_luogo_index');
        });
    }

    public function down(): void
    {
        Schema::table('segnalazioni', function (Blueprint $table) {
            $table->dropIndex('segnalazioni_luogo_index');
            $table->dropColumn(['luogo_lat', 'luogo_lng', 'luogo']);
        });
    }
};
