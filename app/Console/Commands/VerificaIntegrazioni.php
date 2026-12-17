<?php

namespace App\Console\Commands;

use App\Services\Admin\ProveIntegrazioni;
use Illuminate\Console\Command;

/**
 * Prova da sola le integrazioni accese, così Stato del sistema non resta «Da verificare» finché
 * qualcuno non preme «Prova» (prima l'esito scadeva dopo 30 minuti).
 */
class VerificaIntegrazioni extends Command
{
    protected $signature = 'integrazioni:verifica';

    protected $description = 'Prova le integrazioni accese (SPID, Telegram, assistente AI, antivirus) e salva l\'esito per Stato del sistema';

    public function handle(ProveIntegrazioni $prove): int
    {
        foreach (ProveIntegrazioni::SLUG as $slug) {
            if (! $prove->accesa($slug)) {
                continue;
            }
            try {
                [$ok, $messaggio] = $prove->provaERegistra($slug);
            } catch (\Throwable $e) {
                // Una prova che esplode è un servizio che non risponde, non un comando fallito.
                $prove->registra($slug, false, 'Verifica automatica non riuscita: '.$e->getMessage());
                $ok = false;
                $messaggio = $e->getMessage();
            }
            $this->line(($ok ? 'ok   ' : 'NO   ').$slug.': '.$messaggio);
        }

        return self::SUCCESS;
    }
}
