# MlabFactory API module

## Pettorina ad H su misura (1.1.10)

Il controller autenticato `harnessquote` valida colore, quattro misure in cm
e tariffa per il prodotto e il negozio. Impostare `pricing.biothaneWidthMm` a
16 o 25 sul prodotto. Il carrello verifica il preventivo prima di salvare il
prezzo e le note sulla singola personalizzazione.

Per la vendita servono PrestaShop 9 e il modulo 1.1.10 aggiornato insieme
all’API. Il contratto e il collaudo atteso sono in `docs/harness-quotes.md`.

Modulo PrestaShop realizzato da **MlabFactory / Marco De Felice** per esporre API JSON dedicate a:

- registrazione cliente
- creazione cliente
- login cliente
- invio form contatto
- creazione/aggiornamento carrello
- finalizzazione ordine
- integrazione come metodo di pagamento custom

## Autenticazione

Ogni endpoint richiede una chiave Webservice PrestaShop attiva, inviata in uno dei seguenti modi:

- `Authorization: Bearer <webservice_key>`
- header `X-WS-Key: <webservice_key>`
- query string `?ws_key=<webservice_key>`

## Endpoint

Sono registrate sia le route parlanti sia il fallback nativo modulo `index.php?fc=module&module=mlabfactoryapi&controller=...`.
L'elenco seguente descrive **gli endpoint del modulo PrestaShop** (non le route del microservizio Slim).

- `POST /api/register`
- `POST /api/login`
- `POST /api/contact`
- `POST /api/customers`
- `GET /api/account?id_customer=12`
- `PUT /api/account`
- `GET /api/addresses?id_customer=12`
- `PUT /api/addresses`
- `POST /api/logout`
- `GET /api/carts?id_customer=12`
- `GET /api/carts?id_guest=34`
- `POST /api/carts`
- `GET /api/cart_rules`
- `GET /api/cart_rules?code=ESTATE2026&id_cart=55&id_customer=12`
- `POST /api/cart_rules`
- `POST /api/purchase_protection` (interno, disabilitato; integrazione checkout in corso)
- `GET /api/wishlists?id_customer=12`
- `POST /api/wishlists`
- `PUT /api/wishlists`
- `DELETE /api/wishlists`
- `GET /api/orders?id_order=99`
- `GET /api/orders?reference=ABCDEF`
- `GET /api/orders?id_customer=12`
- `GET /api/orders?id_guest=34`
- `POST /api/orders`
- `GET /api/promotions`

### Protezione della spedizione

L'endpoint è in sviluppo e deve rimanere disabilitato. È riservato al webservice
autenticato e usa un prodotto virtuale dedicato, attivo, nascosto dal catalogo e
senza combinazioni. Il suo ID deve corrispondere a `PURCHASE_PROTECTION_PRODUCT_ID`
nell'ambiente PHP dell'API. Nel progetto PrestaShop il controller legge
`purchase_protection_module_enabled` e `purchase_protection_product_id` da
`app/config/parameters.php` (sezione `parameters`); in alternativa sono supportate
le chiavi PrestaShop `PURCHASE_PROTECTION_MODULE_ENABLED` e
`PURCHASE_PROTECTION_PRODUCT_ID` della tabella di configurazione. L'attivazione è
disabilitata se non è configurata.

È stato preparato un collegamento al checkout con blocco Redis, registro persistente
delle modifiche e riconciliazione delle sessioni precedenti. Un'operazione che non
restituisce una risposta lascia il carrello bloccato per la riconciliazione manuale;
occorre verificare che il processo sia terminato, controllare il carrello e le
sessioni Stripe e solo dopo rimuovere il blocco e il relativo record. Non sbloccare
automaticamente un'operazione dall'esito incerto. La migrazione
`20261124140000_create_protection_cart_mutations` è necessaria prima dell'attivazione.
L'attivazione richiede ancora il collaudo dei timeout e di tutti i flussi di carrello.
`PURCHASE_PROTECTION_CHECKOUT_ENABLED` deve rimanere disabilitato. L'API verifica
la disponibilità del modulo con una richiesta GET autenticata al controller
`purchaseprotection`, confrontando l'ID del prodotto e verificandone le proprietà;
se il modulo non è installato o configurato, l'opzione non viene proposta e
un checkout che la richiede viene fermato prima di modificare il carrello. Le regole fiscali
del prodotto e l'esclusione dagli sconti sul carrello devono essere verificate in
staging. Il servizio richiesto segnala all'operatore
di acquistare Packlink Extra per ogni spedizione: l'aggiunta del prodotto non
acquista né conferma la copertura.

