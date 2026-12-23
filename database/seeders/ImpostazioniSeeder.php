<?php

namespace Database\Seeders;

use App\Services\Sla\CalendarioUfficio;
use App\Support\Avvisi\Categorie;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ImpostazioniSeeder extends Seeder
{
    public function run(): void
    {
        $impostazioni = [
            // Brand
            [
                'chiave'      => 'ente_nome',
                'valore'      => 'ProntoPA',
                'tipo'        => 'text',
                'gruppo'      => 'brand',
                'descrizione' => 'Nome dell\'ente o dell\'istanza (mostrato in header e notifiche)',
            ],
            [
                'chiave'      => 'ente_logo_url',
                'valore'      => null,
                'tipo'        => 'image',
                'gruppo'      => 'brand',
                'descrizione' => 'URL o path del logo (lascia vuoto per usare il logo di default)',
            ],
            [
                'chiave'      => 'ente_logo_file',
                'valore'      => null,
                'tipo'        => 'text',
                'gruppo'      => 'brand',
                'descrizione' => "File del logo caricato (gestito dall'upload, ha la precedenza sull'URL)",
            ],
            [
                'chiave'      => 'ente_colore_primario',
                'valore'      => '#1D4ED8',
                'tipo'        => 'color',
                'gruppo'      => 'brand',
                'descrizione' => 'Colore primario dell\'interfaccia (hex)',
            ],
            [
                'chiave'      => 'ente_colore_secondario',
                'valore'      => '#1E40AF',
                'tipo'        => 'color',
                'gruppo'      => 'brand',
                'descrizione' => 'Colore secondario / accento (hex)',
            ],
            [
                'chiave'      => 'ente_sito_url',
                'valore'      => null,
                'tipo'        => 'url',
                'gruppo'      => 'brand',
                'descrizione' => 'URL del sito web dell\'ente (usato nei link footer)',
            ],
            [
                'chiave'      => 'etichetta_ufficio_segnalante',
                'valore'      => 'Ufficio manutenzioni',
                'tipo'        => 'text',
                'gruppo'      => 'brand',
                'descrizione' => 'Come compare il personale del comune a chi ha segnalato (i nomi interni non vengono mostrati)',
            ],
            [
                'chiave'      => 'giorni_risposta_informazioni',
                'valore'      => '10',
                'tipo'        => 'integer',
                'gruppo'      => 'workflow',
                'descrizione' => 'Giorni lavorativi proposti per rispondere a una richiesta di informazioni',
            ],

            // Email
            [
                'chiave'      => 'mail_from_address',
                'valore'      => 'noreply@comune.example.it',
                'tipo'        => 'text',
                'gruppo'      => 'email',
                'descrizione' => 'Indirizzo email mittente per le notifiche',
            ],
            [
                'chiave'      => 'mail_from_name',
                'valore'      => 'ProntoPA',
                'tipo'        => 'text',
                'gruppo'      => 'email',
                'descrizione' => 'Nome mittente email (es. "Comune di Montesilvano")',
            ],

            // Mappa OpenStreetMap
            [
                'chiave'      => 'osm_lat',
                'valore'      => '41.9028',
                'tipo'        => 'text',
                'gruppo'      => 'mappa',
                'descrizione' => 'Latitudine del centro mappa di default',
            ],
            [
                'chiave'      => 'osm_lng',
                'valore'      => '12.4964',
                'tipo'        => 'text',
                'gruppo'      => 'mappa',
                'descrizione' => 'Longitudine del centro mappa di default',
            ],
            [
                'chiave'      => 'osm_zoom',
                'valore'      => '13',
                'tipo'        => 'integer',
                'gruppo'      => 'mappa',
                'descrizione' => 'Livello di zoom default (1-19)',
            ],
            [
                'chiave'      => 'geocoding_comune',
                'valore'      => null,
                'tipo'        => 'text',
                'gruppo'      => 'mappa',
                'descrizione' => 'Comune aggiunto agli indirizzi delle sedi per trovarne la posizione',
            ],

            // Pubblicazione automatica
            [
                'chiave'      => 'publication_enabled',
                'valore'      => '0',
                'tipo'        => 'boolean',
                'gruppo'      => 'pubblicazione',
                'descrizione' => 'Abilita pubblicazione automatica segnalazioni quando raggiungono uno stato configurato',
            ],
            [
                'chiave'      => 'publication_auto_state_id',
                'valore'      => null,
                'tipo'        => 'integer',
                'gruppo'      => 'pubblicazione',
                'descrizione' => 'ID stato a partire da cui le segnalazioni diventano pubbliche (es. 2=In carico). NULL=disabilitato',
            ],

            // Webhook (integrazione sito Comune)
            [
                'chiave'      => 'webhook_cittadini_url',
                'valore'      => null,
                'tipo'        => 'url',
                'gruppo'      => 'webhook',
                'descrizione' => 'URL endpoint del sito web Comune per notifiche cambio stato',
            ],
            [
                'chiave'      => 'webhook_cittadini_secret',
                'valore'      => null,
                'tipo'        => 'text',
                'gruppo'      => 'webhook',
                'descrizione' => 'Secret HMAC per firmare i payload webhook in uscita',
            ],
            [
                'chiave'      => 'utenzepa_url',
                'valore'      => null,
                'tipo'        => 'url',
                'gruppo'      => 'utenzepa',
                'descrizione' => 'Indirizzo di UtenzePA (immobili e impianti del comune)',
            ],
            [
                'chiave'      => 'utenzepa_token',
                'valore'      => null,
                'tipo'        => 'text',
                'gruppo'      => 'utenzepa',
                'descrizione' => 'Segreto condiviso con UtenzePA (PRONTOPA_TOKEN)',
            ],
            [
                'chiave'      => 'telegram_bot_token',
                'valore'      => null,
                'tipo'        => 'text',
                'gruppo'      => 'telegram',
                'descrizione' => 'Token API del bot Telegram generato da BotFather',
            ],
            [
                'chiave'      => 'telegram_bot_username',
                'valore'      => null,
                'tipo'        => 'text',
                'gruppo'      => 'telegram',
                'descrizione' => 'Username del bot Telegram senza URL completo (es. pronto_pa_bot)',
            ],
            [
                'chiave'      => 'telegram_webhook_secret',
                'valore'      => null,
                'tipo'        => 'text',
                'gruppo'      => 'telegram',
                'descrizione' => 'Secret inviato da Telegram nell\'header del webhook',
            ],

            // Riepilogo avvisi: ritmo per categoria (ora | giorno) e riepiloghi su Telegram
            ...$this->ritmiAvvisi(),
            [
                'chiave'      => 'telegram_riepiloghi',
                'valore'      => '1',
                'tipo'        => 'boolean',
                'gruppo'      => 'avvisi',
                'descrizione' => 'Manda i riepiloghi degli avvisi anche su Telegram',
            ],

            // Allegati segnalazioni
            [
                'chiave'      => 'allegati_max_size_mb',
                'valore'      => '10',
                'tipo'        => 'integer',
                'gruppo'      => 'allegati',
                'descrizione' => 'Dimensione massima singolo allegato in MB',
            ],
            [
                'chiave'      => 'allegati_max_per_request',
                'valore'      => '5',
                'tipo'        => 'integer',
                'gruppo'      => 'allegati',
                'descrizione' => 'Numero massimo di file caricabili per singola richiesta',
            ],
            [
                'chiave'      => 'allegati_mime_consentiti',
                'valore'      => 'image/jpeg,image/png,image/webp,image/gif,video/mp4,video/quicktime',
                'tipo'        => 'text',
                'gruppo'      => 'allegati',
                'descrizione' => 'Elenco MIME consentiti separati da virgola',
            ],
            [
                'chiave'      => 'allegati_storage_disk',
                'valore'      => 'local',
                'tipo'        => 'text',
                'gruppo'      => 'allegati',
                'descrizione' => 'Disk di storage per gli allegati (local oppure s3)',
            ],

            // Workflow
            [
                'chiave'      => 'reopen_days_limit',
                'valore'      => '30',
                'tipo'        => 'integer',
                'gruppo'      => 'workflow',
                'descrizione' => 'Giorni entro cui è consentita la riapertura di una segnalazione chiusa (0 = mai)',
            ],


            // v0.6 — Adozione
            [
                'chiave'      => 'adesioni_enabled',
                'valore'      => '1',
                'tipo'        => 'boolean',
                'gruppo'      => 'adesioni',
                'descrizione' => 'Abilita suggerimento duplicati e adesioni alle segnalazioni',
            ],
            [
                'chiave'      => 'adesioni_soglia_priorita',
                'valore'      => '3',
                'tipo'        => 'integer',
                'gruppo'      => 'adesioni',
                'descrizione' => 'Ogni quante adesioni la priorità aumenta di un livello',
            ],
            [
                'chiave'      => 'dedup_giorni',
                'valore'      => '90',
                'tipo'        => 'integer',
                'gruppo'      => 'adesioni',
                'descrizione' => 'Finestra temporale in giorni per la ricerca di segnalazioni simili',
            ],
            [
                'chiave'      => 'digest_enabled',
                'valore'      => '1',
                'tipo'        => 'boolean',
                'gruppo'      => 'digest',
                'descrizione' => 'Abilita il digest mattutino per i gestori',
            ],
            [
                'chiave'      => 'digest_ora',
                'valore'      => '07:30',
                'tipo'        => 'text',
                'gruppo'      => 'digest',
                'descrizione' => 'Orario di invio del digest (HH:MM)',
            ],
            [
                'chiave'      => 'squadre_enabled',
                'valore'      => '0',
                'tipo'        => 'boolean',
                'gruppo'      => 'squadre',
                'descrizione' => 'Abilita la gestione squadre di operai',
            ],

            // v0.8 — Assistente locale
            [
                'chiave'      => 'ai_enabled',
                'valore'      => '0',
                'tipo'        => 'boolean',
                'gruppo'      => 'ai',
                'descrizione' => 'Abilita suggerimenti LLM locali (richiede Ollama)',
            ],
            [
                'chiave'      => 'ai_modello',
                'valore'      => 'qwen2.5:3b',
                'tipo'        => 'text',
                'gruppo'      => 'ai',
                'descrizione' => 'Modello Ollama per generazione testo (titoli, triage)',
            ],
            [
                'chiave'      => 'ai_embedding_modello',
                'valore'      => 'nomic-embed-text',
                'tipo'        => 'text',
                'gruppo'      => 'ai',
                'descrizione' => 'Modello Ollama per embeddings semantici (dedup)',
            ],
            [
                'chiave'      => 'ai_ollama_url',
                'valore'      => 'http://ollama:11434',
                'tipo'        => 'text',
                'gruppo'      => 'ai',
                'descrizione' => 'URL interno del servizio Ollama',
            ],

            // v1.1 — Scansione antimalware allegati
            [
                'chiave'      => 'antivirus_enabled',
                'valore'      => '0',
                'tipo'        => 'boolean',
                'gruppo'      => 'antivirus',
                'descrizione' => 'Scansiona gli allegati caricati con ClamAV (richiede il profilo Docker "security")',
            ],

            // v1.2 — SPID/CIE via pa-sso-proxy (OIDC)
            [
                'chiave'      => 'oidc_issuer',
                'valore'      => null,
                'tipo'        => 'url',
                'gruppo'      => 'spid',
                'descrizione' => 'Issuer di pa-sso-proxy (radice, senza /OIDC finale)',
            ],
            [
                'chiave'      => 'oidc_client_id',
                'valore'      => null,
                'tipo'        => 'text',
                'gruppo'      => 'spid',
                'descrizione' => 'Client ID registrato su pa-sso-proxy',
            ],
            [
                'chiave'      => 'oidc_client_secret',
                'valore'      => null,
                'tipo'        => 'secret',
                'gruppo'      => 'spid',
                'descrizione' => 'Client secret (salvato cifrato; lascia vuoto per non modificarlo)',
            ],
            [
                'chiave'      => 'miur_anagrafe_url',
                'valore'      => 'https://dati.istruzione.it/opendata/opendata/catalogo/elements1/SCUANAGRAFESTAT20252620250901.json',
                'tipo'        => 'text',
                'gruppo'      => 'scuole',
                'descrizione' => 'Link al file JSON "Anagrafe scuole statali" (dati.istruzione.it). Cambia ogni anno scolastico: aggiornalo e riscarica da Admin → Anagrafe MIUR',
            ],
            [
                'chiave'      => 'miur_comune_default',
                'valore'      => null,
                'tipo'        => 'text',
                'gruppo'      => 'scuole',
                'descrizione' => 'Comune precompilato nella ricerca dell\'anagrafe MIUR (es. MONTESILVANO). Vuoto = nessun filtro',
            ],
            [
                'chiave'      => 'deleghe_max_pendenti',
                'valore'      => '3',
                'tipo'        => 'integer',
                'gruppo'      => 'deleghe',
                'descrizione' => 'Richieste di delega in attesa contemporanee per persona',
            ],
            [
                'chiave'      => 'deleghe_giorni_stop_rifiuto',
                'valore'      => '30',
                'tipo'        => 'integer',
                'gruppo'      => 'deleghe',
                'descrizione' => 'Giorni prima di poter ripresentare una richiesta rifiutata dalla stessa scuola',
            ],
            [
                'chiave'      => 'deleghe_giorni_scadenza_richiesta',
                'valore'      => '30',
                'tipo'        => 'integer',
                'gruppo'      => 'deleghe',
                'descrizione' => 'Giorni di validità del link inviato alla segreteria',
            ],
            [
                'chiave'      => 'deleghe_email_giorno_istituto',
                'valore'      => '10',
                'tipo'        => 'integer',
                'gruppo'      => 'deleghe',
                'descrizione' => 'Email di richiesta delega al giorno per scuola (oltre: partono il mattino dopo)',
            ],
            [
                'chiave'      => 'deleghe_mesi_validita',
                'valore'      => '12',
                'tipo'        => 'integer',
                'gruppo'      => 'deleghe',
                'descrizione' => 'Mesi di validità di una delega prima del rinnovo',
            ],
            [
                'chiave'      => 'deleghe_giorni_avviso_delegato',
                'valore'      => '7',
                'tipo'        => 'integer',
                'gruppo'      => 'deleghe',
                'descrizione' => 'Giorni prima della scadenza in cui avvisare il delegato se la segreteria non ha confermato',
            ],
            ...$this->orario(),
        ];

        // Rilanciabile a ogni avvio: aggiunge le chiavi nuove (es. dopo un
        // aggiornamento) e allinea tipo/gruppo/descrizione, ma non tocca MAI
        // il valore già configurato dall'admin.
        foreach ($impostazioni as $impostazione) {
            $esiste = DB::table('impostazioni')->where('chiave', $impostazione['chiave'])->exists();

            if ($esiste) {
                DB::table('impostazioni')->where('chiave', $impostazione['chiave'])->update([
                    'tipo'        => $impostazione['tipo'],
                    'gruppo'      => $impostazione['gruppo'],
                    'descrizione' => $impostazione['descrizione'],
                    'updated_at'  => now(),
                ]);

                continue;
            }

            DB::table('impostazioni')->insert(array_merge($impostazione, [
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        }
    }

    /** Ritmo di invio per categoria di avviso configurabile: default in Categorie::DEFAULT (1.0.23). */
    private function ritmiAvvisi(): array
    {
        $righe = [[
            'chiave'      => 'avvisi_ora_pomeriggio',
            'valore'      => '14:00',
            'tipo'        => 'text',
            'gruppo'      => 'avvisi',
            'descrizione' => 'Ora del riepilogo del pomeriggio (ritmo «due volte al giorno»), HH:MM',
        ]];
        foreach (Categorie::DEFAULT as $categoria => $ritmo) {
            $righe[] = [
                'chiave'      => "avvisi_ritmo_$categoria",
                'valore'      => $ritmo,
                'tipo'        => 'text',
                'gruppo'      => 'avvisi',
                'descrizione' => 'Ritmo degli avvisi «' . Categorie::etichetta($categoria) . '»: due_ore, due_volte o giorno',
            ];
        }

        return $righe;
    }

    /** Orario d'ufficio (scadenze SLA): una fascia per giorno, vuota = chiuso. */
    private function orario(): array
    {
        $nomi = ['lun' => 'Lunedì', 'mar' => 'Martedì', 'mer' => 'Mercoledì', 'gio' => 'Giovedì', 'ven' => 'Venerdì', 'sab' => 'Sabato', 'dom' => 'Domenica'];
        $righe = [];
        foreach (CalendarioUfficio::ORARIO_DEFAULT as $giorno => $fascia) {
            $righe[] = [
                'chiave'      => "orario_$giorno",
                'valore'      => $fascia,
                'tipo'        => 'text',
                'gruppo'      => 'orario',
                'descrizione' => "{$nomi[$giorno]}: orario di apertura (es. 08:00-14:00), vuoto = chiuso",
            ];
        }
        $righe[] = [
            'chiave'      => 'patrono',
            'valore'      => '',
            'tipo'        => 'text',
            'gruppo'      => 'orario',
            'descrizione' => 'Giorno del santo patrono (GG/MM, es. 13/06): ufficio chiuso, non conta per le scadenze',
        ];

        return $righe;
    }
}
