<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Impostazione;
use App\Services\Admin\ProveIntegrazioni;
use App\Services\Directory\Directory;
use App\Services\Impostazioni\SalvaImpostazioni;
use App\Services\Oidc\OidcConfig;
use App\Services\TelegramBotService;
use App\Support\FotoBotTelegram;
use App\Support\Impostazioni\Sezioni;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class IntegrazioniController extends Controller
{
    /** Sezioni di questa pagina: slug in URL => nome in Sezioni. */
    public const SEZIONI = [
        'spid' => 'INTEGRAZIONI_SPID',
        'telegram' => 'INTEGRAZIONI_TELEGRAM',
        'webhook' => 'INTEGRAZIONI_WEBHOOK',
        'utenzepa' => 'INTEGRAZIONI_UTENZEPA',
        'ai' => 'INTEGRAZIONI_AI',
        'antivirus' => 'INTEGRAZIONI_ANTIVIRUS',
        'allegati' => 'INTEGRAZIONI_ALLEGATI',
        'miur' => 'INTEGRAZIONI_MIUR',
        'deleghe' => 'INTEGRAZIONI_DELEGHE',
    ];

    /** Sezioni con il tasto "Prova". */
    public const CON_PROVA = ProveIntegrazioni::SLUG;

    public function index(OidcConfig $oidc, Directory $directory): View
    {
        $problemiSpid = $oidc->problemi();
        $attivo = [
            'spid' => $problemiSpid === [],
            'telegram' => filled(Impostazione::get('telegram_bot_token')),
            'webhook' => filled(Impostazione::get('webhook_cittadini_url')),
            'utenzepa' => app(\App\Services\UtenzePa\UtenzePa::class)->configurato(),
            'ai' => (bool) Impostazione::get('ai_enabled', false),
            'antivirus' => (bool) Impostazione::get('antivirus_enabled', false),
        ];
        $motivi = [
            'spid' => implode(' ', $problemiSpid),
            'telegram' => $attivo['telegram'] ? '' : 'Manca il token del bot.',
            'webhook' => $attivo['webhook'] ? '' : 'Manca l\'indirizzo a cui inviare gli aggiornamenti.',
            'utenzepa' => $attivo['utenzepa'] ? '' : 'Servono l\'indirizzo e un segreto di almeno 32 caratteri, uguale a quello di UtenzePA.',
            'ai' => $attivo['ai'] ? '' : 'Spenta: titolo, suggerimenti e ricerca dei duplicati simili non sono disponibili.',
            'antivirus' => $attivo['antivirus'] ? '' : 'Spento: gli allegati non vengono controllati.',
        ];

        $esiti = [];
        foreach (self::CON_PROVA as $slug) {
            $esiti[$slug] = Cache::get(app(ProveIntegrazioni::class)->chiave($slug));
        }

        return view('admin.integrazioni', [
            'slugs' => array_keys(self::SEZIONI),
            'attivo' => $attivo,
            'motivi' => $motivi,
            'esiti' => $esiti,
            'conProva' => self::CON_PROVA,
            'redirectUri' => $oidc->redirectUri(),
            'urlTelegram' => app(TelegramBotService::class)->urlWebhook(),
            'syncConfigurata' => $directory->syncConfigurata(),
        ]);
    }

    public function update(Request $request, string $sezione, SalvaImpostazioni $salva): RedirectResponse
    {
        $salva->salva(self::SEZIONI[$sezione], $request->input('impostazioni', []), (array) $request->input('impostazioni_rimuovi', []));

        // Un esito di prova fallito non deve sopravvivere alla correzione.
        Cache::forget(app(ProveIntegrazioni::class)->chiave($sezione));

        if ($sezione === 'telegram') {
            return $this->collegaTelegram();
        }

        return back()->with('success', 'Impostazioni salvate.');
    }

    /**
     * Telegram con un solo tasto (1.0.9): dal token ProntoPA legge il nome del bot, genera il segreto,
     * registra il webhook, imposta il menu dei comandi e fa la prova. Prima servivano la console
     * (`telegram:set-webhook`) e BotFather (/setcommands).
     */
    private function collegaTelegram(): RedirectResponse
    {
        $bot = app(TelegramBotService::class);
        if (! $bot->isConfigured()) {
            return back()->with('success', 'Impostazioni salvate.');
        }

        $username = $bot->botVerificato();
        if ($username === null) {
            return $this->esito('telegram', false, 'Telegram non riconosce il token: ricopialo da @BotFather e salva di nuovo.');
        }
        Impostazione::set('telegram_bot_username', $username);

        if (! $bot->registraWebhook()) {
            return $this->esito('telegram', false, "Il bot @{$username} esiste, ma Telegram ha rifiutato il collegamento: l'indirizzo {$bot->urlWebhook()} deve essere pubblico e in HTTPS.");
        }

        // Menu dei comandi, nome, descrizioni e foto del bot: tutto dai dati dell'ente (1.0.11).
        $esiti = [
            'menu dei comandi' => $bot->impostaComandi(),
            'nome e descrizione' => $bot->impostaProfilo((string) Impostazione::get('ente_nome', '')),
        ];
        // Telegram non riusa le foto (ogni invio si aggiunge allo storico del bot): solo se il logo è cambiato.
        $foto = FotoBotTelegram::daLogo();
        if ($foto !== null && $foto['hash'] !== Impostazione::get('telegram_foto_hash')) {
            $esiti['foto (logo dell\'ente)'] = $bot->impostaFoto($foto['jpeg']);
            if ($esiti['foto (logo dell\'ente)']) {
                Impostazione::set('telegram_foto_hash', $foto['hash']);
            }
        }
        $fatti = array_keys(array_filter($esiti));
        $mancati = array_keys(array_filter($esiti, fn ($ok) => ! $ok));

        [$ok, $messaggio] = app(ProveIntegrazioni::class)->prova('telegram');
        if ($ok) {
            $messaggio = 'Salvato e collegato. '.$messaggio
                .($fatti !== [] ? ' Impostati: '.implode(', ', $fatti).'.' : '')
                .($mancati !== [] ? ' Non impostati: '.implode(', ', $mancati).' (salva di nuovo per riprovare).' : '');
        }

        return $this->esito('telegram', $ok, $messaggio);
    }

    private function esito(string $sezione, bool $ok, string $messaggio): RedirectResponse
    {
        app(ProveIntegrazioni::class)->registra($sezione, $ok, $messaggio);

        return back()->with($ok ? 'success' : 'error', $messaggio);
    }

    public function prova(string $sezione): RedirectResponse
    {
        abort_unless(in_array($sezione, ProveIntegrazioni::SLUG, true), 404);
        [$ok, $messaggio] = app(ProveIntegrazioni::class)->prova($sezione);

        return $this->esito($sezione, $ok, $messaggio);
    }
}