### Prodotti in promozione

```text
GET /api/promotions?page=1&limit=20&order_by=id_product&order_way=DESC
```

Richiede la stessa chiave Webservice degli altri endpoint. Fallback nativo:
`index.php?fc=module&module=webserviceapi&controller=promotions`.

Usa `Product::getPricesDrop`, la selezione nativa delle offerte PrestaShop:
prodotti attivi, visibili in catalogo e con prezzo visibile, con promozioni
valide nel contesto corrente di negozio, valuta, paese e cliente/gruppo.
Il solo flag `on_sale` non basta; i coupon carrello non sono inclusi.
Le offerte sulle combinazioni seguono il comportamento nativo PrestaShop.

Parametri opzionali: `page` (default 1, massimo 1000000), `limit` (default 20,
massimo 100), `order_by` (`id_product`, `name`, `date_add`, `date_upd`, `price`)
e `order_way` (`ASC` o `DESC`). Valori non validi restituiscono HTTP 400;
metodi diversi da GET restituiscono HTTP 405.

La risposta ha la forma `{"success":true,"data":{"products":[],
"pagination":{"page":1,"limit":20,"total":0,"pages":0},
"id_lang":1,"id_currency":1,"id_shop":1}}`.
`products` contiene i dati nativi dei prodotti, inclusi `id_product`, `name`,
`link_rewrite`, `id_image`, `price`, `price_without_reduction`, `reduction`
e `specific_prices`. Una pagina fuori intervallo restituisce una lista vuota.

Dopo aver copiato i file sul negozio, svuotare la cache PrestaShop se la
route parlante non viene riconosciuta. Non serve resettare il modulo.

## Esempi payload

### Registrazione / creazione cliente

```json
{
  "customer": {
    "email": "mario@example.com",
    "password": "Secret123!",
    "firstname": "Mario",
    "lastname": "Rossi",
    "newsletter": true,
    "delivery_address": {
      "alias": "Casa",
      "address1": "Via Roma 1",
      "city": "Milano",
      "postcode": "20100",
      "id_country": 10,
      "phone_mobile": "+39000000000"
    }
  }
}
```

### Login

```json
{
  "email": "mario@example.com",
  "password": "Secret123!"
}
```

### Invio form contatto

```json
{
  "email": "mario@example.com",
  "firstname": "Mario",
  "lastname": "Rossi",
  "subject": "Richiesta informazioni",
  "message": "Vorrei sapere i tempi di spedizione.",
  "id_contact": 1,
  "id_customer": 12,
  "id_order": 99
}
```

`POST /api/contact` crea un thread contatto PrestaShop, salva il messaggio e invia l'email al reparto configurato. `id_contact`, `id_customer` e `id_order` sono opzionali, ma se presenti vengono validati.

### Creazione / aggiornamento carrello

```json
{
  "cart": {
    "id_customer": 12,
    "id_currency": 1,
    "id_lang": 1,
    "id_carrier": 2,
    "replace_products": false,
    "id_address_delivery": 34,
    "id_address_invoice": 34,
    "products": [
      {
        "id_product": 10,
        "id_product_attribute": 0,
        "quantity": 2
      }
    ]
  }
}
```

Quando si aggiorna un carrello, `replace_products` è `false` se omesso: i prodotti
esistenti vengono mantenuti e le righe inviate vengono aggiunte/aggiornate.
Impostarlo esplicitamente a `true` elimina prima i prodotti esistenti.
Gli indirizzi `id_address_delivery` e `id_address_invoice` sono opzionali:
se omessi o non positivi, il modulo mantiene quelli già associati al carrello;
su un carrello cliente, un ID positivo sostituisce l'indirizzo solo dopo la
verifica di appartenenza al cliente.

### Recupero carrello cliente o guest

