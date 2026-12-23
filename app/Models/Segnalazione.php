<?php

namespace App\Models;

use App\Enums\SegnalazioneStato;
use App\Observers\SegnalazioneObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Squadra;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

#[ObservedBy(SegnalazioneObserver::class)]
class Segnalazione extends Model
{
    use HasFactory;

    /** true = niente email ai gestori su creazione/riclassificazione (dati demo). */
    public static bool $silenziaAvvisi = false;

    protected $table      = 'segnalazioni';
    protected $primaryKey = 'id_segnalazione';

    // data_segnalazione funge da created_at; no updated_at
    const CREATED_AT = 'data_segnalazione';
    const UPDATED_AT = null;

    protected $fillable = [
        'id_tipologia_segnalazione',
        'id_plesso',
        'id_utente_segnalazione',
        'id_cittadino_segnalazione',
        'id_stradario',
        'id_area',
        'id_immobile',
        'testo_segnalazione',
        'flag_riservata',
        'flag_pubblicata',
        'flag_evidenza',
        'id_stato_segnalazione',
        'id_appalto',
        'id_operatore_assegnato',
        'importo_preventivo',
        'importo_liquidato',
        'id_segnalazione_madre',
        'id_segnalazione_correlata',
        'data_chiusura',
        'data_scadenza_sla',
        'scadenza_manuale',
        'fine_lavori_at',
        'sla_violato',
        'sla_warning_inviato',
        'avviso_inattivita_at',
        'external_id',
        'livello_priorita',
        'ubicazione_tipo',
        'id_squadra_assegnata',
        'titolo',
        'triage_suggerito',
        'embedding',
        'luogo_lat',
        'luogo_lng',
        'luogo',
        'utenzepa_tipo',
        'utenzepa_id',
        'utenzepa_nome',
    ];

    protected function casts(): array
    {
        return [
            'data_segnalazione'      => 'datetime',
            'data_chiusura'          => 'datetime',
            'id_stato_segnalazione'  => SegnalazioneStato::class,
            'flag_riservata'         => 'boolean',
            'flag_pubblicata'        => 'boolean',
            'flag_evidenza'          => 'boolean',
            'importo_preventivo'     => 'decimal:2',
            'importo_liquidato'      => 'decimal:2',
            'id_utente_segnalazione' => 'integer',
            'id_operatore_assegnato' => 'integer',
            'livello_priorita'       => 'integer',
            'ubicazione_tipo'        => 'integer',
            'data_scadenza_sla'      => 'datetime',
            'scadenza_manuale'       => 'boolean',
            'fine_lavori_at'         => 'datetime',
            'sla_violato'            => 'boolean',
            'sla_warning_inviato'    => 'boolean',
            'avviso_inattivita_at'   => 'datetime',
            'triage_suggerito'       => 'array',
            'embedding'              => 'array',
            'luogo_lat'              => 'float',
            'luogo_lng'              => 'float',
            'utenzepa_id'            => 'integer',
        ];
    }

