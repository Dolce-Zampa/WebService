# Preventivo API della collana

DZ-256 implementa la validazione della selezione cliente e il preventivo pubblico in euro. Usa lo schema di [DZ-255](necklace-configurator.md) e il modello prezzi di [DZ-267](necklace-pricing.md). Il modulo `webserviceapi` passa alla versione 1.1.7.

## Richiesta

```http
POST /api/product/10/necklace/quote
Content-Type: application/json
```

```json
{
  "combinationId": 103,
  "charms": ["heart", "paw", "heart", "paw"],
  "tagShape": "round",
  "letteringType": "gold",
  "name": "Fido",
  "quantity": 1
}
```

`quantity` è facoltativa, predefinita a 1. Deve essere un intero positivo entro il limite di 1000000 già previsto dal modello prezzi. Gli altri cinque campi sono obbligatori. Non sono accettati importi, un catalogo del browser, identificativi di negozio, cliente o carrello, né altri campi aggiuntivi.

`charms` contiene esattamente 0, 2, 4 o 6 ID presenti nel catalogo corrente. Le ripetizioni sono ammesse. La lista viene ordinata per restituire la stessa selezione per ogni permutazione. `combinationId` è un intero e deve essere quello associato al numero di ciondoli nel JSON corrente. Il modulo verifica nuovamente che le combinazioni appartengano al prodotto e al negozio e mantengano impatto prezzo zero, anche se il configuratore è stato attivato in precedenza.

Forma e scritta devono essere abilitate nel catalogo. Il nome è testo UTF-8 senza controlli ASCII o marcatori HTML. Gli spazi iniziali e finali vengono rimossi. Il limite viene misurato in caratteri Unicode tramite `mb_strlen`, con valore predefinito 20 o quello configurato. Nome, forma e scritta sono richiesti anche con `charms: []`.

## Risposta

La risposta WebService mantiene la struttura `success` e `data`. Esempio del contenuto di `data` per base già scontata a 25 €, due `heart` ordinari e due `paw` promozionali da 1,50 €.

```json
{
  "productId": 10,
  "shopId": 1,
  "priceContext": "catalog",
  "selection": {
    "combinationId": 103,
    "charms": ["heart", "heart", "paw", "paw"],
    "tagShape": "round",
    "letteringType": "gold",
    "name": "Fido",
    "quantity": 1
  },
  "price": {
    "currency": "EUR",
    "baseCents": 2500,
    "charmCount": 4,
    "charms": [
      {"id": "heart", "quantity": 2, "unitPriceCents": 200, "totalCents": 400},
      {"id": "paw", "quantity": 2, "unitPriceCents": 150, "totalCents": 300}
    ],
    "supplementCents": 700,
    "unitTotalCents": 3200,
    "quantity": 1,
    "lineTotalCents": 3200,
    "roundingAdjustmentCents": 0
  }
}
```

La risposta contiene i prezzi calcolati dal server e la selezione normalizzata. Non costituisce un’autorizzazione ad addebitare quegli importi in un secondo momento. DZ-257 deve ricaricare il catalogo e ricalcolare i prezzi nel contesto autorizzato del carrello prima di salvare o confermare un checkout.

## Calcolo nativo e contesto

Il WebService inoltra la richiesta al controller autenticato del modulo, tramite `index.php?fc=module&module=webserviceapi&controller=necklacequote&id_product=10`. La chiave Webservice resta sul server. L’endpoint pubblico non richiede una nuova route riscritta in PrestaShop. Il modulo ricarica configuratore e combinazioni dal database corrente, senza usare gli snapshot prodotto in cache.

Il preventivo pubblico usa un cliente anonimo, un carrello non salvato, la valuta EUR e il paese predefinito del negozio. Il contesto precedente viene ripristinato anche in caso di errore. Non accetta l’identità di un cliente nella richiesta. Il risultato include `priceContext: catalog` per distinguerlo dal prezzo di checkout, che può dipendere da cliente, gruppo, indirizzo e regole carrello. Il WebService verifica che prodotto, negozio, valuta e struttura della risposta corrispondano al contratto.

`Product::getPriceStatic` calcola la base della combinazione a impatto zero, con riduzioni e quantità richieste. Non viene passato un ID di personalizzazione, così non si aggiunge un supplemento preesistente. `MlabNecklacePricing` calcola il supplemento da ogni occorrenza degli ID e dai prezzi promozionali del catalogo. Il supplemento viene sommato dopo la promozione della base. Non sono introdotte aliquote o regole IVA del configuratore.

Il preventivo conserva la precisione della base restituita dal core fino al calcolo del totale riga. Usa `Tools::ps_round`, la precisione del contesto EUR e `PS_ROUND_TYPE` come il carrello nativo. Gli importi esposti sono centesimi. `roundingAdjustmentCents` indica la differenza tra il totale riga e il prezzo unitario mostrato moltiplicato per la quantità. Per esempio, con base 25,005 €, supplemento 3,50 € e quantità 2, i valori mostrati sono 28,51 € unitari e 57,01 € di riga, con aggiustamento di -1 centesimo. Per `ROUND_TOTAL`, l’arrotondamento dell’intero carrello può dipendere dalle altre righe, che non fanno parte di questo preventivo pubblico.

## Errori

| Stato | Codice | Significato |
| --- | --- | --- |
| 422 | `invalid_necklace_configuration` | Campi, numero di ciondoli, ID, combinazione, nome o scelte non validi |
| 404 | `necklace_product_unavailable` | Prodotto assente, disattivato o non ordinabile |
| 409 | `necklace_configurator_unavailable` | Configuratore assente, disattivato o di altro tipo nel negozio corrente |
| 503 | `necklace_pricing_unavailable` | Catalogo server non valido, combinazione rimossa/modificata, prezzo non disponibile o comunicazione non riuscita |

Il proxy usa messaggi controllati e non inoltra dettagli grezzi degli errori PrestaShop. Successi ed errori del preventivo sono `no-store`. Il preventivo non salva carrelli, personalizzazioni o prezzi specifici.

## Verifiche e distribuzione

I test verificano il contratto di selezione, i nomi Unicode, le ripetizioni e le permutazioni, la base senza ciondoli, l’esempio da 32 €, due selezioni da 29/28 €, le promozioni per quantità, le frazioni di centesimo, il catalogo riletto a ogni richiesta, l’isolamento per negozio e gli errori di appartenenza delle combinazioni. Le chiamate al prezzo nativo vengono verificate con doppi delle dipendenze PrestaShop e combinazioni/configuratori in SQLite. Il proxy HTTP viene eseguito con trasporto di test, senza cache e senza inoltro di importi client.

Aggiornare i file del modulo e portarlo alla versione 1.1.7 prima di usare la nuova API WebService. La versione richiede PrestaShop 9+ per il configuratore collana, come DZ-267. Non sono necessarie nuove tabelle. Restano da verificare su PrestaShop installato le promozioni reali nel contesto del negozio. Pagamento, ordine, anteprima e persistenza delle scelte appartengono alle issue successive.
