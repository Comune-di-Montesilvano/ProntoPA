<?php

namespace App\Services\UtenzePa;

use App\Models\Impostazione;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Immobili e impianti del comune letti da UtenzePA al momento (1.0.34): qui non se ne tiene copia, sulla
 * segnalazione restano solo tipo, id e nome. Un solo segreto condiviso vale nei due sensi, solo letture.
 *
 * @phpstan-type Luogo array{tipo: string, id: int, nome: string, genere: ?string, indirizzo: ?string, lat: ?float, lng: ?float}
 */
class UtenzePa
{
    public const TIPI = ['asset' => 'Immobile', 'plant' => 'Impianto'];

    /** Come in UtenzePA: un segreto più corto vale come assente. */
    public const LUNGHEZZA_SEGRETO = 32;

    public static function segreto(): ?string
    {
        $segreto = trim((string) Impostazione::get('utenzepa_token', ''));

        return strlen($segreto) >= self::LUNGHEZZA_SEGRETO ? $segreto : null;
    }

    public function configurato(): bool
    {
        return self::segreto() !== null && filled(Impostazione::get('utenzepa_url'));
    }

    /**
     * @param  array<string, mixed>  $parametri  q, lat, lng, type, limit
     * @return list<Luogo>|null null = UtenzePA non risponde
     */
    public function cerca(array $parametri): ?array
    {
        $dati = $this->leggi('', array_filter($parametri, fn ($v) => $v !== null && $v !== ''));

        return is_array($dati) && array_is_list($dati)
            ? array_values(array_filter(array_map(self::luogo(...), $dati)))
            : null;
    }

    /** @return Luogo|null null = non esiste o UtenzePA non risponde */
    public function trova(string $tipo, int $id): ?array
    {
        return isset(self::TIPI[$tipo]) ? self::luogo($this->leggi("/{$tipo}/{$id}")) : null;
    }

    /** @param  array<string, mixed>  $parametri */
    private function leggi(string $percorso, array $parametri = []): mixed
    {
        if (! $this->configurato()) {
            return null;
        }

        try {
            $risposta = Http::timeout(8)->connectTimeout(4)->acceptJson()
                ->withToken((string) self::segreto())
                // Un rinvio porterebbe il segreto altrove.
                ->withoutRedirecting()
                ->get(rtrim((string) Impostazione::get('utenzepa_url'), '/').'/api/v1/integration/places'.$percorso, $parametri);
        } catch (Throwable $e) {
            Log::warning('UtenzePA non raggiungibile', ['errore' => $e->getMessage()]);

            return null;
        }
        if (! $risposta->successful()) {
            Log::warning('UtenzePA: risposta non valida', ['http' => $risposta->status()]);

            return null;
        }

        return $risposta->json();
    }

    /** @return Luogo|null */
    private static function luogo(mixed $r): ?array
    {
        if (! is_array($r) || ! isset(self::TIPI[$r['type'] ?? '']) || ! is_int($r['id'] ?? null) || ! is_string($r['name'] ?? null)) {
            return null;
        }
        $testo = fn (string $chiave): ?string => is_string($r[$chiave] ?? null) && $r[$chiave] !== '' ? $r[$chiave] : null;
        $lat = is_numeric($r['lat'] ?? null) ? (float) $r['lat'] : null;
        $lng = is_numeric($r['lng'] ?? null) ? (float) $r['lng'] : null;

        return [
            'tipo' => $r['type'], 'id' => $r['id'], 'nome' => mb_substr($r['name'], 0, 255),
            'genere' => $testo('kind'), 'indirizzo' => $testo('address'),
            'lat' => $lng === null ? null : $lat, 'lng' => $lat === null ? null : $lng,
        ];
    }
}
