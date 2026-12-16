# Collana in carrello e ordine — DZ-257

Il modulo `webserviceapi` 1.1.8 conserva le scelte sulla personalizzazione nativa
`id_customization`. Richiede DZ-255, DZ-256 e il modello prezzi di DZ-267, con
PrestaShop 9+. Aggiornare i file del modulo ed eseguire il suo upgrade prima del
WebService: l’upgrade crea tre tabelle e registra `actionValidateOrder`.

## Richiesta del frontend

Le API carrello esistenti accettano `necklace` insieme a `productId`,
`productAttributeId` e `qty`. Esempio del singolo prodotto:

```json
{
  "productId": 10,
  "productAttributeId": 102,
  "qty": 1,
  "necklace": {
    "combinationId": 102,
    "charms": ["paw", "paw"],
    "tagShape": "round",
    "letteringType": "gold",
    "name": "Fido"
  }
}
```

Gli ID dell’esempio vanno sostituiti con quelli del catalogo. Non inviare prezzi,
note o campi di personalizzazione liberi per le collane. Il modulo applica la
stessa validazione del [preventivo](necklace-quotes.md), usando il JSON corrente
del negozio. Sono ammessi 0/2/4/6 ciondoli con ripetizioni e ordine irrilevante;
forma, scritta e nome sono obbligatori anche con zero ciondoli.

Ogni aggiunta senza `customizationId` crea una riga indipendente. La risposta
contiene `products[].id_customization`: usare questo valore come
`customizationId` negli aggiornamenti di quantità e nelle rimozioni. `qty` è la
variazione, con gli operatori `up`/`down` già previsti dall’API. Omettere
`necklace` per cambiare solo la quantità. Per cambiare la combinazione nativa,
rimuovere la riga precedente e aggiungerne una nuova. La rimozione completa
rimane possibile anche con un catalogo disabilitato. Un carrello già ordinato
non può essere modificato.

Nel controller PrestaShop autenticato il payload usa i campi nativi
`id_product`, `id_product_attribute`, `quantity`, `id_customization`, `op` e
`necklace`. Per un carrello esistente occorre fornire l’identità del proprietario.
Le API pubbliche continuano a ricavare l’identità dal flusso di autenticazione.

## Dati restituiti e ordine artigiano

Le righe restituiscono `necklace` con:

- `selection`: combinazione, ID dei ciondoli ordinati, forma, scritta, nome;
- `details`: etichette delle scelte e ciondoli raggruppati con quantità;
- `configurationHash`: impronta delle scelte e del riferimento di anteprima;
- `preview`: `null` oppure `{ "id": "…", "url": "…" }`.

Le note native sono generate dal server e riportano nome, forma, scritta e
quantità dei ciondoli, così restano leggibili anche nei dettagli ordine
esistenti. Il frontend riceve i dati strutturati sia nell’ordine cliente sia
nelle sole righe del venditore autenticato in `SellerController::orders`.
`actionValidateOrder` copia i dati in una tabella ordine indipendente dal
catalogo; i tentativi successivi conservano la prima copia.

## Anteprima facoltativa e privata

DZ-258 deve generare l’immagine, salvarla in uno storage S3 **non accessibile
pubblicamente** e registrarla tramite
`MlabNecklaceCart::registerPreview($cart, $productId, $selection, $storageKey)`
nel contesto di un carrello già autorizzato. Il percorso deve iniziare con
`private/necklace-previews/`. Questa issue prepara la persistenza e non espone
un endpoint per registrare immagini o URL forniti dal browser.

Il metodo restituisce un token opaco di 32 caratteri esadecimali. Il frontend
può allegarlo come `necklace.previewId`. Il modulo verifica carrello, negozio,
prodotto e impronta delle scelte correnti, incluso il nome. Un token di un altro
carrello o di scelte precedenti viene rifiutato. Un cambiamento delle scelte
senza token rimuove l’anteprima; un semplice aggiornamento di quantità la
conserva. L’assenza di anteprima consente sempre acquisto e ordine.

La chiave storage resta interna. Il WebService genera URL firmati validi dieci
minuti solo nelle risposte autorizzate del cliente o dell’artigiano. Se lo
storage non risponde, l’ordine rimane leggibile con token e URL nullo. Non si
aggiunge alcuna immagine al prodotto pubblico. Il riferimento viene copiato
nell’ordine e non va cancellato quando scade o viene ripulito il carrello.

## Checkout, promozioni e conferma

Il passaggio nativo di preparazione del checkout (`coupon`) rilegge il catalogo,
rivalida ogni riga e aggiorna il supplemento dai prezzi promozionali in euro.
PrestaShop calcola il prezzo base, incluse le riduzioni native applicabili al
cliente e alla quantità. Il supplemento segue il modello
[DZ-267](necklace-pricing.md), senza una seconda implementazione dell’IVA o
delle regole voucher. La semantica dei voucher PrestaShop rimane quella nativa;
l’esclusione del supplemento da regole carrello percentuali non è aggiunta qui.

Per le collane il checkout richiede uno snapshot server immutabile. Il totale
della riga usa `total_wt` di PrestaShop: quando il prezzo unitario ha frazioni di
centesimo, Stripe riceve al massimo due voci con importi interi che preservano
esattamente il totale e la quantità. Il nome non viene inviato nei metadati
Stripe. L’impronta delle scelte distingue tentativi con nomi o anteprime diversi
anche a parità di prezzo. Nome e scelte sono nella parte cifrata dello snapshot;
il payload di verifica contiene solo identità, importi e impronta.

Alla conferma il modulo rivalida il catalogo e confronta prezzi, quantità,
combinazioni, personalizzazioni e impronta con lo snapshot. Un cambiamento
successivo al pagamento produce `409`: non viene corretto il prezzo di un
ordine pagato tramite il prodotto tecnico di riconciliazione. Il pagamento
rimane da riconciliare tramite il flusso esistente. Il controller di pagamento
diretto del modulo non consente collane senza questo checkout verificato.

## Persistenza e verifica

| Tabella | Scopo |
| --- | --- |
| `webserviceapi_necklace_cart` | Selezione e impronta per personalizzazione/cart/shop/product/combination |
| `webserviceapi_necklace_preview` | Token, carrello/negozio/prodotto, impronta delle scelte e chiave privata |
| `webserviceapi_necklace_order` | Copia immutabile per ordine/personalizzazione/prodotto |

Rimane in uso `webserviceapi_necklace_price` per il supplemento nativo. Le
modifiche della singola riga vengono serializzate sul carrello e salvate in
transazione con personalizzazione, note e supplemento. Non è introdotta
gestione del magazzino.

I test eseguono il bootstrap reale del WebService, SQLite per la persistenza,
runtime PrestaShop simulato, controllo nativo dello snapshot e firma S3 locale
senza richieste di rete. Prima del rilascio rimane la prova su PrestaShop 9
installato con promozioni reali, Stripe test e ordine visibile all’artigiano.
