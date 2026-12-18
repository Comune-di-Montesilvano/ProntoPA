<?php

namespace App\Support\Segnalazioni;

use App\Enums\SegnalazioneStato;
use App\Models\Appalto;
use App\Models\Impostazione;
use App\Models\Impresa;
use App\Models\NotaSegnalazione;
use App\Models\NotificaSegnalazione;
use App\Models\Segnalazione;
use App\Models\StoricoStatoSegnalazione;
use App\Models\User;
use App\Services\Sla\CalendarioUfficio;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * "Com'è andata finora": la vita della segnalazione su una barra in tempo reale, già pronta
 * per la vista (posizioni in percentuale, fumetti in parole). Nessun HTML qui.
 *
 * Scala non lineare (1.0.31, scelta del committente): conta capire cosa è successo, non le proporzioni.
 * Ogni tratto ha una larghezza di base più una parte che cresce col logaritmo della durata; dentro il tratto
 * due righe, cosa (stato) e chi (o da quanto). Sotto la barra solo le date dei passaggi e la fascia dei mesi.
 *
 * @phpstan-type Tratto array{stato: ?SegnalazioneStato, nome: string, classe: string, chi: ?string, deciso_da: ?string, da: Carbon, a: Carbon, sinistra: float, larghezza: float, durata: string, lavorativi: int, fumetto: string, cosa: string, scritta: ?string, iniziali: bool}
 * @phpstan-type Evento array{posizione: float, testo: string, riga?: int}
 * @phpstan-type Voce array{titolo: string, quando: string, testo: ?string, foto: ?string}
 * @phpstan-type Marcatore array{tipo: string, posizione: float, quanti: int, fumetto: string, voci: list<Voce>, sotto?: bool, riga?: int}
 */
class Cronogramma
{
    /** Tratti "Sospesa" più corti di così sono una pausa (marcatore), non un tratto. */
    private const PAUSA_BREVE_SECONDI = 3600;

    /** Marcatori più vicini di così (punti percentuali) diventano uno con contatore. */
    private const RAGGRUPPA_ENTRO = 1.5;

    /** Etichetta di una fascia chiusa solo se è larga almeno così. */
    private const LARGHEZZA_ETICHETTA = 8.0;

    /** Spazio di una scritta nel tratto: margini e larghezza di un carattere (11px su ~1000 px). */
    private const MARGINE_SCRITTA = 2.0;

    /** Peso di un tratto nella scala: base uguale per tutti + logaritmo dei giorni (1 minuto ≈ 19 giorni / 2,5). */
    private const PESO_BASE = 2.6;

    private const PERCENTUALE_PER_CARATTERE_SCRITTA = 0.65;

    /** Larghezza stimata di un carattere delle date sotto la barra (13px semibold su una barra di ~1000 px). */
    private const PERCENTUALE_PER_CARATTERE = 0.75;

    private const LEGENDA = [
        'nuova' => "Nuova, nessuno l'ha presa",
        'in-carico' => 'In carico',
        'assegnata' => 'Assegnata',
        'ditta' => 'Assegnata a ditta',
        'preventivo' => 'Preventivo in attesa',
        'sospesa' => 'In pausa',
        'attesa' => 'In attesa di risposta',
        'completata' => 'Completata',
        'finale' => 'Chiusa',
        'non-noto' => 'Storia non registrata',
        'risposta' => 'Risposta a chi ha segnalato',
        'nota' => 'Messaggio',
        'risegnalata' => 'Segnalata di nuovo',
        'pausa' => 'Pausa breve',
        'passaggio' => 'Passaggio',
    ];

    private Carbon $da;

    private Carbon $a;

    private Carbon $fineReale;

    private float $durata;

    /** @var list<array{0: int, 1: int, 2: float, 3: float}> tratti della scala: [da, a] in secondi → [da, a] in % */
    private array $scala = [];

    /** @var array<int, string> */
    private array $nomi = [];

    /** gestore | lavoro | segnalante (LetturaScheda) */
    private string $lettura;

    private function __construct(
        private readonly Segnalazione $s,
        private readonly User $lettore,
        private readonly Carbon $ora,
        private readonly CalendarioUfficio $calendario,
    ) {
        $this->lettura = LetturaScheda::per($lettore);
    }

    /** @return array<string, mixed>|null */
    public static function per(Segnalazione $s, User $lettore, ?CarbonInterface $ora = null): ?array
    {
        if ($s->data_segnalazione === null) {
            return null;
        }

        return (new self($s, $lettore, Carbon::instance($ora ?? now()), CalendarioUfficio::daImpostazioni()))->calcola();
    }

