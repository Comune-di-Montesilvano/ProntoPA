# ProntoPA

Open-source manutenzione PA. Scuole/comuni/URP segnalano guasti, gestori assegnano imprese/operatori, traccia workflow chiusura. Brand via tabella `impostazioni` (non `.env`). Licenza EUPL-1.2, riuso via `publiccode.yml`.

## Convenzioni Claude Code

- Commit con `/commit` (skill caveman-commit)
- Roadmap: `PIANO-SVILUPPO.md` (piano per release) · `TODO.md` (stato completato/in corso)

## Stack

Laravel 13 · PHP 8.5-FPM · Nginx · MariaDB 12.3 LTS · Redis · Blade+Tailwind4+Alpine.js · Chart.js · Leaflet+OSM · Breeze+Spatie Permission v6 · Sanctum · Docker+compose · GHCR · GitHub Actions

## Setup Dev

```bash
cp .env.example .env
# vendor/ e node_modules/ stanno in volumi Docker (dev_vendor, dev_node_modules), non sull'host:
# il bind mount da Windows/WSL2 rendeva ogni pagina lenta (~5 s). Da rifare solo con volumi nuovi.
MSYS_NO_PATHCONV=1 docker compose run --rm --no-deps --entrypoint "" --user root --cap-add CHOWN php chown www:www vendor node_modules
MSYS_NO_PATHCONV=1 docker compose run --rm --no-deps --entrypoint "" php composer install
MSYS_NO_PATHCONV=1 docker compose run --rm --no-deps --entrypoint "" php npm ci
MSYS_NO_PATHCONV=1 docker compose up -d
MSYS_NO_PATHCONV=1 docker compose exec php php artisan key:generate
MSYS_NO_PATHCONV=1 docker compose exec php php artisan migrate --seed
MSYS_NO_PATHCONV=1 docker compose exec php npm run build
```

`migrate --seed` non crea utenti: con `LDAP_HOST=mock` (default `.env.example`) si entra con `mock.admin`/`mock.admin`. Altri utenti AD simulati (password = username): `mock.supervisore` `mock.gestore` `mock.operaio` `mock.urp` `mock.segnalatore` `mock.nessungruppo`. Prefisso `mock.` voluto: `admin`/`gestore` collidono con admin legacy e utenti `artisan demo` (login rifiutato "username già usato").

**Smoke login via curl** (porta = `HTTP_PORT` del `.env`): `T=$(curl -s -c c.txt -b c.txt localhost:$PORT/login | grep -o 'name="_token" value="[^"]*"' | sed 's/.*value="//;s/"//')` poi `curl -b c.txt -c c.txt --data-urlencode "_token=$T" --data-urlencode username=mock.admin --data-urlencode password=mock.admin localhost:$PORT/login -w '%{redirect_url}'`. Stesso schema per `/auth/spid/mock` (`OIDC_MOCK=true`).

App: http://localhost | Adminer: :8081 | Mailpit: :8025 (profilo `dev`)  
Dev: `docker compose --profile dev up -d`  
`docker-compose.yml`=prod · `docker-compose.override.yml`=dev (auto, bind mount+Adminer+Mailpit, OPcache hot-reload)  
AI locale opzionale: `docker compose --profile ai up -d` (container Ollama)

Dati demo realistici (istituti/utenti/segnalazioni in tutti gli stati, rilanciabile senza accumulo). Gli utenti demo locali non accedono (solo autori dei dati); le 2 ditte demo sono persone SPID pre-delegate: `/accesso` → simulatore SPID con CF `DMOMRC80A01G482E` o `DMOLCU82B02G482T`:
```bash
docker compose exec php php artisan demo
```

```bash
docker compose up -d / down / logs -f php
docker compose exec php sh
docker compose exec php php artisan <cmd>
docker compose exec php composer <cmd>
docker compose exec php npm run build
docker compose exec php composer run analyse   # larastan, baseline in phpstan-baseline.neon
```

**Dopo `git pull`/merge**: se `composer.json` è cambiato, `docker compose exec php composer install` (sempre nel container: il `vendor/` dell'host non è quello usato dall'app, resta solo per l'editor e può essere vecchio) — "Class not found" spesso è solo questo, non un bug. Stesso discorso per `package.json` → `npm ci` nel container.

**Worker dev**: `queue`/`queue-lunghi` girano con `queue:listen` (override dev), non `queue:work --max-time`: con `restart: "no"` morivano dopo un'ora lasciando backup/ripristini "in coda" per sempre.

**Gotcha Docker dev**: `docker compose restart php` da solo → nginx tiene l'IP upstream vecchio (risolto una volta sola all'avvio) → 502. Riavvia anche `nginx`, o l'intero stack.

**Gotcha versione PHP**: `docker/php/Dockerfile` (dev) e `Dockerfile` (prod, usato anche da CI) possono disallinearsi silenziosamente — verifica `php -v` nel container dev contro `tests.yml` prima di fidarti che riproducano lo stesso ambiente (es. differenze `phpstan`/larastan tra versioni PHP).

**phpredis** (1.0.13): compilato dal sorgente in entrambi i Dockerfile (`ARG PHPREDIS_VERSION` + `PHPREDIS_SHA256`, `docker-php-source extract` → `ext/redis` → `docker-php-ext-install`), non `pecl install` (con PHP 8.5 falliva a tratti "unable to unpack"). Dependabot non lo aggiorna: nuova versione = cambiare entrambi gli ARG (sha256 del .tgz di pecl.php.net).

**Gotcha PHPStan CI**: `phpstan.neon` ha `reportUnmatchedIgnoredErrors: false` e `treatPhpDocTypesAsCertain: false` — un run locale pulito non garantisce CI verde, larastan risolve i cast dei model (`casts(): array`) in modo leggermente diverso tra ambienti per motivi mai isolati con certezza. Se tocchi `phpstan-baseline.neon`, verifica sempre su CI (push), non fidarti solo del locale.

## .env

```env
APP_URL=http://localhost  APP_KEY=
DB_HOST=mariadb  DB_PORT=3306  DB_DATABASE=segnalazioni
DB_USERNAME=segnalazioni  DB_PASSWORD=  DB_ROOT_PASSWORD=
REDIS_HOST=redis
MAIL_MAILER=smtp  MAIL_HOST=mailpit  MAIL_PORT=1025
PEC_HOST=mbox.cert.legalmail.it  PEC_USERNAME=  PEC_PASSWORD=
WEBHOOK_CITTADINI_URL=  WEBHOOK_CITTADINI_SECRET=
LDAP_HOST=mock  LDAP_BASE_DN=  LDAP_USER_DN_TEMPLATE=%s@ente.local  # mock vietato in prod (app non parte)
OIDC_MOCK=true  # simulatore SPID dev (/auth/spid/mock), vietato in prod
BACKUP_PASSPHRASE=  # passphrase AES-256 dei backup, uguale tra dev e prod per migrare
```

Nuova env var → anche nel blocco `x-php-env` di `docker-compose.yml` (niente passthrough automatico).

Brand/mappa/email → **Admin → Ente e sistema → Aspetto** (le altre impostazioni stanno nelle pagine di Regole di lavoro e Integrazioni, vedi sotto).

## Impostazioni (`impostazioni`) e menu Amministrazione (v0.9.18)

Spec: `docs/superpowers/specs/2026-11-12-area-admin-design.md`. Non c'è più un form unico: ogni chiave appartiene a **una pagina** e `App\Support\Impostazioni\Sezioni` è la mappa (sezione → chiave → tipo: `testo` `url` `email` `intero` `colore` `ora` `bool` `segreto` `segreto_cifrato` `stato` `disco` `orario` `patrono`…). `App\Services\Impostazioni\SalvaImpostazioni::salva($sezione, $input)` valida e salva solo le chiavi della sezione (mai `Impostazione::CHIAVI_INTERNE`, valori array rifiutati, segreto vuoto = invariato, `segreto_cifrato` con `Crypt`). Nuova chiave → riga in `Sezioni` + `ImpostazioniSeeder`, e `<x-pa.impostazione chiave="…" tipo="…">` nella pagina.

