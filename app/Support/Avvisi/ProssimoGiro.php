<?php

namespace App\Support\Avvisi;

use App\Models\Impostazione;
use App\Services\Sla\CalendarioUfficio;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Quando parte il riepilogo degli avvisi (1.0.23): regole condivise tra `avvisi:invia` (che decide quali
 * giri cadono adesso) e la scheda (che dice quando partirà un avviso in attesa). Solo giorni lavorativi.
 * - mattino: a `digest_ora`, porta tutti i ritmi e il quadro;
 * - pomeriggio: a `avvisi_ora_pomeriggio` (se in fascia), porta `due_volte` e `due_ore`;
 * - ogni 2 ore: ore piene da quella di apertura, a passo 2, più la chiusura portata al quarto d'ora.
 * Un giro porta con sé anche le righe dei ritmi più frequenti: `giorno` ⊃ `due_volte` ⊃ `due_ore`.
 */
final class ProssimoGiro
{
    private const GIORNI_ORIZZONTE = 14;

    /** Ritmi inviati da ciascun giro (il mattino vince se coincide con altri). */
    private const GIRO_MATTINO = [Categorie::RITMO_GIORNO, Categorie::RITMO_DUE_VOLTE, Categorie::RITMO_DUE_ORE];

    private const GIRO_POMERIGGIO = [Categorie::RITMO_DUE_VOLTE, Categorie::RITMO_DUE_ORE];

    private const GIRO_DUE_ORE = [Categorie::RITMO_DUE_ORE];

    public function __construct(private readonly CalendarioUfficio $calendario) {}

    public static function daImpostazioni(): self
    {
        return new self(CalendarioUfficio::daImpostazioni());
    }

    /** Chiusura portata al quarto d'ora successivo (lo schedule gira ogni 15 minuti). */
    public static function aiQuartiDOra(CarbonInterface $chiusura): Carbon
    {
        $c = Carbon::instance($chiusura)->startOfMinute();
        $resto = $c->minute % 15;

        return $resto === 0 ? $c : $c->addMinutes(15 - $resto);
    }

    /** Un giro ogni 2 ore a meno di questo da mattino o pomeriggio si salta: lo copre quello. */
    private const MINUTI_VICINANZA = 60;