    /** @return array<string, mixed> */
    private function calcola(): array
    {
        $storico = StoricoOrdinato::di($this->s);
        $this->da = Carbon::parse($this->s->data_segnalazione);
        // Chi lavora vede la storia da quando il lavoro è arrivato a lui (come in Attivita).
        if ($this->lettura === 'lavoro' && ($inizio = Attivita::inizioLavoroPer($this->lettore, $storico)) && $inizio->gt($this->da)) {
            $this->da = $inizio;
        }
        $chiusura = $this->s->data_chiusura ? Carbon::parse($this->s->data_chiusura) : null;
        $this->fineReale = $chiusura ?? $this->ora->copy();
        if ($this->fineReale->lt($this->da)) {
            $this->fineReale = $this->da->copy();
        }
        $scadenza = $this->s->data_scadenza_sla ? Carbon::parse($this->s->data_scadenza_sla) : null;
        // Aperta: la barra arriva alla scadenza, per vedere quanto manca. Chiusa: finisce alla chiusura,
        // una scadenza mai raggiunta schiaccerebbe tutta la storia in un punto (chiusa in 6 minuti, scala di 5 giorni).
        $this->a = $chiusura === null && $scadenza && $scadenza->gt($this->fineReale) ? $scadenza->copy() : $this->fineReale->copy();
        $this->durata = (float) max(1, $this->a->getTimestamp() - $this->da->getTimestamp());

        [$tratti, $pause] = $this->tratti($storico);
        if ($this->pesa($tratti)) {
            [$tratti, $pause] = $this->tratti($storico);
        }
        $eventi = $this->eventi($tratti, $chiusura, $scadenza);
        // Sopra la barra chi ha scritto (scuola, ufficio, ditta), sotto gli avvisi partiti (solo gestore).
        $marcatori = [...$this->raggruppa(array_merge($pause, $this->marcatori())),
            ...array_map(fn ($m) => $m + ['sotto' => true], $this->raggruppa($this->avvisi()))];
        $presenti = array_unique(array_merge(array_column($tratti, 'classe'), array_column($marcatori, 'tipo')));

        $superata = $scadenza !== null && $scadenza->lt($this->fineReale);

        return [
            'da' => $this->da,
            'a' => $this->a,
            'tratti' => $tratti,
            'marcatori' => $marcatori,
            'eventi' => $eventi,
            'bandiere' => $this->bandiere($chiusura, $scadenza),
            'resto' => $this->resto($chiusura, $scadenza),
            'mesi' => $this->mesi($tratti, $chiusura),
            'ora' => $chiusura === null ? $this->posizione($this->ora) : null,
            'scadenza' => $scadenza && $scadenza->lte($this->a) ? $this->posizione($scadenza) : null,
            'superata_da' => $superata ? $this->posizione($scadenza) : null,
            'fine_reale' => $this->posizione($this->fineReale),
            'riassunto' => $this->riassunto($tratti, $chiusura),
            'legenda' => array_intersect_key($this->legenda(), array_flip($presenti)),
        ];
    }

    /** @return array<string, string> */
    private function legenda(): array
    {
        return $this->lettura === 'segnalante'
            ? ['risposta' => "Messaggio dell'ufficio", 'risegnalata' => 'Tuo sollecito o aggiunta'] + self::LEGENDA
            : self::LEGENDA;
    }

    private function posizione(CarbonInterface $t): float
    {
        $ts = $t->getTimestamp();
        foreach ($this->scala as [$t0, $t1, $p0, $p1]) {
            if ($ts <= $t1) {
                $p = $t1 > $t0 ? $p0 + ($ts - $t0) / ($t1 - $t0) * ($p1 - $p0) : $p1;

                return max(0.0, min(100.0, $p));
            }
        }
        $p = ($ts - $this->da->getTimestamp()) / $this->durata * 100;

        return max(0.0, min(100.0, $p));
    }

    /**
     * Scala a pesi: ogni tratto (e l'attesa fino alla scadenza) largo PESO_BASE + ln(1 + giorni).
     * Vero se la scala è cambiata (i tratti vanno ricalcolati).
     *
     * @param  list<Tratto>  $tratti
     */
    private function pesa(array $tratti): bool
    {
        if ($this->da->eq($this->a)) {
            return false;
        }
        $pezzi = [];
        foreach ($tratti as $t) {
            $pezzi[] = [$t['da']->getTimestamp(), $t['a']->getTimestamp()];
        }
        if ($this->a->gt($this->fineReale)) {
            $pezzi[] = [$this->fineReale->getTimestamp(), $this->a->getTimestamp()];
        }
        $pesi = array_map(fn ($p) => self::PESO_BASE + log(1 + max(0, $p[1] - $p[0]) / 86400), $pezzi);
        $totale = array_sum($pesi);
        $p0 = 0.0;
        foreach ($pezzi as $i => [$t0, $t1]) {
            $w = $pesi[$i] / $totale * 100;
            $this->scala[] = [$t0, $t1, $p0, $p0 + $w];
            $p0 += $w;
        }

        return true;
    }

    // ── Tratti ───────────────────────────────────────────────────────────────

