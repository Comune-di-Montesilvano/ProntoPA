<?php

namespace App\Policies;

use App\Enums\SegnalazioneStato;
use App\Models\Segnalazione;
use App\Models\Squadra;
use App\Models\User;
use App\Services\Sla\CalendarioUfficio;
use Illuminate\Support\Carbon;

class SegnalazionePolicy
{
    /**
     * Admin e gestori supervisori vedono tutte le segnalazioni.
     * Gestori non supervisori vedono solo quelle assegnate a loro.
     * Segnalatori vedono solo le proprie.
     * Imprese vedono solo quelle assegnate alla propria impresa (via appalto).
     */
    public function viewAny(User $user): bool
    {
        return true; // filtro applicato nel model scope
    }

    /**
     * Una sola regola: si apre ciò che si vede in elenco (Segnalazione::scopeVisibileA).
     */
    public function view(User $user, Segnalazione $segnalazione): bool
    {
        if ($user->isAdmin() || $user->hasRole('admin')) {
            return true;
        }

        return Segnalazione::visibileA($user)->whereKey($segnalazione->getKey())->exists();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin()
            || $user->isGestore()
            || $user->hasRole('admin')
            || $user->hasRole('gestore')
            || $user->hasAnyRole(['segnalatore', 'operaio']);
    }

    /** 1.0.33: strada o altro luogo fuori dagli edifici. Solo gestori, supervisori, operai e admin. */
    public function createFuoriSede(User $user): bool
    {
        return $user->isAdmin() || $user->isGestore() || $user->hasAnyRole(['admin', 'gestore', 'operaio']);
    }

    public function update(User $user, Segnalazione $segnalazione): bool
    {
        if ($user->isAdmin() || $user->hasRole('admin')) {
            return true;
        }

        if ($user->isGestore() || $user->hasRole('gestore')) {
            return $user->isSupervisore()
                || $segnalazione->id_operatore_assegnato === $user->id
                || $user->copreTipologia((int) $segnalazione->id_tipologia_segnalazione ?: null);
        }

        if ($user->hasRole('impresa')) {
            return $segnalazione->appalto?->id_impresa === $user->id_impresa;
        }

        return false;
    }

    /**
     * Priorità e urgenza le decide il comune (admin o gestore che può gestirla),
     * non chi segnala né chi esegue il lavoro.
     */
    public function modificaPriorita(User $user, Segnalazione $segnalazione): bool
    {
        if (! ($user->isAdmin() || $user->hasRole('admin') || $user->isGestore() || $user->hasRole('gestore'))) {
            return false;
        }

        return $this->update($user, $segnalazione);
    }

    /** Ditta o operaio assegnati comunicano la fine dei lavori: chiude, salvo ditta con preventivo (verifica del comune). */
    public function comunicaFineLavori(User $user, Segnalazione $segnalazione): bool
    {
        if ($segnalazione->isChiusa() || ! in_array($segnalazione->statoEnum(), [
            SegnalazioneStato::ASSEGNATA_OPERATORE, SegnalazioneStato::ASSEGNATA_IMPRESA,
        ], true)) {
            return false;
        }

        if ($user->hasRole('impresa')) {
            return $user->id_impresa !== null && $segnalazione->appalto?->id_impresa === $user->id_impresa;
        }

        // Solo chi ha il lavoro: l'operaio vede anche quello che ha segnalato lui (1.0.33).
        return $user->hasRole('operaio')
            && Segnalazione::lavoroDi($user)->whereKey($segnalazione->getKey())->exists();
    }

