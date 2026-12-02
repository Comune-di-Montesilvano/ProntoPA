<?php

namespace App\Notifications\Concerns;

use App\Channels\TelegramChannel;
use App\Models\User;

/**
 * Avvisi che partono subito (1.0.23): anche su Telegram per chi l'ha collegato (`usaTelegram()`:
 * gestori, operai, ditte, admin; le scuole solo email). Testo di default dalle righe del riepilogo;
 * una notifica con un `toTelegram()` suo lo tiene.
 */
trait ConTelegram
{
    /** @return list<string> */
    protected function canali(object $notifiable): array
    {
        return $notifiable instanceof User && $notifiable->routeNotificationForTelegram()
            ? ['mail', TelegramChannel::class]
            : ['mail'];
    }

    /** @return array{text: string} */
    public function toTelegram(object $notifiable): array
    {
        return ['text' => '🔔 '.$this->motivoRiepilogo()."\n".$this->rigaRiepilogo($notifiable)];
    }
}
