# Avvisi a chi ce l'ha in carico, messaggi chiari, note eliminabili (1.0.23)

Data: 2026-12-02 · Stato: approvato in conversazione, da pianificare

## Perché

Primo giorno con operai e scuole sul campo (dopo la 1.0.21, riepilogo avvisi):

- Una scuola ha segnalato alle 09:27 (telefoni fuori uso). La categoria `nuove` era «una volta al giorno»:
  il gestore l'avrebbe saputo la mattina dopo. Se ne è accorto solo perché la scuola ha telefonato.
- Il gestore voleva scrivere alla scuola «Potete ricontrollare?». Il selettore del compositore parte da
  «Solo il comune» ed è facile non vederlo: la nota è uscita interna, ha dovuto riscriverla come messaggio
  alla scuola, e la prima non si poteva togliere.
- Le note non si possono eliminare.

**Principio del committente:** un avviso arriva **subito** a chi ha la segnalazione **in carico in quel
momento**. In riepilogo solo **nuove** (salvo priorità alta/critica), **chiusure/esiti** e **ritardi**.

## Obiettivi

1. Avvisi immediati per tutto ciò che riguarda il lavoro in corso, verso l'incaricato del momento.
2. Riepilogo solo per nuove (non urgenti), esiti, scadenze, inattività, con ritmi nuovi.
3. Compositore senza stato nascosto: il pulsante scelto è la destinazione.
4. Eliminare le note, lasciando traccia per il comune.

## Non obiettivi / anti-obiettivi

- **Niente modifica** del testo di una nota, **niente cambio di visibilità** dopo l'invio (deciso: un'email
  già partita non si modifica, l'errore di destinazione lo previene il compositore).
- Niente giro «ogni ora»: sparisce.
- Non si tocca il ritmo degli avvisi di sistema (backup, sync AD, deleghe): già immediati.
- Anti-obiettivo: un messaggio scuola↔incaricato che resta in coda fino al prossimo giro. Se succede, la
  modifica è fallita anche se «funziona».
- Fuori ambito: priorità alzata *dopo* la creazione (adesioni, correzione dalla scheda) non anticipa una
  riga `nuove` già in attesa. Si accetta.

## Approcci considerati

- **A) Ritmo `subito` dentro il sistema di riepilogo — scelto.** `IntercettaAvvisi` resta l'unico punto
  che decide: se la categoria è immediata (o è una nuova con priorità ≥ 3) non trattiene la notifica.
  Le notifiche restano `Raggruppabile`, tracciate come oggi, e ogni scelta futura resta un'impostazione.
- B) Togliere `Raggruppabile` da ~10 classi. Stesso risultato, regola sparsa in 10 file e irreversibile in
  pratica. Scartato.

## Design

### 1. Ritmi e categorie (`App\Support\Avvisi\Categorie`)

Ritmi: `subito` (solo interno, mai nel form) · `due_ore` · `due_volte` · `giorno`.

| Categoria | Ritmo | Configurabile |
|---|---|---|
| `assegnazioni` `solleciti` `richieste` `lavoro` | `subito` | no (principio) |
| `nuove` | default `due_ore`; **`subito` se `livello_priorita` ≥ 3** | sì |
| `esiti` `scadenze` `inattivita` | default `due_volte` | sì |

- `Categorie::ritmo($categoria)` restituisce `subito` per le immediate senza leggere impostazioni.
- Per `nuove` serve la priorità: il listener la legge dalla segnalazione (`segnalazioneRiepilogo()`) al
  momento dell'intercettazione. Regola in un metodo di `Categorie` (es. `ritmoPer(Raggruppabile)`), non
  nella notifica.
- `IntercettaAvvisi::handle`: ritmo `subito` → `return null` (invio normale, nel worker; il listener
  `TracciaNotificaInviata` la traccia come oggi, canale senza suffisso `:riepilogo`).

