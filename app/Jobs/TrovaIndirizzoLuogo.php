<?php

namespace App\Jobs;

use App\Models\Segnalazione;
use App\Services\Sedi\Geocoding;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** 1.0.33: dà un nome (via) al punto di una segnalazione fuori dagli edifici. Senza risposta restano le coordinate. */
class TrovaIndirizzoLuogo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $idSegnalazione) {}

    public function handle(Geocoding $geocoding): void
    {
        $s = Segnalazione::find($this->idSegnalazione);
        if ($s === null || ! $s->isFuoriSede() || filled($s->luogo)) {
            return;
        }

        $indirizzo = $geocoding->indirizzoDi((float) $s->luogo_lat, (float) $s->luogo_lng);
        if ($indirizzo !== null) {
            $s->update(['luogo' => $indirizzo]);
        }
    }
}