```text
GET /api/carts?id_customer=12
GET /api/carts?id_guest=34
GET /api/carts?id_customer=12&id_cart=55
```

Se passi `id_cart`, l'API verifica che il carrello appartenga davvero al cliente o al guest indicato.
Senza `id_cart`, viene restituito il carrello aperto piu recente non ancora convertito in ordine.
Nel payload del carrello viene incluso anche `cart_rules` con i coupon gia applicati.

### Coupon / Regole carrello

```text
GET /api/cart_rules
GET /api/cart_rules?code=ESTATE2026&id_cart=55&id_customer=12
```

- `GET /api/cart_rules` restituisce l'elenco coupon esistenti (code, name, date_to, quantity, reduction_*).
- Se passi `code` + `id_cart` (+ `id_customer` oppure `id_guest`) l'API verifica la validita reale del coupon sul carrello.

```json
{
  "id_cart": 55,
  "id_customer": 12,
  "code": "ESTATE2026"
}
```

`POST /api/cart_rules` applica il coupon al carrello e restituisce il carrello aggiornato.

### Wishlist

```text
GET /api/wishlists?id_customer=12
GET /api/wishlists?id_customer=12&id_wishlist=4
```

- `GET /api/wishlists` restituisce tutte le wishlist del cliente.
- Se passi `id_wishlist`, l'API restituisce solo quella lista e verifica che appartenga davvero al cliente.

```json
{
  "id_customer": 12,
  "name": "Preferiti estate",
  "default": true
}
```

`POST /api/wishlists` crea una nuova wishlist. Se invece nel payload passi `id_product`, l'endpoint aggiunge il prodotto alla wishlist indicata con `id_wishlist` oppure alla wishlist di default del cliente.

```json
{
  "id_customer": 12,
  "id_wishlist": 4,
  "id_product": 55,
  "id_product_attribute": 0,
  "quantity": 1,
  "priority": "1"
}
```

`PUT /api/wishlists` aggiorna nome/default della wishlist oppure la quantità di un prodotto già presente.

```json
{
  "id_customer": 12,
  "id_wishlist": 4,
  "id_product": 55,
  "quantity": 3
}
```

`DELETE /api/wishlists` rimuove un prodotto dalla wishlist oppure elimina l'intera wishlist se non passi `id_product`.

```json
{
  "id_customer": 12,
  "id_wishlist": 4,
  "id_product": 55,
  "id_product_attribute": 0
}
```

### Finalizzazione ordine

```json
{
  "id_cart": 55,
  "payment_module": "webserviceapi",
  "payment_label": "Pagamento personalizzato API",
  "id_order_state": 1
}
```

Se `payment_module` non viene passato, l'API usa il valore configurato nel modulo. Ora il modulo stesso puo essere usato come payment module tecnico con nome `webserviceapi`, quindi puoi finalizzare l'ordine senza dipendere da un altro modulo pagamento installato.
Nel checkout Stripe il modulo selezionato può essere passato con `payment_module`;
se omesso viene usato `PAYMENT_MODULE`. La finalizzazione accetta solo moduli di
pagamento installati e attivi.

## Metodo di pagamento custom

Il modulo si registra anche come metodo di pagamento PrestaShop minimale:

- compare tra le opzioni checkout con etichetta `Pagamento personalizzato API`
- espone un controller di validazione interno che crea l'ordine con `validateOrder`
- l'hook di return del pagamento restituisce volutamente una stringa vuota

Il controller di checkout usato dal metodo di pagamento e il fallback modulo `index.php?fc=module&module=webserviceapi&controller=validation`.

### Recupero riepilogo ordine

```text
GET /api/orders?id_order=99
GET /api/orders?reference=ABCDEF
GET /api/orders?id_order=99&id_customer=12
GET /api/orders?reference=ABCDEF&id_guest=34
```

Il riepilogo include dati ordine, stato, totali, valuta, cliente, indirizzi e righe prodotto.
Se passi `id_customer` o `id_guest`, l'API verifica che l'ordine appartenga davvero al soggetto richiesto.
Il dettaglio include `tracking.number` e `tracking.url` quando disponibili. Per gli ordini Packlink si usa il link della singola spedizione; altrimenti si usa il numero salvato in PrestaShop e l'URL configurato sul corriere.