    /**
     * @param  Collection<int, StoricoStatoSegnalazione>  $storico
     * @return array{0: list<Tratto>, 1: list<Marcatore>}
     */
    private function tratti(Collection $storico): array
    {
        if ($storico->isEmpty()) {
            $stato = $this->s->statoEnum();
            $noto = $stato === SegnalazioneStato::NUOVA;

            return [[$this->tratto($noto ? $stato : null, null, null, $this->da, $this->fineReale)], []];
        }

        // Permanenze: [stato, assegnatario, chi ha deciso, da]
        $permanenze = [[SegnalazioneStato::NUOVA, null, (int) $this->s->id_utente_segnalazione, $this->da->copy()]];
        $assegnatario = null;
        foreach ($storico as $evento) {
            $quando = Carbon::parse($evento->data_registrazione);
            $quando = $quando->lt($this->da) ? $this->da->copy() : $quando;
            $collegato = (int) $evento->id_utente_collegato;
            $appalto = (int) $evento->id_appalto;
            $stato = SegnalazioneStato::tryFrom((int) $evento->id_stato_segnalazione);
            if ($stato?->isTerminale() || $stato === SegnalazioneStato::NUOVA) {
                // Chiusa (o tornata nuova): nessuno ha più il lavoro. Senza questo, la riapertura
                // ("in carico" con collegato 0) restava della ditta che l'aveva chiusa.
                $assegnatario = null;
            } elseif ($collegato > 0 || $appalto > 0) {
                $assegnatario = $appalto > 0 ? $this->ditta($appalto) : $this->nome($collegato);
            } elseif ($stato === SegnalazioneStato::IN_CARICO && $assegnatario === null && (int) $evento->id_utente > 0) {
                // "Assegna a me" e "Riapri" registrano collegato 0: è di chi l'ha presa.
                $assegnatario = $this->nome((int) $evento->id_utente);
            }
            $permanenze[] = [$stato, $assegnatario, (int) $evento->id_utente, $quando];
        }

        // Ultima permanenza fino alla fine reale; quelle a durata zero spariscono.
        $grezzi = [];
        foreach ($permanenze as $i => [$stato, $chi, $deciso, $inizio]) {
            $fine = isset($permanenze[$i + 1]) ? $permanenze[$i + 1][3] : $this->fineReale;
            if ($fine->gt($inizio)) {
                $grezzi[] = compact('stato', 'chi', 'deciso', 'inizio', 'fine');
            }
        }
        if ($grezzi === []) {
            $ultima = end($permanenze);

            return [[$this->tratto($ultima[0], $ultima[1], $ultima[2], $this->da, $this->fineReale)], []];
        }

        // Pause brevi: marcatore, e il tratto prima le assorbe.
        $pause = [];
        $tenuti = [];
        foreach ($grezzi as $g) {
            $breve = $g['stato'] === SegnalazioneStato::SOSPESA
                && $g['fine']->getTimestamp() - $g['inizio']->getTimestamp() < self::PAUSA_BREVE_SECONDI;
            if ($breve && $tenuti !== []) {
                $tenuti[count($tenuti) - 1]['fine'] = $g['fine'];
                $tenuti[count($tenuti) - 1]['pause'][] = $g;
                $pause[] = $this->marcatore('pausa', $g['inizio'], 'Pausa di '.$this->durataBreve($g['inizio'], $g['fine']));

                continue;
            }
            $ultimo = $tenuti === [] ? null : $tenuti[count($tenuti) - 1];
            if ($ultimo !== null && $this->stessoTratto($ultimo, $g)) {
                $tenuti[count($tenuti) - 1]['fine'] = $g['fine'];

                continue;
            }
            $tenuti[] = $g + ['pause' => []];
        }

        $tratti = array_map(fn ($t) => $this->tratto($t['stato'], $t['chi'], $t['deciso'], $t['inizio'], $t['fine'], $t['pause']), $tenuti);

        return [$tratti, $pause];
    }

    /**
     * Il segnalante non vede chi lavora: "Assegnata" e "Assegnata a ditta" sono lo stesso "Ci stiamo lavorando".
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function stessoTratto(array $a, array $b): bool
    {
        if ($this->lettura === 'segnalante') {
            return $this->titoloSemplice($a['stato']) === $this->titoloSemplice($b['stato']);
        }

        return $a['stato'] === $b['stato'] && $a['chi'] === $b['chi'];
    }

    private function titoloSemplice(?SegnalazioneStato $stato): string
    {
        return $stato?->fraseSegnalante()['titolo'] ?? 'Storia non registrata';
    }

    private function ufficio(): string
    {
        return (string) (Impostazione::get('etichetta_ufficio_segnalante') ?: 'Ufficio manutenzioni');
    }

    /**
     * @param  list<array<string, mixed>>  $pause
     * @return Tratto
     */
    private function tratto(?SegnalazioneStato $stato, ?string $chi, ?int $deciso, Carbon $da, Carbon $a, array $pause = []): array
    {
        $segnalante = $this->lettura === 'segnalante';
        $nome = $segnalante ? $this->titoloSemplice($stato) : ($stato?->etichetta() ?? 'Storia non registrata');
        if ($segnalante) {
            $chi = $stato === null || $stato === SegnalazioneStato::NUOVA ? null : $this->ufficio();
            $deciso = null;
        }
        $decisoDa = $deciso ? $this->nome($deciso) : null;
        $inCorso = $a->getTimestamp() >= $this->fineReale->getTimestamp() && $this->s->data_chiusura === null;
        $durata = $this->durata($da, $a);
        $lavorativi = $this->lavorativi($da, $a);

        $righe = match (true) {
            $stato === SegnalazioneStato::ATTESA_RISPOSTA => $this->righeAttesa($da, $segnalante),
            $segnalante && $stato !== null => array_filter([$nome, $chi, ($stato === SegnalazioneStato::NUOVA ? 'dal ' : '').$this->momento($da)]),
            $stato === null => ['Storia non registrata', 'dal '.$this->momento($da).' al '.$this->momento($a)],
            $stato === SegnalazioneStato::NUOVA => array_filter([
                "Nuova · nessuno l'ha presa",
                'dal '.$this->momento($da).($inCorso ? '' : ' al '.$this->momento($a)),
                $this->avvisati(),
            ]),
            default => [
                $nome.($chi ? ' a '.$chi : ''),
                $decisoDa !== null && $decisoDa === $chi
                    ? 'presa in carico '.$this->momento($da)
                    : ($decisoDa ? 'affidata da '.$decisoDa.' '.$this->momento($da) : $this->momento($da)),
            ],
        };
        // I lavorativi solo quando dicono qualcosa: almeno uno e meno dei giorni di calendario.
        $calendario = (int) $da->copy()->startOfDay()->diffInDays($a->copy()->startOfDay());
        $righe[] = ($inCorso ? 'da ' : 'per ').$durata
            .($lavorativi > 0 && $lavorativi < $calendario ? ' ('.$lavorativi.' '.($lavorativi === 1 ? 'lavorativo' : 'lavorativi').')' : '');
        if ($segnalante && $inCorso && $this->s->data_scadenza_sla) {
            $righe[] = 'prevista entro '.Carbon::parse($this->s->data_scadenza_sla)->locale('it')->isoFormat('dddd D');
        }
        foreach ($pause as $p) {
            $righe[] = 'pausa di '.$this->durataBreve($p['inizio'], $p['fine']).' '.$this->momento($p['inizio']);
        }

        return [
            'stato' => $stato,
            'nome' => $nome,
            // Il segnalante non distingue ditta e operai ("Ci stiamo lavorando"): un solo colore.
            'classe' => $segnalante && $stato === SegnalazioneStato::ASSEGNATA_IMPRESA ? 'assegnata' : self::classe($stato),
            'chi' => $chi,
            'deciso_da' => $decisoDa,
            'da' => $da,
            'a' => $a,
            'sinistra' => $this->posizione($da),
            // Segnalazione appena aperta (intervallo nullo): un tratto pieno, non una barra vuota.
            'larghezza' => $this->da->eq($this->a) ? 100.0 : $this->posizione($a) - $this->posizione($da),
            'durata' => $durata,
            'lavorativi' => $lavorativi,
            'fumetto' => implode(' · ', $righe),
            'cosa' => $segnalante ? $nome : self::cosa($stato),
            ...$this->scritta($stato, $chi, $segnalante, $da, $a, $durata),
        ];
    }

