<?php

namespace App\Http\Controllers;

use App\Models\Segnalazione;
use App\Models\StoricoStatoSegnalazione;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OperaioDashboardController extends Controller
{
    public function index(Request $request): View
    {
        $user = auth()->user();
        $tab  = $request->get('tab', 'assegnate');

        $segnalazioni = match ($tab) {
            'chiuse' => Segnalazione::where('id_operatore_assegnato', $user->id)
                ->whereNotNull('data_chiusura')
                ->whereDate('data_chiusura', '>=', now()->subMonth())
                ->with(['tipologia', 'plesso'])
                ->orderByDesc('data_chiusura')
                ->paginate(15),
            'squadra' => Segnalazione::whereIn(
                    'id_squadra_assegnata',
                    $user->squadreGuidate()->pluck('id_squadra')
                )
                ->aperte()
                ->with(['tipologia', 'plesso', 'operatore'])
                ->ordinaUrgenti()
                ->paginate(15),
            // 1.0.33: quelle aperte da lui, chiunque ci lavori.
            'segnalate' => Segnalazione::where('id_utente_segnalazione', $user->id)
                ->aperte()
                ->with(['tipologia', 'plesso'])
                ->orderByDesc('data_segnalazione')
                ->paginate(15),
            default => Segnalazione::where('id_operatore_assegnato', $user->id)
                ->aperte()
                ->with(['tipologia', 'plesso'])
                ->ordinaUrgenti()
                ->paginate(15),
        };

        $kpi = $this->calcolaKpi($user->id);

        return view('operaio.dashboard', compact('segnalazioni', 'tab', 'kpi'));
    }

    public function smista(Request $request, Segnalazione $segnalazione): RedirectResponse
    {
        $user = auth()->user();
        $servizio = app(\App\Services\Segnalazioni\SmistaSquadra::class);

        $squadra = $servizio->squadraDiCapo($segnalazione, $user);
        abort_unless($squadra !== null, 403);

        $data = $request->validate([
            'id_membro' => ['required', 'integer', 'exists:users,id'],
        ]);

        $servizio->smista($segnalazione, $squadra, $user, (int) $data['id_membro']);

        return back()->with('success', 'Lavoro smistato al membro della squadra.');
    }

    public function mappa(): JsonResponse
    {
        $user = auth()->user();

        $punti = Segnalazione::where('id_operatore_assegnato', $user->id)
            ->aperte()
            ->with(['tipologia', 'stato', 'plesso'])
            ->get()
            ->filter(fn ($s) => $s->posizione() !== null)
            ->values()
            ->map(fn ($s) => [
                'id'        => $s->id_segnalazione,
                'lat'       => $s->posizione()['lat'],
                'lng'       => $s->posizione()['lng'],
                'titolo'    => $s->tipologia?->descrizione ?? 'Segnalazione',
                'priorita'  => $s->label_priorita,
                'stato'     => $s->stato?->descrizione,
                'url'       => route('segnalazioni.show', $s->id_segnalazione),
            ]);

        return response()->json($punti);
    }

    public function statistiche(): View
    {
        $user = auth()->user();

        $perMese = Segnalazione::where('id_operatore_assegnato', $user->id)
            ->whereNotNull('data_chiusura')
            ->where('data_chiusura', '>=', now()->subMonths(6))
            ->selectRaw("DATE_FORMAT(data_chiusura, '%Y-%m') as mese, COUNT(*) as totale")
            ->groupBy('mese')
            ->orderBy('mese')
            ->get();

        $perTipologia = Segnalazione::where('id_operatore_assegnato', $user->id)
            ->whereNotNull('data_chiusura')
            ->with('tipologia')
            ->selectRaw('id_tipologia_segnalazione, COUNT(*) as totale')
            ->groupBy('id_tipologia_segnalazione')
            ->orderByDesc('totale')
            ->limit(8)
            ->get();

        $tempoMedio = Segnalazione::where('id_operatore_assegnato', $user->id)
            ->whereNotNull('data_chiusura')
            ->selectRaw('AVG(TIMESTAMPDIFF(HOUR, data_segnalazione, data_chiusura) / 24) as giorni_medi')
            ->value('giorni_medi');

        $kpi = $this->calcolaKpi($user->id);

        return view('operaio.statistiche', compact('perMese', 'perTipologia', 'tempoMedio', 'kpi'));
    }

    private function calcolaKpi(int $userId): array
    {
        return [
            'aperte'         => Segnalazione::where('id_operatore_assegnato', $userId)->aperte()->count(),
            'chiuse_mese'    => Segnalazione::where('id_operatore_assegnato', $userId)
                                    ->whereNotNull('data_chiusura')
                                    ->whereDate('data_chiusura', '>=', now()->startOfMonth())
                                    ->count(),
            'tempo_medio_gg' => $this->giorniMediChiusura($userId),
        ];
    }

    /** Giorni medi tra segnalazione e chiusura, calcolati in PHP (TIMESTAMPDIFF non è portabile). */
    private function giorniMediChiusura(int $userId): int
    {
        $durate = Segnalazione::where('id_operatore_assegnato', $userId)
            ->whereNotNull('data_chiusura')
            ->get(['data_segnalazione', 'data_chiusura'])
            ->map(fn (Segnalazione $s) => $s->data_segnalazione?->diffInHours($s->data_chiusura) / 24);

        return (int) round($durate->avg() ?? 0);
    }
}