Il WebService può richiedere fino a 20 tracking in una chiamata autenticata al modulo con `GET /api/orders?tracking_order_ids=99,100`. L'area artigiani invia solo ordini autorizzati e omette i tracking degli ordini con più venditori, finché non è disponibile un'associazione per venditore.

Per le email di spedizione, distribuire anche i template `shipped` aggiornati e verificare che `webserviceapi` sia registrato all'hook `actionGetExtraMailTemplateVars`. Il modulo PrestaShop aggiornato deve essere disponibile prima del rilascio del WebService e del frontend.

### Area riservata: profilo, indirizzi, logout, storico ordini

#### Recupero profilo utente

```text
GET /api/account?id_customer=12
```

Risposta: dati anagrafici cliente + elenco indirizzi.

#### Modifica informazioni utente

```json
{
  "id_customer": 12,
  "firstname": "Mario",
  "lastname": "Rossi",
  "email": "mario@example.com",
  "birthday": "1988-04-01",
  "newsletter": true,
  "optin": false,
  "password": "NuovaPassword123!"
}
```

```text
PUT /api/account
```

Puoi includere anche `delivery_address` e/o `invoice_address` nel payload per aggiornarli insieme al profilo.

#### Recupero indirizzi spedizione/fatturazione

```text
GET /api/addresses?id_customer=12
```

#### Modifica indirizzi spedizione/fatturazione

```json
{
  "id_customer": 12,
  "delivery_address": {
    "id_address": 45,
    "address1": "Via Roma 12",
    "city": "Milano",
    "postcode": "20100",
    "id_country": 10
  },
  "invoice_address": {
    "address1": "Via Torino 8",
    "city": "Milano",
    "postcode": "20121",
    "id_country": 10
  }
}
```

```text
PUT /api/addresses
```

Se passi `id_address` aggiorna un indirizzo esistente del cliente, altrimenti ne crea uno nuovo.

#### Logout

```text
POST /api/logout
```

Rimuove il contesto cliente dalla sessione/cookie PrestaShop.

#### Storico ordini area riservata

```text
GET /api/orders?id_customer=12
GET /api/orders?id_guest=34
```

Se non passi `id_order` o `reference`, l'endpoint restituisce lo storico ordini del cliente/guest.

## Chiamate esposte nel webservice (`routes/api.php`)

Le nuove API sono richiamabili anche dal webservice tramite:

- `POST /api/logout`
- `GET /api/customers/{customerId}`
- `PUT /api/customers/{customerId}`
- `GET /api/customers/{customerId}/addresses`
- `PUT /api/customers/{customerId}/addresses`
- `GET /api/order/history/{customerId}`

## Configurazione modulo

Dal pannello del modulo è possibile configurare:

- nome tecnico del modulo pagamento usato da `validateOrder`

Se imposti `webserviceapi`, le API ordine e il checkout PrestaShop usano il modulo stesso come payment module custom.

## Note operative

- Le risposte sono sempre in JSON.
- L'endpoint `GET /api/carts` richiede `id_customer` oppure `id_guest`.
- Gli endpoint wishlist richiedono le tabelle standard `wishlist` e `wishlist_product` del modulo wishlist PrestaShop.
- Il dettaglio `GET /api/orders` richiede `id_order` oppure `reference`; storico e tracking in blocco usano i parametri descritti sopra.
- Per finalizzare un ordine serve un carrello con prodotti, cliente valido e indirizzi di consegna/fatturazione impostati.
- Se un carrello non virtuale non ha un vettore, l'endpoint ordine risponde con errore `422`.
- Se vuoi usare il modulo come metodo di pagamento nel checkout standard, dopo l'aggiornamento conviene reinstallarlo oppure resettarlo dal back office per registrare i nuovi hook.

 Backend Return URLs:

success_url: /checkout/success?session_id={CHECKOUT_SESSION_ID}&cart_id=227
cancel_url: /checkout/cancel?cart_id=227

## Configuratore prodotto (1.1.1)

