# Trasferimento manuale di un pagamento iniziale

Il comando `app:stripe-connect:manual-initial` ripartisce un incasso in euro, integralmente acquisito con carta, PayPal o Klarna fuori dal normale checkout, tra gli artigiani dello stesso ordine. Eseguire una chiamata per ogni artigiano. L'ordine e la registrazione del pagamento in PrestaShop vanno gestiti separatamente.

Il calcolo automatico è riservato agli ordini di un solo artigiano con prodotti e spedizione. Usa la commissione attuale di `manufacturer_details` per l'artigiano indicato e la stessa commissione minima, i valori predefiniti e l'arrotondamento del flusso Stripe Connect ordinario. La base è il totale pagato meno la spedizione registrata nell'ordine e il totale dell'ordine deve coincidere con l'importo pagato. Per ordini con più artigiani e per ordini con servizi o voci aggiuntive, indicare la quota netta esplicita con `--seller-cents`.

1. Creare l'ordine manualmente, registrare l'incasso e correlare il PaymentIntent. Verificare nella dashboard Stripe che il pagamento sia sulla piattaforma, fuori dal checkout automatico e senza trasferimenti eseguiti al di fuori di questo flusso. Sospendere rimborsi e allocazioni esterne per la durata della ripartizione.
2. Identificare ordine e produttore; controllare nell'anteprima conto, importi, spedizione e commissione.
3. Eseguire l'anteprima, ad esempio:

```sh
php bin/console app:stripe-connect:manual-initial --order-id=1234 --seller-id=7 --payment-intent=pi_SOSTITUIRE --payment-cents=10000
```

4. Per eseguire il calcolo automatico ripetere aggiungendo `--execute --confirm-seller-cents=IMPORTO_MOSTRATO`. Se la quota calcolata cambia dopo l'anteprima, il comando si ferma e richiede una nuova conferma. Gli importi sono centesimi.

## Quote esplicite e ordini con più artigiani

L'esempio ripartisce un incasso di 200 € con una quota netta di 95 € per l'artigiano 7 e di 55 € per l'artigiano 12. Eseguire prima entrambe le anteprime.

```sh
php bin/console app:stripe-connect:manual-initial --order-id=1234 --seller-id=7 --payment-intent=pi_SOSTITUIRE --payment-cents=20000 --seller-cents=9500
php bin/console app:stripe-connect:manual-initial --order-id=1234 --seller-id=12 --payment-intent=pi_SOSTITUIRE --payment-cents=20000 --seller-cents=5500
```

Mantenere gli stessi ID ordine e PaymentIntent e lo stesso totale incassato per tutte le quote. `--seller-cents` è la quota netta in centesimi e va calcolata prima di chiamare il comando. Dopo aver verificato importi e destinatari, ripetere i comandi con `--execute`. `--confirm-seller-cents` serve solo per il calcolo automatico.

`allocated_cents` include le quote già registrate e quella richiesta, mentre `remaining_cents` indica il residuo dell'incasso. L'anteprima simula una quota alla volta. Durante l'esecuzione il comando ricontrolla il totale delle quote anche se vengono inviate in parallelo. Nell'esempio, una volta registrate entrambe, il totale allocato è 150 € e il residuo è 50 €.

Ripetere una quota già pagata con gli stessi parametri restituisce il trasferimento esistente, anche se la prima quota è stata registrata dalla versione precedente. Il comando rifiuta una modifica all'importo già associato allo stesso artigiano, l'uso del pagamento per un altro ordine o flusso e una somma di quote superiore all'incasso. Le quote in `manual_review` e gli importi originari di quote poi ridotte continuano a impegnare l'incasso.

## Pagamenti aggiuntivi

Per ripartire un incasso aggiuntivo, usare `app:stripe-connect:manual-supplement` con gli stessi parametri di quota esplicita, il PaymentIntent del supplemento e il totale incassato per quel supplemento. Per ogni artigiano serve un trasferimento originale già pagato per lo stesso ordine e conto Connect. Se l'incasso aggiuntivo ha già un `transfer_group` in Stripe, le quote usano quel gruppo. Altrimenti tutte le quote usano il gruppo del trasferimento originale dell'artigiano la cui quota viene registrata per prima.

## Riconciliazione

Il trasferimento usa la charge come `source_transaction` e viene salvato nel ledger. Se l'esito è ambiguo o compare `manual_review`, riconciliare Stripe e database prima di riprovare. Coordinare rimborsi, storni e trasferimenti avviati fuori dal WebService con la verifica nel Dashboard Stripe.
