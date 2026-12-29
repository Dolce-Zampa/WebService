# Anteprima privata della collana

Il percorso riusa il client OpenAI e `images/edits` del configuratore colori, con il modello `OPENAI_IMAGE_MODEL` esistente. La prima immagine è la copertina PrestaShop del prodotto; le altre immagini sono quelle dei soli ciondoli selezionati nel catalogo server. Nome, forma, finitura, quantità e combinazione vengono validati dal modulo prima di scaricare immagini o invocare OpenAI. Il browser non può passare prompt, immagini sorgente, URL di anteprima o chiavi S3.

## Contratto HTTP

1. `POST /api/product/{id}/necklace/preview-context`, JSON `{ "cart": { "id": 123, "secureKey": "...", "previewAccessKey": "..." } }`. Senza cart, inviare `{}`: crea un carrello vuoto, senza inserire prodotti acquistabili. Restituisce `success/data` con `productId` e `cart` (`id`, `id_guest`, `id_customer`, `secure_key`). Solo la creazione di un nuovo carrello guest restituisce anche `preview_access_key`.
2. `POST /api/product/{id}/necklace/preview`, JSON con lo stesso `cart` e `selection` (`combinationId`, `charms`, `tagShape`, `letteringType`, `name`). Restituisce `success/data` con `productId`, selezione canonica, carrello, `preview: { id, url }` e `cached`. Il riferimento `id` è un token opaco di 32 caratteri esadecimali, da passare come `necklace.previewId` durante l'aggiunta al carrello.

Per account registrati inviare il Bearer token Cognito. Il proprietario è risolto dai claim verificati e dalla corrispondenza `customer.sub`, mai da un ID cliente nel corpo. Per i guest è obbligatorio il token dedicato `previewAccessKey`: il modulo salva solo SHA256. `secure_key` da sola non autorizza perché i vecchi endpoint numerici la espongono. I carrelli guest creati prima dell'upgrade restano acquistabili senza anteprima; non è possibile recuperarne retroattivamente il token privato via GET.

Anche i normali POST di creazione carrello restituiscono una sola volta `cart.preview_access_key`. Il frontend deve conservarla con quell'ID carrello e inoltrarla nei POST cart/order come `previewAccessKey` e nei GET come header `X-Necklace-Preview-Key`. Le risposte prive di prova conservano prodotto e prezzo, ma omettono configurazione personale, note, personalizzazioni e anteprime delle sole righe collana.

L'anteprima resta facoltativa. Errori o indisponibilità non impediscono di aggiungere il prodotto senza `previewId`. Un errore ritentabile ritorna 409 (richiesta concorrente o catalogo cambiato), 429 (limite raggiunto) oppure 503. Il frontend può ritentare manualmente; non si ripete automaticamente una generazione costosa. Non riutilizzare un token dopo aver cambiato selezione, nome o carrello.

## Verifica, cache e limiti

Una seconda chiamata al modello vision legge il nome effettivamente visibile e conta i ciondoli, escludendo medaglietta e catena; controlla anche forma e finitura. Se lettura esatta, quantità o verifica generale falliscono, il risultato non viene pubblicato. Questo controllo è probabilistico: serve comunque una verifica visiva reale delle prime anteprime nell'ambiente configurato.

La cache dura 24 ore ed è isolata per carrello e prodotto. La chiave comprende selezione canonica (nome incluso), catalogo completo, URL copertina, digest dei byte di ogni riferimento e versione dei modelli/prompt. Permutazioni equivalenti producono lo stesso risultato. Ogni risposta firma nuovamente il file privato, così non si memorizzano URL scaduti. Un lock di 300 secondi evita duplicazioni concorrenti. Prima di registrare il token si ricontrollano catalogo e selezione correnti.

Limiti a finestre fisse, tramite Redis/cache condivisa: 20 context/10 minuti per IP; 20 richieste anteprima/10 minuti per carrello e 40 per IP; 5 nuove generazioni/ora per carrello e 10 per IP. L'identità IP usa `REMOTE_ADDR`: con un reverse proxy non configurato per ripristinarlo il limite sarà condiviso tra utenti. I riferimenti rifiutano indirizzi privati/riservati, credenziali URL e redirect; DNS viene risolto e fissato sulla connessione. Ogni immagine è limitata a 4 MiB e 40 megapixel, con 16 MiB complessivi, e l'output PNG a 10 MiB.

## Installazione e operatività

- Impostare `CACHE_DRIVER=redis` con Redis condiviso tra tutte le repliche: cache, lock e limiti devono avere lo stesso stato. Il driver file predefinito è adatto solo allo sviluppo con una singola istanza.
- Aggiornare il modulo `webserviceapi` a **1.1.9** ed eseguire il relativo upgrade, che aggiunge `webserviceapi_necklace_guest_owner`. Non serve Composer nel modulo: gli include sono espliciti.
- Configurare `NECKLACE_PREVIEW_PRIVATE_BUCKET` con un bucket S3 dedicato diverso dal bucket degli asset pubblici. Attivare tutti e quattro i blocchi di accesso pubblico (`BlockPublicAcls`, `IgnorePublicAcls`, `BlockPublicPolicy`, `RestrictPublicBuckets`); il backend li verifica prima di generare. Senza bucket/configurazione valida l'anteprima fallisce chiusa e l'acquisto senza anteprima rimane disponibile.
- La credenziale AWS richiede `s3:GetBucketPublicAccessBlock`, `s3:PutObject` e `s3:GetObject` sul bucket/prefisso appropriato. Oggetti sotto `private/necklace-previews/`, crittografia AES256, cache privata; URL GET firmati per 10 minuti. Non esporre questo bucket con policy pubbliche, CDN pubblica o listing pubblico. Definire lifecycle/retention coerente con gli ordini e la conservazione dei dati personali: la cache di 24 ore non elimina i file associati agli ordini.
- In sviluppo soltanto, `NECKLACE_PREVIEW_ALLOW_PRIVATE_SOURCE_HOSTS` può contenere hostname esatti separati da virgola per scaricare immagini del PrestaShop locale. Lasciarlo vuoto in produzione.
- Timeout applicativi: riferimento 10 s ciascuno, image edit 75 s, verifica vision 40 s. Il frontend attende 240 s. PHP/FPM e reverse proxy devono consentire tale durata; l'esempio infrastrutturale `nginx-examples/default.conf` ha attualmente 60 s. Il deployment corrente è container Apache/Traefik; `bin/nginx/conf.d/default.conf` imposta già 300 s, mentre `bin/apache/php/custom.ini` non specifica `max_execution_time`. Il file legacy `serverless.yml` usa `httpApi` senza timeout esplicito: un gateway con limite inferiore richiede un flusso asincrono prima dell'uso su quel deployment. Non è stato modificato né distribuito alcun componente infrastrutturale.

I test usano risposte OpenAI e S3 simulate, senza consumare chiamate a pagamento. Eseguire `vendor/bin/phpunit Test` e `vendor/bin/phpstan analyse --no-progress --debug --memory-limit=1G` con il bootstrap reale.