**Orari dei giri** (`ProssimoGiro`, in fascia d'ufficio dei giorni lavorativi, come oggi):

- `giorno`: a `digest_ora` (invariato) — porta con sé anche le righe `due_volte` e `due_ore` in attesa
  e il quadro del mattino.
- `due_volte`: a `digest_ora` e a `avvisi_ora_pomeriggio` (nuova chiave, tipo `ora`, default `14:00`,
  sezione `AVVISI`). Il giro del pomeriggio porta anche le `due_ore`.
- `due_ore`: ore piene a partire dall'ora di apertura, ogni 2 ore (apertura 08:00 → 8, 10, 12, 14, 16),
  più la chiusura portata al quarto d'ora (come il vecchio giro orario). Ora < apertura esclusa.
- Ogni giro porta con sé le righe dei ritmi più frequenti in attesa (gerarchia
  `giorno` ⊃ `due_volte` ⊃ `due_ore`). Due giri che coincidono nello stesso quarto d'ora = **un solo
  invio** (oggi: il mattino vince sull'orario; stessa logica).

**Comando**: `avvisi:invia` schedulato ogni 15 min senza `--ritmo` decide da sé quali giri cadono in quel
quarto d'ora (stessa tolleranza al quarto d'ora di oggi). Il giro del mattino resta l'unico che manda il
quadro. Togliere la seconda voce di schedule `--ritmo=giorno` e tenere `--ritmo=` (con `--forza`) solo
per prove manuali, oppure toglierlo: scelta del builder, purché lo schedule abbia **una** voce.

**Righe legacy**: righe in attesa con ritmo `ora` (al momento del rilascio) = trattate come `due_ore`; righe
già in attesa di categorie diventate immediate partono al primo giro utile (non si rimandano indietro).

**Scheda gestore** («avvisi in attesa con orario di partenza»): `ProssimoGiro::perRitmo` con i ritmi nuovi.

### 2. Impostazioni e migration

- `Sezioni::AVVISI`: tolte `avvisi_ritmo_assegnazioni|solleciti|richieste|lavoro`; aggiunta
  `avvisi_ora_pomeriggio` (`ora`); il tipo `ritmo` accetta `due_ore|due_volte|giorno`.
- `ImpostazioniSeeder`: idem (idempotente, mai sovrascrive valori).
- Migration (decisione del committente, sovrascrive): `avvisi_ritmo_nuove` = `due_ore`;
  `avvisi_ritmo_esiti|scadenze|inattivita` = `due_volte`; elimina le 4 chiavi delle immediate;
  `avvisi_in_attesa.ritmo` `ora` → `due_ore`.
- Pagina Regole di lavoro → Avvisi: solo le 4 categorie configurabili con le 3 scelte, più l'ora del
  pomeriggio; una riga che spiega che assegnazioni, solleciti, richieste e messaggi partono subito, e le
  nuove con priorità alta o critica.

### 3. Destinatari: l'incaricato del momento

Regola unica, già esistente in `SegnalazioneController::avvisaChiLaSegue`: `DestinatariAssegnatario`
(ditta: persone delegate + email aziendale · operaio o caposquadra), se vuoto `DestinatariComune`
(gestore assegnatario, altrimenti supervisori). Va estratta in un servizio (es.
`Services/Segnalazioni/Incaricato::per($s, ?User $escludi)`) e usata per:

- **nota della scuola/segnalante** (`notificaNota`, ramo esterno: oggi `DestinatariComune`) → incaricato.
  **Decisione del committente (opzione A):** se l'incaricato è la ditta, la nota della scuola diventa
  anche `visibile_impresa=true` (la ditta la riceve per email e la ritrova nella scheda). Vale per le note
  scritte mentre la ditta è incaricata; le vecchie non cambiano. Il gestore **non** riceve copia quando
  l'incaricato è operaio o ditta (*proposta nostra, non contestata*): vede tutto nella scheda.
- **risposta a richiesta di informazioni** (`RichiesteInformazioni::registraRisposta`): oggi chi ha
  chiesto (+ operatore). Diventa: incaricato, più chi ha chiesto se diverso e attivo (ha fatto la domanda,
  aspetta la risposta). — *chiamata nostra.* Se l'incaricato è la ditta, anche la nota di risposta
  diventa `visibile_impresa` (stessa regola sopra).
- **sollecito del segnalante** (già così).
- **note di operaio/ditta** verso il comune: restano `DestinatariComune`, che con lo stato 3/4 dà i
  supervisori perché l'assegnatario è l'operaio. Meglio: il gestore dell'ultimo passaggio a 3/4 (stessa
  regola di `rimandaAlGestore`), poi supervisori. — *chiamata del builder.*

Stato 11 (in attesa di risposta): l'assegnatario non cambia, quindi la regola sopra funziona.

Stato 1 (nessuno in carico) — *chiamata nostra*: messaggio della scuola ai **gestori della tipologia**
(`DestinatariTipologia::perNuova`, gli stessi che la prenderebbero), tipologia orfana → supervisori.
`Incaricato::per` incorpora questo ramo.

`SegnalazioneStatoCambiato` — *chiamata nostra*: la categoria dipende dallo stato raggiunto, non dalla
classe. Stato terminale (`isTerminale()`) → `esiti` (riepilogo `due_volte`); altrimenti (riapertura,
preventivo rifiutato, ripresa…) → `lavoro` (subito). `categoriaRiepilogo()` della notifica lo calcola.

### 4. Telegram sugli immediati