    /** Prima riga del tratto: lo stato in breve. */
    private static function cosa(?SegnalazioneStato $stato): string
    {
        return match ($stato) {
            null => 'Non registrata',
            SegnalazioneStato::ASSEGNATA_IMPRESA => 'Ditta',
            SegnalazioneStato::ATTESA_RISPOSTA => 'Attesa risposta',
            SegnalazioneStato::SOSPESA => 'In pausa',
            SegnalazioneStato::PREVENTIVO_IN_ATTESA => 'Preventivo',
            default => $stato->etichetta(),
        };
    }

    /**
     * Seconda riga del tratto: chi ha il lavoro ("V. Caruso", la ditta) se ci sta, se no le iniziali ("VC", "OLS");
     * senza nessuno (nuova, chiusa, lettura della scuola) da quanto.
     *
     * @return array{scritta: ?string, iniziali: bool}
     */
    private function scritta(?SegnalazioneStato $stato, ?string $chi, bool $segnalante, Carbon $da, Carbon $a, string $durata): array
    {
        if ($segnalante || $chi === null || $stato === null || $stato === SegnalazioneStato::NUOVA) {
            return ['scritta' => $durata, 'iniziali' => false];
        }
        $nome = $stato === SegnalazioneStato::ASSEGNATA_IMPRESA ? $chi : self::abbrevia($chi);
        $spazio = $this->posizione($a) - $this->posizione($da);
        if ($spazio >= self::MARGINE_SCRITTA + mb_strlen($nome) * self::PERCENTUALE_PER_CARATTERE_SCRITTA) {
            return ['scritta' => $nome, 'iniziali' => false];
        }

        return ['scritta' => self::iniziali($chi), 'iniziali' => true];
    }

    /** "Vincenzo Caruso" → "VC", "ORANGE LED SERVICE marzoli paolo" → "OLS" (al massimo tre). */
    private static function iniziali(string $nome): string
    {
        $parole = preg_split('/[\s.\-]+/u', trim($nome), -1, PREG_SPLIT_NO_EMPTY) ?: [$nome];

        return mb_strtoupper(implode('', array_map(fn ($p) => mb_substr($p, 0, 1), array_slice($parole, 0, 3))));
    }

    /** @return list<string> "Chiesto da Anna · ven 13, 10:00: «Quale aula?» · termine ven 27" */
    private function righeAttesa(Carbon $da, bool $segnalante): array
    {
        $r = \App\Models\RichiestaInformazioni::where('id_segnalazione', $this->s->id_segnalazione)
            ->where('created_at', '<=', $da->copy()->addMinutes(5))->orderByDesc('created_at')->orderByDesc('id')->first();
        $termine = $r ? 'termine '.$r->termine_at->locale('it')->isoFormat('ddd D') : null;
        if ($segnalante) {
            return array_values(array_filter(["L'ufficio ti ha chiesto informazioni", $this->momento($da), $termine]));
        }
        $testo = $r ? ': «'.\Illuminate\Support\Str::limit($r->testo, 80).'»' : '';

        return array_values(array_filter([
            'Chiesto da '.($r ? $this->nome((int) $r->id_utente) : 'il comune'),
            $this->momento($da).$testo,
            $termine,
        ]));
    }

    public static function classe(?SegnalazioneStato $stato): string
    {
        return match ($stato) {
            null => 'non-noto',
            SegnalazioneStato::NUOVA => 'nuova',
            SegnalazioneStato::IN_CARICO => 'in-carico',
            SegnalazioneStato::ASSEGNATA_OPERATORE => 'assegnata',
            SegnalazioneStato::ASSEGNATA_IMPRESA => 'ditta',
            SegnalazioneStato::PREVENTIVO_IN_ATTESA => 'preventivo',
            SegnalazioneStato::SOSPESA => 'sospesa',
            SegnalazioneStato::ATTESA_RISPOSTA => 'attesa',
            SegnalazioneStato::COMPLETATA => 'completata',
            default => 'finale',
        };
    }

    // ── Passaggi ─────────────────────────────────────────────────────────────

