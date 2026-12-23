<?php

namespace App\Services\Segnalazioni;

use App\Enums\SegnalazioneStato;
use App\Models\Azione;
use App\Models\Segnalazione;
use App\Models\Squadra;
use App\Models\StoricoStatoSegnalazione;
use App\Models\User;
use App\Notifications\OperatoreAssegnatoNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** 1.0.33: l'operaio che ha il lavoro lo passa a un collega (scheda web e bot Telegram). */
class PassaCollega
{
    /** @return Collection<int, User> operai attivi a cui si può passare il lavoro */
    public function colleghi(Segnalazione $s, User $chi): Collection
    {
        return User::role('operaio')
            ->where(fn ($q) => $q->whereNull('attivo')->orWhere('attivo', true))
            ->whereNotIn('id', array_filter([(int) $chi->id, (int) $s->id_operatore_assegnato]))
            ->orderBy('name')
            ->get();
    }

    /** @throws ValidationException se il collega non è valido o il lavoro nel frattempo è cambiato di mano */
    public function passa(Segnalazione $s, User $chi, int $idCollega, ?string $nota = null): User
    {
        $collega = $this->colleghi($s, $chi)->firstWhere('id', $idCollega);
        if (! $collega instanceof User) {
            throw ValidationException::withMessages(['id_collega' => 'Scegli un collega in elenco.']);
        }
        $nota = trim((string) $nota);

        DB::transaction(function () use ($s, $chi, $collega, $nota) {
            $attuale = Segnalazione::whereKey($s->id_segnalazione)->lockForUpdate()->firstOrFail();
            if ($attuale->isChiusa() || $attuale->statoEnum() !== SegnalazioneStato::ASSEGNATA_OPERATORE
                || (int) $attuale->id_operatore_assegnato !== (int) $s->id_operatore_assegnato
                || (int) $attuale->id_squadra_assegnata !== (int) $s->id_squadra_assegnata) {
                throw ValidationException::withMessages(['id_collega' => 'Il lavoro nel frattempo è cambiato: riapri la scheda.']);
            }

            // La squadra resta solo se il collega ne fa parte.
            $squadra = $attuale->id_squadra_assegnata ? Squadra::find($attuale->id_squadra_assegnata) : null;
            $restaSquadra = $squadra !== null && $squadra->membri()->where('users.id', $collega->id)->exists();

            $s->update([
                'id_operatore_assegnato' => $collega->id,
                'id_squadra_assegnata' => $restaSquadra ? $squadra->id_squadra : null,
            ]);

            StoricoStatoSegnalazione::create([
                'id_segnalazione' => $s->id_segnalazione,
                'id_stato_segnalazione' => SegnalazioneStato::ASSEGNATA_OPERATORE->value,
                'id_utente' => $chi->id,
                'id_utente_collegato' => $collega->id,
                'id_appalto' => 0,
            ]);

            if ($nota !== '') {
                $s->note()->create([
                    'testo' => $nota,
                    'id_utente' => $chi->id,
                    'visibile_web' => false,
                    'visibile_impresa' => false,
                ]);
            }
        });

        $collega->notify(new OperatoreAssegnatoNotification(
            $s->fresh() ?? $s,
            Azione::where('codice', 'assegna_operatore')->firstOrFail(),
            $chi,
            $nota !== '' ? $nota : null,
        ));

        return $collega;
    }
}
