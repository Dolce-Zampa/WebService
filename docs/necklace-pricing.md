# Prezzi del configuratore collana

Contratto di DZ-267 per DZ-255, DZ-256 e DZ-257. Il modulo contiene il calcolo e il punto di integrazione del prezzo nativo. L’attivazione del configuratore e il salvataggio delle scelte nelle API sono gestiti dalle issue dipendenti.

## Decisione e verifica del core

Le combinazioni per 0, 2, 4 e 6 ciondoli restano una mappatura della quantità. Devono avere impatto prezzo zero. Il prezzo effettivo dipende dagli ID selezionati e dalle loro promozioni, quindi non può essere memorizzato nel prezzo condiviso della combinazione.

La riga usa l’identità nativa `(id_shop, id_cart, id_product, id_product_attribute, id_customization)`. Due configurazioni diverse devono avere due personalizzazioni distinte. Non creare SpecificPrice globali o per carrello per i supplementi, perché non hanno una dimensione `id_customization`.

Verifica eseguita sul sorgente locale PrestaShop 9.2, nei metodi seguenti.

- `Product::priceCalculation` include `id_customization` nella chiave della cache e passa tale ID all’hook `actionProductPriceCalculation`.
- Il prezzo di `Customization::getCustomizationPrice` viene aggiunto prima delle riduzioni prodotto e gruppo. Usarlo direttamente sconterebbe anche i ciondoli.
- `actionProductPriceCalculation` avviene dopo tali riduzioni e prima dell’arrotondamento finale. Il modulo aggiunge qui il supplemento unitario e ignora `only_reduc`.
- `Cart::getProducts` distingue le personalizzazioni e le passa al calcolo del prezzo. `OrderDetail::setDetailProductPrice` usa a sua volta la personalizzazione nel calcolo unitario. I prezzi nativi vengono così riutilizzati da totali, pagamento e ordine.

La funzione collana richiede PrestaShop 9+. Il modulo mantiene il comportamento precedente per gli altri prodotti e sulle versioni più vecchie, dove la scrittura di un supplemento collana viene rifiutata.

## JSON di catalogo e selezione

Esempio del frammento prezzo che DZ-255 inserirà nel JSON per prodotto e negozio.

```json
{
  "charms": [
    {"id": "heart", "label": "Cuore", "image": "/img/heart.png"},
    {"id": "paw", "label": "Zampa", "image": "/img/paw.png", "promotionalPriceEur": 1.50}
  ]
}
```

Il prezzo ordinario è 2 € per singolo ciondolo. L’assenza di `promotionalPriceEur` applica il prezzo ordinario. Il prezzo promozionale può essere zero, deve essere compreso tra 0 e 2 € e avere al massimo due decimali. Sono ammessi numeri JSON e stringhe decimali con punto, per esempio `"1.50"`. `null`, valori negativi, percentuali e frazioni di centesimo vengono rifiutati. Non sono previste date di validità.

Il client invia solo una lista di ID, per esempio `['heart', 'paw', 'heart', 'paw']`. Non invia prezzi. Sono valide liste con 0, 2, 4 o 6 ID. Ogni occorrenza contribuisce al supplemento. Gli ID vengono raggruppati e ordinati, rendendo equivalenti le permutazioni.

Forma, scritta, nome, combinazione e catalogo attivo sono validati da DZ-256. I nomi diversi devono continuare a distinguere le righe anche se i prezzi sono identici. Il modello prezzo non determina da solo l’identità dell’intera configurazione.

## Calcolo e arrotondamenti

`MlabNecklacePricing::quote($catalog, $charmIds, $baseCents, $quantity)` riceve il catalogo server del prodotto/negozio e la base già calcolata da PrestaShop con le riduzioni applicabili. Ritorna importi interi in centesimi, dettaglio per ID, quantità, prezzo unitario e totale riga. Non ricava la base dalla risposta del browser.

Il supplemento unitario è la somma dei prezzi effettivi delle singole occorrenze. Il totale unitario è base più supplemento. Il totale riga moltiplica questo risultato per la quantità di collane. Il supplemento non viene moltiplicato per la quantità nell’hook, perché lo fa il core.

Con base di 25 €, due `heart` da 2 € e due `paw` da 1,50 €, il supplemento è 7 €, il totale unitario è 32 € e tre collane costano 96 €. Due righe con due ciondoli ciascuna costano rispettivamente 29 € per due `heart` e 28 € per due `paw`.

