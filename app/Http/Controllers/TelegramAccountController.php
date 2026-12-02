<?php

namespace App\Http\Controllers;

use App\Models\Impostazione;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TelegramAccountController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->usaTelegram(), 403);

        $token = $this->nuovoToken($request);

        // Compatibilità con pagine già aperte col vecchio form "Collega Telegram" (POST con apri=1).
        $bot = $this->bot();
        if ($request->boolean('apri') && $bot !== '') {
            return redirect()->away('https://t.me/'.$bot.'?start='.$token);
        }

        return back()->with('status', 'telegram-link-generated');
    }

    /**
     * "Collega Telegram" (1.0.22): link GET in una nuova scheda che genera il codice e apre il bot.
     * Era un form POST con target=_blank: sul telefono, tornando dall'app Telegram, il browser
     * ricaricava la scheda in GET su /profile/telegram/link → 405.
     * Ricaricare questa pagina genera solo un codice nuovo (quello vecchio non serve più).
     */
    public function apri(Request $request): RedirectResponse
    {
        abort_unless($request->user()->usaTelegram(), 403);

        $bot = $this->bot();
        if ($bot === '') {
            return redirect()->route('profile.edit');
        }

        return redirect()->away('https://t.me/'.$bot.'?start='.$this->nuovoToken($request));
    }

    /** Scheda rimasta aperta su /profile/telegram/link e ricaricata in GET: al profilo, non 405. */
    public function mostra(): RedirectResponse
    {
        return redirect()->route('profile.edit');
    }

    private function nuovoToken(Request $request): string
    {
        $token = Str::upper(Str::random(24));
        $request->user()->forceFill([
            'telegram_link_token' => $token,
            'telegram_link_expires_at' => now()->addHour(),
        ])->save();

        return $token;
    }

    private function bot(): string
    {
        return ltrim((string) Impostazione::get('telegram_bot_username'), '@');
    }

    /** "Ignora" sull'invito in cima agli elenchi: non riproporlo per 30 giorni. */
    public function ignora(Request $request): RedirectResponse
    {
        $request->user()->forceFill(['telegram_invito_nascosto_fino' => now()->addDays(30)])->save();

        return back();
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->user()->forceFill([
            'telegram_chat_id' => null,
            'telegram_verified_at' => null,
            'telegram_link_token' => null,
            'telegram_link_expires_at' => null,
        ])->save();

        return back()->with('status', 'telegram-unlinked');
    }
}