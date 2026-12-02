<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 1.0.23 (decisione del committente, sovrascrive i valori): il lavoro in corso parte subito, in riepilogo
 * restano nuove (ogni 2 ore), esiti, scadenze e inattività (due volte al giorno). Il ritmo «ogni ora»
 * sparisce: le righe già in attesa con quel ritmo passano a «ogni 2 ore».
 */
return new class extends Migration
{
    private const NUOVI = [
        'avvisi_ritmo_nuove'      => 'due_ore',
        'avvisi_ritmo_esiti'      => 'due_volte',
        'avvisi_ritmo_scadenze'   => 'due_volte',
        'avvisi_ritmo_inattivita' => 'due_volte',
    ];

    private const TOLTE = ['avvisi_ritmo_assegnazioni', 'avvisi_ritmo_solleciti', 'avvisi_ritmo_richieste', 'avvisi_ritmo_lavoro'];

    public function up(): void
    {
        foreach (self::NUOVI as $chiave => $valore) {
            DB::table('impostazioni')->where('chiave', $chiave)->update(['valore' => $valore, 'updated_at' => now()]);
        }
        DB::table('impostazioni')->whereIn('chiave', self::TOLTE)->delete();

        foreach ([...array_keys(self::NUOVI), ...self::TOLTE] as $chiave) {
            Cache::forget("impostazione:$chiave");
        }

        DB::table('avvisi_in_attesa')->where('ritmo', 'ora')->update(['ritmo' => 'due_ore']);
    }

    public function down(): void
    {
        // Senza ritorno: i valori di prima non sono conservati (all'avvio il seeder ricrea solo le chiavi mancanti).
    }
};
