<?php

namespace App\Services\UtenzePa;

use App\Models\Plesso;
use Illuminate\Support\Collection;

/** Per ogni sede gli immobili di UtenzePA che le somigliano di più: decide l'amministratore (1.0.34). */
class AbbinaSedi
{
    private const CANDIDATI = 10;

    /** Entro questa distanza, e con una parola del nome in comune, l'immobile è proposto già scelto. */
    private const METRI_PROPOSTA = 80;

    /** Parole che hanno tutte le scuole: non dicono di quale si tratta. */
    private const COMUNI = ['scuola', 'scuole', 'istituto', 'comprensivo', 'plesso', 'edificio', 'infanzia', 'primaria',
        'secondaria', 'grado', 'materna', 'elementare', 'media', 'statale', 'sede', 'via', 'viale', 'piazza', 'montesilvano'];

    /**
     * @param  Collection<int, Plesso>  $sedi
     * @param  list<array{tipo: string, id: int, nome: string, genere: ?string, indirizzo: ?string, lat: ?float, lng: ?float}>  $immobili
     * @return array<int, array{proposta: ?int, candidati: list<array{id: int, etichetta: string}>}>
     */
    public function proponi(Collection $sedi, array $immobili): array
    {
        $parole = array_map(fn (array $i) => self::parole($i['nome'].' '.$i['indirizzo']), $immobili);
        $esito = [];
        foreach ($sedi as $sede) {
            $della = self::parole($sede->nome.' '.$sede->indirizzo);
            $righe = [];
            foreach ($immobili as $n => $i) {
                $metri = $sede->haCoordinate() && $i['lat'] !== null
                    ? self::metri((float) $sede->latitudine, (float) $sede->longitudine, $i['lat'], (float) $i['lng']) : null;
                $uguali = count(array_intersect($della, $parole[$n]));
                $righe[] = ['i' => $i, 'metri' => $metri, 'uguali' => $uguali,
                    // Ogni parola in comune vale come 150 metri più vicino.
                    'peso' => ($metri ?? 3000) - 150 * $uguali];
            }
            usort($righe, fn ($a, $b) => $a['peso'] <=> $b['peso'] ?: strcmp($a['i']['nome'], $b['i']['nome']));
            $prima = $righe[0] ?? null;

            $candidati = array_map(fn (array $r) => ['id' => $r['i']['id'], 'etichetta' => implode(' · ', array_filter([
                $r['i']['nome'], $r['i']['indirizzo'], $r['metri'] === null ? null : round($r['metri']).' m',
            ]))], array_slice($righe, 0, self::CANDIDATI));
            // L'abbinamento salvato resta in elenco anche se non è tra i più simili.
            if ($sede->utenzepa_id && ! in_array($sede->utenzepa_id, array_column($candidati, 'id'), true)) {
                array_unshift($candidati, ['id' => $sede->utenzepa_id, 'etichetta' => (string) $sede->utenzepa_nome]);
            }
            $esito[$sede->id_plesso] = [
                'proposta' => ! $sede->utenzepa_id && $prima && $prima['uguali'] > 0 && $prima['metri'] !== null && $prima['metri'] <= self::METRI_PROPOSTA
                    ? $prima['i']['id'] : null,
                'candidati' => $candidati,
            ];
        }

        return $esito;
    }

    /** @return list<string> */
    private static function parole(string $testo): array
    {
        $parole = preg_split('/[^a-z0-9]+/', \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii($testo))) ?: [];

        return array_values(array_unique(array_filter($parole, fn ($p) => strlen($p) > 2 && ! in_array($p, self::COMUNI, true))));
    }

    private static function metri(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return hypot(($lat1 - $lat2) * 111320, ($lng1 - $lng2) * 111320 * cos(deg2rad($lat1)));
    }
}
