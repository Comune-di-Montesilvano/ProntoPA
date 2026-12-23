# Collegamento con UtenzePA (1.0.34)

**Perché**: segnalare guasti su immobili e impianti del comune che ProntoPA non conosce, e vedere da UtenzePA
quante segnalazioni sono aperte su ognuno.

**Scelte del committente**: nessuna importazione dell'anagrafe, UtenzePA espone un'API; in UtenzePA bastano link e
conteggio per tipologia, i dettagli si vedono su ProntoPA; le scuole vanno abbinate.

- Un segreto condiviso (`utenzepa_token` = `PRONTOPA_TOKEN`, almeno 32 caratteri) nei due sensi, solo letture.
- ProntoPA → UtenzePA: `GET /api/v1/integration/places` (testo, vicinanza, tipo) e `/places/{tipo}/{id}`.
  Sulla segnalazione restano tipo, id, nome e punto. Al salvataggio l'oggetto è riletto da UtenzePA: se non
  risponde si può togliere e segnalare col solo punto.
- UtenzePA → ProntoPA: `GET /api/patrimonio/{tipo}/{id}/segnalazioni-aperte`. Se ProntoPA non risponde UtenzePA
  scrive «non disponibile», mai zero.
- Doppione: stesso oggetto e tipologia a ogni distanza; oggetti diversi mai; senza oggetto valgono i 30 m.
- Sedi ↔ immobili: Admin → Enti e sedi → UtenzePA. Proposte da vicinanza e nome, salvate solo a mano; più sedi
  possono stare nello stesso immobile. Scegliendo un immobile abbinato il form passa alla sede.
