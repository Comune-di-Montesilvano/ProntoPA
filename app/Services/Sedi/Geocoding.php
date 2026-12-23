<?php

namespace App\Services\Sedi;

use App\Models\Impostazione;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Indirizzo → coordinate via Nominatim (OpenStreetMap). Solo dal server, mai dal browser,
 * User-Agent dell'app senza dati personali; chi chiama rispetta 1 richiesta al secondo.
 */
class Geocoding
{
    public const URL = 'https://nominatim.openstreetmap.org/search';

    public const URL_INVERSA = 'https://nominatim.openstreetmap.org/reverse';

    public const TROVATA = 'trovata';

    public const NON_TROVATA = 'non_trovata';

    public const ERRORE = 'errore';

    /** @return array{lat: float, lng: float}|null */
    public function cerca(string $indirizzo): ?array
    {
        $esito = $this->esegui($indirizzo);

        return $esito['stato'] === self::TROVATA ? ['lat' => $esito['lat'], 'lng' => $esito['lng']] : null;
    }

    /** @return array{stato: string, lat: ?float, lng: ?float} */
    public function esegui(string $indirizzo): array
    {
        $comune = trim((string) Impostazione::get('geocoding_comune', ''));
        $q = trim($indirizzo);
        if ($q === '') {
            return ['stato' => self::NON_TROVATA, 'lat' => null, 'lng' => null];
        }
        if ($comune !== '' && stripos($q, $comune) === false) {
            $q .= ', '.$comune;
        }

        try {
            $risposta = Http::timeout(10)
                ->withHeaders(['User-Agent' => 'ProntoPA (+'.config('app.url').')', 'Accept-Language' => 'it'])
                ->get(self::URL, ['q' => $q, 'format' => 'json', 'limit' => 1, 'countrycodes' => 'it']);
        } catch (Throwable $e) {
            Log::warning('Geocoding non raggiungibile', ['errore' => $e->getMessage()]);

            return ['stato' => self::ERRORE, 'lat' => null, 'lng' => null];
        }

        if (! $risposta->successful()) {
            return ['stato' => self::ERRORE, 'lat' => null, 'lng' => null];
        }

        $primo = $risposta->json('0');
        if (! is_array($primo) || ! is_numeric($primo['lat'] ?? null) || ! is_numeric($primo['lon'] ?? null)) {
            return ['stato' => self::NON_TROVATA, 'lat' => null, 'lng' => null];
        }

        return ['stato' => self::TROVATA, 'lat' => (float) $primo['lat'], 'lng' => (float) $primo['lon']];
    }

    /** Coordinate → via e numero (1.0.33). null = non trovato o servizio non raggiungibile. */
    public function indirizzoDi(float $lat, float $lng): ?string
    {
        try {
            $risposta = Http::timeout(10)
                ->withHeaders(['User-Agent' => 'ProntoPA (+'.config('app.url').')', 'Accept-Language' => 'it'])
                ->get(self::URL_INVERSA, ['lat' => $lat, 'lon' => $lng, 'format' => 'jsonv2', 'zoom' => 18, 'addressdetails' => 1]);
        } catch (Throwable $e) {
            Log::warning('Geocoding non raggiungibile', ['errore' => $e->getMessage()]);

            return null;
        }

        $indirizzo = $risposta->successful() ? $risposta->json('address') : null;
        if (! is_array($indirizzo)) {
            return null;
        }
        $via = trim(implode(' ', array_filter([
            $indirizzo['road'] ?? $indirizzo['pedestrian'] ?? $indirizzo['footway'] ?? $indirizzo['path'] ?? null,
            $indirizzo['house_number'] ?? null,
        ])));
        $luogo = implode(', ', array_filter([
            $via !== '' ? $via : ($indirizzo['neighbourhood'] ?? $indirizzo['suburb'] ?? null),
            $indirizzo['city'] ?? $indirizzo['town'] ?? $indirizzo['village'] ?? null,
        ]));

        return $luogo !== '' ? mb_substr($luogo, 0, 200) : null;
    }
}
