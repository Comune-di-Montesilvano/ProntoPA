<?php

namespace App\Http\Controllers;

use App\Enums\SegnalazioneStato;
use App\Models\Appalto;
use App\Models\Impostazione;
use App\Models\Plesso;
use App\Models\Segnalazione;
use App\Models\Squadra;
use App\Models\TipologiaSegnalazione;
use App\Models\User;
use App\Support\Segnalazioni\GruppiElenco;
use App\Support\Segnalazioni\PaginaPerGruppi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\View\View;

class GestioneController extends Controller
{
    private const TAB_LABELS = [
        'nuove' => 'Nuove', 'aperte' => 'Aperte', 'in_carico' => 'In carico',
        'in_gestione' => 'In gestione', 'evidenza' => 'In evidenza', 'chiuse' => 'Chiuse',
    ];

    private const ORDINI = ['urgenti', 'recenti', 'vecchie'];

    /** Raggruppato: pagine più lunghe, sennò un gruppo grande resta da solo (committente, 1.0.4). */
    private const RIGHE_PER_PAGINA_GRUPPI = 100;

    private const FILTRI_RAPIDI = ['scadute', 'entro24h', 'sollecitate', 'ricorrenti'];

    private const STATI_IN_CARICO = [SegnalazioneStato::IN_CARICO, SegnalazioneStato::SOSPESA];

    private const STATI_IN_GESTIONE = [
        SegnalazioneStato::ASSEGNATA_OPERATORE, SegnalazioneStato::ASSEGNATA_IMPRESA, SegnalazioneStato::PREVENTIVO_IN_ATTESA,
    ];