Ogni notifica che può partire `subito` aggiunge `TelegramChannel` se `routeNotificationForTelegram()`
(alcune già lo fanno: `NuovaNotaSegnalazione`, `OperatoreAssegnato`, `ImpresaAssegnata`; mancano es.
`NotaDaEsterno`, `RispostaInformazioni`, `Sollecito`, `RimandataAlGestore`, `FineLavori`,
`RichiestaInformazioni`, `SquadraAssegnata`, `NuovaSegnalazione` per alta/critica). Le scuole non usano
Telegram (`usaTelegram()`), quindi per loro solo email. `TelegramChannel` aggiunge già «Apri #ID».

### 5. Compositore (`segnalazioni/scheda/_composer.blade.php`)

Lettura gestore: il selettore radio sparisce; pulsanti di invio, ciascuno con `name="destinazione"`:

```
[ Scrivi...                                         ]
[📷 Scatta foto] [Galleria]
                  [🔒 Nota interna]  [✉ Invia alla scuola]
                                     [✉ Invia alla ditta]   ← solo con appalto
```

- Etichetta «Invia alla scuola» se il segnalante è SPID, altrimenti «Invia a chi ha segnalato» (come
  oggi). Aiuto breve sotto: «Parte subito un'email».
- Controller (`segnalazioni.nota`): `destinazione` ∈ `comune|web|ditta` → `visibile_web` /
  `visibile_impresa` come oggi. Retrocompatibilità: se arrivano `visibile_web`/`visibile_impresa` senza
  `destinazione` (pagina vecchia aperta), valgono quelli.
- Pulsante primario = «Invia alla scuola» (azione più frequente verso l'esterno)? *Chiamata del builder:
  stile `primary` sul messaggio esterno, `outline` sulla nota interna.* Invio con Ctrl+Invio non richiesto.
- Ditta/operaio/segnalante: invariato («Invia al comune»).
- La riga sugli allegati («li vede chiunque apra la segnalazione») resta.

### 6. Eliminare una nota

- **Chi**: l'autore (sulle proprie) e i supervisori/admin (su tutte). Policy `eliminaNota` su
  `NotaSegnalazione` o su `SegnalazionePolicy` con la nota.
- **Quali**: solo note scritte da una persona (`origine` null = nota libera, e messaggi/risposte). Le note
  di sistema o di un'azione (`ORIGINE_*`: scadenza, priorità, senza intervento, rimando, richiesta,
  sollecito…) **no**: sono la motivazione di un passaggio. `id_utente` 0 (sistema) mai.
  `ORIGINE_INTEGRAZIONE` (testo aggiunto dal segnalante col sollecito) — *chiamata nostra*: **non**
  eliminabile, fa parte del sollecito e pesa nel conteggio dei solleciti (`Segnalazione`, `ProssimoPasso`).
- **Come**: soft delete applicativo — colonne `eliminata_at`, `eliminata_da` su `note_segnalazioni`;
  il **testo viene svuotato** (chi elimina vuole che sparisca). La riga resta per la Storia.
- **Storia** (`Support/Segnalazioni/Attivita`): lettura gestore → voce «Mario Rossi ha eliminato una nota»
  (ora dell'eliminazione, autore dell'eliminazione); letture lavoro/segnalante → la voce non c'è.
  `visibiliA` / scope dei conteggi e di stampa/fascicolo escludono le eliminate.
- **Allegati**: non toccati (hanno il loro «Elimina»).
- **Avvisi**: righe in `avvisi_in_attesa` della nota eliminata → `ancoraValida` false (non partono).
  Se l'email è già partita, la conferma lo dice: «L'email è già stata inviata: la nota sparisce solo dalla
  scheda.» (si sa da `notifiche_segnalazioni`, o semplicemente sempre per note visibili all'esterno).
- **Richiesta di informazioni**: eliminare la nota che ha fatto da risposta non riapre la richiesta.
- UI: link «Elimina» discreto sulla voce (come per le foto), conferma, `DELETE segnalazioni/{id}/note/{nota}`.
- Rotta non-JS: form con `@method('DELETE')`.

## Vincoli

- `AllineamentoSeeder` idempotente, mai valori configurati (la migration è l'unico punto che sovrascrive,
  per decisione esplicita).
- Notifiche nel worker; `IntercettaAvvisi` gira su `NotificationSending`.
- Gotcha test: `Notification::fake()` non passa dal listener; per l'intercettazione usare il sender vero
  e asserire su `avvisi_in_attesa`.
- SQLite vs MariaDB: colonne nuove nullable.
- Versione 1.0.23: `publiccode.yml` + CHANGELOG nella stessa PR. Aggiornare `CLAUDE.md` (sezione
  Riepilogo avvisi).

## Lasciato al builder

Nomi esatti di servizi/metodi, struttura del comando di giro, stile dei pulsanti, come mostrare
l'avvertenza «email già partita», test (feature: intercettazione per categoria e priorità, orari dei giri
due_ore/due_volte/giorno e coincidenze, destinatari per stato 2/3/4/11, compositore con `destinazione`,
eliminazione con permessi/origini/Storia per lettura).