    /** Chi ha il lavoro (operaio assegnato, caposquadra, ditta) lo rimanda al comune. */
    /** Chiedere informazioni a chi ha segnalato (1.0.2): comune, stati 1–4, una richiesta alla volta, autore che può rispondere. */
    public function chiediInformazioni(User $user, Segnalazione $segnalazione): bool
    {
        if (\App\Support\Segnalazioni\LetturaScheda::per($user) !== 'gestore' || ! $this->update($user, $segnalazione)) {
            return false;
        }
        if ($segnalazione->isChiusa() || ! in_array($segnalazione->statoEnum(), [
            SegnalazioneStato::NUOVA, SegnalazioneStato::IN_CARICO, SegnalazioneStato::ASSEGNATA_OPERATORE, SegnalazioneStato::ASSEGNATA_IMPRESA,
        ], true)) {
            return false;
        }
        if ($segnalazione->richiestaAperta()->exists()) {
            return false;
        }

        return self::autorePuoRispondere($segnalazione);
    }

    /** Chi ha segnalato può rispondere da qui: persona vera (SPID o dominio), attiva, con email. */
    public static function autorePuoRispondere(Segnalazione $segnalazione): bool
    {
        $autore = User::find((int) $segnalazione->id_utente_segnalazione);

        // Solo chi legge come segnalante può rispondere (un gestore che ha aperto da telefono no).
        return $autore !== null && in_array($autore->auth_source, ['spid', 'ldap'], true)
            && $autore->attivo !== false && trim((string) $autore->email) !== ''
            && \App\Support\Segnalazioni\LetturaScheda::per($autore) === 'segnalante';
    }

    public function ritiraInformazioni(User $user, Segnalazione $segnalazione): bool
    {
        return \App\Support\Segnalazioni\LetturaScheda::per($user) === 'gestore'
            && $this->update($user, $segnalazione)
            && $segnalazione->richiestaAperta()->exists();
    }

    public function rimanda(User $user, Segnalazione $segnalazione): bool
    {
        if ($segnalazione->isChiusa() || ! in_array($segnalazione->statoEnum(), [
            SegnalazioneStato::ASSEGNATA_OPERATORE, SegnalazioneStato::ASSEGNATA_IMPRESA, SegnalazioneStato::PREVENTIVO_IN_ATTESA,
        ], true)) {
            return false;
        }

        if ($user->hasRole('impresa')) {
            return $user->id_impresa !== null && $segnalazione->id_appalto && $segnalazione->appalto?->id_impresa === $user->id_impresa;
        }

        if (! $user->hasRole('operaio')) {
            return false;
        }

        if ((int) $segnalazione->id_operatore_assegnato === $user->id) {
            return true;
        }

        // Della squadra decide solo il caposquadra, non ogni membro.
        return $segnalazione->id_squadra_assegnata
            && Squadra::whereKey($segnalazione->id_squadra_assegnata)->where('id_caposquadra', $user->id)->exists();
    }

    /** 1.0.33: l'operaio che ha il lavoro (o il caposquadra) lo passa a un collega. */
    public function passa(User $user, Segnalazione $segnalazione): bool
    {
        return $user->hasRole('operaio')
            && $segnalazione->statoEnum() === SegnalazioneStato::ASSEGNATA_OPERATORE
            && $this->rimanda($user, $segnalazione);
    }

    /** Il comune sollecita chi ha il lavoro. */
    public function sollecita(User $user, Segnalazione $segnalazione): bool
    {
        return ! $segnalazione->isChiusa()
            && in_array($segnalazione->statoEnum(), [
                SegnalazioneStato::ASSEGNATA_OPERATORE, SegnalazioneStato::ASSEGNATA_IMPRESA, SegnalazioneStato::PREVENTIVO_IN_ATTESA,
            ], true)
            && $this->modificaPriorita($user, $segnalazione);
    }

    /**
     * Dal form di nuova segnalazione: chi la vede ed è ancora aperta può sollecitarla o
     * aggiungere informazioni invece di aprirne un'altra (nessun limite di tempo: stava
     * per aprirne una nuova, fermarlo sarebbe peggio).
     */
    public function aggiornaDalForm(User $user, Segnalazione $segnalazione): bool
    {
        if ($segnalazione->isChiusa()) {
            return false;
        }

        // Buca già segnalata da un altro (1.0.33): chi può segnalare in strada scrive lì anche se non la vedeva.
        return $this->view($user, $segnalazione)
            || ($segnalazione->isFuoriSede() && ! $segnalazione->flag_riservata && $this->createFuoriSede($user));
    }

