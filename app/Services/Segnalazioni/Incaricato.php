<?php

namespace App\Services\Segnalazioni;

use App\Enums\SegnalazioneStato;
use App\Models\Segnalazione;
use App\Models\StoricoStatoSegnalazione;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification as Notifiche;

/**
 * Chi ha la segnalazione in carico in questo momento (1.0.23, principio del committente: un avviso
 * arriva subito a lui). Nuova: i gestori della tipologia (orfana: supervisori). Poi chi ha in mano il
 * lavoro (`DestinatariAssegnatario`: ditta, caposquadra, operaio); se nessuno, il comune
 * (`DestinatariComune`: gestore assegnatario, altrimenti supervisori).
 */
class Incaricato
{
    /** @return array{utenti: Collection<int, User>, email: list<string>} */
    public static function per(Segnalazione $s, ?User $escludi = null): array
    {
        if ($s->statoEnum() === SegnalazioneStato::NUOVA) {
            $utenti = app(DestinatariTipologia::class)->perNuova($s, $escludi);

            return ['utenti' => $utenti, 'email' => []];
        }

        $destinatari = DestinatariAssegnatario::per($s, $escludi, self::statoDelLavoro($s));
        // Chi non ha né email né Telegram non riceverebbe nulla: meglio il comune che nessuno.
        $destinatari['utenti'] = $destinatari['utenti']
            ->filter(fn (User $u) => filled($u->email) || $u->routeNotificationForTelegram())->values();
        if ($destinatari['utenti']->isEmpty() && $destinatari['email'] === []) {
            $destinatari = ['utenti' => DestinatariComune::per($s, $escludi), 'email' => []];
        }

        return $destinatari;
    }

    /**
     * Stato da cui leggere l'assegnatario: in attesa di risposta (11) l'assegnatario non cambia, quindi
     * si guarda a chi è assegnata (ditta, squadra/operaio); negli altri stati quello attuale.
     */
    private static function statoDelLavoro(Segnalazione $s): SegnalazioneStato
    {
        $stato = $s->statoEnum();
        if ($stato !== SegnalazioneStato::ATTESA_RISPOSTA) {
            return $stato;
        }
        if ($s->id_appalto) {
            return SegnalazioneStato::ASSEGNATA_IMPRESA;
        }
        $operatore = $s->id_operatore_assegnato ? User::find($s->id_operatore_assegnato) : null;
        if ($s->id_squadra_assegnata || ($operatore && $operatore->hasRole('operaio'))) {
            return SegnalazioneStato::ASSEGNATA_OPERATORE;
        }

        return $stato;
    }

    /** Il lavoro ce l'ha una ditta attiva (stessa condizione di `DestinatariAssegnatario`). */
    public static function eDitta(Segnalazione $s): bool
    {
        if (! in_array(self::statoDelLavoro($s), [SegnalazioneStato::ASSEGNATA_IMPRESA, SegnalazioneStato::PREVENTIVO_IN_ATTESA], true)) {
            return false;
        }

        return self::dittaAttiva($s);
    }

    /** La segnalazione ha una ditta (appalto) ancora attiva, a prescindere dallo stato. */
    public static function dittaAttiva(Segnalazione $s): bool
    {
        $impresa = $s->id_appalto ? $s->appalto()->with('impresa')->first()?->impresa : null;

        return $impresa !== null && $impresa->attiva !== false;
    }

    /**
     * Gestore (o admin) attivo dell'ultima assegnazione fatta dal comune verso operaio o ditta: lo
     * smistamento del caposquadra (storico 3 scritto da un operaio) non conta.
     */
    public static function gestoreDelPassaggio(Segnalazione $s): ?User
    {
        $ultima = StoricoStatoSegnalazione::where('id_segnalazione', $s->id_segnalazione)
            ->whereIn('id_stato_segnalazione', [SegnalazioneStato::ASSEGNATA_OPERATORE->value, SegnalazioneStato::ASSEGNATA_IMPRESA->value])
            ->whereIn('id_utente', User::role(['gestore', 'admin'])->select('users.id'))
            ->orderByDesc('data_registrazione')->orderByDesc('id')
            ->first();
        $gestore = $ultima ? User::find($ultima->id_utente) : null;

        return $gestore && $gestore->attivo !== false ? $gestore : null;
    }

    /** Manda la notifica all'incaricato: utenti e, per le ditte, l'email aziendale. */
    public static function invia(Segnalazione $s, Notification $notifica, ?User $escludi = null): void
    {
        self::inviaA(self::per($s, $escludi), $notifica);
    }

    /** @param  array{utenti: Collection<int, User>, email: list<string>}  $destinatari */
    public static function inviaA(array $destinatari, Notification $notifica): void
    {
        if ($destinatari['utenti']->isNotEmpty()) {
            Notifiche::send($destinatari['utenti'], $notifica);
        }
        foreach ($destinatari['email'] as $email) {
            Notifiche::route('mail', $email)->notify($notifica);
        }
    }
}
