# Avvisi subito all'incaricato, compositore a pulsanti, note eliminabili — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Gli avvisi sul lavoro in corso partono subito verso chi ha la segnalazione in carico; in riepilogo restano solo nuove (non urgenti), esiti e ritardi; il compositore sceglie la destinazione col pulsante; le note si possono eliminare.

**Architecture:** `Categorie` diventa la sola fonte del ritmo (`subito|due_ore|due_volte|giorno`), `IntercettaAvvisi` lascia passare i `subito`. `ProssimoGiro` calcola i giri dei tre ritmi; un solo comando `avvisi:invia` ogni 15 min decide quali giri cadono. Nuovo servizio `Incaricato` = destinatari del momento. Note: soft delete applicativo con traccia nella Storia del comune.

**Tech Stack:** Laravel 13, PHP 8.5, Blade + Alpine, PHPUnit (feature test su SQLite), MariaDB in prod.

**Spec:** `docs/superpowers/specs/2026-12-02-avvisi-subito-note-design.md`

## Global Constraints

- Versione **1.0.23**: `publiccode.yml` `softwareVersion` + CHANGELOG `## [1.0.23] - <data>` nella stessa PR.
- Ritmi: `subito` (interno, mai nel form) · `due_ore` · `due_volte` · `giorno`. Il ritmo `ora` sparisce.
- Immediate fisse: `assegnazioni` `solleciti` `richieste` `lavoro`. `nuove` con `livello_priorita` ≥ 3 → `subito`.
- Default: `avvisi_ritmo_nuove=due_ore`; `avvisi_ritmo_esiti|scadenze|inattivita=due_volte`; nuova chiave `avvisi_ora_pomeriggio` (tipo `ora`, default `14:00`).
- `AllineamentoSeeder` idempotente, mai sovrascrive valori; solo la migration sovrascrive (decisione committente).
- Test: `Notification::fake()` NON passa da `IntercettaAvvisi` → per l'intercettazione usare il sender vero e asserire su `avvisi_in_attesa`; feature test sui POST web con `withoutMiddleware([PreventRequestForgery::class, ThrottleRequests::class])`.
- Comandi test: `MSYS_NO_PATHCONV=1 docker compose exec -T php php artisan test <file>`; analisi: `docker compose exec -T php composer run analyse`.
- Commit con skill `caveman-commit`, trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Branch: `feat/avvisi-subito-note` (esiste, contiene la spec).

## Review Focus

1. Una nota della scuola scritta mentre la segnalazione è assegnata a una ditta **disattivata** o senza persone attive → deve arrivare comunque a qualcuno (fallback `DestinatariComune`), mai a nessuno in silenzio. Test in Task 4.
2. Giri coincidenti (es. `digest_ora`=08:00 e due_ore alle 08:00; `avvisi_ora_pomeriggio`=14:00 e due_ore alle 14:00) → **un solo** riepilogo per destinatario in quel quarto d'ora. Test in Task 2.
3. Pagina vecchia del compositore aperta durante il rilascio (POST con `visibile_web=1` senza `destinazione`) → la nota esce visibile alla scuola come prima. Test in Task 6.
4. Righe `avvisi_in_attesa` con ritmo `ora` rimaste al rilascio → partono col primo giro `due_ore`, mai bloccate. Test in Task 3.
5. Eliminare una nota già usata come risposta a una richiesta di informazioni → la richiesta resta conclusa, stato invariato. Test in Task 7.

---

### Task 1: Ritmi in `Categorie` e intercettazione

**Files:**
- Modify: `app/Support/Avvisi/Categorie.php`
- Modify: `app/Listeners/IntercettaAvvisi.php:40-49`
- Modify: `app/Notifications/SegnalazioneStatoCambiato.php:25-34`
- Test: `tests/Feature/Avvisi/RitmoSubitoTest.php` (nuovo)