    /**
     * Tutte le date sotto la barra, solo il giorno (il mese è nella fascia): apertura, chiusura o oggi,
     * scadenza, poi i passaggi dagli ultimi indietro. Una per giorno, solo se non si sovrappongono.
     * Sopra, nelle bandierine e nei tratti, solo cosa e chi.
     *
     * @param  list<Tratto>  $tratti
     * @return list<Evento>
     */
    private function eventi(array $tratti, ?Carbon $chiusura, ?Carbon $scadenza): array
    {
        $giornoDi = fn (CarbonInterface $t) => $this->da->isSameDay($this->a) ? $t->format('H:i') : $t->format('Y-m-d');
        // Precedenza se lo spazio non basta: apertura, chiusura o oggi, scadenza, poi i passaggi dai più recenti.
        $momenti = [$this->da, $chiusura ?? $this->ora];
        if ($scadenza !== null && $scadenza->lte($this->a)) {
            $momenti[] = $scadenza;
        }
        // Chi lavora non vede chi altro ha avuto il lavoro (come in Attivita): niente passaggi prima del suo.
        if ($this->lettura !== 'lavoro') {
            foreach (array_reverse(array_slice($tratti, 1)) as $t) {
                if ($t['stato'] !== null) {
                    $momenti[] = $t['da'];
                }
            }
        }
        // Una data per giorno, sotto il primo momento di quel giorno: una richiesta fatta stamattina ha il
        // numero di oggi dove comincia il suo tratto, non in fondo sotto «Oggi».
        $primo = [];
        foreach ($momenti as $t) {
            $k = $giornoDi($t);
            if (! isset($primo[$k]) || $t->lt($primo[$k])) {
                $primo[$k] = $t;
            }
        }
        $messe = [];
        $giorni = [];
        foreach ($momenti as $t) {
            $k = $giornoDi($t);
            $e = ['posizione' => $this->posizione($primo[$k]), 'testo' => $this->data($primo[$k])];
            if (! in_array($k, $giorni, true) && $this->rigaLibera($messe, $e, 1) === 0) {
                $messe[] = $e;
                $giorni[] = $k;
            }
        }
        usort($messe, fn ($x, $y) => $x['posizione'] <=> $y['posizione']);

        return $messe;
    }

    /**
     * Eventi singoli come bandierine sopra la barra: apertura, chiusura, scadenza, oggi. Testo dentro la
     * bandierina; due vicine non si coprono: la seconda sale di un piano.
     *
     * @return list<array{tipo: string, posizione: float, testo: string, piano: int, verso: string}>
     */
    private function bandiere(?Carbon $chiusura, ?Carbon $scadenza): array
    {
        $bandiere = [[
            'tipo' => 'inizio', 'posizione' => 0.0,
            'testo' => $this->lettura === 'lavoro' ? 'Arrivata' : 'Aperta',
        ]];
        if ($scadenza !== null && $scadenza->lte($this->a)) {
            $scaduta = $scadenza->lt($this->fineReale);
            $bandiere[] = ['tipo' => $scaduta ? 'scaduta' : 'scadenza', 'posizione' => $this->posizione($scadenza),
                'testo' => $scaduta ? 'Scaduta' : 'Scadenza'];
        }
        if ($chiusura !== null) {
            $stato = $this->s->statoEnum();
            $nome = $this->lettura === 'segnalante' ? $this->titoloSemplice($stato) : $stato->etichetta();
            $bandiere[] = ['tipo' => $stato === SegnalazioneStato::COMPLETATA ? 'fine' : 'fine-senza',
                'posizione' => $this->posizione($chiusura), 'testo' => $nome];
        } else {
            $bandiere[] = ['tipo' => 'oggi', 'posizione' => $this->posizione($this->ora), 'testo' => 'Oggi'];
        }
        usort($bandiere, fn ($x, $y) => $x['posizione'] <=> $y['posizione']);

        $messe = [];
        foreach ($bandiere as $b) {
            // Il drappo va a destra dell'asta; verso il bordo destro, a sinistra.
            $b['verso'] = $b['posizione'] > 75 ? 'sinistra' : 'destra';
            $w = mb_strlen($b['testo']) * self::PERCENTUALE_PER_CARATTERE + 2;
            [$da, $a] = $b['verso'] === 'destra' ? [$b['posizione'], $b['posizione'] + $w] : [$b['posizione'] - $w, $b['posizione']];
            $piano = 0;
            while (array_filter($messe, fn ($m) => $m['piano'] === $piano && $da < $m['a'] + 1 && $m['da'] < $a + 1) !== []) {
                $piano++;
            }
            $messe[] = $b + ['piano' => $piano, 'da' => $da, 'a' => $a];
        }

        return array_map(fn ($m) => array_diff_key($m, ['da' => 0, 'a' => 0]), $messe);
    }

    /** Il pezzo di barra tra oggi e la scadenza, con quanto manca. @return array{sinistra: float, larghezza: float, testo: string}|null */
    private function resto(?Carbon $chiusura, ?Carbon $scadenza): ?array
    {
        if ($chiusura !== null || $scadenza === null || $scadenza->lte($this->fineReale)) {
            return null;
        }
        $sinistra = $this->posizione($this->fineReale);

        return [
            'sinistra' => $sinistra,
            'larghezza' => $this->posizione($scadenza) - $sinistra,
            'testo' => 'ancora '.$this->durata($this->fineReale, $scadenza),
        ];
    }

    /**
     * Prima riga in cui un'etichetta a questa posizione non si sovrappone a quelle già messe.
     *
     * @param  list<Evento>  $messe
     * @param  array{posizione: float, testo: string}  $etichetta
     */
    private function rigaLibera(array $messe, array $etichetta, int $righe): ?int
    {
        [$da, $a] = self::ingombro($etichetta);
        for ($r = 0; $r < $righe; $r++) {
            $libera = true;
            foreach ($messe as $m) {
                [$mDa, $mA] = self::ingombro($m);
                if (($m['riga'] ?? 0) === $r && $da < $mA + 1 && $mDa < $a + 1) {
                    $libera = false;
                    break;
                }
            }
            if ($libera) {
                return $r;
            }
        }

        return null;
    }