Aggiornare il modulo alla versione 1.1.1 dal gestore moduli di PrestaShop:
l'upgrade crea la tabella e registra i nuovi hook, senza reset del modulo.
Se i file sono stati copiati manualmente e i campi non compaiono, aprire
**Moduli > Gestione moduli > Webserviceapi API > Configura**: questa pagina
ripristina tabella e hook. Riaprire poi la scheda prodotto; se necessario,
svuotare la cache da **Parametri avanzati > Prestazioni**.

La scheda prodotto mostra **Tipo di configuratore**, **Configuratore attivo** e
**Configurazione JSON** (nella scheda Configuratore su PrestaShop 8.1 e 9).
Scegliere **Configuratore esistente** mantiene il JSON legacy senza riscriverlo;
scegliere **Pettorina su misura** aggiunge il discriminante
`type: "made_to_measure_harness"` al JSON. Le configurazioni sono salvate per
prodotto e negozio corrente; modificare ogni negozio nel relativo contesto. La
tabella viene conservata alla disinstallazione per evitare perdita delle
configurazioni.

Per la pettorina, `colors` usa lo stesso array di colori esadecimali del
configuratore attuale. Il JSON include inoltre `guideImageUrl`, `unit`, i limiti
`min`, `max` e `step` per ciascuna misura `neck`, `torso`, `chest` e `length`,
e un oggetto `pricing` con `biothaneWidthMm` uguale a 16 o 25. `length`
rappresenta la misura del dorso. Questi campi si configurano per prodotto.
Un configuratore pettorina attivo viene rifiutato se mancano colori,
immagine, unità, limiti validi o impostazioni tariffarie; una configurazione
disattivata può essere salvata come bozza incompleta.

`GET /api/catalog?by_slug=nome-prodotto` restituisce anche
`configurator_active` (booleano, default false) e `configurator_json`
(stringa, default vuota); il discriminante è nel JSON. Si tratta delle API del
modulo, non del Webservice nativo `/api/products` di PrestaShop.

`POST /api/products/update` accetta i due campi opzionali:

```json
{
  "id": 42,
  "active": 1,
  "configurator_active": true,
  "configurator_json": "{\"options\":[]}"
}
```

I campi configuratore omessi mantengono il valore esistente. JSON non valido,
una configurazione attiva pettorina incompleta o valori di attivazione diversi
da true/false/0/1 restituiscono HTTP 400.
Il campo prodotto `active` continua a seguire il comportamento preesistente:
se omesso, il prodotto viene disattivato. Per mantenerlo pubblicato inviare
`active: 1`. La risposta include entrambi i valori del configuratore.

### Coupon e checkout

La validazione usa le condizioni native di PrestaShop e restituisce `valid: false`
con il messaggio di errore quando il coupon non è applicabile. Applicare nuovamente
lo stesso codice non duplica lo sconto. Le altre regole compatibili restano nel carrello.

Il backend prepara il checkout con `POST /api/cart_rules`, `checkout: true`,
`id_cart`, un identificatore del proprietario e `id_carrier`; può inviare anche
`code`, `delivery_address` e `invoice_address`. Senza `code`, verifica le regole
esistenti e restituisce il carrello aggiornato. `currency_iso` identifica la valuta
nel carrello serializzato.

Per carrelli con coupon, il pagamento usa prodotti, spedizione e totale finale
calcolati da PrestaShop. Stripe riceve un unico sconto a importo fisso corrispondente
alla riduzione effettiva, anche quando sono presenti più regole o restrizioni sui
prodotti. Percentuali e importi forniti dal client non vengono usati. Il codice
originale rimane nei metadata; la conferma conserva tutte le regole del carrello
e rifiuta importi pagati diversi dal totale scontato. La valuta supportata è EUR.

Distribuire insieme il modulo e il backend PsWebService aggiornati.

Test (dalla radice PsWebService):

```sh
APP_DISABLE_CACHE=false php vendor/bin/phpunit Test
php vendor/bin/phpunit resources/prestashop-modules/webserviceapi/Test/CouponValidationTest.php
```

### Cache e promozioni programmate

