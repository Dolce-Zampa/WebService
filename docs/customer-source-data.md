# Dati cliente, lingua e indirizzi

I profili e gli ordini conservano i dati della sorgente PrestaShop o del checkout.

- La lingua dell'ordine viene letta dall'ordine, poi dal carrello, poi dal cliente; in assenza di questi valori viene usato `PS_LANG_DEFAULT`. Un valore esplicito non valido viene rifiutato. Anche registrazione cliente e traduzioni seller usano la lingua fornita o quella configurata.
- Un profilo senza password può essere serializzato per acquisti guest o letture. La creazione di un account, sia nel repository sia nel servizio cliente, richiede una password non vuota. Non vengono generate credenziali vuote.
- Un indirizzo richiede un paese: `id_country` positivo, codice ISO oppure nome presente in `country_lang`. Nomi non risolvibili o ambigui vengono rifiutati. Non viene sostituito un paese fisso. Lo stesso criterio vale per i seller.
- La provincia fornita tramite ID, codice o nome deve appartenere al paese dell'indirizzo. Una provincia omessa resta `0`; una provincia fornita ma non risolvibile produce un errore, anche se il database non è disponibile. Ogni indirizzo richiede via e città.
- Intestatario, identificativo, azienda, dati fiscali e telefoni degli indirizzi di consegna e fatturazione vengono conservati separatamente. Per il telefono vengono saltate le stringhe vuote: prima il telefono del cliente, poi il suo cellulare, poi cellulare e telefono della consegna. L'indirizzo usa i propri numeri prima del telefono del cliente.

`GET /addresses` mantiene l'elenco completo e restituisce `delivery_address` e `invoice_address`. Le query `id_address_delivery` e `id_address_invoice` selezionano esplicitamente indirizzi del cliente; ID non validi o non appartenenti al cliente vengono rifiutati. Negli altri flussi la selezione può provenire dal carrello o dalla risposta cliente. Sono riconosciuti anche gli indirizzi nominati `delivery`/`invoice` e preferenze univoche `is_default_delivery`/`is_default_invoice` o `type`.

Un unico indirizzo può coprire entrambi i ruoli. Con più indirizzi senza una selezione univoca, il ruolo resta `null`: il client deve richiedere la scelta dell'utente. Alias e posizione nell'elenco non determinano il ruolo.

## Test delle registrazioni

`Test/RegistrationFlowTest.php` esegue controller, orchestrazione signup e repository reali su SQLite. Cognito, Mailjet e l'invio email sono sostituiti da fake o mock: i test non creano account esterni né inviano messaggi.

Copre registrazione utente e artigiano con lingua esplicita e lingua predefinita, consumo della verifica email, hash della password nel database e assenza di credenziali nella risposta utente. Per l'artigiano verifica anche il collegamento tra manufacturer e supplier con sequenze ID diverse, la risposta contenente il profilo creato, paese/provincia, CAP e telefono. I casi negativi controllano password vuota, email artigiano duplicata e rollback delle tabelle del profilo artigiano quando la provincia non appartiene al paese.

Test mirati senza bootstrap applicativo:

```sh
vendor/bin/phpunit --bootstrap Test/bootstrap-unit.php --filter 'Customer|OrderSession|OrderTest|CheckoutSnapshot|CheckoutIdempotency|StripeConnectOrderSession|CouponFlow|CartEntity|ManufacturerRepository' Test
vendor/bin/phpunit --bootstrap Test/bootstrap-unit.php Test/RegistrationFlowTest.php Test/SellerExistingAccountTest.php Test/GuestAccountRegistrationTest.php Test/ManufacturerRepositoryTest.php
```