**Interfaces:**
- Produces:
  - `Categorie::RITMO_SUBITO = 'subito'`, `RITMO_DUE_ORE = 'due_ore'`, `RITMO_DUE_VOLTE = 'due_volte'`, `RITMO_GIORNO = 'giorno'` (rimossa `RITMO_ORA`).
  - `Categorie::IMMEDIATE = ['assegnazioni','solleciti','richieste','lavoro']`, `Categorie::CONFIGURABILI = ['nuove','esiti','scadenze','inattivita']` (ordine di pagina), `Categorie::RITMI_CONFIGURABILI = ['due_ore','due_volte','giorno']`.
  - `Categorie::DEFAULT` solo per le configurabili: `nuove=>due_ore`, le altre tre `due_volte`.
  - `Categorie::ritmo(string $categoria): string` — `subito` per le immediate; per le configurabili valore salvato se in `RITMI_CONFIGURABILI`, altrimenti default.
  - `Categorie::ritmoPer(Raggruppabile $notifica): string` — come `ritmo()`, ma `nuove` con segnalazione `livello_priorita >= 3` → `subito`.
  - `ORDINE` invariato (serve al riepilogo).
- `SegnalazioneStatoCambiato::categoriaRiepilogo()` → `'esiti'` se lo stato della segnalazione al momento della costruzione è terminale (`statoEnum()->isTerminale()`), altrimenti `'lavoro'`. Calcolarlo nel costruttore in una proprietà pubblica `bool $terminale` (la notifica viene serializzata).