L'inizio e la fine di un prezzo specifico non generano un hook al momento del
cambio. Il worker `bin/workers/scheduler` avvia ogni minuto il controllo tramite
un endpoint POST autenticato del modulo. Il worker usa `PS_BASE_URL` e
`WEBSERVICE_KEY`; l'endpoint nativo è
`/index.php?fc=module&module=webserviceapi&controller=scheduledpromotioncache`.
Il worker e PrestaShop devono potersi raggiungere in rete; PrestaShop deve a
sua volta poter raggiungere il webservice configurato per il webhook.
Il file `docker-compose.yml` include un servizio scheduler con una replica.
Distribuire sia l'immagine del webservice sia i file aggiornati del modulo
PrestaShop, quindi avviare o aggiornare il servizio scheduler nello stack.
Configurare URL e secret del webhook e abilitare l'opzione webhook del modulo.

Il controllo invia il webhook di clear cache esistente una volta per prodotto
interessato, sia all'inizio sia dopo la fine del prezzo specifico. La precisione
dipende dalla frequenza dello scheduler e dalla disponibilità del webhook; il
confronto usa l'ora del database PrestaShop. Il primo avvio invalida anche i
prodotti con prezzi specifici programmati già iniziati o terminati, per
recuperare eventuali cambiamenti precedenti all'installazione. Le esecuzioni
successive riprendono dall'ultimo completamento; in caso di errore ripetono
l'intervallo. La prima esecuzione può quindi richiedere tempo su cataloghi con
molti prezzi storici: verificare i timeout HTTP e PHP del server PrestaShop.
Un lock sul database impedisce esecuzioni concorrenti. È disponibile anche
lo script CLI `cron/scheduled-promotion-cache.php` per l'esecuzione manuale
nel container PrestaShop; non è necessario configurare un cron esterno.

Vengono inoltre rilevati i prezzi specifici attivi inseriti dopo la scansione
precedente, anche se la loro data `from` è già passata (per esempio una
promozione inserita oggi con decorrenza da ieri). Il modulo mantiene un
checkpoint dell'ID massimo esaminato per evitare di reinviare il clear cache a
ogni esecuzione per tutte le promozioni già attive.

Sono inclusi i prezzi specifici associati a un prodotto, anche per combinazioni
e negozi; i prezzi specifici globali con `id_product = 0` e le regole carrello
non sono coperti. Questo controllo rileva il passaggio del tempo: modifiche o
cancellazioni di prezzi specifici già trascorsi richiedono la normale
invalidazione al salvataggio o uno svuotamento esplicito della cache.

## Supplementi collana (1.1.5)

Il modello prezzi, la persistenza del supplemento per personalizzazione e l’hook
`actionProductPriceCalculation` sono documentati in
[docs/necklace-pricing.md](../../../docs/necklace-pricing.md).
La funzione collana richiede PrestaShop 9+. Le API di validazione e salvataggio
sono da collegare in DZ-256 e DZ-257. Aggiornare il modulo dal back office per
creare la tabella e registrare l’hook prima di collegare queste API.

## Configuratore collana (1.1.6)

Il tipo `necklace` aggiunge catalogo ciondoli, forme, scritte, limite del nome e
mappatura delle combinazioni per 0, 2, 4 e 6 ciondoli nel JSON del prodotto/negozio.
Il salvataggio verifica schema e appartenenza delle combinazioni a impatto zero.
La lettura WebService usa `PS_SHOP_ID`, predefinito a 1.
Vedere il [contratto del configuratore collana](../../../docs/necklace-configurator.md)
e il [JSON di esempio](../../../docs/examples/necklace-configurator.json).

## Preventivo collana (1.1.7)

Il controller nativo autenticato `necklacequote` valida la selezione e restituisce
il prezzo base nativo più i supplementi dal catalogo corrente. Il WebService lo
espone con `POST /api/product/{id_product}/necklace/quote`.
Il preventivo è pubblico, in EUR, non persistente e `no-store`.
Vedere il [contratto API collana](../../../docs/necklace-quotes.md).

## Collana in carrello e ordine (1.1.8)

La personalizzazione nativa conserva le scelte validate e il riferimento
facoltativo all’anteprima privata. Il checkout ricalcola il supplemento e la
conferma verifica la riga contro lo snapshot immutabile del pagamento. L’ordine
conserva una copia indipendente, con note leggibili e dati per l’artigiano.

Eseguire l’upgrade del modulo per creare le tabelle e registrare il nuovo hook.
Vedere il [contratto carrello e ordine](../../../docs/necklace-cart-order.md).
