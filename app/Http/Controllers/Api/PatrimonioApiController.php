<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Segnalazione;
use Illuminate\Http\JsonResponse;

/** Per UtenzePA (1.0.34): quante segnalazioni aperte su un immobile o un impianto. I dettagli restano qui. */
class PatrimonioApiController extends Controller
{
    public function segnalazioniAperte(string $tipo, int $id): JsonResponse
    {
        $tipologie = Segnalazione::aperte()->suUtenzePa($tipo, $id)
            ->with('tipologia')->get(['id_segnalazione', 'id_tipologia_segnalazione'])
            ->groupBy(fn (Segnalazione $s) => $s->tipologia?->nomeLeggibile() ?? 'Senza tipologia')
            ->map->count()->sortDesc();

        return response()->json([
            'aperte' => $tipologie->sum(),
            'url' => route('gestione.dashboard', ['patrimonio' => "{$tipo}-{$id}"]),
            'tipologie' => $tipologie->map(fn (int $n, string $nome) => ['nome' => $nome, 'aperte' => $n])->values(),
        ]);
    }
}
