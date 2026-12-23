<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Plesso;
use App\Services\UtenzePa\AbbinaSedi;
use App\Services\UtenzePa\UtenzePa;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Sedi ↔ immobili di UtenzePA, tutte in una pagina (1.0.34). */
class AbbinaUtenzePaController extends Controller
{
    public function index(UtenzePa $utenzePa, AbbinaSedi $abbina): View
    {
        $sedi = Plesso::with('istituto')->whereHas('istituto', fn ($q) => $q->where('attivo', true))->get()
            ->sortBy([['istituto.descrizione', 'asc'], ['nome', 'asc']])->values();
        $immobili = $utenzePa->cerca(['type' => 'asset', 'limit' => 5000]);

        return view('admin.enti.utenzepa', [
            'sedi' => $sedi,
            'configurato' => $utenzePa->configurato(),
            'raggiungibile' => $immobili !== null,
            'proposte' => $immobili === null ? [] : $abbina->proponi($sedi, $immobili),
        ]);
    }

    public function update(Request $request, UtenzePa $utenzePa): RedirectResponse
    {
        $data = $request->validate(['sedi' => ['required', 'array'], 'sedi.*' => ['nullable', 'integer', 'min:1']]);
        $immobili = $utenzePa->cerca(['type' => 'asset', 'limit' => 5000]);
        if ($immobili === null) {
            return back()->with('error', 'UtenzePA non risponde: abbinamenti non salvati, riprova.');
        }
        $nomi = array_column($immobili, 'nome', 'id');

        DB::transaction(function () use ($data, $nomi) {
            foreach (Plesso::whereKey(array_keys($data['sedi']))->get() as $sede) {
                $id = $data['sedi'][$sede->id_plesso] ? (int) $data['sedi'][$sede->id_plesso] : null;
                // Immobile non più in elenco (dismesso): vale solo se era già l'abbinamento salvato.
                if ($id !== null && ! isset($nomi[$id]) && $id !== $sede->utenzepa_id) {
                    continue;
                }
                $sede->update(['utenzepa_id' => $id, 'utenzepa_nome' => $id === null ? null : ($nomi[$id] ?? $sede->utenzepa_nome)]);
            }
        });

        return back()->with('success', 'Abbinamenti salvati: '.Plesso::whereNotNull('utenzepa_id')->count().' sedi abbinate a un immobile.');
    }
}