    /**
     * Spazio (in % della barra) che una data occupa, ancorata come nella vista: ai bordi (sotto il 3%, oltre
     * il 97%) allineata al bordo, altrimenti centrata. Larghezza stimata dal testo su una barra di ~1000 px.
     *
     * @param  array{posizione: float, testo: string}  $e
     * @return array{0: float, 1: float}
     */
    private static function ingombro(array $e): array
    {
        $w = mb_strlen($e['testo']) * self::PERCENTUALE_PER_CARATTERE;
        $p = $e['posizione'];

        return match (true) {
            $p < 3 => [$p, $p + $w],
            $p > 97 => [$p - $w, $p],
            default => [$p - $w / 2, $p + $w / 2],
        };
    }

    /** Data delle etichette: solo il giorno ("17", il mese sta nella fascia sotto); tutto in un giorno: l'ora ("13:22"). */
    private function data(CarbonInterface $t): string
    {
        return $this->da->isSameDay($this->a) ? $t->format('H:i') : $t->format('j');
    }

    /** "Fabrizio Conte" → "F. Conte" */
    private static function abbrevia(string $nome): string
    {
        $parti = preg_split('/\s+/u', trim($nome)) ?: [];
        if (count($parti) < 2) {
            return $nome;
        }

        return mb_substr($parti[0], 0, 1).'. '.implode(' ', array_slice($parti, 1));
    }

    private function avvisati(): ?string
    {
        if ($this->lettura !== 'gestore') {
            return null;
        }
        $n = \App\Models\NotificaSegnalazione::where('id_segnalazione', $this->s->id_segnalazione)
            ->where('tipo', 'NuovaSegnalazioneNotification')->distinct()->count('id_utente');

        return $n > 0 ? 'avvisati: '.$n.' '.($n === 1 ? 'gestore' : 'gestori').' della tipologia' : null;
    }

    // ── Marcatori ────────────────────────────────────────────────────────────

    /**
     * Un punto sulla barra; nel fumetto chi e cosa (in grassetto), quando, il testo e la foto.
     *
     * @return Marcatore
     */
    private function marcatore(string $tipo, CarbonInterface $quando, string $titolo, ?string $testo = null, ?string $foto = null): array
    {
        $voce = ['titolo' => $titolo, 'quando' => $this->momento($quando), 'testo' => $testo, 'foto' => $foto];

        return [
            'tipo' => $tipo, 'posizione' => $this->posizione($quando), 'quanti' => 1,
            'fumetto' => implode(' · ', array_filter([$titolo, $voce['quando'], $testo])), 'voci' => [$voce],
        ];
    }

    /** @return list<Marcatore> */
    private function marcatori(): array
    {
        $marcatori = [];
        $autore = (int) $this->s->id_utente_segnalazione;

        $note = $this->s->note()->visibiliA($this->lettore)->reorder('data')->get();
        foreach ($note as $nota) {
            $quando = Carbon::parse($nota->data);
            $tipo = match ($this->lettura) {
                'gestore' => $this->tipoMarcatore($nota, $autore),
                'segnalante' => $this->tipoPerSegnalante($nota),
                default => $quando->gte($this->da) ? ($this->scrittaDaChiLavora($nota) ? ['lavoro', 'ha scritto'] : ['nota', 'ha scritto']) : null,
            };
            if ($tipo === null) {
                continue;
            }
            $testo = $nota->origine === NotaSegnalazione::ORIGINE_SOLLECITO || trim((string) $nota->testo) === ''
                ? null : '«'.Str::limit(trim((string) $nota->testo), 160).'»';
            $marcatori[] = $this->marcatore($tipo[0], $quando, $this->autore((int) $nota->id_utente).' '.$tipo[1], $testo);
        }

        // Foto e file: come nella Storia, li vede chiunque apra la segnalazione (chi lavora: dal suo arrivo).
        /** @var \App\Models\AllegatoSegnalazione $allegato */
        foreach ($this->s->allegati()->get() as $allegato) {
            $quando = Carbon::parse($allegato->created_at);
            if ($this->lettura === 'lavoro' && $quando->lt($this->da)) {
                continue;
            }
            $foto = str_starts_with((string) $allegato->tipo, 'image/');
            $frase = $allegato->fase === 'dopo' ? 'ha aggiunto una foto del lavoro finito' : ($foto ? 'ha aggiunto una foto' : 'ha allegato un file');
            $marcatori[] = $this->marcatore($foto ? 'foto' : 'file', $quando,
                $this->autore((int) $allegato->id_utente_creazione).' '.$frase,
                $foto ? null : (string) $allegato->nome_originale,
                $allegato->isFotoVisibile() ? route('segnalazioni.allegati.foto', [$this->s->id_segnalazione, $allegato->id_allegato]) : null);
        }

        if ($this->lettura === 'lavoro') {
            return $marcatori;
        }
        $accorpate = $this->s->duplicati()
            ->when($this->lettura === 'segnalante', fn ($q) => $q->where('id_utente_segnalazione', $this->lettore->id))->get();
        foreach ($accorpate as $accorpata) {
            $marcatori[] = $this->marcatore('risegnalata', Carbon::parse($accorpata->data_segnalazione),
                $this->autore((int) $accorpata->id_utente_segnalazione).' l\'ha segnalata di nuovo', '#'.$accorpata->id_segnalazione);
        }

        return $marcatori;
    }

