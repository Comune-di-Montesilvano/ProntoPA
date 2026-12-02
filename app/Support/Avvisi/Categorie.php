<?php

namespace App\Support\Avvisi;

use App\Models\Impostazione;
use App\Models\Segnalazione;
use App\Notifications\Riepilogo\Raggruppabile;

/**
 * Categorie di avviso e loro ritmo (1.0.23). Principio del committente: quello che riguarda il lavoro in
 * corso parte subito a chi ce l'ha in carico; in riepilogo restano solo nuove (salvo priorità alta o
 * critica), esiti e ritardi, col ritmo scelto dall'admin.
 */
final class Categorie
{
    public const RITMO_SUBITO = 'subito';

    public const RITMO_DUE_ORE = 'due_ore';

    public const RITMO_DUE_VOLTE = 'due_volte';

    public const RITMO_GIORNO = 'giorno';

    /** Ritmo delle righe rimaste in attesa da prima della 1.0.23: trattato come `due_ore`. */
    public const RITMO_ORA_LEGACY = 'ora';

    /** Ordine delle sezioni nel riepilogo. */
    public const ORDINE = ['assegnazioni', 'solleciti', 'richieste', 'lavoro', 'scadenze', 'nuove', 'inattivita', 'esiti'];

    /** Sempre subito, non configurabili. */
    public const IMMEDIATE = ['assegnazioni', 'solleciti', 'richieste', 'lavoro'];

    /** In riepilogo, ritmo scelto dall'admin (ordine della pagina Regole di lavoro → Avvisi). */
    public const CONFIGURABILI = ['nuove', 'esiti', 'scadenze', 'inattivita'];

    public const RITMI_CONFIGURABILI = [self::RITMO_DUE_ORE, self::RITMO_DUE_VOLTE, self::RITMO_GIORNO];

    /** Priorità da cui una nuova segnalazione parte subito (3 = Alta, 4 = Critica). */
    public const PRIORITA_SUBITO = 3;

    /** @var array<string, string> */
    public const DEFAULT = [
        'nuove'      => self::RITMO_DUE_ORE,
        'esiti'      => self::RITMO_DUE_VOLTE,
        'scadenze'   => self::RITMO_DUE_VOLTE,
        'inattivita' => self::RITMO_DUE_VOLTE,
    ];

    private const ETICHETTE = [
        'assegnazioni' => 'Assegnate a te',
        'solleciti'    => 'Solleciti',
        'richieste'    => 'Richieste di informazioni',
        'lavoro'       => 'Da seguire',
        'scadenze'     => 'Scadenze',
        'nuove'        => 'Nuove',
        'inattivita'   => 'Ferme o archiviate',
        'esiti'        => 'Esiti',
    ];

    public static function etichetta(string $categoria): string
    {
        return self::ETICHETTE[$categoria] ?? $categoria;
    }

    /** Ritmo della categoria: `subito` per le immediate, altrimenti quello salvato se valido o il default. */
    public static function ritmo(string $categoria): string
    {
        if (in_array($categoria, self::IMMEDIATE, true)) {
            return self::RITMO_SUBITO;
        }

        $default = self::DEFAULT[$categoria] ?? self::RITMO_GIORNO;
        $valore = Impostazione::get("avvisi_ritmo_$categoria", $default);

        return in_array($valore, self::RITMI_CONFIGURABILI, true) ? $valore : $default;
    }

    /** Come `ritmo()`, ma una nuova segnalazione con priorità alta o critica parte subito. */
    public static function ritmoPer(Raggruppabile $notifica): string
    {
        $categoria = $notifica->categoriaRiepilogo();
        if ($categoria === 'nuove') {
            $priorita = (int) Segnalazione::query()->whereKey($notifica->segnalazioneRiepilogo())->value('livello_priorita');
            if ($priorita >= self::PRIORITA_SUBITO) {
                return self::RITMO_SUBITO;
            }
        }

        return self::ritmo($categoria);
    }
}
