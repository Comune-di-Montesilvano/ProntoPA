<?php

namespace App\Models;

use App\Observers\PlessoObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy(PlessoObserver::class)]
class Plesso extends Model
{
    protected $table      = 'plessi';
    protected $primaryKey = 'id_plesso';
    public    $timestamps = false;

    protected $fillable = [
        'id_istituto', 'nome', 'codice_meccanografico', 'indirizzo', 'email', 'recapiti', 'fonte_dati',
        'latitudine', 'longitudine', 'geocodifica_tentata_at',
        'utenzepa_id', 'utenzepa_nome',
    ];

    protected function casts(): array
    {
        return ['latitudine' => 'float', 'longitudine' => 'float', 'geocodifica_tentata_at' => 'datetime', 'utenzepa_id' => 'integer'];
    }

    /**
     * Sedi senza un telefono da chiamare (1.0.16): il MIUR non lo pubblica, va scritto a mano.
     *
     * @param  Builder<Plesso>|\Illuminate\Database\Eloquent\Relations\Relation<Plesso, *, *>  $query
     */
    public static function senzaRecapiti($query): void
    {
        $query->where(fn ($q) => $q->whereNull('recapiti')->orWhereRaw("TRIM(recapiti) = ''"));
    }

    /** Sedi con indirizzo, senza posizione e mai provate: il lavoro del giro automatico. */
    public function scopeDaGeocodificare(Builder $query): Builder
    {
        return $query->whereNull('latitudine')
            ->whereNotNull('indirizzo')->where('indirizzo', '!=', '')
            ->whereNull('geocodifica_tentata_at');
    }

    /** Posizione della sede (1.0.0: le segnalazioni non hanno più coordinate proprie). */
    public function haCoordinate(): bool
    {
        return $this->latitudine !== null && $this->longitudine !== null
            && ($this->latitudine != 0 || $this->longitudine != 0);
    }

    /** @return BelongsTo<Istituto, $this> */
    public function istituto(): BelongsTo
    {
        return $this->belongsTo(Istituto::class, 'id_istituto', 'id_istituto');
    }

    public function isMiur(): bool
    {
        return $this->fonte_dati === 'miur';
    }

    /** Ordine di scuola dal codice meccanografico MIUR (3ª-4ª lettera), se riconoscibile. */
    public function ordineScuola(): ?string
    {
        return match (strtoupper(substr((string) $this->codice_meccanografico, 2, 2))) {
            'AA' => 'infanzia',
            'EE' => 'primaria',
            'MM' => 'secondaria I grado',
            default => null,
        };
    }

    /**
     * Testo per le select: nomi simili (doppioni legacy/MIUR, più plessi nella
     * stessa via) si distinguono solo con ordine, codice e indirizzo.
     */
    /** Nome per elenchi e testate: a DB è spesso tutto maiuscolo. */
    public function nomeLeggibile(): string
    {
        return \App\Support\NomeLeggibile::di($this->nome);
    }

    public function etichetta(): string
    {
        return $this->nome.' — '.$this->dettagli();
    }

    /** "primaria · PEEE037078 · VIA LAZIO, MONTESILVANO" */
    public function dettagli(): string
    {
        return implode(' · ', array_filter([
            $this->ordineScuola(),
            $this->codice_meccanografico ?: 'senza codice',
            $this->indirizzo,
        ]));
    }

    /** Abbinamento per codice meccanografico, indipendente da maiuscole e spazi. */
    /**
     * Le sedi dello stesso istituto, questa compresa, per nome (cambio sede di una segnalazione, 1.0.6).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Plesso>
     */
    public function stessoIstituto(): \Illuminate\Database\Eloquent\Collection
    {
        return self::where('id_istituto', $this->id_istituto)->orderBy('nome')->get();
    }

    public function scopeConCodice(Builder $query, string $codice): Builder
    {
        return $query->whereRaw('UPPER(TRIM(codice_meccanografico)) = ?', [strtoupper(trim($codice))]);
    }
}