    /**
     * Gestore: ogni scritto è un punto sulla barra, col colore di chi scrive. Le note che motivano un
     * passaggio stanno già nel fumetto del tratto.
     *
     * @return array{0: string, 1: string}|null tipo e frase dopo il nome
     */
    private function tipoMarcatore(NotaSegnalazione $nota, int $autore): ?array
    {
        $daSegnalante = (int) $nota->id_utente === $autore || $this->scrittaDaSegnalante($nota);

        return match (true) {
            (int) $nota->id_utente <= 0 => null,
            $nota->origine === NotaSegnalazione::ORIGINE_SOLLECITO => ['risegnalata', 'ha sollecitato'],
            $nota->origine === NotaSegnalazione::ORIGINE_INTEGRAZIONE => ['scuola', 'ha aggiunto informazioni'],
            $nota->origine === NotaSegnalazione::ORIGINE_RICHIESTA => ['richiesta', 'ha chiesto informazioni'],
            $nota->origine !== null, $nota->motivaUnPassaggio() => null,
            $daSegnalante => ['scuola', 'ha scritto'],
            $this->scrittaDaChiLavora($nota) => ['lavoro', 'ha scritto'],
            (bool) $nota->visibile_web => ['risposta', 'ha risposto a chi ha segnalato'],
            default => ['nota', 'ha scritto una nota interna'],
        };
    }

    private function scrittaDaChiLavora(NotaSegnalazione $nota): bool
    {
        $utente = User::find((int) $nota->id_utente);

        return $utente !== null && LetturaScheda::per($utente) === 'lavoro';
    }

    /**
     * Avvisi partiti (email, Telegram), solo per il gestore: un punto per tipo e minuto, nel fumetto chi
     * li ha ricevuti.
     *
     * @return list<Marcatore>
     */
    private function avvisi(): array
    {
        if ($this->lettura !== 'gestore') {
            return [];
        }
        $gruppi = NotificaSegnalazione::where('id_segnalazione', $this->s->id_segnalazione)
            ->with('utente')->orderBy('created_at')->orderBy('id')->get()
            ->groupBy(fn ($n) => $n->tipo.'|'.$n->created_at?->format('Y-m-d H:i'));
        $avvisi = [];
        foreach ($gruppi as $righe) {
            $prima = $righe->first();
            if ($prima === null || $prima->created_at === null) {
                continue;
            }
            $a = $righe->map(fn ($n) => ($n->utente->name ?? $n->destinatario).' ('.$n->canaleLeggibile().')')->unique()->implode(', ');
            $avvisi[] = $this->marcatore('avviso', Carbon::parse($prima->created_at), 'Avviso «'.$prima->etichetta().'»', 'a '.$a);
        }

        return $avvisi;
    }

    /**
     * Scuola: messaggi dell'ufficio e i propri; mai quelli di altri segnalanti.
     *
     * @return array{0: string, 1: string}|null
     */
    private function tipoPerSegnalante(NotaSegnalazione $nota): ?array
    {
        if ((int) $nota->id_utente === $this->lettore->id) {
            return match ($nota->origine) {
                NotaSegnalazione::ORIGINE_SOLLECITO => ['risegnalata', 'hai sollecitato'],
                NotaSegnalazione::ORIGINE_INTEGRAZIONE => ['scuola', 'hai aggiunto informazioni'],
                default => ['scuola', 'hai scritto'],
            };
        }

        return (int) $nota->id_utente > 0 && ! $this->scrittaDaSegnalante($nota) ? ['risposta', 'ti ha scritto'] : null;
    }

    /** Nome dell'autore come lo vede chi legge: il segnalante vede "Tu" o l'ufficio. */
    private function autore(int $id): string
    {
        if ($this->lettura !== 'segnalante') {
            return $this->nome($id);
        }

        return $id === $this->lettore->id ? 'Tu' : $this->ufficio();
    }

    private function scrittaDaSegnalante(NotaSegnalazione $nota): bool
    {
        $utente = User::find((int) $nota->id_utente);

        return $utente !== null && LetturaScheda::per($utente) === 'segnalante';
    }

    /**
     * @param  list<Marcatore>  $marcatori
     * @return list<Marcatore>
     */
    private function raggruppa(array $marcatori): array
    {
        usort($marcatori, fn ($x, $y) => $x['posizione'] <=> $y['posizione']);
        $gruppi = [];
        foreach ($marcatori as $m) {
            $i = count($gruppi) - 1;
            // Vicini si coprirebbero: un punto solo col numero, nel fumetto tutte le voci (anche di tipo diverso).
            if ($i >= 0 && $m['posizione'] - $gruppi[$i]['posizione'] < self::RAGGRUPPA_ENTRO) {
                $gruppi[$i]['quanti']++;
                $gruppi[$i]['fumetto'] .= "\n".$m['fumetto'];
                $gruppi[$i]['voci'] = [...$gruppi[$i]['voci'], ...$m['voci']];

                continue;
            }
            $gruppi[] = $m;
        }

        // Tipi diversi troppo vicini si coprirebbero: il secondo sale di una riga.
        $ultimoInBasso = null;
        foreach ($gruppi as $i => $g) {
            $sopra = $ultimoInBasso !== null && $g['posizione'] - $ultimoInBasso < self::RAGGRUPPA_ENTRO;
            $gruppi[$i]['riga'] = $sopra ? 1 : 0;
            if (! $sopra) {
                $ultimoInBasso = $g['posizione'];
            }
        }

        return $gruppi;
    }

    // ── Mesi ─────────────────────────────────────────────────────────────────

