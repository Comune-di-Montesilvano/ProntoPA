# Operai: passare un lavoro a un collega e segnalare fuori dagli edifici (1.0.33)

**Perché.** Gli operai hanno ora il telefono e ricevono i lavori. Devono poterseli passare senza tornare
all'ufficio, e chi lavora per il comune deve poter segnalare ciò che non sta in un edificio censito (una buca).

## Decisioni del committente (2026-12-23)
- Segnalano fuori dagli edifici: gestori, supervisori, operai (e admin). Scuole, URP e ditte no.
- Il luogo sono le **coordinate**; entro **30 m** è un duplicato.
- L'operaio che segnala sceglie: di base decide l'ufficio, con «Me ne occupo io» il lavoro è già suo.

## A. Passa a un collega
- Policy `passa`: stato 3, operaio assegnato o caposquadra della squadra assegnata (come `rimanda`).
- `Services/Segnalazioni/PassaCollega`: destinatario = qualunque operaio attivo diverso da sé. Resta la squadra
  solo se il collega ne fa parte. Riga di storico 3 con `id_utente_collegato`, nota interna facoltativa, scadenza
  invariata, `OperatoreAssegnatoNotification` subito. Chi passa non lo vede più tra i suoi.
- Scheda (pannello `passa`) e bot (`pas:ID:DA`, `psc:ID:UTENTE`). Si cede, non si prende il lavoro altrui.

## B. Strada o altro luogo
- Colonne `segnalazioni.luogo_lat`, `luogo_lng`, `luogo` (via o riferimento), `id_plesso` = 0. Solo additive.
- Form: «Edificio» / «Strada o altro luogo»; punto da GPS, mappa o ricerca indirizzo (dal server). Se `luogo`
  è vuoto lo riempie il job `TrovaIndirizzoLuogo` (Nominatim reverse).
- Doppione: aperta con **stessa tipologia** entro 30 m (`Segnalazione::vicinoA`), cercata su tutte e non solo su
  quelle visibili; stesso riquadro «Esiste già» e stessa conferma `diversa_da` delle sedi. Le riservate che chi
  segnala non vede sono escluse. Stessa regola dei 30 m per accorpare.
- L'operaio vede anche ciò che ha aperto o a cui ha aderito, ma il lavoro resta di chi ce l'ha
  (`Segnalazione::lavoroDi`): fine lavori, passa e rimanda solo a lui.

## Alternative scartate
- Sede finta «Strade comunali»: ogni buca risulterebbe doppione della precedente e la mappa avrebbe un punto solo.
- Sede nuova per ogni luogo: sporcherebbe l'anagrafe di enti e deleghe.

## Fuori da questo lavoro
Apertura di segnalazioni dal bot, correzione del punto dopo l'invio, API per i cittadini.