La conversione del catalogo in centesimi è esatta e rifiuta i decimali in eccesso. Al confine con PrestaShop l’hook lascia al core conversione valuta, trattamento fiscale e arrotondamento. I prezzi in euro sono interpretati come importi finali cliente. Per una richiesta senza imposte l’hook delega a `TaxManagerFactory` la conversione usando le regole del prodotto. Non introduce aliquote, configurazioni fiscali o arrotondamenti IVA propri.

Le riduzioni SpecificPrice e gruppo interessano la base, poiché precedono l’aggiunta del supplemento. Le regole carrello e i voucher sono una fase distinta del core e possono scontare il totale già composto. Non dichiarare supportata l’esclusione dei supplementi dai voucher senza una verifica dedicata in DZ-257. L’hook non modifica il motore CartRule.

## Integrazione e persistenza

L’upgrade del modulo a 1.1.5 crea `webserviceapi_necklace_price` e registra l’hook. La tabella contiene solo il supplemento unitario in centesimi e la sua identità nativa. L’hook non legge importi dalle note testuali del cliente e non modifica il prezzo condiviso della combinazione. Un carrello che non ha righe nella nuova tabella mantiene il comportamento esistente.

Dopo aver validato prodotto, negozio, combinazione, nome e scelte, DZ-257 deve creare una personalizzazione distinta e chiamare la funzione server seguente prima di ricalcolare il carrello.

```php
MlabNecklacePriceImpact::save(
    $cart,
    $productId,
    $combinationId,
    $customizationId,
    $serverConfiguration['charms'],
    $validatedCharmIds
);
```

La funzione verifica che la personalizzazione appartenga al carrello, prodotto e combinazione, ricalcola il supplemento dal catalogo e invalida la cache prezzi. Non è esposta come endpoint. Il chiamante deve caricare il catalogo del negozio del carrello e verificare che la combinazione abbia impatto zero. Non salvare anche il supplemento in `customized_data.price`, che causerebbe un doppio addebito.

DZ-257 conserva separatamente scelte e anteprima facoltativa, rinnova il supplemento dal catalogo attuale prima del checkout e applica il controllo prezzi durante la conferma. Se il prezzo cambia dopo l’avvio del pagamento, deve invalidare il checkout precedente e richiedere un nuovo importo. Non aggiornare solo l’importo di un pagamento già avviato. Eliminazione e modifica della riga usano sempre `id_customization`. Le righe prezzo residue non vengono applicate se la personalizzazione nativa non esiste più, grazie al join di lettura. La pulizia definitiva e lo snapshot delle scelte nell’ordine appartengono a DZ-257.

## Prove e limiti

`Test/NecklacePricingTest.php` esegue il calcolo e l’hook reale del modulo con doppi delle dipendenze PrestaShop. Copre i prezzi 32/29/28 €, base senza ciondoli, tutte le quantità ammesse, ripetizioni, permutazioni, prezzo zero, input alterati, centesimi, isolamento per negozio/carrello/prodotto/combinazione/personalizzazione, invalidazione cache, conversione valuta, delega fiscale e richieste della sola riduzione.

Eseguire da un checkout con dipendenze Composer installate.

```sh
vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php Test/NecklacePricingTest.php
```

I test con doppi non eseguono un pagamento o un ordine reali. Con DZ-256/DZ-257 collegati, completare su PrestaShop 9+ in ambiente di test la prova seguente.

1. Preparare base 50 € scontata al 50%, combinazioni a impatto zero e catalogo dell’esempio.
2. Aggiungere due righe dello stesso prodotto e della stessa combinazione con due `heart` e due `paw`. Verificare 29 € e 28 € sia nel carrello sia nel totale prodotti di 57 €.
3. Aggiungere una collana da 32 €, aumentare la sua quantità a tre e verificare 96 €. Rimuovere solo una delle righe precedenti tramite personalizzazione.
4. Verificare base senza ciondoli, promozione base di importo fisso, ripetizioni e modifica della promozione nel catalogo prima di pagare.
5. Completare un pagamento di test e confrontare totale carrello, importo addebitato e prezzi unitari/totali di OrderDetail, includendo spedizione e le regole carrello eventualmente attive.
6. Verificare con e senza anteprima, controllare che le scelte restino sulla riga corretta e che una variazione del catalogo successiva all’ordine non riscriva il prezzo già ordinato.

La prova completa pagamento/ordine rimane da eseguire. Non sono state usate credenziali o scritture verso un negozio attivo per questa verifica.