    /**
     * Fascia dei mesi sotto le date ("novembre | dicembre"): le date dicono solo il giorno.
     *
     * @param  list<Tratto>  $tratti
     * @return list<array{sinistra: float, larghezza: float, nome: ?string}>
     */
    private function mesi(array $tratti, ?Carbon $chiusura): array
    {
        // Momenti in cui succede qualcosa: il confine del mese va sul primo di quel mese, non sulla mezzanotte
        // interpolata (sulla scala a pesi cadrebbe in mezzo a un tratto, lontano dalla sua data).
        // Tutto in un giorno: sotto ci sono le ore, la fascia dice il giorno intero.
        if ($this->da->isSameDay($this->a)) {
            return [['sinistra' => 0.0, 'larghezza' => 100.0, 'nome' => ucfirst($this->da->copy()->locale('it')->isoFormat('dddd D MMMM'))]];
        }
        $momenti = array_map(fn ($t) => $t['da'], array_slice($tratti, 1));
        if ($chiusura !== null) {
            $momenti[] = $chiusura;
        }
        $inizi = [];
        for ($m = $this->da->copy()->startOfMonth(); $m->lte($this->a); $m = $m->copy()->addMonthNoOverflow()) {
            if ($m->lte($this->da)) {
                $inizi[] = [$m->copy(), 0.0];

                continue;
            }
            $fine = $m->copy()->addMonthNoOverflow();
            $primo = collect($momenti)->filter(fn ($t) => $t->gte($m) && $t->lt($fine))->sort()->first();
            $inizi[] = [$m->copy(), $this->posizione($primo ?? $m)];
        }
        $mesi = [];
        foreach ($inizi as $i => [$m, $sinistra]) {
            $larghezza = ($inizi[$i + 1][1] ?? 100.0) - $sinistra;
            $mesi[] = [
                'sinistra' => $sinistra,
                'larghezza' => $larghezza,
                'nome' => $larghezza >= self::LARGHEZZA_ETICHETTA ? ucfirst($m->locale('it')->monthName) : null,
            ];
        }

        return $mesi;
    }

    // ── Riassunto ────────────────────────────────────────────────────────────

    /** @param  list<Tratto>  $tratti */
    private function riassunto(array $tratti, ?Carbon $chiusura): string
    {
        if ($chiusura !== null) {
            return 'Chiusa in '.$this->giorni($this->da, $chiusura);
        }
        if ($this->lettura === 'lavoro') {
            return ($this->lettore->hasRole('impresa') ? 'Assegnata alla tua ditta da ' : 'Assegnata a te da ').$this->giorni($this->da, $this->ora);
        }
        if ($this->lettura === 'segnalante') {
            // Frase neutra: nessun giudizio sui tempi dell'ufficio.
            $presa = collect($tratti)->first(fn ($t) => $t['stato'] !== null && $t['stato'] !== SegnalazioneStato::NUOVA);

            return 'Aperta da '.$this->giorni($this->da, $this->ora)
                .($presa ? ' · presa in carico '.$presa['da']->copy()->locale('it')->dayName : '');
        }

        $parti = [];
        $nuova = $tratti[0]['stato'] === SegnalazioneStato::NUOVA ? $tratti[0] : null;
        if ($nuova !== null && Giorni::giorniDiCalendario($nuova['da'], $nuova['a']) >= 1) {
            $parti[] = $this->giorni($nuova['da'], $nuova['a'])." senza che nessuno la aprisse";
        }
        $attuale = $tratti[count($tratti) - 1];
        if ($attuale['stato'] !== null && $attuale['stato'] !== SegnalazioneStato::NUOVA) {
            $chiusi = $this->giorniChiusi($attuale['da'], $attuale['a']);
            $parti[] = $this->giorni($attuale['da'], $attuale['a']).' '.mb_strtolower($attuale['nome'])
                .($chiusi > 0 ? ' (di cui '.$chiusi.' di fine settimana)' : '');
        }

        return implode(' · ', $parti);
    }

    // ── Parole ───────────────────────────────────────────────────────────────

    private function giorni(CarbonInterface $da, CarbonInterface $a): string
    {
        $n = Giorni::giorniDiCalendario($da, $a);

        return match (true) {
            $n <= 0 => 'meno di un giorno',
            $n === 1 => '1 giorno',
            default => $n.' giorni',
        };
    }

    private function durata(CarbonInterface $da, CarbonInterface $a): string
    {
        return Giorni::giorniDiCalendario($da, $a) >= 1 ? $this->giorni($da, $a) : $this->durataBreve($da, $a);
    }

    private function durataBreve(CarbonInterface $da, CarbonInterface $a): string
    {
        $secondi = max(0, $a->getTimestamp() - $da->getTimestamp());
        if ($secondi < 3600) {
            $m = max(1, intdiv($secondi, 60));

            return $m.' '.($m === 1 ? 'minuto' : 'minuti');
        }
        $h = intdiv($secondi, 3600);

        return $h.' '.($h === 1 ? 'ora' : 'ore');
    }

    /** Giorni lavorativi dopo quello d'inizio, fino a quello di fine compreso. */
    private function lavorativi(CarbonInterface $da, CarbonInterface $a): int
    {
        $n = 0;
        for ($g = Carbon::instance($da)->startOfDay()->addDay(); $g->lte($a); $g = $g->copy()->addDay()) {
            if ($this->calendario->fascia($g) !== null) {
                $n++;
            }
        }

        return $n;
    }

    private function giorniChiusi(CarbonInterface $da, CarbonInterface $a): int
    {
        $n = 0;
        for ($g = Carbon::instance($da)->startOfDay()->addDay(); $g->lte($a); $g = $g->copy()->addDay()) {
            if ($this->calendario->fascia($g) === null) {
                $n++;
            }
        }

        return $n;
    }

    /** "ven 13, 08:16" */
    private function momento(CarbonInterface $t): string
    {
        return Carbon::instance($t)->locale('it')->isoFormat('ddd D MMM, HH:mm');
    }

    private function nome(int $id): string
    {
        if ($id <= 0) {
            return 'Sistema';
        }

        return $this->nomi[$id] ??= (User::whereKey($id)->value('name') ?: 'Utente #'.$id);
    }

    private function ditta(int $idAppalto): string
    {
        $idImpresa = Appalto::whereKey($idAppalto)->value('id_impresa');

        return ($idImpresa ? Impresa::whereKey($idImpresa)->value('ragione_sociale') : null) ?: 'una ditta';
    }
}