    /**
     * Chi ha aperto la segnalazione sollecita se è in ritardo o ferma (avviso di inattività),
     * al massimo una volta ogni 3 giorni lavorativi. Le sospese le ha fermate il comune.
     */
    public function sollecitaComeSegnalante(User $user, Segnalazione $segnalazione): bool
    {
        if ($segnalazione->isChiusa()
            || $user->id !== $segnalazione->id_utente_segnalazione
            || $segnalazione->statoEnum() === SegnalazioneStato::SOSPESA
            || ! ($segnalazione->data_scadenza_sla instanceof \DateTimeInterface && $segnalazione->data_scadenza_sla < now()
                || $segnalazione->avviso_inattivita_at)
        ) {
            return false;
        }

        $ultimo = $segnalazione->note()
            ->where('id_utente', $user->id)
            ->where('testo', 'like', 'Sollecito%')
            ->max('data');
        if (! $ultimo) {
            return true;
        }
        $prossimo = CalendarioUfficio::daImpostazioni()->aggiungiGiorniLavorativi(Carbon::parse($ultimo), 3);

        return $prossimo === null || $prossimo->isPast();
    }

    /** Il comune accorpa una segnalazione aperta a un'altra già esistente. */
    public function accorpa(User $user, Segnalazione $segnalazione): bool
    {
        return ! $segnalazione->isChiusa() && $this->modificaPriorita($user, $segnalazione);
    }

    public function delete(User $user, Segnalazione $segnalazione): bool
    {
        return $user->isAdmin() || $user->hasRole('admin');
    }

    /**
     * Può eliminare un allegato:
     * - admin sempre
     * - gestore supervisore sempre
     * - gestore assegnato a quella segnalazione
     * - segnalatore che ha creato la segnalazione
     */
    /**
     * Può aderire a una segnalazione:
     * - admin e gestori sempre
     * - segnalatori: se è la propria OPPURE la segnalazione non è riservata
     * - imprese: no (non pertinente)
     */
    public function adhere(User $user, Segnalazione $segnalazione): bool
    {
        if ($user->isAdmin() || $user->hasRole('admin')) {
            return true;
        }

        if ($user->isGestore() || $user->hasRole('gestore')) {
            return true;
        }

        if ($user->hasRole('segnalatore')) {
            return $segnalazione->id_utente_segnalazione === $user->id
                || ! $segnalazione->flag_riservata;
        }

        return false;
    }

    /** 1.0.23: chi l'ha scritta, un admin o un supervisore; solo messaggi di persone (`eliminabile`). */
    public function eliminaNota(User $user, Segnalazione $segnalazione, \App\Models\NotaSegnalazione $nota): bool
    {
        if (! $nota->eliminabile() || (int) $nota->id_segnalazione !== (int) $segnalazione->id_segnalazione) {
            return false;
        }
        $puo = (int) $nota->id_utente === $user->id
            || $user->isAdmin() || $user->hasRole('admin')
            || ($user->hasRole('gestore') && $user->supervisore_segnalazioni);

        return $puo && $this->view($user, $segnalazione);
    }

    public function deleteAllegato(User $user, Segnalazione $segnalazione): bool
    {
        if ($user->isAdmin() || $user->hasRole('admin')) {
            return true;
        }

        if ($user->isGestore() || $user->hasRole('gestore')) {
            return $user->isSupervisore()
                || $segnalazione->id_operatore_assegnato === $user->id;
        }

        if ($user->hasRole('segnalatore')) {
            return $segnalazione->id_utente_segnalazione === $user->id;
        }

        return false;
    }
}