    /**
     * Dashboard gestione con tab + ricerca
     */
    public function index(Request $request): View
    {
        $user = auth()->user();
        $tab  = $request->get('tab', 'aperte');
        $q    = trim($request->get('q', ''));
        $idTipologia      = $request->get('id_tipologia');
        $idOperatore      = $request->get('id_operatore');
        $dataDa           = $request->get('data_da');
        $dataA            = $request->get('data_a');
        $livelloPriorita  = $request->get('livello_priorita');
        $ordine = in_array($request->get('ordine'), self::ORDINI, true) ? $request->get('ordine') : 'urgenti';
        $filtro = in_array($request->get('filtro'), self::FILTRI_RAPIDI, true) ? $request->get('filtro') : null;

        // Raggruppa per (1.0.4): pagine fatte di gruppi di primo livello interi, conteggi sull'intero filtro.
        // 1.0.5: predefinito sede poi tipologia; la scelta resta all'utente (users.gruppo_elenco).
        $gruppo = $this->gruppoScelto($request, $user);
        $request->merge(['gruppo' => $gruppo]);
        $righe = null;
        if ($gruppo === '') {
            $segnalazioni = $this->elencoFiltrato($request)
                ->with(['tipologia', 'operatore', 'plesso', 'squadraAssegnata', 'appalto.impresa'])
                ->conVolteSegnalata()
                ->paginate(30);
        } else {
            [$segnalazioni, $righe] = $this->paginaRaggruppata($request, $gruppo);
        }

        // Conteggi (senza filtro ricerca per non distorcere i badge)
        $baseCount = Segnalazione::visibileA($user);
        $conteggi  = [
            'nuove'       => (clone $baseCount)->where('id_stato_segnalazione', SegnalazioneStato::NUOVA->value)->count(),
            'evidenza'    => (clone $baseCount)->inEvidenza()->count(),
            'in_carico'   => (clone $baseCount)->aperte()->whereIn('id_stato_segnalazione', self::valori(self::STATI_IN_CARICO))->count(),
            'in_gestione' => (clone $baseCount)->aperte()->whereIn('id_stato_segnalazione', self::valori(self::STATI_IN_GESTIONE))->count(),
            'aperte'      => (clone $baseCount)->aperte()->count(),
            'chiuse'      => (clone $baseCount)->whereNotNull('data_chiusura')->count(),
            // "Da guardare": stessi criteri dei filtri rapidi
            'scadute'     => self::filtroRapido(clone $baseCount, 'scadute')->count(),
            'entro24h'    => self::filtroRapido(clone $baseCount, 'entro24h')->count(),
        ];

        $tipologie        = TipologiaSegnalazione::orderBy('descrizione')->get();
        $operatori        = User::where(function ($q) {
                                $q->where('gestore_segnalazioni', true)
                                  ->orWhere('amministratore', true);
                            })->orderBy('name')->get();

        $workflow = app(\App\Services\SegnalazioneWorkflowService::class);
        $azioniRapidePerSegnalazione = $segnalazioni->getCollection()
            ->mapWithKeys(fn ($s) => [
                $s->id_segnalazione => $workflow->getAzioniRapide($s, $user),
            ]);

        $filtri = $this->parametriFiltro($request);
        $nomePatrimonio = null;
        if ($patrimonio = self::patrimonio($request)) {
            [$tipo, $id] = $patrimonio;
            $nomePatrimonio = Segnalazione::where('utenzepa_tipo', $tipo)->where('utenzepa_id', $id)->value('utenzepa_nome')
                ?? ($tipo === 'asset' ? Plesso::where('utenzepa_id', $id)->value('utenzepa_nome') : null)
                ?? \App\Services\UtenzePa\UtenzePa::TIPI[$tipo]." {$id} di UtenzePA";
        }

        // Pannelli delle azioni multiple: stessi elenchi del pannello Assegna della scheda.
        $operatoriAssegnabili = User::assegnabili()->orderBy('name')->get();
        $squadre = Impostazione::get('squadre_enabled', false)
            ? Squadra::where('attiva', true)->orderBy('nome')->get()
            : collect();
        $appaltiValidi = Appalto::where('valido', true)->with(['impresa', 'tipologie'])->orderBy('descrizione')->get();

        return view('gestione.dashboard', compact(
            'segnalazioni', 'tab', 'conteggi',
            'q', 'idTipologia',
            'idOperatore', 'dataDa', 'dataA', 'livelloPriorita',
            'ordine', 'filtro', 'tipologie', 'operatori', 'gruppo', 'righe',
            'azioniRapidePerSegnalazione', 'filtri', 'operatoriAssegnabili', 'squadre', 'appaltiValidi', 'nomePatrimonio'
        ));
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $segnalazioni = $this->elencoFiltrato($request)
            ->with(['tipologia', 'plesso', 'operatore', 'appalto.impresa'])
            ->get();

        $filename = 'segnalazioni-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($segnalazioni) {
            $handle = fopen('php://output', 'w');
            fputs($handle, "\xEF\xBB\xBF"); // BOM UTF-8 per Excel
            fputcsv($handle, [
                'ID', 'Data', 'Tipologia', 'Plesso', 'Stato', 'Operatore',
                'Priorità',
                'Importo preventivo', 'Importo liquidato', 'Data chiusura', 'Testo',
            ], ';');
            foreach ($segnalazioni as $s) {
                fputcsv($handle, [
                    $s->id_segnalazione,
                    $s->data_segnalazione?->format('d/m/Y'),
                    $s->tipologia?->descrizione,
                    $s->doveLeggibile(nomeOriginale: true),
                    $s->statoEnum()->label(),
                    $s->operatore?->name,
                    $s->label_priorita,
                    $s->importo_preventivo ? number_format((float) $s->importo_preventivo, 2, ',', '') : '',
                    $s->importo_liquidato  ? number_format((float) $s->importo_liquidato,  2, ',', '') : '',
                    $s->data_chiusura?->format('d/m/Y'),
                    mb_substr((string) $s->testo_segnalazione, 0, 200),
                ], ';');
            }
            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function stampaLista(Request $request): View
    {
        $segnalazioni = $this->elencoFiltrato($request)
            ->with(['tipologia', 'operatore', 'plesso.istituto', 'utente'])
            ->get();

        return view('gestione.print', [
            'segnalazioni' => $segnalazioni,
            'tab' => $request->get('tab', 'aperte'),
            'tabLabels' => self::TAB_LABELS,
            'q' => trim($request->get('q', '')),
        ]);
    }

    /** Tutte le schede dell'elenco filtrato, una per pagina, in un unico documento. */
    public function stampaSchede(Request $request): View
    {
        // Selezione dall'elenco (azioni multiple): solo quelle, raggruppate per chi lavora e sede.
        $ids = array_slice(array_filter(array_map('intval', (array) $request->query('ids', []))), 0, 100);
        $query = $ids
            ? Segnalazione::visibileA($request->user())->whereIn('id_segnalazione', $ids)
            : $this->elencoFiltrato($request);

        // Stesse relazioni di SegnalazioneController::stampa (scheda singola).
        $segnalazioni = $query
            ->with([
                'stato', 'tipologia', 'plesso.istituto',
                'operatore', 'utente', 'appalto.impresa', 'squadraAssegnata',
                'note' => fn ($q) => $q->visibiliA($request->user()),
                'storicoStati.stato', 'storicoStati.utente',
            ])
            ->get();

        if ($ids) {
            // Un mazzo di fogli per chi va sul posto: per nome di chi lavora, poi per sede.
            $segnalazioni = $segnalazioni->sortBy([
                fn ($a, $b) => self::chiLavora($a) <=> self::chiLavora($b),
                fn ($a, $b) => strcasecmp((string) $a->doveLeggibile(), (string) $b->doveLeggibile()),
                fn ($a, $b) => $a->id_segnalazione <=> $b->id_segnalazione,
            ])->values();
        }

        return view('segnalazioni.print-multiple', [
            'segnalazioni' => $segnalazioni,
            'tab' => $request->get('tab', 'aperte'),
            'tabLabels' => self::TAB_LABELS,
        ]);
    }

    /**
     * Chiave di ordinamento: non assegnate in fondo, poi ditta, squadra o persona per nome.
     *
     * @return array{0: int, 1: string}
     */
    private static function chiLavora(Segnalazione $s): array
    {
        $nome = $s->appalto->impresa->ragione_sociale
            ?? $s->squadraAssegnata->nome
            ?? $s->operatore->name
            ?? null;

        return $nome === null ? [1, ''] : [0, mb_strtolower((string) $nome)];
    }

    /**
     * Query dell'elenco: visibilità, filtri e tab, già ordinata. Unica per dashboard, CSV e stampe.
     *
     * @return Builder<Segnalazione>
     */
    private function elencoFiltrato(Request $request): Builder
    {
        $q = trim($request->get('q', ''));
        $base = Segnalazione::visibileA($request->user());

        if ($q !== '') {
            $base->where(function ($query) use ($q) {
                $query->where(function ($qq) use ($q) {
                        // FULLTEXT per la ricerca in produzione (dati committed);
                        // LIKE come fallback corretto (RefreshDatabase usa transazioni,
                        // InnoDB FULLTEXT non vede righe uncommitted).
                        if (\Illuminate\Support\Facades\DB::getDriverName() === 'sqlite') {
                            $qq->where('testo_segnalazione', 'like', "%{$q}%");
                        } else {
                            $qq->whereFullText('testo_segnalazione', $q)
                               ->orWhere('testo_segnalazione', 'like', "%{$q}%");
                        }
                    })
                      ->orWhere('titolo', 'like', "%{$q}%")
                      ->orWhereHas('utente', fn ($u) => $u->where('name', 'like', "%{$q}%"))
                      ->orWhere('id_segnalazione', $q);
            });
        }

        $colonne = [
            'id_tipologia' => 'id_tipologia_segnalazione',
            'id_operatore' => 'id_operatore_assegnato',
            'livello_priorita' => 'livello_priorita',
        ];
        foreach ($colonne as $parametro => $colonna) {
            if ($request->filled($parametro)) {
                $base->where($colonna, $request->get($parametro));
            }
        }
        if ($patrimonio = self::patrimonio($request)) {
            $base->suUtenzePa(...$patrimonio);
        }
        if ($request->filled('data_da')) {
            $base->whereDate('data_segnalazione', '>=', $request->get('data_da'));
        }
        if ($request->filled('data_a')) {
            $base->whereDate('data_segnalazione', '<=', $request->get('data_a'));
        }

        if (in_array($request->get('filtro'), self::FILTRI_RAPIDI, true)) {
            self::filtroRapido($base, $request->get('filtro'));
        }

        $tab = $request->get('tab', 'aperte');
        match ($tab) {
            'nuove'       => $base->where('id_stato_segnalazione', SegnalazioneStato::NUOVA->value),
            'evidenza'    => $base->inEvidenza(),
            'in_carico'   => $base->aperte()->whereIn('id_stato_segnalazione', self::valori(self::STATI_IN_CARICO)),
            'in_gestione' => $base->aperte()->whereIn('id_stato_segnalazione', self::valori(self::STATI_IN_GESTIONE)),
            'chiuse'      => $base->whereNotNull('data_chiusura'),
            default       => $base->aperte(),
        };

        foreach (GruppiElenco::livelli($request->get('gruppo')) as $tipo) {
            if ($tipo === 'sede') {
                $base->orderByRaw('coalesce(segnalazioni.id_plesso, 0) = 0')
                    ->orderBy(Plesso::select('nome')->whereColumn('plessi.id_plesso', 'segnalazioni.id_plesso')->limit(1))
                    ->orderBy('segnalazioni.id_plesso');
            } else {
                $base->orderByRaw('coalesce(segnalazioni.id_tipologia_segnalazione, 0) = 0')
                    ->orderBy(TipologiaSegnalazione::select('descrizione')
                    ->whereColumn('tipologie_segnalazioni.id_tipologia_segnalazione', 'segnalazioni.id_tipologia_segnalazione')->limit(1))
                    ->orderBy('segnalazioni.id_tipologia_segnalazione');
            }
        }

        if ($tab === 'chiuse') {
            return $base->orderByDesc('data_chiusura');
        }

        return match ($request->get('ordine')) {
            'recenti' => $base->orderByDesc('data_segnalazione'),
            'vecchie' => $base->orderBy('data_segnalazione'),
            default   => $base->ordinaUrgenti(),
        };
    }

    /** Gruppo dell'elenco: quello chiesto (e ricordato) o l'ultimo scelto dall'utente, se no sede poi tipologia. */
    private function gruppoScelto(Request $request, User $user): string
    {
        if ($request->has('gruppo')) {
            $scelto = (string) $request->get('gruppo');
            if ($scelto !== '' && ! array_key_exists($scelto, GruppiElenco::GRUPPI)) {
                return '';
            }
            if ($user->gruppo_elenco !== $scelto) {
                $user->forceFill(['gruppo_elenco' => $scelto])->save();
            }

            return $scelto;
        }

        $salvato = $user->gruppo_elenco ?? 'sede_tipologia';

        return array_key_exists($salvato, GruppiElenco::GRUPPI) ? $salvato : '';
    }

    /**
     * Una pagina dell'elenco raggruppato: gruppi di primo livello mai spezzati (committente, 1.0.4).
     * Si riempie fino a ~100 righe; un gruppo più grande sta comunque intero nella sua pagina.
     *
     * @return array{0: PaginaPerGruppi, 1: list<array{s: Segnalazione, celle: list<array<string, mixed>>}>}
     */
    private function paginaRaggruppata(Request $request, string $gruppo): array
    {
        $tipo = GruppiElenco::livelli($gruppo)[0];
        $colonna = $tipo === 'sede' ? 'segnalazioni.id_plesso' : 'segnalazioni.id_tipologia_segnalazione';
        $conteggi = $this->elencoFiltrato($request)->reorder()->toBase()
            ->selectRaw(
                "{$colonna} as chiave, count(*) as totale, sum(case when data_chiusura is null and id_stato_segnalazione <> ? and data_scadenza_sla < ? then 1 else 0 end) as in_ritardo",
                [SegnalazioneStato::ATTESA_RISPOSTA->value, now()]
            )
            ->groupBy($colonna)
            ->get()
            ->reduce(function (array $c, $r) {
                $k = (int) $r->chiave; // null e 0 = senza sede/tipologia, un solo gruppo
                $c[$k] = ['totale' => ($c[$k]['totale'] ?? 0) + (int) $r->totale, 'in_ritardo' => ($c[$k]['in_ritardo'] ?? 0) + (int) $r->in_ritardo];

                return $c;
            }, []);

        // Stesso ordine dell'elenco: per nome, i "senza" in fondo.
        $nomi = $tipo === 'sede'
            ? Plesso::whereIn('id_plesso', array_keys($conteggi))->pluck('nome', 'id_plesso')->all()
            : TipologiaSegnalazione::whereIn('id_tipologia_segnalazione', array_keys($conteggi))->pluck('descrizione', 'id_tipologia_segnalazione')->all();
        $chiavi = array_keys($conteggi);
        usort($chiavi, fn (int $a, int $b) => [! isset($nomi[$a]), mb_strtolower((string) ($nomi[$a] ?? '')), $a]
            <=> [! isset($nomi[$b]), mb_strtolower((string) ($nomi[$b] ?? '')), $b]);

        $pagine = [];
        $corrente = [];
        $righeCorrenti = 0;
        foreach ($chiavi as $k) {
            if ($corrente !== [] && $righeCorrenti + $conteggi[$k]['totale'] > self::RIGHE_PER_PAGINA_GRUPPI) {
                $pagine[] = $corrente;
                $corrente = [];
                $righeCorrenti = 0;
            }
            $corrente[] = $k;
            $righeCorrenti += $conteggi[$k]['totale'];
        }
        if ($corrente !== []) {
            $pagine[] = $corrente;
        }

        $numero = max(1, min((int) $request->get('page', 1), max(1, count($pagine))));
        $chiaviPagina = $pagine[$numero - 1] ?? [];
        $prima = 1;
        foreach (array_slice($pagine, 0, $numero - 1) as $precedente) {
            $prima += array_sum(array_map(fn ($k) => $conteggi[$k]['totale'], $precedente));
        }

        $elementi = $chiaviPagina === [] ? collect() : $this->elencoFiltrato($request)
            ->where(function (Builder $q) use ($colonna, $chiaviPagina) {
                $q->whereIn($colonna, $chiaviPagina);
                if (in_array(0, $chiaviPagina, true)) {
                    $q->orWhereNull($colonna);
                }
            })
            ->with(['tipologia', 'operatore', 'plesso', 'squadraAssegnata', 'appalto.impresa'])
            ->conVolteSegnalata()
            ->get();

        $paginatore = new PaginaPerGruppi($elementi, max(1, count($pagine)), $numero, $prima, array_sum(array_column($conteggi, 'totale')), [
            'path' => $request->url(),
            'pageName' => 'page',
        ]);

        return [$paginatore, GruppiElenco::costruisci($elementi, $gruppo, $conteggi)];
    }

    /**
     * @param  Builder<Segnalazione>  $query
     * @return Builder<Segnalazione>
     */
    private static function filtroRapido(Builder $query, string $filtro): Builder
    {
        return match ($filtro) {
            // In attesa di risposta: scadenza ferma, non è in ritardo.
            'scadute'     => $query->aperte()->where('id_stato_segnalazione', '!=', SegnalazioneStato::ATTESA_RISPOSTA->value)->where('data_scadenza_sla', '<', now()),
            'entro24h'    => $query->aperte()->where('id_stato_segnalazione', '!=', SegnalazioneStato::ATTESA_RISPOSTA->value)->whereBetween('data_scadenza_sla', [now(), now()->addDay()]),
            'sollecitate' => $query->aperte()->has('adesioni'),
            'ricorrenti'  => $query->whereNotNull('id_segnalazione_correlata'),
            default       => $query,
        };
    }

    /** @return array<string, string> filtri attivi, per i link di stampa/export */
    private function parametriFiltro(Request $request): array
    {
        return array_filter($request->only([
            'tab', 'q', 'id_tipologia', 'id_operatore',
            'data_da', 'data_a', 'livello_priorita', 'ordine', 'filtro', 'gruppo', 'patrimonio',
        ]), fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Filtro `patrimonio=asset-12`: il link che UtenzePA mostra nelle sue schede (1.0.34).
     *
     * @return array{0: string, 1: int}|null
     */
    public static function patrimonio(Request $request): ?array
    {
        return is_string($v = $request->query('patrimonio')) && preg_match('/^(asset|plant)-(\d{1,9})$/', $v, $m) === 1
            ? [$m[1], (int) $m[2]] : null;
    }

    /**
     * @param  list<SegnalazioneStato>  $stati
     * @return list<int>
     */
    private static function valori(array $stati): array
    {
        return array_map(fn (SegnalazioneStato $s) => $s->value, $stati);
    }
}
