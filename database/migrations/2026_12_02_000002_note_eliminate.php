<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 1.0.23: una nota si può eliminare; resta la traccia (chi e quando) per il comune, senza testo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('note_segnalazioni', function (Blueprint $table) {
            $table->dateTime('eliminata_at')->nullable();
            $table->unsignedBigInteger('eliminata_da')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('note_segnalazioni', function (Blueprint $table) {
            $table->dropColumn(['eliminata_at', 'eliminata_da']);
        });
    }
};
