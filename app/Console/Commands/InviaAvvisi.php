<?php

namespace App\Console\Commands;

use App\Jobs\InviaRiepilogo;
use App\Models\AvvisoInAttesa;
use App\Models\Impostazione;
use App\Models\Impresa;
use App\Models\User;
use App\Support\Avvisi\Categorie;
use App\Support\Avvisi\ProssimoGiro;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Giro del riepilogo degli avvisi (1.0.23). Schedulato ogni 15 minuti: decide da sé quali giri cadono
 * adesso (`ProssimoGiro::giriAl`): mattino (tutti i ritmi + quadro), pomeriggio (due volte al giorno e
 * ogni 2 ore), ogni 2 ore. Per destinatario prenota le righe (`giro`) e accoda un job: un giro
 * concorrente non le riprende. Righe rimaste col ritmo `ora` (prima della 1.0.23) = ogni 2 ore.
 */
class InviaAvvisi extends Command
{
    protected $signature = 'avvisi:invia {--giro= : giorno | due_volte | due_ore (solo per prove, a qualunque ora)} {--forza : invia tutti i ritmi subito, quadro compreso}';

    protected $description = 'Invia il riepilogo degli avvisi in attesa (decide da sé quali giri cadono adesso)';

    private const GIORNI_CONSERVAZIONE = 30;

    /** Prenotazione di un job mai concluso (worker ucciso): oltre, le righe tornano libere. */
    private const ORE_PRENOTAZIONE = 3;

    private const GIRI = [
        Categorie::RITMO_GIORNO    => [Categorie::RITMO_GIORNO, Categorie::RITMO_DUE_VOLTE, Categorie::RITMO_DUE_ORE],
        Categorie::RITMO_DUE_VOLTE => [Categorie::RITMO_DUE_VOLTE, Categorie::RITMO_DUE_ORE],
        Categorie::RITMO_DUE_ORE   => [Categorie::RITMO_DUE_ORE],
    ];

    public function handle(): int
    {
        AvvisoInAttesa::riallineaRitmi();
        $giro = $this->option('giro');
        if ($this->option('forza')) {
            $ritmi = self::GIRI[Categorie::RITMO_GIORNO];
        } elseif ($giro !== null) {
            if (! isset(self::GIRI[$giro])) {
                $this->error('Giro non valido: usa giorno, due_volte o due_ore.');

                return self::INVALID;
            }
            $ritmi = self::GIRI[$giro];
        } else {
            $ritmi = ProssimoGiro::daImpostazioni()->giriAl($this->quartoDOra());
        }

        if ($ritmi === []) {
            $this->info('Nessun giro adesso.');
            $this->pulisci();

            return self::SUCCESS;
        }

        $mattino = in_array(Categorie::RITMO_GIORNO, $ritmi, true);
        if (in_array(Categorie::RITMO_DUE_ORE, $ritmi, true)) {
            $ritmi[] = Categorie::RITMO_ORA_LEGACY;
        }
        $accodati = 0;

        $righe = AvvisoInAttesa::query()->inAttesa()->whereNull('giro')
            ->whereIn('ritmo', $ritmi)
            ->get(['id', 'destinatario_tipo', 'id_utente', 'email']);

        $chiavi = [];
        foreach ($righe->groupBy(fn (AvvisoInAttesa $r) => $r->chiaveDestinatario()) as $chiave => $gruppo) {
            $chiave = (string) $chiave;
            $uuid = (string) Str::uuid();
            $prenotate = AvvisoInAttesa::query()->whereIn('id', $gruppo->pluck('id')->all())
                ->whereNull('giro')->inAttesa()
                ->update(['giro' => $uuid]);
            if ($prenotate === 0) {
                continue; // già prese da un giro concorrente: il quadro, se serve, parte sotto
            }
            $chiavi[$chiave] = true;
            InviaRiepilogo::dispatch($uuid, $chiave, $mattino && $this->primoQuadroDiOggi($chiave));
            $accodati++;
        }

        // Il quadro del mattino arriva anche a chi non ha avvisi in attesa (il job salta se è vuoto).
        if ($mattino && Impostazione::get('digest_enabled', false)) {
            foreach ($this->destinatariQuadro() as $chiave) {
                if (isset($chiavi[$chiave]) || ! $this->primoQuadroDiOggi($chiave)) {
                    continue;
                }
                InviaRiepilogo::dispatch((string) Str::uuid(), $chiave, true);
                $accodati++;
            }
        }

        $this->pulisci();
        $this->info("Riepiloghi accodati: $accodati.");

        return self::SUCCESS;
    }

    /**
     * Adesso, al quarto d'ora: con `schedule:run; sleep 60` e runInBackground il comando può partire il
     * minuto dopo quello schedulato, e il giro non va perso.
     */
    private function quartoDOra(): Carbon
    {
        $adesso = now()->setTimezone((string) config('app.timezone'))->startOfMinute();

        return $adesso->setTime($adesso->hour, intdiv($adesso->minute, 15) * 15);
    }

    /** Una sola volta al giorno per destinatario, anche se il giro del mattino viene rilanciato. */
    private function primoQuadroDiOggi(string $chiave): bool
    {
        return Cache::add('avvisi:quadro:'.now()->format('Y-m-d').':'.$chiave, true, now()->addDay());
    }

    /**
     * Chi può avere un quadro: gestori, operai e persone delle ditte attivi, più le email aziendali
     * delle ditte attive che non coincidono con quella di una loro persona (avrebbe il quadro doppio).
     *
     * @return list<string>
     */
    private function destinatariQuadro(): array
    {
        $utenti = User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['gestore', 'operaio', 'impresa']))
            ->with('roles')
            ->get()
            ->filter(fn (User $u) => $u->attivo !== false)
            ->values();

        $chiavi = $utenti->map(fn (User $u) => 'u:'.$u->id)->all();

        $emailPersone = [];
        foreach ($utenti as $u) {
            if ($u->id_impresa && $u->hasRole('impresa')) {
                $emailPersone[(int) $u->id_impresa][] = mb_strtolower(trim((string) $u->email));
            }
        }

        foreach (Impresa::query()->where('attiva', true)->get(['id_impresa', 'email']) as $impresa) {
            $email = mb_strtolower(trim((string) $impresa->email));
            if ($email === '' || in_array($email, $emailPersone[(int) $impresa->id_impresa] ?? [], true)) {
                continue;
            }
            $chiavi[] = 'e:'.$email;
        }

        return array_values(array_unique($chiavi));
    }

    private function pulisci(): void
    {
        $limite = now()->subDays(self::GIORNI_CONSERVAZIONE);
        AvvisoInAttesa::query()
            ->where(fn ($q) => $q->where('inviata_at', '<', $limite)->orWhere('scartata_at', '<', $limite))
            ->delete();

        AvvisoInAttesa::query()->inAttesa()->whereNotNull('giro')
            ->where('updated_at', '<', now()->subHours(self::ORE_PRENOTAZIONE))
            ->update(['giro' => null]);
    }
}