| Pagina (menu) | Sezioni | Chiavi principali |
|---|---|---|
| Ente e sistema → Aspetto (`admin.aspetto`) | `ASPETTO` | `ente_nome` `ente_logo_url` `ente_logo_file` (interna: upload su disco `local` `brand/`, `Brand::salvaLogoFile()`, servito da `brand.logo-ente`, ha precedenza sull'URL) `ente_colore_primario/secondario` `ente_sito_url` · `osm_lat/lng/zoom` · `mail_from_address/name` |
| Ente e sistema → Integrazioni (`admin.integrazioni`, `PATCH integrazioni/{slug}`, `POST integrazioni/{slug}/prova`) | `INTEGRAZIONI_*` (spid telegram webhook ai antivirus allegati miur deleghe) | `oidc_*` · `telegram_*` · `webhook_cittadini_*` · `ai_*` · `antivirus_enabled` · `allegati_*` · `miur_*` · `deleghe_*`. "Prova" (spid/telegram/ai/antivirus) salva l'esito in cache `integrazioni:prova:<slug>` (30 min), cancellato a ogni salvataggio della sezione. Telegram (1.0.9): un solo tasto, il salvataggio della sezione (`collegaTelegram()`) legge username (getMe), `TelegramBotService::registraWebhook()` (segreto generato se vuoto), `impostaComandi()` (setMyCommands da `TelegramBotService::COMANDI`, da tenere allineato a `TelegramWebhookController`) e prova; la prova verifica anche `getWebhookInfo` (url = `urlWebhook()`, nessun errore di consegna). Telegram solo per `User::usaTelegram()` (gestore/operaio/impresa/admin: profilo, codice, avvisi via `routeNotificationForTelegram`, bot). Al Salva anche `impostaProfilo()` (setMyName/Description/ShortDescription) e foto `Support/FotoBotTelegram` (logo → JPG 640, setMyProfilePhoto solo se cambia `telegram_foto_hash`, chiave interna). Bot a pulsanti (1.0.11, 2×3 tasti dalla 1.0.12 con scadenze/cerca/aiuto, numero da solo = apri, `/start` da collegato = aiuto con tastiera): tastiera fissa `TelegramBotService::TASTIERA` (testo → comando in `TelegramWebhookController::TASTI`), callback `apri:ID` `note:ID` `lista` `azione:ID:AZ`; azioni della scheda (1.0.14) in `Services/Telegram/AzioniBot` (assegna/senza intervento/sollecita/fine lavori/rimanda/nota, stesse policy del web; quelle con testo mettono in attesa `telegram:attesa:{user}` in cache 30 min, consumata dal messaggio successivo, annullata da comando/tasto); sollecito del comune condiviso in `Services/Segnalazioni/Sollecito`; 1.0.15: `TelegramChannel` aggiunge «Apri #ID» a ogni avviso con `segnalazione`/`idSegnalazione`, foto senza didascalia durante le attese `fl`/`chi`/`foto` (`AzioniBot::fotoInAttesa`), foto del dettaglio solo col tasto `fot:ID` (`TelegramBotService::inviaFoto`, mai infette), smista via `Services/Segnalazioni/SmistaSquadra`, contatti di chi ha aperto solo a `LetturaScheda` gestore; invito `x-pa.invito-telegram` negli elenchi (`mostraInvitoTelegram()`, «Ignora» = `users.telegram_invito_nascosto_fino` +30 gg) |
| Regole di lavoro → Scadenze / Segnalazioni / Avvisi (`admin.regole.*`) | `SCADENZE` `SEGNALAZIONI` `AVVISI` | Scadenze: regole SLA (tabella) + `orario_lun`…`orario_dom` (`HH:MM-HH:MM`, vuoto = chiuso) `patrono` (`GG/MM`) · Segnalazioni: riapertura, adesioni/dedup, pubblicazione automatica, `etichetta_ufficio_segnalante` (vuota = default) · Avvisi: ritmo per categoria `avvisi_ritmo_<categoria>` (`ora`|`giorno`) · quadro del mattino (`digest_enabled`, `digest_ora`) · `telegram_riepiloghi` (1.0.21: `telegram_notifica_*` e `digest_skip_weekend` tolte, vale `CalendarioUfficio`) |
| Squadre (`organizzazione.squadre.index`) | `SQUADRE` | `squadre_enabled` (solo admin) |

**Menu Amministrazione** (`layouts/app.blade.php`, solo admin salvo Squadre/Tipologie): Stato del sistema (`admin.dashboard`) · Persone (Utenti di dominio / Scuole (SPID) / Ditte (SPID) / Deleghe delle scuole / Squadre / Tipologie dei gestori: queste due anche al supervisore, `@can('gestisci-organizzazione')`) · Enti e sedi (`admin.enti.*`, categorie, "Aggiungi da MIUR" non è voce di menu) · Regole di lavoro · Ente e sistema. Vecchi URL (`/admin/impostazioni`, `utenti`, `organizzazioni*`, `sedi*`, `sla`, `profili*`, `provenienze*`) → 301 alla pagina nuova (`MenuERedirectTest`). **Stato del sistema** (`Services/Admin/StatoSistema` → `Riquadro` ok|attenzione|problema|non_verificabile): sync AD, backup, SPID, email, webhook, MIUR (anche link di un anno scolastico passato), recapiti delle sedi (telefoni: NON nei dati aperti MIUR, solo a mano), tipologie orfane, deleghe in attesa, Telegram/AI/antivirus; **mai chiamate di rete** (per i servizi esterni conta solo l'esito in cache dell'ultima prova), "meglio grigio che verde falso"; in fondo "Non attive: …".

```php
$val = Impostazione::get('ente_nome', 'ProntoPA');
```

`APP_VERSION` iniettato SOLO nel build Docker (`release.yml` → build-arg dal tag git → `ENV` nell'immagine) → `config('app.version')`. Dev=`dev` (default config). **Mai** nell'env del container né in `.env`: lo riscriverebbe (bug v0.7.0: il compose lo forzava a `latest`). Il tag dell'immagine da scaricare è `IMAGE_TAG` (stesso schema di ComunicaPA).

## Architettura

```
app/Http/Controllers/
  Auth/  GestioneController  SegnalazioneController
  SegnalatoreDashboardController  OperaioDashboardController  RoleDashboardController
  ImpreseDashboardController  ImpreseCRUDController  AppaltiController
  StatisticheController  ReportController  FascicoloPdfController
  AdesioniSegnalazioniController  AllegatiSegnalazioniController  BrandLogoController  DelegheImpresaController
  AiTriageController  PublicHomeController  ProfileController  TelegramAccountController
  Admin/{AdminDashboardController (Stato del sistema),UtentiController (dominio|scuole|ditte),EntiController,CategorieEntiController,SediController,
         AspettoController,IntegrazioniController,SlaController,Regole/{ScadenzeController,SegnalazioniController,AvvisiController},
         AnagrafeMiurController,DelegheController,BackupController}
  Organizzazione/{SquadreController,TipologieGestoriController}  # admin + supervisori
  Deleghe/{DecisioneDelegaController,RinnovoDelegheController}  DelegheScuolaController
  Api/{SegnalazioneApiController,TelegramWebhookController}
app/Models/
  Segnalazione  User  Impresa  Appalto  NotaSegnalazione  AllegatoSegnalazione
  StatoSegnalazione  StoricoStatoSegnalazione  Squadra  AdesioneSegnalazione
  SlaConfigurazione  Specializzazione  TipologiaSegnalazione  Azione  ApiLog
  Delega  DelegaStorico  DelegaImpresa  Istituto  Plesso (coordinate lat/lng)  Impostazione (helper statico+cache)
app/Enums/SegnalazioneStato.php    # fonte di verità sugli stati, vedi sotto
app/Policies/SegnalazionePolicy.php
app/Services/
  SegnalazioneWorkflowService  WebhookService  SlaService
  Admin/{StatoSistema,Riquadro}  Impostazioni/SalvaImpostazioni  # home admin e salvataggio guidato da `Sezioni`
  Sla/CalendarioUfficio  # orario d'ufficio + festivi nazionali (Pasqua calcolata) + patrono: ore/giorni lavorativi
  DedupService     # anti-duplicato: simili per stessa sede + tipologia (+ embeddings)
  Tipologie/UnisciTipologie  Sedi/Geocoding (Nominatim dal server, job GeocodificaSedi)
  Segnalazioni/  CoperturaTipologie (chi copre quale tipologia, orfane) · AccorpamentoService (accorpa: allegati/adesioni alla più vecchia, stato 8) · FineLavoriService · DestinatariComune (chi avvisare in comune) · DestinatariAssegnatario (sollecito/assegnazione: delegati ditta+email aziendale, operaio o caposquadra)
  OllamaService    # LLM locale opzionale (titolo auto, triage suggerito, embeddings)
  TelegramBotService
  Backup/     dump logico JSONL · archivio ZIP AES-256 · BackupService (crea/retention) · RipristinoService (con rollback)
  Directory/  Directory (interfaccia) · LdapRecordDirectory (AD reale) · MockDirectory · NullDirectory
  Auth/       LdapLoginService · AllineaUtenteAd (unica scrittura utente AD: login+sync) · SincronizzaUtentiAd (ldap:sincronizza) · MappaGruppiLdap · NormalizzaUsernameAd · SpidLoginService
  Deleghe/    DelegaService (scuole: richiesta, decisione segreteria, pre-delega, rinnovo, scadenze) · DelegaImpresaService (ditte: predelega CF→impresa, revoca, disattiva ditta, allinea ruolo)
app/Support/Segnalazioni/  LetturaScheda (gestore|lavoro|segnalante) · ProssimoPasso · Attivita (voci per lettura: passaggi/messaggi, `letta_da`, nomi interni nascosti al segnalante) · Storia (Attivita per giorno, giorni fermi) · Cronogramma (tratti/marcatori in %) · Fatti (4 card gestore) · StoricoOrdinato (storico senza doppioni) · Scadenza (SLA in parole) · CaricaAllegati
app/Support/Brand.php  # logo ente (file/URL), loghi email inline (cid; logo da URL scaricato in cache storage/framework/cache/brand)
  Scuole/     AnagrafeMiur (indice open data MIUR su disco local, miur/*.json) · SincronizzaScuole (selezione admin + riallineamento, fonte_dati=miur)
  Oidc/       OidcClient (discovery/PKCE/token/id_token/userinfo) · OidcConfig · ClaimsSpid · IdentitaSpid
app/Jobs/           RicalcolaScadenzeSla  ScaricaAnagrafeMiur  CreaBackup  EseguiRipristino  CompletaCaricamento  CalcolaEmbeddingSegnalazione  GeneraTitoloSegnalazione  SuggerisciTriageSegnalazione
app/Http/Middleware/EnsureUserIsActive.php  LimitaAccessoSpid.php
app/Console/Commands/PopulateDemoData.php (artisan demo)  InviaDigestGestori (non schedulato)  InviaAvvisi (avvisi:invia)  CheckSlaViolazioni  ControllaInattivita (segnalazioni:inattivita)  ProvaLdap (ldap:prova)  SincronizzaLdap (ldap:sincronizza)  DelegheScadenze (deleghe:scadenze)  DelegheRinnovi (deleghe:rinnovi)  backup:crea · backup:ripristina · backup:pulisci
```

## Ruoli (Spatie)

| Ruolo | Accesso |
|---|---|
| `admin` | Totale: persone, enti, regole, integrazioni, sistema |
| `gestore` | Segnalazioni. `supervisore_segnalazioni=true`→tutto (+ area Organizzazione: squadre, tipologie dei gestori; gate `gestisci-organizzazione`); altrimenti le sue **tipologie** (`gestori_tipologie` o `gestore_tutte_tipologie`) + assegnate/aperte da sé, e agisce su quelle (riapertura ed eliminazione allegati restano al supervisore) |
| `operaio` | Lavori assegnati a sé o alla propria squadra (`Squadra`, caposquadra riassegna ai membri) |
| `segnalatore` | Proprie segnalazioni. Scuola = utente `spid` con delega (`User::isSpid()`), comune = personale AD (`isPersonaleComune()`); niente provenienza (1.0.0) |
| `impresa` | Solo lavori propria impresa (anche appalti scaduti, via `appalto.id_impresa`). Solo persone `spid` con `DelegaImpresa` attiva: ruolo e `id_impresa` decisi da `DelegaImpresaService::allinea()` (login SPID, predelega, revoca), mai a mano |

**Accesso (v1.2, spec `docs/superpowers/specs/2026-09-30-v12-identita-accessi-design.md`)** — campo form `username`, instradato da `LoginRequest`:
- `/login` = solo personale del comune via AD (`m.rossi`, `m.rossi@ente.local`, `ENTE\m.rossi` → `LdapLoginService`). Email non-UPN → `auth.failed` senza bind AD. Nessun fallback `locale` (v0.8.19: account `locale` tutti disattivati da migration, mai eliminati; niente registrazione/reset/cambio password/verifica annuale)
- `/accesso` = scuole e ditte via SPID/CIE. Ditte: operatore aggiunge il CF della persona nella scheda impresa (`deleghe_imprese`, una persona = una ditta); ditta disattivata (`imprese.attiva=false`) revoca tutto. Magic-link rimosso
- 2FA: solo TOTP per eventuali `locale` (`User::metodoSecondoFattore()`), 2FA email rimosso
- **Username per tipo di account** (regola del committente, non derogabile): dominio = sAMAccountName (`mario.rossi`), SPID = codice fiscale (anche persone delle ditte). Niente generatori `nome.cognome`.
- Nome/cognome utenti `spid`: non modificabili (profilo e admin: `exclude`), riscritti dai claim a ogni login SPID
- `users.auth_source` = `locale`·`ldap`·`spid`; `ldap_guid` chiave identità AD; `email` NON unique a DB (unicità applicativa solo tra `locale` attivi); reset password solo `locale` attivi

**Scuole via SPID/CIE** (`/auth/spid` → pa-sso-proxy): OIDC Authorization Code + PKCE, solo `client_secret_basic`, id_token verificato via JWKS (senza `kid` ok se JWKS ha una chiave) + claim persona da userinfo (`sub` deve coincidere). Identità = `users.codice_fiscale` (`TINIT-` rimosso), **mai** il `sub`. Primo accesso → "Completa profilo" (utente creato SOLO con l'email) → verifica email (`verification.*`) → `LimitaAccessoSpid`: senza delega attiva gli utenti `spid` vedono solo verifica email e "Le mie deleghe" (`scuola.deleghe.*`); visibilità segnalazioni = `Delega::plessiCopertiDa()` (scope, policy, form). Deleghe decise dalla segreteria via link firmato senza login (`deleghe/decidi|rinnovo/{token}`, solo hash SHA-256 a DB, firma legata ad `APP_URL`). `state`/`nonce`/`verifier` in sessione Laravel (monouso). Config in Admin → Integrazioni → SPID: issuer (radice, senza `/OIDC`), client id, secret **cifrato con `APP_KEY`** (cambiare `APP_KEY` = reinserire il secret); redirect URI `{APP_URL}/auth/spid/callback` mostrato in sola lettura. Logout SPID → `end_session_endpoint` del proxy.

Gruppi AD → ruolo (nomi in env `LDAP_GRUPPO_*` → `config('ldap.gruppi')`, NON in Impostazioni: servono al primo login, prima che esista un admin), precedenza in quest'ordine, un solo ruolo, ricalcolato a ogni login:

| Gruppo default | Ruolo | Note |
|---|---|---|
| `PRONTOPA_ADMIN` | `admin` | |
| `PRONTOPA_SUPERVISORI` | `gestore` | `supervisore_segnalazioni=true` |
| `PRONTOPA_GESTORI` | `gestore` | |
| `PRONTOPA_OPERAI` | `operaio` | caposquadra NON da AD: si decide sulla squadra |
| `PRONTOPA_URP` | `segnalatore` | come i segnalatori (1.0.0: niente "per conto") |
| `PRONTOPA_SEGNALATORI` | `segnalatore` | |

**Sync AD (v0.9.14, spec `docs/superpowers/specs/2026-11-11-sync-ad-design.md`)**: account di servizio in sola lettura (`LDAP_SYNC_USERNAME`/`LDAP_SYNC_PASSWORD`, vuote = sync spenta; mock sincronizza sempre) → `ldap:sincronizza` 05:30 + "Sincronizza ora" in Admin → Persone → Utenti di dominio (job): crea/aggiorna/riattiva i membri dei gruppi, **disattiva** utenti `ldap` usciti dai gruppi o disabilitati in AD (ruoli/tipologie conservati). Mai scritture se AD giù, 0 membri o manca in AD un gruppo i cui utenti hanno ancora quel ruolo (gruppo assente senza utenti, es. URP mai creato, ignorato: i default `LDAP_GRUPPO_*` del compose usano `:-` e non si possono svuotare); errori grezzi di ldap_search → esito fallita; >50% di disattivazioni (con ≥5 attivi) → giro bloccato, `--forza`/"Sincronizza comunque". Esito in `impostazioni.ldap_sync_esito`; notturna fallita → email admin. Utenti `ldap`: attivo, nome, username, email, ruolo, supervisore e decisi solo da AD (gate `cambia-attivo-utente`; form admin modifica solo telefono/profilo). "Sincronizza comunque" passa `confermati` (le disattivazioni viste): se sono aumentate, di nuovo bloccata. Errore su un utente → savepoint, contato in `errori`, gli altri proseguono. Giro con lock già preso → stato `in_corso` (non salvato, nessuna email); pulsante deduplicato da `ldap-sync-in-coda` + `inCorso()`. Gestore che cambia ruolo perde le tipologie (admin tiene le esplicite). Diagnosi `ldap:prova --sync`, anteprima `ldap:sincronizza --prova`.

Primo login AD: aggancio account legacy `locale` non-ditta con stessa email (se unico). Username AD già usato da altro account → login rifiutato ("contatta l'amministratore"). Diagnosi: `php artisan ldap:prova <username>` (nessuna scrittura DB): stampa la config letta e `Directory::motivoUltimoRifiuto()` (bind 49 con messaggio AD data 52e/533/775…, oppure bind ok ma utente non trovato → base DN/template). Il form di login mostra sempre il generico `auth.failed` (`lang/it/auth.php`).
**Blocco tentativi** (`LoginRequest`, `config('auth.login')`): chiave account = identità normalizzata **senza IP** (`LOGIN_MAX_TENTATIVI`=5 in `LOGIN_BLOCCO_MINUTI`=15, da tenere sotto soglia/finestra di lockout AD), chiave IP 20/60 min. Il controllo precede il bind AD; ogni blocco → `Log::warning`. IP reale da `trustProxies('*')` = solo il peer diretto (reverse proxy) è fidato.
**Gotcha LdapRecord**: `Guard::attempt()` restituisce `false` per QUALSIASI errore di bind (anche server irraggiungibile) — `LdapRecordDirectory` usa `auth()->bind()` e solo codice 49 = credenziali errate.

## Workflow Stati

Fonte di verità: `app/Enums/SegnalazioneStato.php` (int-backed enum, **non** una tabella di riferimento).

Schema semplificato v0.9.19 (spec `docs/superpowers/specs/2026-11-13-iter-segnalazioni-semplice-design.md`): 1=Nuova 2=In carico (a un gestore, "Assegna a me") 3=Assegnata (operaio/squadra) 4=Assegnata a ditta 5=Preventivo in attesa 6=Sospesa 7=Completata† 8=Accorpata† 9=Chiusa senza intervento† 10=Archiviata† (solo automatica per inattività) 11=In attesa di risposta (1.0.2) († = `isTerminale()`). Valori invariati, descrizioni/stati ammessi delle azioni allineati dalla migration `2026_11_13_000001` (`aggiornaRiferimenti()`, anche nel seeder).

Azioni: **Assegna/Riassegna** da 1–5 (me/operaio/squadra/ditta; riassegnare sostituisce il precedente, la ditta perde la visibilità, avvisato solo il nuovo) · **Chiudi** da 2/3/4 (nota e foto facoltative, niente rapportino) · **Chiudi senza intervento** da 1–6 (azione `annulla`, `motivo` obbligatorio `SegnalazioneWorkflowService::MOTIVI_SENZA_INTERVENTO`, nota obbligatoria se `altro`, nota visibile al segnalante) · **fine lavori** (ditta/operaio, foto facoltative, `fine_lavori_at`): chiude subito, salvo ditta con preventivo nello storico (`Segnalazione::haPreventivo()`) → resta 4 "verifica e chiudi" · rifiuta preventivo con motivo obbligatorio · **Sospendi tolta** (0.9.20: filtro stati vuoto, sospese riportate allo stato di prima dalla migration `2026_11_14_000001`; Riprendi resta solo per storico) · riapri (→ 2 in carico a chi riapre) · sollecita · accorpa · collega a precedente · **Rimanda al comune** (1.0.0, operaio assegnato/caposquadra/ditta da 3/4/5, nota obbligatoria, `SegnalazioneWorkflowService::rimandaAlGestore`, policy `rimanda`, pannello `rimanda`; azione `rimanda` in `db_azioni` mai nel menu): → 2 al gestore dell'ultimo passaggio a 3/4 (se attivo), altrimenti 1 + supervisori; chi rimanda perde il lavoro, scadenza invariata.
**Richiesta di informazioni (1.0.2, spec `docs/superpowers/specs/2026-11-16-scheda-cronologia-doppioni-sedi-design.md` §E)**: `Services/Segnalazioni/RichiesteInformazioni` (chiedi/registraRisposta/ritira/riprendi/controlla), tabella `richieste_informazioni` (al massimo una aperta), policy `chiediInformazioni` (comune, stati 1–4, autore `spid`/`ldap` attivo con email) e `ritiraInformazioni`, rotte `POST|DELETE segnalazioni/{id}/richiesta-informazioni`. Stato 11 con assegnatario invariato (storico con collegato 0); azione `chiedi_informazioni` (id 16) mai nel menu, come `rimanda`. Risposta = prima nota o allegato di chi legge come segnalante e vede la segnalazione (observer `NotaSegnalazioneObserver` + hook `AllegatoSegnalazione::booted`) → stato precedente. Scadenza ferma: `SlaService::calcolaScadenza` aggiunge `RichiestaInformazioni::oreDiAttesa` (ore lavorative delle concluse), scadenza manuale spostata una volta alla ripresa; `sla:check` e inattività ignorano 11. `segnalazioni:richieste` 07:20: promemoria a ≤2 giorni lavorativi, poi chiusura (motivo `nessuna_risposta`, fuori da `MOTIVI_MANUALI`) o ritorno al gestore.
**Scadenza manuale** (`segnalazioni.scadenza_manuale`, `Services/Segnalazioni/ScadenzaManuale`): pulsante **Scadenza…** (pannello `scadenza`, `PATCH segnalazioni/{id}/scadenza`, policy `modificaPriorita`) con data e **motivo obbligatorio**, nota sempre visibile al segnalante + email; dalle azioni multiple solo data, nota interna. Data = chiusura d'ufficio di quel giorno, nessun ricalcolo automatico (job SLA, priorità) la tocca; Riapri e "Torna al calcolo automatico" la tolgono.
**Azioni multiple** in elenco gestione (`AzioniMultipleController`, `Services/Segnalazioni/AzioniMultiple`, max 100): assegna/chiudi/chiudi senza intervento/stampa schede (`stampa-schede?ids[]=`); ognuna passa dal workflow in transazione propria, le non applicabili saltate col motivo.
**Email** (`Notifications/Concerns/DescriveSegnalazione`): oggetto `<motivo> — #id · TIPOLOGIA · titolo` + riepilogo; a chi lavora anche testo, sede, telefono della sede, scadenza, nota del comune (assegnazioni: ultimo argomento `?string $nota`).

Transizioni: `app/Services/SegnalazioneWorkflowService.php` · storico: tabella `stati_segnalazioni` (model `StoricoStatoSegnalazione`, alimenta i KPI)

## Funzionalità v0.6+

- **Scheda e elenchi (v0.9.0, spec `docs/superpowers/specs/2026-10-25-segnalazioni-redesign-design.md`)**: `segnalazioni/show` include `scheda/{lettura}` (lettura da `LetturaScheda::per()`), pannelli laterali in `scheda/pannelli/` (form con `_pannello`, il drawer si riapre su `old('_pannello')` dopo errore di validazione). Elenchi: riga condivisa `segnalazioni/_riga` (param `colonne`), tabella `.pa-elenco` che diventa a scheda sotto 768px; gestione con `ordine` (default `urgenti` = scope `ordinaUrgenti`) e `filtro` rapido. `SegnalazionePolicy::view` = `scopeVisibileA` (una sola regola). Componenti `x-pa.*` e token CSS `.pa-*`: **Font Awesome (`.fas`) non è a layer e batte le utility Tailwind** (`hidden`/`sm:hidden` su un `<i>` non funzionano: avvolgere in uno span).

- **SLA in orario d'ufficio (v0.9.2, spec `docs/superpowers/specs/2026-10-26-sla-orario-ufficio-design.md`)**: scadenza = regola (`sla_configurazioni.unita` `ore`|`giorni`, valore in `ore_target`) contata da `CalendarioUfficio` solo nelle fasce aperte (una per giorno, gruppo impostazioni `orario`); N giorni = chiusura dell'N-esimo giorno lavorativo successivo. "A rischio" in ore lavorative, "superata" in tempo reale. Modifica di regole/orario/patrono → job `RicalcolaScadenzeSla` sulle aperte. Flag urgente rimosso: colonna `segnalazione_urgente` ancora a DB ma mai letta/scritta (test `UrgenteRimossoTest` lo verifica).
- **Segnalazioni ferme (v0.9.3, spec `docs/superpowers/specs/2026-10-26-inattivita-archiviazione-design.md`)**: soglie `giorni_avviso_inattivita`/`giorni_archiviazione_inattivita` sulla regola SLA (vuote = spento), giorni lavorativi. `Segnalazione::ultimaAttivita()` (note, storico, allegati, adesioni) → `Services/Segnalazioni/Inattivita` (comando `segnalazioni:inattivita` 07:15): avviso (`avviso_inattivita_at`) a chi ha aperto + in carico, riepilogo ai supervisori, poi archiviazione automatica (storico/nota con `id_utente` 0 = sistema). Sollecito del segnalante: policy `sollecitaComeSegnalante` (scaduta o ferma, 1 ogni 3 g lav.), rotta `segnalazioni.sollecito-segnalante`.
- **Notifiche tracciate (v0.9.4)**: listener `App\Listeners\TracciaNotificaInviata` (auto-discovery, evento `NotificationSent`, quindi all'invio vero nel worker) → tabella `notifiche_segnalazioni` (model `NotificaSegnalazione`, una riga per destinatario/canale). Segnalazione ricavata da proprietà `segnalazione`/`idSegnalazione` o dal metodo `segnalazioniTracciate()` (riepiloghi, accorpa). Nuova notifica → etichetta in `NotificaSegnalazione::ETICHETTE`. Widget `scheda/_notifiche` solo nella lettura gestore. Dalla 1.0.21 i riepiloghi tracciano una riga per (segnalazione, tipo originale) col canale suffissato `:riepilogo` (es. `mail:riepilogo`, `tipiTracciati()`).
- **Scheda leggibile (1.0.2, spec `docs/superpowers/specs/2026-11-16-scheda-cronologia-doppioni-sedi-design.md`)**: `note_segnalazioni.origine` (`NotaSegnalazione::ORIGINE_*`, mai dedotta dal testo nel codice nuovo; la migration ha classificato le vecchie dai prefissi) guida frasi della Storia e fusione nota→passaggio. Doppioni: nuova segnalazione con una aperta per stessa sede+tipologia (`DedupService::apertaPerSedeETipologia`) → errore `esistente` e proposta di scrivere lì, `diversa_da` per confermare che è un'altra cosa. Sedi: `sedi:geocodifica` 06:10 cerca le coordinate mancanti (`plessi.geocodifica_tentata_at`, azzerata al cambio indirizzo). Cronogramma (`Support/Segnalazioni/Cronogramma`, 1.0.31: deve leggersi **senza legenda**, richiesta del committente): scala a pesi (`pesa()`, `PESO_BASE` + log della durata, non lineare); tratto a due righe cosa+chi; bandierine (aperta/oggi/scadenza/chiusura) senza date; sotto TUTTE le date solo col giorno (prima del giorno per i passaggi dello stesso giorno), poi fascia mesi agganciata al primo passaggio del mese; punti per note/messaggi (sopra) e avvisi `NotificaSegnalazione` (sotto, solo gestore). Niente tacche né fasce dei giorni chiusi.
- **Colori ed elenco (1.0.4, spec `docs/superpowers/specs/2026-11-16-elenco-segnalazioni-design.md`)**: `App\Support\Colori` unica fonte (toni con nome → esadecimali, `stato()`, `priorita()`), il layout stampa `.pa-tono-*` (`partials/toni`). Tipologie: colonna `colore` (null = grigio, `TipologiaSegnalazione::tono()`). Componenti `x-pa.stato` (pallino) · `x-pa.tipologia` (sfondo) · `x-pa.priorita` (etichetta, Media nascosta; `x-pa.prio` = sempre visibile). Nomi maiuscoli → `NomeLeggibile::di()` / `nomeLeggibile()`. Elenchi: `segnalazioni/_riga` + `_intestazione` (stesse chiavi colonna). "Raggruppa per" (`gruppo`, 1.0.5: default `sede_tipologia`, ultima scelta in `users.gruppo_elenco`, `''` = nessuno): `GruppiElenco` (celle rowspan) + `PaginaPerGruppi` (pagina = gruppi di primo livello interi, ~100 righe `RIGHE_PER_PAGINA_GRUPPI`, mai spezzati: richiesta committente; senza gruppo resta 30). Accorpa multiplo solo stessa sede+tipologia, destinazione la più vecchia aperta. Correzioni dalla scheda (policy `modificaPriorita`, nota interna): tipologia (`segnalazioni.tipologia`, ricalcola SLA) e sede solo nello stesso istituto (`segnalazioni.sede`, `Plesso::stessoIstituto()`). Anteprima al passaggio del mouse (1.0.6): link con `data-anteprima` → `segnalazioni.anteprima` (frammento `_anteprima`, policy `view`) via `resources/js/anteprima.js`, solo dispositivi con hover. Ultima aperta evidenziata al ritorno (1.0.7): `tr[data-segnalazione]` + `resources/js/ultima-aperta.js` (sessionStorage `pa-ultima-aperta`, anche `pageshow` da bfcache), classe `.pa-riga-ultima`; solo al ritorno dalla scheda (navigazione `back_forward` o referrer `/segnalazioni/{id}`), mai dopo azioni/ricaricamento (1.0.8).
- **Riepilogo avvisi (1.0.21, spec `docs/superpowers/specs/2026-11-27-riepilogo-avvisi-design.md`)**: nessun avviso sulle segnalazioni parte subito, partono come **un solo riepilogo per destinatario**. Le notifiche implementano `Notifications/Riepilogo/Raggruppabile` (`categoriaRiepilogo` `segnalazioneRiepilogo` `rigaRiepilogo` `ancoraValida`); il listener `Listeners/IntercettaAvvisi` (su `NotificationSending`, nel worker) salva una riga in `avvisi_in_attesa` (model `AvvisoInAttesa`, chiave destinatario `id_utente`=0/`email`='' per non-utenti, unique con `id_notifica`) e annulla l'invio; mai toccati i punti che chiamano `notify()`. `Support/Avvisi/Categorie` (assegnazioni solleciti richieste lavoro = `ora`; scadenze nuove inattivita esiti = `giorno`) + impostazioni `avvisi_ritmo_<categoria>` (tipo `ritmo`). `avvisi:invia --ritmo=ora|giorno` (`InviaAvvisi`): `ora` schedulato ogni 15 min, parte alle ore piene in fascia d'ufficio (estremi inclusi) e alla chiusura portata al quarto d'ora (`Support/Avvisi/ProssimoGiro`, usato anche dalla scheda); `giorno` a `digest_ora` nei giorni lavorativi e porta con sé anche le orarie in attesa. Job `InviaRiepilogo` (coda default, mai rilancia l'eccezione: `tentativi`+1, a 3 `scartata_at` + `Log::warning`, niente `failed_jobs`): `Services/Avvisi/ComponiRiepilogo` rilegge le righe (`ancoraValida`, una riga per segnalazione, stato al momento dell'invio) + `QuadroMattino` (da fare / in ritardo / nuove, una volta al giorno via `Cache::add`, precedenza `in_ritardo` > `da_fare` > `nuove`; `da_fare` del gestore include stato 11) → `Composizione`/`Voce` → `RiepilogoAvvisiNotification` (email + Telegram se `telegram_riepiloghi` e `usaTelegram()`). Successo = almeno un canale consegnato (l'altro fallito solo `Log::warning`, per non duplicare email). Righe inviate tenute 30 gg. Restano immediate: avvisi di sistema (backup, sync AD, job falliti, `Deleghe/*`), `DigestGestoreNotification`/`RiepilogoInattivitaNotification` e webhook. Scheda gestore: storico e «avvisi in attesa» con orario di partenza. Nuova notifica di una segnalazione → implementa `Raggruppabile` + categoria in `Categorie` + etichetta in `NotificaSegnalazione::ETICHETTE`. **Gotcha test**: `Notification::fake()` NON passa dal listener (le notifiche risultano inviate subito) e `Mail::fake()` non registra le notifiche mail (solo Mailable): per testare l'intercettazione usa il sender vero e asserisci righe in `avvisi_in_attesa`, per il riepilogo usa `Notification::fake()` sul job o l'evento `NotificationSent`.
- **Avvisi subito all'incaricato (1.0.23, spec `docs/superpowers/specs/2026-12-02-avvisi-subito-note-design.md`)**: principio del committente: chi ha la segnalazione in carico **in quel momento** riceve subito; solo nuove, esiti (chiusure), scadenze e inattività vanno nel riepilogo. `Categorie::IMMEDIATE` (assegnazioni solleciti richieste lavoro → ritmo interno `subito`: `IntercettaAvvisi` non trattiene) e `CONFIGURABILI` (nuove `due_ore`; esiti/scadenze/inattivita `due_volte`, scelta tra `due_ore` `due_volte` `giorno`); nuove con `livello_priorita` ≥ `Categorie::PRIORITA_SUBITO` (3, alta/critica) partono subito (`Categorie::ritmoPer`). `SegnalazioneStatoCambiato` terminale = `esiti`. Giri: un solo `avvisi:invia` ogni 15 min, `ProssimoGiro::giriAl()` (ogni 2 ore dalla prima ora piena di apertura + chiusura; `due_volte` = `digest_ora` + `avvisi_ora_pomeriggio` (default 14:00); il mattino porta tutti i ritmi + quadro); `--giro=` e `--forza` solo per prove; giro ogni 2 ore a < 60 min da mattino/pomeriggio saltato (1.0.24); a ogni giro `AvvisoInAttesa::riallineaRitmi()` porta le righe in attesa al ritmo attuale della categoria (immediate → `due_ore`); righe legacy `ora` = `due_ore` (migration `2026_12_02_000001`). Destinatari: `Services/Segnalazioni/Incaricato` (`per`/`invia`/`inviaA`/`eDitta`/`gestoreDelPassaggio`): stato 1 → gestori della tipologia (orfana: supervisori); poi `DestinatariAssegnatario` (stato 11 letto come stato del lavoro), vuoto → `DestinatariComune`. Nota di chi ha segnalato → incaricato (ditta incaricata: nota diventa `visibile_impresa`); nota di operaio/ditta → gestore dell'ultimo passaggio 3/4 (`gestoreDelPassaggio`, anche `rimandaAlGestore`); ogni nota (scheda web, bot `/note`, pulsante nota del bot) passa da `Services/Segnalazioni/ScriviNota` (`scrivi` = visibilità + salvataggio + avvisi, `avvisa` per note di altri flussi) (1.0.25); risposta a richiesta → incaricato + chi ha chiesto, senza `NotaDaEsterno` doppio. Telegram per le immediate: trait `Notifications/Concerns/ConTelegram` (`canali()`, `toTelegram` da `motivoRiepilogo`+`rigaRiepilogo`).
- **Compositore e note eliminabili (1.0.23)**: `_composer` del comune = pulsanti `name="destinazione"` (`comune` Nota interna · `ditta` Invia alla ditta se `id_appalto` · `web` Invia alla scuola/a chi ha segnalato); senza `destinazione` (pagina vecchia) valgono `visibile_web`/`visibile_impresa`. Eliminare: `DELETE segnalazioni/{s}/note/{nota}` (`segnalazioni.nota.elimina`, policy `eliminaNota`: autore, admin o supervisore; `NotaSegnalazione::eliminabile()` = non eliminata, `id_utente` > 0, `origine` null, non `motivaUnPassaggio()` (storico dello stesso autore nello stesso minuto), conferma da `emailGiaInviata()`). Pulsante e mapping `ditta` solo con `Incaricato::dittaAttiva()`. Testo svuotato, `eliminata_at`/`eliminata_da`; `scopeVisibiliA` esclude sempre le eliminate, `Attivita` aggiunge «ha eliminato una nota» solo in lettura gestore; `ancoraValida` delle notifiche di nota falso. Email già partite restano (lo dice la conferma).
- **Strade e colleghi (1.0.33, spec `docs/superpowers/specs/2026-12-23-operai-colleghi-e-strade-design.md`)**: segnalazione fuori dagli edifici = `id_plesso` 0 + `luogo_lat`/`luogo_lng`/`luogo` (`Segnalazione::isFuoriSede()`; per mostrare il posto sempre `doveLeggibile()`, mai `plesso?->nome`). Solo policy `createFuoriSede` (admin, gestori, supervisori, operai); form con `dove` = `edificio`|`luogo`, ricerca via da `segnalazioni.cerca-luogo` (server), nome della via dal job `TrovaIndirizzoLuogo`. Doppione = stessa tipologia entro `METRI_DOPPIONE` (30 m): scope `vicinoA`, `DedupService::apertaVicina` (cerca anche tra quelle che chi segnala non vede; `flag_riservata` nasce a 1 e riguarda solo le statistiche pubbliche: mai usarla per la visibilità). L'operaio vede anche ciò che ha segnalato o a cui ha aderito: per sapere se il lavoro è suo usare `Segnalazione::lavoroDi($user)`, non `visibileA`/policy `view`. «Me ne occupo io» → `SegnalazioneWorkflowService::affidaAChiSegnala`. «Passa a un collega»: policy `passa`, `Services/Segnalazioni/PassaCollega`, bot `pas:`/`psc:`
- **UtenzePA (1.0.34)**: immobili (`asset`) e impianti (`plant`) letti al momento da `Services/UtenzePa/UtenzePa` (`{utenzepa_url}/api/v1/integration/places`), mai copiati: sulla segnalazione restano `utenzepa_tipo`/`utenzepa_id`/`utenzepa_nome` (sempre con un punto, quindi `isFuoriSede()`), sulla sede `plessi.utenzepa_id` (solo immobili, `admin.enti.utenzepa`, proposte di `AbbinaSedi`). Un solo segreto condiviso nei due sensi (`utenzepa_token` = `PRONTOPA_TOKEN` di UtenzePA, ≥ 32 caratteri), solo letture. UtenzePA chiama `GET /api/patrimonio/{asset|plant}/{id}/segnalazioni-aperte` (middleware `AutenticaUtenzePa`) e apre `gestione.dashboard?patrimonio=asset-12`; scope `suUtenzePa` = riferimento diretto + sedi abbinate. `null` da `cerca()` = non risponde, mai trattarlo come elenco vuoto
- **Anti-duplicato**: adesioni (una per persona, unique) a una segnalazione esistente + merge a posteriori (`DedupService`, `AdesioneSegnalazione`)
- **Nuova segnalazione 1.0.0 (spec `docs/superpowers/specs/2026-11-13-nuova-segnalazione-da-zero-design.md`)**: form unico in vista, sede obbligatoria da `Support/Segnalazioni/SediSegnalabili::per()`, foto obbligatoria per gli utenti SPID (1.0.15) (SPID: sedi delle deleghe; tutti: enti attivi — la visibilità resta `Delega::plessiCopertiDa`), tipologie `TipologiaSegnalazione::attive()`, "Dove" facoltativo (0 = non so). Tipologie gestite in Admin → Tipologie (`admin.tipologie.*`, unisci = `UnisciTipologie`), il seeder le crea solo su tabella vuota. Appalti per tipologia (`appalti_tipologie` / `tutte_tipologie`, `Appalto::copreTipologia()`, ordinamento `AppaltiPerTipologia`). Posizione = sede (`Segnalazione::posizione()`), coordinate da `admin.sedi.geocodifica(-mancanti)`, `geocoding_comune` in Aspetto. Eliminati (migration 2026_11_15_000004–06, senza ritorno): provenienza, per conto, chiamante, specializzazioni, gruppi, coordinate per segnalazione. Test di aggiornamento: `AggiornamentoDa0920Test`.
- **Notifiche ditta** (v0.8.19): assegnazione a impresa → email alle persone delegate attive + email aziendale, dedup case-insensitive; ditta disattivata → nessuna email; link solo a `route('accesso')`.
- **Squadre**: assegnazione a operatore singolo o squadra, notifica al solo caposquadra. Gestite in `/organizzazione/squadre` (admin + supervisori), visibili nel pannello Assegna solo con impostazione `squadre_enabled`
- **Tipologie dei gestori (v0.9.11, spec `docs/superpowers/specs/2026-11-11-ruoli-smistamento-design.md`)**: `Services/Segnalazioni/CoperturaTipologie` è l'unica fonte su chi copre cosa (copre solo gestore non supervisore, attivo, **con email**). Tipologia orfana → segnalazioni solo ai supervisori, alert in `/organizzazione/tipologie-gestori`, dashboard supervisore e scheda. Gestori esistenti al rilascio messi a "tutte" dalla migration
- **Avvisi per tipologia (v0.9.13)**: `App\Observers\SegnalazioneObserver` (`#[ObservedBy]` su `Segnalazione`, copre tutti i canali) → `NuovaSegnalazioneNotification` su `created` e su cambio `id_tipologia_segnalazione`; destinatari da `Services/Segnalazioni/DestinatariTipologia` (`perNuova` / `perSlaScaduto` / `perSlaArischio`). `Segnalazione::$silenziaAvvisi = true` per import/demo. Admin con tipologie esplicite in `gestori_tipologie` contano come gestori di quelle (mai "tutte"). `sla:check`: scaduto sempre immediato a gestori tipologia + supervisori; admin puri esclusi. Test che creano segnalazioni con `Notification::fake()` + `assertNothingSent()` ora vedono anche questo avviso: restringere al tipo atteso
- **Assistente AI locale opzionale** (profilo Docker `ai`, Ollama): titolo proposto solo se vuoto (segnalazioni API senza `titolo`; dal form è obbligatorio, max 100, colonna `segnalazioni.titolo`, lettura via `Segnalazione::titoloLeggibile()`), triage suggerito, dedup semantico via embeddings — sempre asincrono (queue), mai sul path sincrono; degrada in silenzio se Ollama non è raggiungibile (`Impostazione::get('ai_enabled')`)
- **Digest mattutino gestori**: dalla 1.0.21 è il quadro del mattino (`Services/Avvisi/QuadroMattino`, dentro il riepilogo del giro `avvisi:invia --ritmo=giorno`, se `digest_enabled`); `digest:invia` / `InviaDigestGestori` resta come comando ma non è più schedulato
- **Rendicontazione**: export XLSX (report mensile gestore, riepilogo impresa) e fascicolo PDF per segnalazione (richiede `composer install` per `phpoffice/phpspreadsheet` e `barryvdh/laravel-dompdf`)
- **Nessun wizard/admin da `.env`** (rimossi in v1.2): il primo admin è chi sta nel gruppo AD `PRONTOPA_ADMIN`
- **2FA** (TOTP + recovery codes; codice via email rimosso in v0.8.19): Fortify usato solo come libreria (`Fortify::ignoreRoutes()` in `App\Providers\FortifyServiceProvider::register()`) — login resta ai controller custom in `routes/auth.php`, zero rotte Fortify attive. **Va registrato a mano in `bootstrap/providers.php`** (non auto-discovered come le altre integrazioni Laravel). Self-service da profilo, dietro `password.confirm`.
- **Scan antimalware allegati** (opzionale, profilo Docker `security` + `Impostazione::get('antivirus_enabled')`): `ClamAvService` parla INSTREAM via socket raw a `clamav/clamav:stable` (no dipendenza composer), job `ScansionaAllegato` dispatchato da un unico hook su `AllegatoSegnalazione::booted()` (created event) — copre tutti i path di upload senza doverli aggiornare uno per uno. Infetto → spostato (non cancellato) su disco `quarantena`, mai servito dalla route di download. Degrada in silenzio se disattivato/clamd irraggiungibile.

## Backup e ripristino (v0.8.2)

Spec: `docs/superpowers/specs/2026-10-21-backup-ripristino-design.md`. Admin → Backup: Backup ora, Scarica, Elimina, Carica a blocchi da 512 KB (sotto il limite 1 MB dei reverse proxy) (l'ultimo blocco accoda `CompletaCaricamento` su `lunghi`: verifica+ricifratura fuori dalla richiesta, la pagina interroga lo stesso `ripristino/stato/{token}`), Ripristina (conferma digitando `RIPRISTINA`, pagina d'attesa che interroga `ripristino/stato/{token}`).

- **Formato**: dump logico in PHP (una tabella = un JSONL, snapshot coerente su MariaDB) + `storage` → ZIP AES-256 (apribile con 7-Zip data la passphrase; **nomi e dimensioni dei file NON sono cifrati**). Accanto a ogni zip un sidecar `<nome>.json`. Volume `backups` → `/var/www/html/backups` (dev: bind mount `./backups`; su host Linux `mkdir backups` prima del primo `up`, altrimenti nasce root).
- **`segreti.json`** (secret SPID ecc.) è ricifrato con l'`APP_KEY` di destinazione. Compatibilità giudicata dalle migrations del manifest, non dalla versione.
- **Ripristino** (job su coda `lunghi`): verifica+estrae TUTTO prima di toccare qualcosa → maintenance → backup `pre-ripristino` (sempre se c'è `BACKUP_PASSPHRASE`; saltato solo su installazione vuota — 0 segnalazioni e ≤1 utente — senza passphrase locale, dove basta quella digitata) → drop tabelle → migrations del manifest → import → storage → `migrate` → `AllineamentoSeeder` → segreti → `ripristino_id` (invalida tutte le sessioni) → `up`. Errore → rollback automatico dal `pre-ripristino`.
- **Env** (`BACKUP_PASSPHRASE` e `BACKUP_MAX_UPLOAD_MB` anche in `x-php-env`): `BACKUP_PASSPHRASE` (senza, nessun backup; dev e prod devono averla uguale per migrare, oppure si digita quella del file in upload/ripristino) · `BACKUP_MAX_UPLOAD_MB` (10240) · `BACKUP_QUEUE_CONNECTION` è solo un default interno di config (`redis-lunghi`, `sync` forzato in phpunit): non passata dal compose, non impostarla in prod.
- **Notturno 02:00**, retention: sempre l'ultimo; tutti quelli degli ultimi 7 giorni; il più recente per settimana ISO fino a 30 giorni; l'ultimo `pre-ripristino` resta finché non c'è un notturno successivo verificato. Allarme in dashboard admin e pagina Backup se l'ultimo (esclusi i `caricato`) è fallito o più vecchio di 36 h; fallimento → Sentry + email agli admin attivi.
- **Temporanei**: `backups/tmp/` (cartelle 0700: dump/estrazioni/ricifrature in chiaro) e `backups/stato/` (stati dei job, marcatore `backup-in-corso.json` per la pagina) → `CatalogoBackup::pulisciTemporanei()` solo per età (>3 h, oltre ogni timeout/TTL lock; stati >30 gg), a ogni retention e upload. Niente controllo del lock: prenderlo farebbe rinunciare un notturno concorrente.
- **Comandi**: `backup:crea --tipo=` · `backup:ripristina {file} --passphrase=` · `backup:pulisci` (dev/CI, in prod non serve).
- **Gotcha**: il worker `queue-lunghi` (`--force`, `retry_after` 7300) è obbligatorio: senza, backup/ripristini da UI restano in coda per sempre. `--force` serve a recuperare un ripristino interrotto da un worker ucciso (l'app torna su).
- Job che può superare 90 s (`retry_after` della connessione `redis`) → `$this->onConnection(config('backup.connessione_coda'))->onQueue('lunghi')` nel costruttore, altrimenti riconsegnato a metà → `MaxAttemptsExceeded`.

## Database

Migrations `database/migrations/` (27 file, naming datato `YYYY_MM_DD_......`), schema base da `legacy/export.sql`, evoluto per release additiva (v0.5→v1.0). Non fare affidamento sui nomi legacy `000000..000005`, ormai storici.

Seeders (`DatabaseSeeder`): `AllineamentoSeeder` (= `TabelleRiferimentoSeeder` · `RolesAndPermissionsSeeder` · `ImpostazioniSeeder`, gira a ogni avvio) · `IstitutiPlessiSeeder` (vuoto by design, no dati demo in prod — usa `artisan demo`) · `AdminUserSeeder` (dev/CI, marca `setup_completato`). **Tutto ciò che sta in `AllineamentoSeeder` deve essere idempotente e non toccare mai dati configurati né ruoli degli utenti** (bug 0.8.1: permesso `segnalazioni.per-conto` mai arrivato in prod perché il seed ruoli girava solo con `users` vuota → 500 a ogni login AD). Nuovo ruolo/permesso/riga di riferimento → basta aggiungerlo al seeder, arriva al prossimo avvio. Mai far fare all'admin interventi da console.

Parametri password: sempre `#[\SensitiveParameter]` (con backslash, siamo in un namespace) — altrimenti gli stacktrace in `laravel.log`/Sentry li scrivono in chiaro. Coperto da `tests/Unit/PasswordNonNeiLogTest.php`: nuovo metodo con password → aggiungilo lì.

Import prod: `docker compose exec -T mariadb mariadb -u segnalazioni -p segnalazioni < legacy/export.sql`

## API

Spec completa: [`docs/API.md`](docs/API.md) · [`docs/openapi.yaml`](docs/openapi.yaml) (OpenAPI 3.1, importabile Swagger/Postman).

```
POST /api/segnalazioni              # crea da sito Comune (Sanctum), 409 se simili aperte (anti-dup)
GET  /api/segnalazioni/{id}/stato   # legge stato
```

Webhook outbound: HTTP POST HMAC-firmato al cambio stato → Admin → Integrazioni → Webhook.

## Test E2E (Dusk)

`tests/Browser/` (login, login AD mock, creazione segnalazione, cambio stato) gira solo in CI (con `LDAP_HOST=mock`) (`.github/workflows/dusk.yml`, `ubuntu-latest` ha Chrome già installato) — **non nell'immagine dev**, Alpine/musl non è compatibile col chromedriver glibc di Dusk (serve `gcompat`, non vale la pena). Se serve debuggare un test Dusk localmente, usa un ambiente Linux glibc (o WSL), non il container `php`.

## CI/CD

Tag `v*.*.*` → `.github/workflows/release.yml` → build **amd64 only** (arm64 droppato, niente QEMU) → push GHCR `:X.Y.Z`+`:X.Y`+`:latest` (**senza `v`**; `APP_VERSION=vX.Y.Z` cotta nell'immagine).

**Pubblicazione immagini** (`release.yml`, tag/dev/rebuild): bake pusha app+web **solo per digest** (nessun tag), con SBOM + provenance `mode=max` → Trivy **bloccante** su `IMAGE@digest` (CRITICAL/HIGH con fix) → firma **cosign keyless** del digest → solo allora `imagetools create` applica i tag. Immagine bocciata = digest orfano, mai raggiungibile da tag (lo rimuove `ghcr-cleanup.yml`). Verifica firma: `cosign verify --certificate-identity-regexp 'https://github.com/Comune-di-Montesilvano/ProntoPA/.github/workflows/release.yml@.*' --certificate-oidc-issuer https://token.actions.githubusercontent.com ghcr.io/comune-di-montesilvano/pronto-pa:latest`.

**Rebuild giornaliero** (04:30 UTC, dopo il giro Dependabot delle 01:00; o dispatch `rebuild_latest`): rebuild di `main` con base/patch Alpine fresche (`APK_REFRESH` = data del giorno invalida il layer `apk upgrade`) → stessa pipeline digest/Trivy/firma → tag `:latest-YYYYMMDD` + `:latest`. `:X.Y.Z`/`:X.Y` mai toccati; saltato se nelle 24 h è uscito un tag. `APP_VERSION` = ultimo tag, `APP_BUILD_TYPE=auto` (tag Sentry `build_type`/`commit`/`build_date`). Le patch arrivano in prod solo con `IMAGE_TAG=latest` (default). `ghcr-cleanup.yml` (domenica, dispatch = dry-run): tiene tag di rilascio/`latest`/`dev`, ultimi 30 `latest-*`, firme cosign (tag `sha256-<digest>`) delle sole immagini tenute, figli degli indici tenuti, versioni < 6 h.

**Rilascio**: bump `publiccode.yml` `softwareVersion` + CHANGELOG `## [X.Y.Z] - data` **nella stessa PR della modifica** (preferenza committente, niente PR di rilascio separata) → `main` protetto: PR squash con CI verde (`test`+`dusk`+`publiccode.yml validation`) → `git switch main && git pull` → `git tag -a vX.Y.Z -m "..." && git push origin vX.Y.Z` → `gh run watch <id> --exit-status` sul workflow release.

Migrations distruttive: già il **merge** su `main` va in prod (rebuild `:latest` 04:30 UTC), non solo il tag → backup manuale in prod prima del merge.

```bash
git tag v1.2.0 && git push origin v1.2.0
```

**Dependabot**: composer, npm, actions, docker (Dockerfile prod+dev), docker-compose; **giornaliero alle 01:00 Europe/Rome, cooldown 7 gg** (14 sulle major; soglia minima della regola Semgrep `dependabot-missing-cooldown`) (una release compromessa non ha advisory nelle prime ore: audit e Trivy non la vedono; i Dependabot security updates, attivi sul repo, non hanno cooldown). Immagini base e servizi compose fissati per **digest** (`tag@sha256:…`): Dependabot aggiorna il digest quando l'immagine ufficiale viene ripubblicata. minor+patch raggruppate (`minor-patch`) → `dependabot-automerge.yml` abilita auto-merge squash a CI verde (required check compresi quelli di `security.yml`) e aggiorna le PR behind una alla volta. Manuali: major e **cambio di tag** di php/mariadb/redis (deciso dal diff della PR: il solo digest nuovo dello stesso tag va in auto-merge). mariadb: Dependabot propone solo digest della LTS in uso, le nuove LTS le segnala `mariadb-lts-check.yml`. Serve la GitHub App `comune-montesilvano-bot` (stessa di GovPay; l'installazione su ProntoPA la aggiunge solo un owner dell'org) con secret `BOT_CLIENT_ID`/`BOT_PRIVATE_KEY` salvati **sia Actions sia Dependabot** (permessi Contents/PR/Workflows RW); senza secret il workflow non fa nulla. Altri workflow: `semgrep.yml` (PR diff-aware bloccante, scan completo settimanale), `trivy-version-check.yml` (issue quando esce un Trivy più nuovo di `v0.76.1` fissato in release/security, dopo 3 giorni), `scorecard.yml` (OpenSSF Scorecard, tab Security + scorecard.dev).

PR dependabot con conflitto `composer.lock`/`package-lock.json` (tipico se ne mergi più di una in sequenza) → commenta `@dependabot rebase`, aspetta, ricontrolla `gh pr checks`. Se lento/bloccato, applicare il bump a mano (`composer require pkg:^X` o `npm install pkg@X`) è più veloce che aspettare — poi chiudi la PR come superata (`gh pr close N --comment "..." --delete-branch`).
**Tante PR Dependabot insieme** → un'unica PR: cherry-pick dei commit actions/npm (file distinti, niente conflitti); per composer rigenera il lock con `composer update <pkg...> -w --with symfony/<x>:^7.4 ... --with guzzlehttp/guzzle:^7 --no-install` su `php:8.5-cli` (stessa versione di prod) per non tirare major non richiesti. `Closes #N` nel body NON chiude le PR: chiuderle con `gh pr close N --comment "Consolidata in #M" --delete-branch`.
**Gotcha peer-dep**: `vite` e `laravel-vite-plugin` sono accoppiati (`laravel-vite-plugin` fissa la major di vite richiesta) — dependabot le propone come PR separate ma vanno bumpate insieme o falliscono con `ERESOLVE`.

**Baseline sicurezza (v0.9.5, stesso schema di ComunicaPA)**: `security.yml` a ogni PR/push su main + giro giornaliero: `dependency-audit` (`composer audit --locked --no-dev`, `npm audit --omit=dev --audit-level=high`), `trivy-fs` (vuln+secret+misconfig sui lockfile e Dockerfile), `trivy-image (app)`/`trivy-image (web)` (build dalla PR senza push, cache GHA in sola lettura, scan bloccante). Tutto CRITICAL/HIGH con fix, eccezioni motivate e limitate per percorso in `.trivyignore.yaml` (mai CVE reali alla cieca). Action pinnate per SHA (`# vX` a commento), `permissions` esplicite, `persist-credentials: false` su ogni checkout. Compose prod: `no-new-privileges` + `cap_drop: ALL` su tutto lo stack (php/worker girano come `www` senza capability; nginx/mariadb/redis riaggiungono solo CHOWN/DAC_OVERRIDE/FOWNER/SETUID/SETGID, nginx anche NET_BIND_SERVICE) — eredità anche nel dev (setup `chown` con `--cap-add CHOWN`); ollama/clamav (profili opzionali) esclusi. `main` è protetto (anche per gli admin): required check `test`+`dusk`+`semgrep`+`dependency-audit`+`trivy-fs`+`trivy-image (app)`+`trivy-image (web)`, strict (branch aggiornato), no force-push, no delete branch. Sul repo: Dependabot security updates, secret scanning e push protection attivi.

**`aquasecurity/trivy-action` — il binario Trivy pinnato di default da certe release dell'action può non esistere/non installare** (visto dal vivo: v0.34.0 dell'action prova a scaricare Trivy `0.69.1`, fallisce silenziosamente con solo "Process completed with exit code 1", nessun dettaglio). Fix: `version: latest` esplicito nell'input dello step — stesso gotcha già preso una volta su ComunicaPA.

**Gotcha `release.yml` bake/trivy (risolti 2026-09-08, 4 bug in cascata su `docker/metadata-action@v6`+`bake-action`+trivy+codeql, ognuno emerso solo dopo il fix del precedente — verificabili solo su un vero tag push, non in locale)**:
- `docker/metadata-action@v6` non setta più l'output combinato `bake-file` (rimosso, nonostante il README lo elenchi ancora) — usare `bake-file-tags`+`bake-file-labels`.
- `docker/bake-action` risolve quei path solo se prefissati `cwd://` (`cwd://${{ steps.meta.outputs.bake-file-tags }}`), altrimenti "no such file or directory" anche se il file esiste.
- Il tag pushato da bake è quello risolto da metadata-action (`type=semver,pattern={{version}}` strippa la "v": `0.6.3`, non `v0.6.3`) — uno step successivo che referenzia il ref git grezzo (`v0.6.3`, es. per lo scan Trivy) punta a un tag inesistente (`MANIFEST_UNKNOWN`). Usare `steps.meta-*.outputs.version`.
- `upload-sarif` con più file (app+web) sotto la stessa `category` di default viene rifiutato da CodeQL dal 2025-07-21 ("multiple SARIF runs with the same category") — uno step `upload-sarif` per file, `category` esplicita e distinta.

**Rilanciare la build su un tag già esistente**: spostare il tag (`git tag -f vX.Y.Z <commit> && git push origin vX.Y.Z --force`) ritriggera `release.yml` — utile per iterare su fix del workflow senza bumpare versione. Force-push su tag già pubblicato è distruttivo (sovrascrive ref remoto, immagini GHCR già pushate restano finché non arriva il prossimo push): conferma con l'utente prima.

**gh CLI come fallback quando l'MCP GitHub è down**: `gh run list`/`gh run view --log-failed`/`gh pr create`/`gh pr checks --watch`/`gh pr merge` coprono l'intero giro PR senza bisogno dell'MCP.

**Gotcha ambiente Windows**: la Bash tool (MSYS) può crashare a metà sessione con `fatal error - add_item (...) failed, errno 1` su comandi altrimenti innocui (git, gh log a file) — non è un errore del comando, è l'MSYS runtime. Fix: retry con PowerShell tool sullo stesso comando, poi si può tornare a Bash (era transiente qui).
Heredoc Bash altera i backslash (`\App\...`) → modifiche PHP con Edit tool o uno script .py scritto con Write (`newline=''`, rispetta CRLF).

## Convenzioni

- Controller: Resource Controllers, autorizzazione via Policy (no ruoli nel controller)
- Models: Eloquent+relazioni esplicite, `scopeVisibileA(User $user)`, cast date+bool
- Views: layout `layouts/app.blade.php`, componenti `components/`, sezioni `gestione/ segnalatore/ imprese/ admin/`
- **Niente CDN** per asset: Font Awesome importato in `resources/css/app.css`; Leaflet e Chart.js (globali `L`/`Chart` usati da script inline) copiati UMD da `node_modules` in `public/build/vendor/` dal plugin in `vite.config.js` → `asset('build/vendor/...')`. Nuova libreria = npm + stesso schema, mai `<script src="https://...">` (la CSP in `docker/nginx/default.conf` li blocca).
- Plesso nelle select: `Plesso::etichetta()` / `dettagli()` (ordine scuola da codice, codice, indirizzo). Sedi con storico non si eliminano: `admin.sedi.unisci`.
- **CSP `img-src 'self' data: https:`**: niente `blob:` → anteprime di file locali con `FileReader.readAsDataURL`, non `URL.createObjectURL`
- Mappa Leaflet nuova → `@include('partials.strati-mappa')` dopo leaflet.js + `window.paStratiMappa(mappa)` (Strade/Satellite, scelta in localStorage `pa-mappa-sfondo`)
- Foto mostrate → `segnalazioni/scheda/_miniatura` (rotta inline `segnalazioni.allegati.foto`, `AllegatoSegnalazione::isFotoVisibile()`, carosello `resources/js/galleria.js` su `a[data-galleria]`, 1.0.17)
- Allegati foto → `<x-pa.foto id=… mime=…>` (mai `<input type=file name="allegati[]">` grezzi: il reverse proxy dell'ente rifiuta richieste >1 MB → 413): "Scatta foto" (`capture`) + galleria; `resources/js/foto.js` (`paFoto`) riduce (2048 px JPEG) e carica subito ogni foto a blocchi da 512 KB su `allegati.temporanei.store` (`Support/Segnalazioni/AllegatiTemporanei`, disco `local` `allegati-temporanei/{user}/`), il form invia solo `allegati_caricati[]` (evento `formdata`, saltato se l'input nascosto è `disabled`) e il middleware web `RicomponiAllegatiCaricati` li rimette in `allegati[]` come `UploadedFile` → controller/validazione/antivirus invariati, temporanei cancellati dopo la richiesta (1.0.20)
- Email: Laravel Notifications → Mailpit dev, SMTP/PEC prod

## Test

CSRF/throttle non auto-bypassati nei Feature test nonostante `APP_ENV=testing` (`app()->runningUnitTests()` risulta `false` qui). Sui POST a rotte `web`: `$this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, \Illuminate\Routing\Middleware\ThrottleRequests::class])`.

**SQLite ≠ MariaDB strict**: i test non vedono lunghezze varchar né NOT NULL → `max:` della validazione = lunghezza colonna, campi `nullable` su colonne NOT NULL → `?? ''` prima del save.

**Gotcha suite locale (Windows bind mount)**: nel container `RecursiveDirectoryIterator` di PHP può vedere solo una parte di `tests/Feature` (visto: 53 file su 153, `find` li vede tutti) → `php artisan test` passa "verde" con pochi test e `--filter` dice "No tests found". Controlla il totale (~1300); se basso: `docker compose exec php sh -c 'php artisan test $(find tests/Unit tests/Feature -name "*Test.php" | sort)'`. In CI non succede.

Prima del push: in locale solo i test toccati (+ quelli che cercano il comportamento cambiato: `grep` nei test) e `composer run analyse`. La **suite intera la fa la CI** (`test`, check obbligatorio: rosso = merge bloccato), niente giro locale da 12 min (decisione committente 2026-11-18).

**Prova di aggiornamento su dati veri** (DB dev = copia prod): `mariadb-dump --single-transaction` nello scratchpad → `migrate` + `AllineamentoSeeder` ×2 → smoke curl delle pagine; per rifarla `DROP/CREATE DATABASE` + reimport del dump.

Causa trovata (v1.2): nel container dev `CACHE_STORE`/`SESSION_DRIVER`/`QUEUE_CONNECTION`/`MAIL_MAILER` arrivano dall'env del compose (redis/smtp) e Laravel legge `$_SERVER` prima di `$_ENV` — un `<env>` senza `force` non li sovrascrive, e i test scrivevano nella cache Redis del dev (test flaky + impostazioni dev inquinate). `phpunit.xml` ora li forza con `<env … force="true"/>` **e** `<server … force="true"/>` (idem `LDAP_HOST` vuoto). Nuova variabile che il compose passa al container e che i test devono controllare → stessa coppia env+server forzata.

Test SPID: `tests/Support/FakeOidcProvider` simula pa-sso-proxy con `Http::fake` e chiave RSA vera (discovery, JWKS con/senza `kid`, token solo `client_secret_basic`, userinfo); `configura()` scrive le impostazioni OIDC, `nonce` va impostato dopo `GET /auth/spid` (`session('spid.nonce')`). Test AD: `tests/Support/FakeDirectory`. `APP_ENV` resta non forzato.

## Deploy Prod (Portainer/Podman rootless)

1. `git push tag` → Actions builda GHCR
2. Portainer stack → `docker-compose.yml`, env vars (APP_KEY, DB_PASSWORD, `LDAP_HOST` `LDAP_BASE_DN` `LDAP_USER_DN_TEMPLATE`…). **Mai `LDAP_HOST=mock`**
3. L'entrypoint a OGNI avvio esegue migrate + `AllineamentoSeeder` (dati di riferimento, ruoli/permessi, impostazioni nuove; mai valori configurati né ruoli utenti; nessun utente creato)
4. Crea in AD i gruppi `PRONTOPA_*` e un account di servizio in sola lettura (`LDAP_SYNC_USERNAME`/`LDAP_SYNC_PASSWORD` nello stack, consigliato), verifica con `php artisan ldap:prova <utente>` e `ldap:prova --sync`, entra con un utente di `PRONTOPA_ADMIN` → Admin → Aspetto e Integrazioni per configurare l'ente

Rootless: no bind mount, named volumes `mariadb_data` `redis_data` `app_storage` → `/var/www/html/storage`

Servizi `queue` (`queue:work`), `queue-lunghi` (connessione `redis-lunghi`, coda `lunghi`: backup e ripristini) e `scheduler` (loop `schedule:run` ogni 60s) obbligatori: senza, webhook/job AI/backup restano in coda per sempre e i comandi schedulati (`sla:check`, `segnalazioni:inattivita`, `segnalazioni:richieste`, `sedi:geocodifica`, `allegati:pulisci-temporanei` (ogni ora), `avvisi:invia` (ogni 15 min, decide da sé quali giri: 2 ore, mattino/pomeriggio) — `digest:invia` non è più schedulato —, `deleghe:scadenze`, `deleghe:rinnovi`, `ldap:sincronizza`, `miur:scarica` (1° del mese 04:00, `AnagrafeMiur::avvia()` condiviso col pulsante), verifica annuale, backup notturno) non partono mai. Stessa immagine di `php`, `entrypoint: []` (niente migrate/seed duplicato). `queue-lunghi` compare da solo con "Update the stack" (lo stack si legge da GitHub), nessun passo manuale.

**Password MariaDB** (v0.8.2): `DB_PASSWORD` obbligatoria (`:?`, stesso valore per `php` e `mariadb`), nessun default `segnalazioni_secret`/`root_secret`. Le password valgono SOLO alla creazione del volume `mariadb_data`: cambiarle nello stack dopo non ha effetto. `DB_ROOT_PASSWORD` è ignorata su volume esistente ma su un volume NUOVO mariadb non si inizializza senza → nuove installazioni: impostarla. Se il DB rifiuta l'accesso l'entrypoint, dopo ~30 s, stampa l'errore PDO reale con suggerimento "Access denied".
**Reset password DB senza shell host** (emergenza, non operatività ordinaria): ferma `mariadb` dello stack → da Portainer crea un container temporaneo `mariadb:12.3` (stessa versione dello stack) con command `--skip-grant-tables` sullo stesso volume `mariadb_data` → dalla sua console Portainer: `FLUSH PRIVILEGES; ALTER USER 'segnalazioni'@'%' IDENTIFIED BY '<nuova>';` → rimuovi il container temporaneo → imposta la stessa `<nuova>` in `DB_PASSWORD` e riavvia lo stack.
**Disaster recovery**: ripristina su stack nuovo con stessa `APP_KEY`, `APP_URL`, `BACKUP_PASSPHRASE`. Con `APP_KEY`/`APP_URL` diversi i link firmati già inviati (deleghe) smettono di funzionare e le impostazioni legate all'host (es. `ente_logo_url`) vanno ricontrollate; il secret SPID è ricifrato in automatico.

Error tracking: `sentry/sentry-laravel` (compatibile Glitchtip self-hosted, stesso protocollo). `SENTRY_LARAVEL_DSN` vuoto in `.env` = disattivato, nessuna configurazione aggiuntiva richiesta. `release`/`environment` derivati da `APP_VERSION`/`APP_ENV`.
