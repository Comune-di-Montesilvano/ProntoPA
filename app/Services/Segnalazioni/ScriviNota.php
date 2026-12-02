<?php

namespace App\Services\Segnalazioni;

use App\Models\NotaSegnalazione;
use App\Models\RichiestaInformazioni;
use App\Models\Segnalazione;
use App\Models\User;
use App\Notifications\NotaDaEsternoNotification;
use App\Notifications\NuovaNotaSegnalazione;
use App\Support\Segnalazioni\LetturaScheda;
use Illuminate\Support\Facades\Notification;

/**
 * Scrivere un messaggio su una segnalazione (1.0.25): una sola regola per la scheda web e per il bot
 * Telegram (il mezzo non cambia la sostanza). Decide chi lo legge, lo salva e avvisa subito.
 */
class ScriviNota
{
    /**
     * `$destinazione`: solo per il comune (`comune` | `web` | `ditta`); `$legacy`: i due campi
     * `visibile_web`/`visibile_impresa` di una pagina aperta prima della 1.0.23.
     *
     * @param  array{visibile_web?: mixed, visibile_impresa?: mixed}  $legacy
     */
    public function scrivi(Segnalazione $s, User $autore, string $testo, ?string $destinazione = null, array $legacy = []): NotaSegnalazione
    {
        [$web, $impresa] = $this->visibilita($s, $autore, $destinazione, $legacy);

        $nota = $s->note()->create([
            'testo'            => $testo,
            'id_utente'        => $autore->id,
            'visibile_web'     => $web,
            'visibile_impresa' => $impresa,
        ]);

        $this->avvisa($s, $nota, $autore);

        return $nota;
    }

    /**
     * Solo il comune decide la visibilità: la ditta parla al comune (e ai suoi), il segnalante a chi ha
     * il lavoro, l'operaio lascia note interne.
     *
     * @param  array{visibile_web?: mixed, visibile_impresa?: mixed}  $legacy
     * @return array{0: bool, 1: bool}
     */
    private function visibilita(Segnalazione $s, User $autore, ?string $destinazione, array $legacy): array
    {
        return match (true) {
            $autore->hasRole('impresa')                  => [false, true],
            // 1.0.23: se il lavoro ce l'ha una ditta, il messaggio arriva a lei e lo ritrova nella scheda.
            LetturaScheda::per($autore) === 'segnalante' => [true, Incaricato::eDitta($s)],
            LetturaScheda::per($autore) === 'lavoro'     => [false, false],
            default => match ($destinazione) {
                'comune' => [false, false],
                'web'    => [true, false],
                'ditta'  => [false, Incaricato::dittaAttiva($s)],
                default  => [(bool) ($legacy['visibile_web'] ?? false), (bool) ($legacy['visibile_impresa'] ?? false)],
            },
        };
    }

    /** Avvisi per una nota già salvata (anche quelle di altri flussi, es. scadenza spostata). */
    public function avvisa(Segnalazione $s, NotaSegnalazione $nota, User $autore): void
    {
        $notifica = new NuovaNotaSegnalazione($s, $nota);
        $daSegnalante = LetturaScheda::per($autore) === 'segnalante';

        // La nota di chi ha segnalato la riceve la ditta come messaggio da esterno (sotto), non due volte.
        if ($nota->visibile_impresa && $s->id_appalto && ! $daSegnalante) {
            $appalto = $s->appalto()->with('impresa')->first();
            if ($appalto?->id_impresa) {
                $ditta = User::role('impresa')->where('id_impresa', $appalto->id_impresa)
                    ->where('id', '!=', $autore->id)->get()
                    ->filter(fn (User $u) => $u->attivo !== false);
                if ($ditta->isNotEmpty()) {
                    Notification::send($ditta, $notifica);
                }
            }
        }

        if ($nota->visibile_web && $s->id_utente_segnalazione && (int) $s->id_utente_segnalazione !== $autore->id) {
            User::find($s->id_utente_segnalazione)?->notify($notifica);
        }

        if (LetturaScheda::per($autore) === 'gestore') {
            return;
        }
        // Risposta a una richiesta di informazioni: l'avviso è già partito (RispostaInformazioniNotification).
        if (RichiestaInformazioni::where('id_nota_risposta', $nota->id_nota)->exists()) {
            return;
        }
        $mittente = $autore->hasRole('impresa') ? ($autore->impresa->ragione_sociale ?? $autore->name) : $autore->name;
        $avviso = new NotaDaEsternoNotification($s, $nota, (string) $mittente);

        // 1.0.23: chi ha segnalato scrive a chi ce l'ha in carico adesso; operaio e ditta al gestore
        // che ha assegnato il lavoro (altrimenti al comune).
        if ($daSegnalante) {
            Incaricato::invia($s, $avviso, $autore);

            return;
        }
        $gestore = Incaricato::gestoreDelPassaggio($s);
        $comune = $gestore && $gestore->id !== $autore->id ? collect([$gestore]) : DestinatariComune::per($s, $autore);
        if ($comune->isNotEmpty()) {
            Notification::send($comune, $avviso);
        }
    }
}
