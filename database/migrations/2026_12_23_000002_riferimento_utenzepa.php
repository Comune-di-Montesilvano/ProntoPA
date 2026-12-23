<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 1.0.34: riferimento a immobili e impianti di UtenzePA (solo id e nome, l'anagrafe resta là). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('segnalazioni', function (Blueprint $table) {
            $table->string('utenzepa_tipo', 10)->nullable();
            $table->unsignedInteger('utenzepa_id')->nullable();
            $table->string('utenzepa_nome', 255)->nullable();
            $table->index(['utenzepa_tipo', 'utenzepa_id'], 'segnalazioni_utenzepa_index');
        });
        Schema::table('plessi', function (Blueprint $table) {
            $table->unsignedInteger('utenzepa_id')->nullable()->index('plessi_utenzepa_index');
            $table->string('utenzepa_nome', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('segnalazioni', function (Blueprint $table) {
            $table->dropIndex('segnalazioni_utenzepa_index');
            $table->dropColumn(['utenzepa_tipo', 'utenzepa_id', 'utenzepa_nome']);
        });
        Schema::table('plessi', function (Blueprint $table) {
            $table->dropIndex('plessi_utenzepa_index');
            $table->dropColumn(['utenzepa_id', 'utenzepa_nome']);
        });
    }
};
