# DZ-270 · Associazione del carrello dopo il login

Se il browser ha un carrello ospite e la sua prova di possesso, il login
trasferisce quel carrello allo stesso cliente usato per il checkout. L'ID del
carrello, le quantità, le varianti e gli ID delle personalizzazioni restano
uguali. Il precedente carrello dell'account resta separato. Senza un carrello
ospite, il frontend ripristina il carrello aperto già selezionato, se ancora
valido, altrimenti il carrello aperto più recente dell'account.

Il trasferimento azzera la spedizione selezionata e gli indirizzi usati da
ospite. Il checkout ricalcola tariffe e sconti nel contesto del cliente. I codici
inseriti a mano vanno riapplicati. Le righe regalo aggiunte da regole sconto e
la protezione acquisti vengono rimosse e rivalutate.

L'API ricava l'intestatario dal token Cognito. Prima del trasferimento controlla
la prova di possesso, acquisisce lo stesso lock del checkout e chiude le
sessioni Stripe che può verificare come non pagate. Se il pagamento è già
concluso, c'è una prenotazione gift card attiva o lo stato è incerto,
l'associazione viene bloccata. Ripetere una richiesta di trasferimento riuscita
per lo stesso cliente restituisce il carrello esistente, anche se sul carrello
è già stato creato un ordine: il retry del claim dopo il checkout è idempotente
e non restituisce un errore di possesso.

Il trasferimento richiede il modulo PrestaShop nativo e il lock Redis condiviso
usato quando `PURCHASE_PROTECTION_CHECKOUT_ENABLED` è attivo. I carrelli ospite
creati nel flusso nativo richiedono la prova di possesso anche per le operazioni
del carrello e del checkout. I carrelli storici privi di prova non sono
trasferibili in sicurezza tramite i loro ID.

Con `PURCHASE_PROTECTION_CHECKOUT_ENABLED=true` la prova di possesso è
obbligatoria per tutte le operazioni sui carrelli ospite, senza eccezioni:
i carrelli ospite storici creati prima dell'introduzione della prova non sono
leggibili, modificabili o avviabili al checkout, e non esiste un percorso di
recupero automatico (nessun grace path). È una rottura di comportamento accettata
consapevolmente: dopo il deploy va monitorato l'impatto sui carrelli storici.
Ogni accesso ospite negato per prova mancante produce un log strutturato di
warning (`Guest cart access denied` / `Guest checkout access denied` /
`Guest cart claim denied`) con `cart_id` e il contesto della richiesta
(percorso, oppure `customer_id` per il claim), senza mai loggare la chiave di
possesso o altri dati sensibili.
