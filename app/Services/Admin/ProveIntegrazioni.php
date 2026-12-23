<?php

namespace App\Services\Admin;

use App\Models\Impostazione;
use App\Services\ClamAvService;
use App\Services\Oidc\OidcClient;
use App\Services\Oidc\OidcConfig;
use App\Services\OllamaService;
use App\Services\TelegramBotService;
use App\Services\UtenzePa\UtenzePa;
use Illuminate\Support\Facades\Cache;

/**
 * Prove dei servizi esterni (SPID, Telegram, assistente AI, antivirus): dal tasto «Prova» della pagina
 * Integrazioni e, ogni ora, da `integrazioni:verifica`. L'esito sta in cache `integrazioni:prova:<slug>`
 * e lo legge Stato del sistema, che non fa mai chiamate di rete.
 */
class ProveIntegrazioni
{
    public const SLUG = ['spid', 'telegram', 'utenzepa', 'ai', 'antivirus'];

    /** Più del giro orario: un giro saltato non fa tornare grigio il riquadro; uno scheduler fermo sì. */
    public const VALIDITA_MINUTI = 180;

    public function chiave(string $slug): string
    {
        return "integrazioni:prova:$slug";
    }

    /** Integrazione accesa (configurata): solo queste si provano da sole. */
    public function accesa(string $slug): bool
    {
        return match ($slug) {
            'spid' => app(OidcConfig::class)->problemi() === [],
            'telegram' => filled(Impostazione::get('telegram_bot_token')),
            'utenzepa' => app(UtenzePa::class)->configurato(),
            'ai' => (bool) Impostazione::get('ai_enabled', false),
            'antivirus' => (bool) Impostazione::get('antivirus_enabled', false),
            default => false,
        };
    }

    /** @return array{0: bool, 1: string} */
    public function prova(string $slug): array
    {
        return match ($slug) {
            'spid' => $this->spid(),
            'telegram' => $this->telegram(),
            'utenzepa' => $this->utenzepa(),
            'ai' => $this->ai(),
            'antivirus' => $this->antivirus(),
            default => throw new \InvalidArgumentException("Integrazione senza prova: $slug"),
        };
    }

    public function registra(string $slug, bool $ok, string $messaggio): void
    {
        Cache::put($this->chiave($slug), [
            'ok' => $ok,
            'messaggio' => $messaggio,
            'quando' => now()->toIso8601String(),
        ], now()->addMinutes(self::VALIDITA_MINUTI));
    }

    /** @return array{0: bool, 1: string} */
    public function provaERegistra(string $slug): array
    {
        [$ok, $messaggio] = $this->prova($slug);
        $this->registra($slug, $ok, $messaggio);

        return [$ok, $messaggio];
    }

    /** @return array{0: bool, 1: string} */
    private function spid(): array
    {
        $motivo = app(OidcClient::class)->verificaDiscovery();

        return $motivo === null
            ? [true, 'SPID raggiungibile: il servizio di accesso risponde correttamente.']
            : [false, $motivo];
    }

    /** @return array{0: bool, 1: string} */
    private function telegram(): array
    {
        $bot = app(TelegramBotService::class);
        if (! $bot->isConfigured()) {
            return [false, 'Manca il token del bot.'];
        }
        $username = $bot->botVerificato();
        if ($username === null) {
            return [false, 'Telegram non risponde o il token non è valido.'];
        }

        $info = $bot->infoWebhook();
        $atteso = $bot->urlWebhook();
        if ($info === null) {
            return [false, "Il bot @{$username} esiste, ma non riesco a leggere lo stato del collegamento."];
        }
        if ($info['url'] !== $atteso) {
            return [false, $info['url'] === ''
                ? "Il bot @{$username} esiste ma non è collegato a ProntoPA: premi «Salva» per collegarlo."
                : "Il bot @{$username} è collegato a un altro indirizzo ({$info['url']}): premi «Salva» per collegarlo qui."];
        }
        if ($info['errore'] !== null) {
            return [false, "Telegram non riesce a consegnare i messaggi a {$atteso}: «{$info['errore']}». L'indirizzo deve essere raggiungibile da internet in HTTPS."];
        }

        return [true, "Telegram collegato al bot @{$username}: i messaggi arrivano a ProntoPA."];
    }

    /** @return array{0: bool, 1: string} */
    private function utenzepa(): array
    {
        $utenzePa = app(UtenzePa::class);
        if (! $utenzePa->configurato()) {
            return [false, 'Servono l\'indirizzo e un segreto di almeno 32 caratteri.'];
        }

        return $utenzePa->cerca(['limit' => 1]) !== null
            ? [true, 'UtenzePA risponde: immobili e impianti disponibili.']
            : [false, 'UtenzePA non risponde o rifiuta il segreto: deve essere uguale a PRONTOPA_TOKEN di UtenzePA.'];
    }

    /** @return array{0: bool, 1: string} */
    private function ai(): array
    {
        return app(OllamaService::class)->raggiungibile()
            ? [true, 'L\'assistente locale risponde.']
            : [false, 'L\'assistente locale non risponde: controlla l\'indirizzo e che il container del profilo Docker `ai` sia avviato.'];
    }

    /** @return array{0: bool, 1: string} */
    private function antivirus(): array
    {
        return app(ClamAvService::class)->raggiungibile()
            ? [true, 'L\'antivirus risponde.']
            : [false, 'L\'antivirus non risponde: serve il container del profilo Docker `security`.'];
    }
}