    // ── Relazioni ─────────────────────────────────────────────────────────────

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_utente_segnalazione');
    }

    /** @return BelongsTo<User, $this> */
    public function operatore(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_operatore_assegnato');
    }

    public function stato(): BelongsTo
    {
        return $this->belongsTo(StatoSegnalazione::class, 'id_stato_segnalazione', 'id_stato');
    }

    /** @return BelongsTo<TipologiaSegnalazione, $this> */
    public function tipologia(): BelongsTo
    {
        return $this->belongsTo(TipologiaSegnalazione::class, 'id_tipologia_segnalazione', 'id_tipologia_segnalazione');
    }

    /**
     * Dove mostrare la segnalazione su una mappa: il suo punto se è fuori dagli edifici (1.0.33),
     * altrimenti la posizione della sede (1.0.0).
     *
     * @return array{lat: float, lng: float}|null
     */
    public function posizione(): ?array
    {
        if ($this->isFuoriSede()) {
            return ['lat' => (float) $this->luogo_lat, 'lng' => (float) $this->luogo_lng];
        }
        $plesso = $this->id_plesso ? $this->plesso : null;
        if ($plesso?->haCoordinate()) {
            return ['lat' => (float) $plesso->latitudine, 'lng' => (float) $plesso->longitudine];
        }

        return null;
    }

    /** Strada o altro luogo fuori dagli edifici censiti (1.0.33): nessuna sede, coordinate proprie. */
    public function isFuoriSede(): bool
    {
        return ! $this->id_plesso && $this->luogo_lat !== null && $this->luogo_lng !== null;
    }

    /** Nome del luogo fuori sede: la via o il riferimento, finché manca le coordinate. */
    public function luogoLeggibile(): ?string
    {
        if (! $this->isFuoriSede()) {
            return null;
        }

        if (filled($this->utenzepa_nome)) {
            return implode(' — ', array_filter([(string) $this->utenzepa_nome, (string) $this->luogo]));
        }

        return filled($this->luogo)
            ? (string) $this->luogo
            : sprintf('Punto sulla mappa (%.5F, %.5F)', $this->luogo_lat, $this->luogo_lng);
    }

    /** Sede o luogo, per elenchi, stampe ed esportazioni (null = non indicato). */
    public function doveLeggibile(bool $nomeOriginale = false): ?string
    {
        if ($this->isFuoriSede()) {
            return $this->luogoLeggibile();
        }

        return $nomeOriginale ? $this->plesso?->nome : $this->plesso?->nomeLeggibile();
    }

    /** @return BelongsTo<Plesso, $this> */
    public function plesso(): BelongsTo
    {
        return $this->belongsTo(Plesso::class, 'id_plesso', 'id_plesso');
    }

    /** @return BelongsTo<Appalto, $this> */
    public function appalto(): BelongsTo
    {
        return $this->belongsTo(Appalto::class, 'id_appalto', 'id_appalto');
    }


    /** @return HasMany<NotaSegnalazione, $this> */
    public function note(): HasMany
    {
        return $this->hasMany(NotaSegnalazione::class, 'id_segnalazione', 'id_segnalazione')
                    ->orderByDesc('data');
    }

    /** @return HasMany<StoricoStatoSegnalazione, $this> */
    public function storicoStati(): HasMany
    {
        return $this->hasMany(StoricoStatoSegnalazione::class, 'id_segnalazione', 'id_segnalazione')
                    ->orderByDesc('data_registrazione');
    }

    public function allegati(): HasMany
    {
        return $this->hasMany(AllegatoSegnalazione::class, 'id_segnalazione', 'id_segnalazione')
            ->orderByDesc('created_at');
    }

    public function notifiche(): HasMany
    {
        return $this->hasMany(NotificaSegnalazione::class, 'id_segnalazione', 'id_segnalazione');
    }

    public function adesioni(): HasMany
    {
        return $this->hasMany(AdesioneSegnalazione::class, 'id_segnalazione', 'id_segnalazione')
            ->orderByDesc('created_at');
    }

    /** @return BelongsTo<Squadra, $this> */
    public function squadraAssegnata(): BelongsTo
    {
        return $this->belongsTo(Squadra::class, 'id_squadra_assegnata', 'id_squadra');
    }

    public function segnalazioneMadre(): BelongsTo
    {
        return $this->belongsTo(self::class, 'id_segnalazione_madre', 'id_segnalazione');
    }

    /**
     * La richiesta di informazioni ancora senza esito (al massimo una).
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne<RichiestaInformazioni, $this>
     */
    public function richiestaAperta(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(RichiestaInformazioni::class, 'id_segnalazione', 'id_segnalazione')
            ->ofMany(['id' => 'max'], fn ($q) => $q->whereNull('conclusa_at'));
    }

    /** @return HasMany<Segnalazione, $this> */
    public function duplicati(): HasMany
    {
        return $this->hasMany(self::class, 'id_segnalazione_madre', 'id_segnalazione');
    }

    public function segnalazioneCorrelata(): BelongsTo
    {
        return $this->belongsTo(self::class, 'id_segnalazione_correlata', 'id_segnalazione');
    }

    public function correlate(): HasMany
    {
        return $this->hasMany(self::class, 'id_segnalazione_correlata', 'id_segnalazione');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Titolo da mostrare: quello scritto (o generato dall'AI), altrimenti l'inizio del testo. */
    public function titoloLeggibile(int $limite = 90): string
    {
        return filled($this->titolo)
            ? (string) $this->titolo
            : \Illuminate\Support\Str::limit((string) $this->testo_segnalazione, $limite);
    }

    public function isChiusa(): bool
    {
        return $this->data_chiusura !== null;
    }

    /** Momento dell'ultima cosa fatta da qualcuno: nota, cambio di stato, allegato, adesione. */
    public function ultimaAttivita(): Carbon
    {
        $momenti = array_filter([
            $this->data_segnalazione,
            $this->note()->whereNull('eliminata_at')->max('data'),
            $this->storicoStati()->max('data_registrazione'),
            $this->allegati()->max('created_at'),
            $this->adesioni()->max('created_at'),
        ]);

        return collect($momenti)->map(fn ($m) => Carbon::parse($m))->max();
    }

    /**
     * Quante volte è stato segnalato lo stesso guasto: l'apertura, le adesioni (anche da
     * accorpamento), i solleciti/integrazioni dell'autore dal form e le sue segnalazioni
     * accorpate qui (per lui l'accorpamento non crea adesione). Gli altri contano con l'adesione.
     */
    public function volteSegnalata(): int
    {
        $adesioni = $this->adesioni_count ?? $this->adesioni()->count();
        $ripetizioni = $this->ripetizioni_autore_count ?? $this->note()
            ->where('id_utente', $this->id_utente_segnalazione)
            ->whereIn('origine', [NotaSegnalazione::ORIGINE_SOLLECITO, NotaSegnalazione::ORIGINE_INTEGRAZIONE])
            ->count();
        $accorpate = $this->accorpate_autore_count ?? $this->duplicati()
            ->where('id_utente_segnalazione', $this->id_utente_segnalazione)
            ->count();

        return 1 + (int) $adesioni + (int) $ripetizioni + (int) $accorpate;
    }

    /** Conteggi di volteSegnalata() in una query sola, per gli elenchi. */
    public function scopeConVolteSegnalata($query)
    {
        $query->withCount('adesioni')
            ->selectSub(
                DB::table('note_segnalazioni')->selectRaw('count(*)')
                    ->whereColumn('note_segnalazioni.id_segnalazione', 'segnalazioni.id_segnalazione')
                    ->whereColumn('note_segnalazioni.id_utente', 'segnalazioni.id_utente_segnalazione')
                    ->whereIn('note_segnalazioni.origine', [NotaSegnalazione::ORIGINE_SOLLECITO, NotaSegnalazione::ORIGINE_INTEGRAZIONE]),
                'ripetizioni_autore_count',
            )
            ->selectSub(
                DB::table('segnalazioni as accorpata')->selectRaw('count(*)')
                    ->whereColumn('accorpata.id_segnalazione_madre', 'segnalazioni.id_segnalazione')
                    ->whereColumn('accorpata.id_utente_segnalazione', 'segnalazioni.id_utente_segnalazione'),
                'accorpate_autore_count',
            );
    }

    /** Ancora aperta e segnalata da più persone: va trattata con più urgenza. */
    public function isSollecitata(): bool
    {
        return ! $this->isChiusa() && $this->volteSegnalata() > 1;
    }

    /**
     * Segnalazioni che l'utente segue per adesione senza esserne l'autore ("Segui" negli elenchi).
     *
     * @return list<int>
     */
    public static function idSeguiteDa(User $user): array
    {
        return AdesioneSegnalazione::where('id_utente', $user->id)
            ->whereHas('segnalazione', fn ($q) => $q->where('id_utente_segnalazione', '!=', $user->id))
            ->pluck('id_segnalazione')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** Chi ha il lavoro, per gli elenchi (null = da assegnare). Usa le relazioni già caricate. */
    public function nomeAssegnatario(): ?string
    {
        if ($this->statoEnum() !== SegnalazioneStato::ASSEGNATA_OPERATORE && $this->id_appalto) {
            return $this->appalto->impresa->ragione_sociale ?? 'Ditta';
        }

        if ($this->id_squadra_assegnata) {
            return trim('Squadra '.($this->squadraAssegnata->nome ?? ''));
        }

        return $this->operatore?->name;
    }

    /** Guasto che si ripresenta: collegata a una riparazione precedente già chiusa. */
    public function isRicorrente(): bool
    {
        return (bool) $this->id_segnalazione_correlata;
    }

    /**
     * La riparazione precedente di un guasto ricorrente: quando è stata chiusa,
     * da chi (ditta o operaio) e quanti giorni prima di questa segnalazione.
     *
     * @return array{id: int, chiusa_il: Carbon, da: string, giorni: int}|null
     */
    public function riparazionePrecedente(): ?array
    {
        $precedente = $this->isRicorrente() ? self::find($this->id_segnalazione_correlata) : null;

        if ($precedente === null || $precedente->data_chiusura === null) {
            return null;
        }

        $chiusaIl = Carbon::parse($precedente->data_chiusura);
        $idImpresa = $precedente->id_appalto ? Appalto::whereKey($precedente->id_appalto)->value('id_impresa') : null;
        $da = ($idImpresa ? Impresa::whereKey($idImpresa)->value('ragione_sociale') : null)
            ?? ($precedente->id_operatore_assegnato ? User::whereKey($precedente->id_operatore_assegnato)->value('name') : null)
            ?? '—';

        return [
            'id' => (int) $precedente->id_segnalazione,
            'chiusa_il' => $chiusaIl,
            'da' => (string) $da,
            'giorni' => (int) $chiusaIl->copy()->startOfDay()->diffInDays(Carbon::parse($this->data_segnalazione ?? now())->startOfDay()),
        ];
    }

    /**
     * Ditta o operaio hanno comunicato la fine dei lavori per l'assegnazione in corso:
     * ogni assegnazione azzera fine_lavori_at, le foto "dopo" di prima restano solo storia.
     */
    public function haFineLavori(): bool
    {
        return $this->fine_lavori_at !== null;
    }

    /** La ditta ha presentato un preventivo: la fine lavori la verifica il comune. */
    public function haPreventivo(): bool
    {
        return $this->storicoStati()->where('id_stato_segnalazione', SegnalazioneStato::PREVENTIVO_IN_ATTESA->value)->exists();
    }

    public function statoEnum(): SegnalazioneStato
    {
        return SegnalazioneStato::from($this->id_stato_segnalazione instanceof SegnalazioneStato
            ? $this->id_stato_segnalazione->value
            : (int) $this->id_stato_segnalazione
        );
    }

    public function getLabelPrioritaAttribute(): string
    {
        return match((int) $this->livello_priorita) {
            1 => 'Bassa',
            3 => 'Alta',
            4 => 'Critica',
            default => 'Media',
        };
    }

    public function getLabelUbicazioneAttribute(): string
    {
        return match((int) $this->ubicazione_tipo) {
            1 => 'Interno edificio',
            2 => 'Esterno',
            3 => 'Impianto',
            4 => 'Area verde',
            default => 'N/D',
        };
    }

    public function getBadgePrioritaClassAttribute(): string
    {
        return match((int) $this->livello_priorita) {
            1 => 'bg-gray-100 text-gray-600',
            3 => 'bg-orange-100 text-orange-700',
            4 => 'bg-red-100 text-red-700',
            default => 'bg-blue-100 text-blue-700',
        };
    }

    /** Entro questa distanza due segnalazioni fuori sede della stessa tipologia sono lo stesso guasto. */
    public const METRI_DOPPIONE = 30;

    /**
     * Fuori sede entro N metri dal punto. Distanza piana, esatta a queste distanze e senza funzioni
     * trigonometriche in SQL. I numeri sono formattati qui (mai testo dell'utente): come parametri
     * SQLite li confronterebbe come testo.
     */
    public function scopeVicinoA($query, float $lat, float $lng, int $metri = self::METRI_DOPPIONE)
    {
        $gradoLng = 111320 * cos(deg2rad($lat));
        $dy = sprintf('((luogo_lat - (%.7F)) * 111320.0)', $lat);
        $dx = sprintf('((luogo_lng - (%.7F)) * %.4F)', $lng, $gradoLng);

        return $query->whereNotNull('luogo_lat')->whereNotNull('luogo_lng')
            ->whereBetween('luogo_lat', [$lat - $metri / 111320 * 1.1, $lat + $metri / 111320 * 1.1])
            ->whereRaw("({$dy} * {$dy} + {$dx} * {$dx}) <= ".($metri * $metri));
    }

    /** Su un immobile o impianto di UtenzePA (1.0.34): indicato aprendola o, per gli immobili, dalla sede abbinata. */
    public function scopeSuUtenzePa($query, string $tipo, int $id)
    {
        return $query->where(fn ($q) => $q
            ->where(fn ($d) => $d->where('utenzepa_tipo', $tipo)->where('utenzepa_id', $id))
            ->when($tipo === 'asset', fn ($d) => $d->orWhereIn('id_plesso', Plesso::where('utenzepa_id', $id)->select('id_plesso'))));
    }

    // ── Scope visibilità per ruolo ────────────────────────────────────────────

    /**
     * I lavori che l'utente ha in mano. Per l'operaio è meno di ciò che vede (1.0.33: vede anche quello
     * che ha segnalato lui, ma il lavoro è di chi ce l'ha); per gli altri coincide con la visibilità.
     */
    public function scopeLavoroDi($query, User $user)
    {
        if ($user->hasRole('admin') || $user->isAdmin() || ! $user->hasRole('operaio')) {
            return $query->visibileA($user);
        }

        $squadreIds        = $user->squadre()->where('attiva', true)->pluck('squadre.id_squadra');
        $squadreGuidateIds = $user->squadreGuidate()->where('attiva', true)->pluck('id_squadra');

        return $query->where(function ($q) use ($user, $squadreIds, $squadreGuidateIds) {
            $q->where('id_operatore_assegnato', $user->id);

            if ($squadreGuidateIds->isNotEmpty()) {
                // Caposquadra: tutto ciò che è della squadra
                $q->orWhereIn('id_squadra_assegnata', $squadreGuidateIds);
            }

            if ($squadreIds->isNotEmpty()) {
                // Membro: lavori di squadra non ancora smistati a un singolo
                $q->orWhere(function ($qq) use ($squadreIds) {
                    $qq->whereIn('id_squadra_assegnata', $squadreIds)
                       ->where(fn ($z) => $z->where('id_operatore_assegnato', 0)
                                             ->orWhereNull('id_operatore_assegnato'));
                });
            }
        });
    }

    public function scopeVisibileA($query, User $user)
    {
        if ($user->hasRole('admin') || $user->isAdmin()) {
            return $query;
        }

        if ($user->hasRole('operaio')) {
            // I suoi lavori, più quello che ha segnalato lui o a cui ha aderito (1.0.33).
            return $query->where(fn ($q) => $q->where(fn ($l) => $l->lavoroDi($user))
                ->orWhere('id_utente_segnalazione', $user->id)
                ->orWhereHas('adesioni', fn ($a) => $a->where('id_utente', $user->id)));
        }

        if ($user->hasRole('gestore') || $user->isGestore()) {
            if ($user->isSupervisore()) {
                return $query;
            }
            if ($user->gestore_tutte_tipologie && $user->hasRole('gestore')) {
                return $query;
            }

            // Le sue + quelle delle tipologie di cui si occupa (anche nuove, da smistare).
            return $query->where(function ($q) use ($user) {
                $q->where('id_operatore_assegnato', $user->id)
                  ->orWhere('id_utente_segnalazione', $user->id);

                if ($user->hasRole('gestore')) {
                    $q->orWhereIn('id_tipologia_segnalazione', $user->tipologieGestite()->select('tipologie_segnalazioni.id_tipologia_segnalazione'));
                }
            });
        }

        if ($user->hasRole('impresa') && $user->id_impresa) {
            return $query->whereHas('appalto', fn ($q) => $q->where('id_impresa', $user->id_impresa));
        }

        // Scuole via SPID: tutte le segnalazioni dei plessi coperti dalle
        // deleghe attive, fatte da chiunque (la segnalazione è della scuola).
        if ($user->isSpid()) {
            if ($user->isBloccato()) {
                return $query->whereRaw('1 = 0');
            }

            return $query->where(fn ($q) => $q->whereIn('id_plesso', Delega::plessiCopertiDa($user))
                ->orWhereHas('adesioni', fn ($a) => $a->where('id_utente', $user->id)));
        }

        // Segnalatore generico (URP, interni): proprie e quelle a cui partecipa (adesione/accorpamento)
        return $query->where(fn ($q) => $q->where('id_utente_segnalazione', $user->id)
            ->orWhereHas('adesioni', fn ($a) => $a->where('id_utente', $user->id)));
    }

    public function scopeAperte($query)
    {
        return $query->whereNull('data_chiusura');
    }

    /** Più urgenti prima: scadute (scadenza più vecchia) prima, poi scadenza crescente, poi priorità. */
    public function scopeOrdinaUrgenti($query)
    {
        return $query->orderByRaw('id_stato_segnalazione = ? ', [SegnalazioneStato::ATTESA_RISPOSTA->value])
            ->orderByRaw('data_scadenza_sla IS NULL')
            ->orderBy('data_scadenza_sla')
            ->orderByDesc('livello_priorita')
            ->orderBy('data_segnalazione');
    }

    public function scopeInEvidenza($query)
    {
        return $query->where('flag_evidenza', true)->whereNull('data_chiusura');
    }

    public function scopePubbliche($query)
    {
        return $query
            ->where('flag_pubblicata', true)
            ->where('flag_riservata', false);
    }

    public function scopeCritica($query)
    {
        return $query->where('livello_priorita', 4);
    }

    public function scopeSlaArischio($query)
    {
        return $query->whereNotNull('data_scadenza_sla')
                     ->where('sla_violato', false)
                     ->where('data_scadenza_sla', '>', now());
    }

    public function scopeSlaViolato($query)
    {
        return $query->where('sla_violato', true);
    }
}