    /**
     * Orari del giro ogni 2 ore di un giorno (vuoto se chiuso), senza quelli a ridosso del mattino o
     * del pomeriggio (1.0.24: niente due riepiloghi a un quarto d'ora). @return list<Carbon>
     */
    public function orariDueOre(CarbonInterface $giorno): array
    {
        $vicini = array_filter([
            $this->mattino(Carbon::instance($giorno)->startOfDay()->subSecond()),
            $this->pomeriggio(Carbon::instance($giorno)->startOfDay()->subSecond()),
        ]);

        return array_values(array_filter($this->orariDueOreTutti($giorno), function (Carbon $o) use ($vicini) {
            foreach ($vicini as $v) {
                if (! $v->equalTo($o) && abs($v->getTimestamp() - $o->getTimestamp()) < self::MINUTI_VICINANZA * 60) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** @return list<Carbon> */
    private function orariDueOreTutti(CarbonInterface $giorno): array
    {
        $fascia = $this->calendario->fascia($giorno);
        if ($fascia === null) {
            return [];
        }
        [$apertura, $chiusura] = $fascia;

        $primo = $apertura->copy()->startOfHour();
        if ($primo->lt($apertura)) {
            $primo->addHour();
        }
        $orari = [];
        for ($o = $primo->copy(); $o->lte($chiusura); $o->addHours(2)) {
            $orari[] = $o->copy();
        }
        $fine = self::aiQuartiDOra($chiusura);
        if (! collect($orari)->contains(fn (Carbon $o) => $o->equalTo($fine))) {
            $orari[] = $fine;
        }

        return $orari;
    }

    /**
     * Ritmi da inviare nel quarto d'ora `$momento` (già normalizzato): mattino, pomeriggio, ogni 2 ore
     * o nessuno. @return list<string>
     */
    public function giriAl(CarbonInterface $momento): array
    {
        $momento = Carbon::instance($momento)->setTimezone((string) config('app.timezone'));
        if ($this->calendario->fascia($momento) === null) {
            return [];
        }
        $primaDi = $momento->copy()->subMinute();

        if ($this->mattino($primaDi)?->equalTo($momento)) {
            return self::GIRO_MATTINO;
        }
        if ($this->pomeriggio($primaDi)?->equalTo($momento)) {
            return self::GIRO_POMERIGGIO;
        }
        foreach ($this->orariDueOre($momento) as $orario) {
            if ($orario->equalTo($momento)) {
                return self::GIRO_DUE_ORE;
            }
        }

        return [];
    }

    /** Prossimo giro ogni 2 ore strettamente dopo `$da`. */
    public function dueOre(CarbonInterface $da): ?Carbon
    {
        $giorno = Carbon::instance($da)->setTimezone((string) config('app.timezone'))->startOfDay();
        for ($i = 0; $i <= self::GIORNI_ORIZZONTE; $i++, $giorno = $giorno->copy()->addDay()) {
            foreach ($this->orariDueOre($giorno) as $orario) {
                if ($orario->gt($da)) {
                    return $orario;
                }
            }
        }

        return null;
    }

    /** Prossimo giro del mattino strettamente dopo `$da`. */
    public function mattino(CarbonInterface $da): ?Carbon
    {
        return $this->allOra((string) Impostazione::get('digest_ora', '07:30'), '07:30', $da, false);
    }

    /** Prossimo giro del pomeriggio strettamente dopo `$da` (solo se l'ora cade nella fascia del giorno). */
    public function pomeriggio(CarbonInterface $da): ?Carbon
    {
        return $this->allOra((string) Impostazione::get('avvisi_ora_pomeriggio', '14:00'), '14:00', $da, true);
    }

    /** Quando parte un avviso in attesa: il primo giro futuro che porta il suo ritmo (`ora` legacy = `due_ore`). */
    public function perRitmo(string $ritmo, CarbonInterface $da): ?Carbon
    {
        $candidati = match ($ritmo) {
            Categorie::RITMO_GIORNO => [$this->mattino($da)],
            Categorie::RITMO_DUE_VOLTE => [$this->mattino($da), $this->pomeriggio($da)],
            Categorie::RITMO_DUE_ORE, Categorie::RITMO_ORA_LEGACY => [$this->mattino($da), $this->pomeriggio($da), $this->dueOre($da)],
            default => [],
        };
        $candidati = array_filter($candidati);

        return $candidati === [] ? null : collect($candidati)->sortBy(fn (Carbon $c) => $c->getTimestamp())->first();
    }

    private function allOra(string $ora, string $default, CarbonInterface $da, bool $soloInFascia): ?Carbon
    {
        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $ora, $m)) {
            preg_match('/^(\d\d):(\d\d)$/', $default, $m);
        }

        $giorno = Carbon::instance($da)->setTimezone((string) config('app.timezone'))->startOfDay();
        for ($i = 0; $i <= self::GIORNI_ORIZZONTE; $i++, $giorno = $giorno->copy()->addDay()) {
            $fascia = $this->calendario->fascia($giorno);
            if ($fascia === null) {
                continue;
            }
            // Al quarto d'ora: lo schedule gira ogni 15 minuti (07:40 → 07:45).
            $giro = self::aiQuartiDOra($giorno->copy()->setTime((int) $m[1], (int) $m[2]));
            if ($soloInFascia && ($giro->lt($fascia[0]) || $giro->gt($fascia[1]))) {
                continue;
            }
            if ($giro->gt($da)) {
                return $giro;
            }
        }

        return null;
    }
}