- [ ] **Step 1: Write the failing tests** in `RitmoSubitoTest` (sender vero, niente `Notification::fake()`):
  - `test_categorie_immediate_partono_subito`: un `OperatoreAssegnatoNotification` a un operaio → `assertDatabaseCount('avvisi_in_attesa', 0)` e riga in `notifiche_segnalazioni` col canale `mail` (senza `:riepilogo`).
  - `test_nuova_media_va_in_riepilogo_due_ore`: `NuovaSegnalazioneNotification` su segnalazione `livello_priorita=2` → riga in `avvisi_in_attesa` con `ritmo='due_ore'`.
  - `test_nuova_alta_e_critica_partono_subito`: priorità 3 e 4 → nessuna riga in `avvisi_in_attesa`.
  - `test_stato_cambiato_non_terminale_subito_terminale_riepilogo`: stato 2 → nessuna riga; stato 7 → riga `categoria='esiti'`, `ritmo='due_volte'`.
  - `test_valore_salvato_non_valido_usa_default`: `Impostazione::set('avvisi_ritmo_nuove','ora')` → `Categorie::ritmo('nuove') === 'due_ore'`.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Avvisi/RitmoSubitoTest.php` → FAIL (costanti mancanti / righe presenti).
- [ ] **Step 3: Implement** `Categorie` come da Interfaces; in `IntercettaAvvisi::handle` calcolare `$ritmo = Categorie::ritmoPer($notifica)` prima dell'insert, `return null` se `subito`, altrimenti usarlo nella colonna `ritmo`. `SegnalazioneStatoCambiato` come da Interfaces.
- [ ] **Step 4: Run** lo stesso test → PASS. Poi `grep -rln "RITMO_ORA\|'ora'" tests/Feature/Avvisi` e sistemare i test esistenti che si aspettano `ora` (atteso: `StoricoRiepilogoTest` e test di `InviaAvvisi`; quelli sui giri si sistemano in Task 2).
- [ ] **Step 5: Commit** `feat(avvisi): ritmo subito per il lavoro in corso`.

### Task 2: Giri `due_ore` / `due_volte` / `giorno` e comando unico

**Files:**
- Modify: `app/Support/Avvisi/ProssimoGiro.php`
- Modify: `app/Console/Commands/InviaAvvisi.php`
- Modify: `routes/console.php:31-45`
- Modify: `app/Models/NotificaSegnalazione.php:96-122` (`inAttesaPer`, `quandoParte`)
- Test: `tests/Feature/Avvisi/GiriAvvisiTest.php` (nuovo), aggiornare `tests/Feature/Avvisi/StoricoRiepilogoTest.php`

**Interfaces:**
- Consumes: costanti di `Categorie` (Task 1).
- Produces:
  - `ProssimoGiro::orariDueOre(CarbonInterface $giorno): list<Carbon>` — ore piene `h` con `h >= ora di apertura` e `(h - apertura->hour) % 2 === 0`, più `aiQuartiDOra(chiusura)`; vuoto se chiuso.
  - `ProssimoGiro::pomeriggio(CarbonInterface $da): ?Carbon` — prossimo `avvisi_ora_pomeriggio` (default `14:00`) in un giorno lavorativo, solo se dentro la fascia; stesso schema di `mattino()`.
  - `ProssimoGiro::giriAl(CarbonInterface $momento): list<string>` — ritmi da inviare in quel quarto d'ora: `['giorno','due_volte','due_ore']` se è il mattino; `['due_volte','due_ore']` se è il pomeriggio; `['due_ore']` se è un orario due_ore; `[]` altrimenti. Il mattino vince sempre (anche se coincide con altri).
  - `ProssimoGiro::perRitmo(string $ritmo, CarbonInterface $da): ?Carbon` — primo giro futuro che porta quel ritmo (minimo tra i candidati: `giorno`→mattino; `due_volte`→min(mattino,pomeriggio); `due_ore`→min(mattino,pomeriggio,orario due_ore)). `subito` → `null`.
  - Rimossi `orariDelGiorno`, `eOrarioDelGiro`, `orario` (sostituiti).
  - `avvisi:invia {--forza} {--giro= : giorno|due_volte|due_ore, solo per prove}`: senza `--giro` usa `giriAl(adesso al quarto d'ora)`; prende le righe con `ritmo IN giri` (più `ora` legacy quando il giro include `due_ore`); quadro solo se il giro include `giorno`.
  - Schedule: **una** voce `avvisi:invia` `everyFifteenMinutes()->withoutOverlapping(10)->runInBackground()`; tolta la voce `--ritmo=giorno` con `dailyAt`.

- [ ] **Step 1: Write the failing tests** `GiriAvvisiTest` (orario 08:00–17:00 lun–ven, `digest_ora=07:30`→ usare `08:00` per i casi coincidenti, `avvisi_ora_pomeriggio=14:00`, `travelTo` su un martedì non festivo, es. `2026-12-15`):
  - `test_orari_due_ore`: `orariDueOre(mar)` formattati `H:i` = `['08:00','10:00','12:00','14:00','16:00','17:00']`; con apertura `07:30` → primo orario `09:00`.
  - `test_giri_al_mattino_coincidente`: `digest_ora=08:00`, `giriAl(08:00)` = `['giorno','due_volte','due_ore']`.
  - `test_giri_al_pomeriggio`: `giriAl(14:00)` = `['due_volte','due_ore']`; `giriAl(10:00)` = `['due_ore']`; `giriAl(11:00)` = `[]`; sabato `[]`.
  - `test_per_ritmo`: da `09:10` → `due_ore` 10:00, `due_volte` 14:00, `giorno` mattino del giorno dopo.
  - `test_un_solo_riepilogo_quando_i_giri_coincidono`: due righe (`due_ore` e `due_volte`) per lo stesso utente, `travelTo 14:00`, `artisan avvisi:invia` → un solo `InviaRiepilogo` accodato (`Queue::fake()` + `assertPushed(InviaRiepilogo::class, 1)`).
  - `test_riga_legacy_ora_parte_col_giro_due_ore`: riga con `ritmo='ora'`, `travelTo 10:00`, comando → riga prenotata (`giro` non null).
- [ ] **Step 2: Run** `php artisan test tests/Feature/Avvisi/GiriAvvisiTest.php` → FAIL.
- [ ] **Step 3: Implement** `ProssimoGiro` e `InviaAvvisi` come da Interfaces (tenere `momentoGiusto`→sostituito da `giriAl`, la normalizzazione al quarto d'ora, `pulisci()`, prenotazione `giro` e `destinatariQuadro()` invariati). Aggiornare `routes/console.php`. In `NotificaSegnalazione::quandoParte` testi: `due_ore`/`due_volte` → «parte con il riepilogo delle HH:MM» (come l'orario di oggi), `giorno` → come oggi.
- [ ] **Step 4: Run** `GiriAvvisiTest`, `StoricoRiepilogoTest` e `grep -rl "avvisi:invia\|ProssimoGiro" tests` → tutti PASS (aggiornare le aspettative `ora` → `due_ore`).
- [ ] **Step 5: Commit** `feat(avvisi): giri ogni 2 ore, 2 volte al giorno, mattino`.

### Task 3: Impostazioni, pagina Avvisi, migration

**Files:**
- Modify: `app/Support/Impostazioni/Sezioni.php:53-62`
- Modify: `app/Services/Impostazioni/SalvaImpostazioni.php:132`
- Modify: `database/seeders/ImpostazioniSeeder.php` (`ritmiAvvisi()` + riga `avvisi_ora_pomeriggio`)
- Modify: `resources/views/components/pa/impostazione.blade.php:23`
- Modify: `resources/views/admin/regole/avvisi.blade.php:13-15`
- Create: `database/migrations/2026_12_02_000001_avvisi_ritmi_subito.php`
- Test: `tests/Feature/Avvisi/ImpostazioniRitmiTest.php` (nuovo)

**Interfaces:**
- Consumes: `Categorie::CONFIGURABILI`, `RITMI_CONFIGURABILI`, `DEFAULT` (Task 1).
- Produces: chiavi `avvisi_ritmo_{nuove,esiti,scadenze,inattivita}`, `avvisi_ora_pomeriggio`.

- [ ] **Step 1: Write the failing tests**:
  - `test_migration_porta_i_default_e_toglie_le_immediate`: prima della migration (usare `$this->artisan('migrate:rollback', ['--step'=>1])` non è affidabile su SQLite → invece eseguire direttamente `(require migration)->up()` dopo aver inserito le vecchie chiavi): `avvisi_ritmo_nuove='giorno'`, `avvisi_ritmo_lavoro='ora'`, riga `avvisi_in_attesa` con `ritmo='ora'` → dopo: `nuove=due_ore`, `esiti|scadenze|inattivita=due_volte`, nessuna `avvisi_ritmo_lavoro|assegnazioni|solleciti|richieste`, riga con `ritmo='due_ore'`.
  - `test_pagina_avvisi_mostra_solo_le_configurabili`: admin GET `admin.regole.avvisi` → `assertSee('Ogni 2 ore')`, `assertSee('avvisi_ora_pomeriggio', false)`, `assertDontSee('avvisi_ritmo_lavoro', false)`, `assertSee('partono subito')`.
  - `test_salvataggio_rifiuta_ritmo_ora`: PATCH sezione avvisi con `avvisi_ritmo_nuove=ora` → errore di validazione.
  - `test_seeder_idempotente`: `ImpostazioniSeeder` due volte, valore `due_volte` impostato a mano su `nuove` resta `due_volte`.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement**: Sezioni (togli 4 chiavi, aggiungi `avvisi_ora_pomeriggio => 'ora'`); validazione `ritmo` → `in:due_ore,due_volte,giorno`; opzioni del componente: `due_ore => "Ogni 2 ore (in orario d'ufficio)"`, `due_volte => 'Due volte al giorno (mattina e pomeriggio)'`, `giorno => 'Una volta al giorno, la mattina'`; pagina: loop su `Categorie::CONFIGURABILI`, campo `avvisi_ora_pomeriggio` etichetta «Ora del riepilogo del pomeriggio», testo: «Assegnazioni, solleciti, richieste di informazioni e messaggi partono subito a chi ha la segnalazione in carico. Le nuove segnalazioni con priorità alta o critica partono subito.»; migration con `up()` che fa gli update/delete sopra (`down()` vuoto con commento); seeder solo per le configurabili + `avvisi_ora_pomeriggio` (gruppo `avvisi`).
- [ ] **Step 4: Run** test + `tests/Feature/Admin` che toccano Regole → PASS.
- [ ] **Step 5: Commit** `feat(avvisi): impostazioni ritmi nuovi e migration`.

### Task 4: Destinatari = incaricato del momento

**Files:**
- Create: `app/Services/Segnalazioni/Incaricato.php`
- Modify: `app/Http/Controllers/SegnalazioneController.php:410-447` (`aggiungiNota`), `:559-571` (`avvisaChiLaSegue` → usa `Incaricato`), `:971-1007` (`notificaNota`)
- Modify: `app/Services/Segnalazioni/RichiesteInformazioni.php:106-118`
- Modify: `app/Services/SegnalazioneWorkflowService.php:139-146` (estrarre la ricerca del gestore dell'ultimo passaggio)
- Test: `tests/Feature/Segnalazioni/IncaricatoTest.php` (nuovo)

**Interfaces:**
- Produces:
  - `Incaricato::per(Segnalazione $s, ?User $escludi = null): array{utenti: Collection<int, User>, email: list<string>}` — stato 1 → `DestinatariTipologia::perNuova($s)` (se vuoto: supervisori attivi); altrimenti `DestinatariAssegnatario::per`; se vuoto → `DestinatariComune::per`. Stato 11 si comporta come lo stato dell'assegnatario (operatore/squadra/appalto valorizzati).
  - `Incaricato::eDitta(Segnalazione $s): bool` — stato 4/5 con impresa attiva (stessa condizione di `DestinatariAssegnatario`).
  - `Incaricato::gestoreDelPassaggio(Segnalazione $s): ?User` — gestore/admin attivo dell'ultimo storico verso 3/4 (logica oggi in `rimandaAlGestore`, che va a usarla).
  - `Incaricato::invia(Segnalazione $s, Notification $n, ?User $escludi = null): void` — manda a utenti + `Notification::route('mail', ...)` per le email.
- Regole:
  - Nota del **segnalante** → `Incaricato::invia(..., new NotaDaEsternoNotification(...))`; se `eDitta` la nota si crea con `visibile_impresa=true`.
  - Nota di **operaio/ditta** → `gestoreDelPassaggio` se c'è, altrimenti `DestinatariComune::per`.
  - Risposta a richiesta → `Incaricato::per` + chi ha chiesto (attivo, con email), deduplicato per id; se `eDitta`, la nota di risposta diventa `visibile_impresa=true`.

- [ ] **Step 1: Write the failing tests** (`Notification::fake()`, qui conta il destinatario):
  - `test_nota_scuola_stato_2_al_gestore`: gestore in carico → `assertSentTo($gestore, NotaDaEsternoNotification::class)`.
  - `test_nota_scuola_stato_3_all_operaio_non_al_gestore`: → `assertSentTo($operaio, …)`, `assertNotSentTo($gestore, …)`.
  - `test_nota_scuola_stato_3_squadra_al_caposquadra`.
  - `test_nota_scuola_stato_4_alla_ditta_e_diventa_visibile`: persona delegata riceve, `Notification::assertSentOnDemand` all'email aziendale (se diversa), nota `visibile_impresa=true`; la persona della ditta la vede in GET scheda (`assertSee` testo).
  - `test_nota_scuola_ditta_disattivata_va_al_comune` (Review Focus 1): impresa `attiva=false` → arriva ai supervisori.
  - `test_nota_scuola_stato_1_ai_gestori_della_tipologia`; tipologia orfana → supervisori.
  - `test_nota_operaio_al_gestore_che_ha_assegnato`: storico 3 scritto dal gestore G → `assertSentTo(G, NotaDaEsternoNotification::class)`, supervisori no.
  - `test_risposta_informazioni_a_incaricato_e_a_chi_ha_chiesto`: stato 3 al momento della domanda (operaio), domanda del gestore G → entrambi ricevono `RispostaInformazioniNotification`, una volta sola ciascuno.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** come da Interfaces; `avvisaChiLaSegue` diventa una chiamata a `Incaricato::invia`.
- [ ] **Step 4: Run** il test + `grep -rl "NotaDaEsterno\|RispostaInformazioni\|rimandaAlGestore\|DestinatariComune" tests` → PASS (aggiornare aspettative che volevano i supervisori sugli stati 3/4).
- [ ] **Step 5: Commit** `feat(avvisi): messaggi all'incaricato del momento`.

### Task 5: Telegram sugli avvisi immediati

**Files:**
- Create: `app/Notifications/Concerns/ConTelegram.php` (trait)
- Modify: `via()` di `NotaDaEsternoNotification`, `RispostaInformazioniNotification`, `RichiestaInformazioniNotification`, `SollecitoNotification`, `RimandataAlGestoreNotification`, `FineLavoriNotification`, `SquadraAssegnataNotification`, `NuovaSegnalazioneNotification`; uniformare `NuovaNotaSegnalazione`, `OperatoreAssegnatoNotification`, `ImpresaAssegnataNotification`, `SegnalazioneStatoCambiato`, `SegnalazioneChiusaNotification` al trait
- Test: `tests/Feature/Avvisi/TelegramSubitoTest.php` (nuovo)

**Interfaces:**
- Produces: trait `ConTelegram` con `protected function canali(object $notifiable): array` → `['mail']` + `TelegramChannel::class` se `$notifiable instanceof User && $notifiable->routeNotificationForTelegram()`. Ogni classe sopra deve avere `toTelegram()` (verificare: dove manca, aggiungerlo con lo stesso formato testo di `NuovaNotaSegnalazione::toTelegram`).
- `NuovaSegnalazioneNotification` aggiunge Telegram solo se priorità ≥ 3 (le altre partono in riepilogo, che ha già il suo Telegram).

- [ ] **Step 1: Write the failing test**: per ciascuna classe dell'elenco, operaio con `telegram_chat_id='1'` → `via($operaio)` contiene `TelegramChannel::class`; segnalatore SPID con `telegram_chat_id` → non lo contiene (`routeNotificationForTelegram()` null per chi non `usaTelegram()`). `NuovaSegnalazioneNotification` con priorità 2 → solo `mail`.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** trait e `via()`/`toTelegram()`.
- [ ] **Step 4: Run** + `tests/Feature/Telegram*` → PASS.
- [ ] **Step 5: Commit** `feat(telegram): avvisi immediati anche su Telegram`.

### Task 6: Compositore a pulsanti

**Files:**
- Modify: `resources/views/segnalazioni/scheda/_composer.blade.php:16-38`
- Modify: `app/Http/Controllers/SegnalazioneController.php:414-429` (`aggiungiNota`)
- Test: `tests/Feature/Segnalazioni/CompositoreDestinazioneTest.php` (nuovo)

**Interfaces:**
- Produces: campo `destinazione` ∈ `comune|web|ditta` (`nullable`, `in:`), inviato da `<button type="submit" name="destinazione" value="…">`. Lettura gestore: senza `destinazione` valgono `visibile_web`/`visibile_impresa` (retrocompatibilità).
- Copy fissa: pulsanti «Nota interna» (icona `fa-lock`, variante `outline`), «Invia alla scuola» / «Invia a chi ha segnalato» (stessa condizione di oggi `utente?->isSpid()`, variante `primary`, icona `fa-paper-plane`), «Invia alla ditta» (solo con `id_appalto`, `outline`). Aiuto sotto i pulsanti esterni: «Parte subito un'email.» Icone dentro `<span>` (gotcha FA vs Tailwind). Su mobile i pulsanti vanno a capo a tutta larghezza (`flex-wrap`, `flex-1 sm:flex-none`).

- [ ] **Step 1: Write the failing tests**:
  - `test_nota_interna`: POST `destinazione=comune` → `visibile_web=false`, `visibile_impresa=false`.
  - `test_invia_alla_scuola`: `destinazione=web` → `visibile_web=true`.
  - `test_invia_alla_ditta`: `destinazione=ditta` su segnalazione con appalto → `visibile_impresa=true`.
  - `test_pagina_vecchia_senza_destinazione` (Review Focus 3): `visibile_web=1` senza `destinazione` → `visibile_web=true`.
  - `test_composer_mostra_i_pulsanti`: GET scheda gestore → `assertSee('name="destinazione" value="web"', false)`, `assertSee('Nota interna')`, `assertDontSee('x-model="chi"', false)`.
  - `test_segnalante_ignora_destinazione`: segnalante POST `destinazione=comune` → nota comunque `visibile_web=true`.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** vista e mappatura nel `match` del controller (ramo `default`: se `destinazione` presente, decide lei).
- [ ] **Step 4: Run** + `grep -rl "segnalazioni.nota" tests` → PASS. Verifica visiva con Playwright a 390px e 1280px sulla scheda gestore (screenshot in `.playwright-mcp/`, da cancellare).
- [ ] **Step 5: Commit** `feat(scheda): destinazione della nota scelta col pulsante`.

### Task 7: Eliminare una nota

**Files:**
- Create: `database/migrations/2026_12_02_000002_note_eliminate.php` (colonne nullable `eliminata_at` datetime, `eliminata_da` unsignedBigInteger)
- Modify: `app/Models/NotaSegnalazione.php` (fillable/casts, `scopeVisibiliA` esclude eliminate **tranne** per lettura gestore nella Storia, `eliminabile(): bool`)
- Modify: `app/Policies/SegnalazionePolicy.php` (`eliminaNota(User $u, Segnalazione $s, NotaSegnalazione $n): bool`)
- Modify: `routes/web.php:122` (aggiungere `DELETE segnalazioni/{segnalazione}/note/{nota}` → `SegnalazioneController@eliminaNota`, nome `segnalazioni.nota.elimina`, `scopeBindings()`)
- Modify: `app/Support/Segnalazioni/Attivita.php:65-75, 153-180`
- Modify: `resources/views/segnalazioni/scheda/_attivita.blade.php` (link «Elimina» + conferma)
- Modify: `NuovaNotaSegnalazione::ancoraValida`, `NotaDaEsternoNotification::ancoraValida` (falso se la nota è eliminata)
- Modify: stampa/fascicolo (`SegnalazioneController::stampa`, `FascicoloPdfController`) → escludono eliminate
- Test: `tests/Feature/Segnalazioni/EliminaNotaTest.php` (nuovo)

**Interfaces:**
- Produces:
  - `NotaSegnalazione::eliminabile(): bool` — `eliminata_at === null && id_utente > 0 && origine === null` (messaggi e risposte del segnalante hanno origine null; tutte le `ORIGINE_*`, `INTEGRAZIONE` compresa, escluse).
  - `NotaSegnalazione::scopeAttive(Builder $q)` → `whereNull('eliminata_at')`.
  - Policy `eliminaNota`: `$n->eliminabile()` e (`$n->id_utente === $u->id` **oppure** `$u->isAdmin()` **oppure** gestore con `supervisore_segnalazioni`), e `view` sulla segnalazione.
  - `eliminaNota(Segnalazione $s, NotaSegnalazione $n): RedirectResponse` — `testo=''`, `eliminata_at=now()`, `eliminata_da=auth id`; redirect alla scheda `#note` con flash «Nota eliminata.».
  - Storia: lettura `gestore` → voce `"<nome di eliminata_da> ha eliminato una nota"`, data `eliminata_at`, senza testo; letture `lavoro`/`segnalante` → nessuna voce.
  - Conferma del link: nota visibile all'esterno (`visibile_web || visibile_impresa`) → «L'email è già stata inviata: la nota sparisce solo dalla scheda. Eliminarla?»; altrimenti «Eliminare la nota?». (`onsubmit="return confirm(…)"`, nessun `blob:`/CDN).

- [ ] **Step 1: Write the failing tests**:
  - `test_autore_elimina_la_propria_nota`: DELETE → `eliminata_at` non null, `testo=''`; GET scheda gestore → `assertSee('ha eliminato una nota')`, `assertDontSee(testo originale)`.
  - `test_scuola_non_vede_ne_nota_ne_traccia`: nota `visibile_web` eliminata → GET scheda segnalante `assertDontSee('ha eliminato una nota')` e niente testo.
  - `test_altro_gestore_non_supervisore_non_puo`: → 403.
  - `test_supervisore_elimina_nota_altrui`: → ok.
  - `test_note_di_sistema_e_integrazione_non_eliminabili`: `origine=scadenza`, `origine=integrazione`, `id_utente=0` → 403 e link «Elimina» assente.
  - `test_eliminare_la_risposta_non_riapre_la_richiesta` (Review Focus 5): richiesta conclusa con risposta = nota N; elimina N → `RichiestaInformazioni` esito invariato, `id_stato_segnalazione` invariato.
  - `test_avviso_in_attesa_della_nota_eliminata_non_parte`: riga `avvisi_in_attesa` di `NuovaNotaSegnalazione` → dopo eliminazione `NotificaSegnalazione::inAttesaPer($s)` vuoto.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** come da Interfaces. In `Attivita` caricare le note con `visibiliA` (che per gestore include le eliminate) e trasformare le eliminate in voce «ha eliminato» solo per lettura gestore; tutti gli altri usi di `note()` (conteggi, `ProssimoPasso`, stampa, fascicolo, API, webhook) → aggiungere `->attive()` (`grep -rn "->note()" app`).
- [ ] **Step 4: Run** + `grep -rl "note()" tests/Feature | head` (Storia/Attivita/Stampa) → PASS.
- [ ] **Step 5: Commit** `feat(note): eliminare una nota con traccia per il comune`.

### Task 8: Documentazione e versione

**Files:**
- Modify: `CLAUDE.md` (sezione «Riepilogo avvisi (1.0.21)» → aggiungere 1.0.23: ritmi, immediate, `Incaricato`, comando unico; sezione Workflow/scheda: compositore e note eliminabili; schedule in «Deploy Prod»)
- Modify: `CHANGELOG.md` (`## [1.0.23] - <data>`, voci in italiano per l'ente: avvisi subito a chi ha in carico, priorità alta/critica subito, riepilogo ogni 2 ore / 2 volte al giorno, pulsanti di invio, eliminare note)
- Modify: `publiccode.yml` `softwareVersion: 1.0.23`

- [ ] **Step 1:** Aggiorna i tre file.
- [ ] **Step 2: Run** `composer run analyse` → `[OK] No errors`; test toccati dei Task 1–7 di nuovo tutti insieme → PASS.
- [ ] **Step 3: Commit** `docs: avvisi subito e note eliminabili (1.0.23)`.
- [ ] **Step 4:** Push, PR con body (cosa cambia per gestori/operai/scuole + migration sulle impostazioni), CI verde, merge squash (verificare `MERGED`), tag `v1.0.23`, `gh run watch` del release.
