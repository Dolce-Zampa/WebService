# Preventivo pettorina ad H (DZ-241)

Il preventivo usa la configurazione attiva del prodotto nel negozio PrestaShop. Impostare `unit: "cm"`, i limiti `min`, `max` e `step` per le quattro misure, i colori e `guideImageUrl`. Impostare `pricing.biothaneWidthMm` a `16` o `25` per ciascun prodotto. Al cliente si mostrano larghezza, colore e misure. La larghezza viene letta dal prodotto.

## Tariffario DZ-238

Somma in centimetri = collo (`neck`) + dorso (`length`) + torace (`torso`) + petto (`chest`). Si prende la prima fascia con un limite maggiore o uguale alla somma.

| Somma | Fascia | Biothane 16 mm | Biothane 25 mm |
| --- | --- | ---: | ---: |
| Fino a 120 cm | XS/S | 65 € | 73 € |
| Oltre 120 e fino a 190 cm | M/L | 74 € | 82 € |
| Oltre 190 e fino a 260 cm | XL/XXL | 81 € | 93 € |

Per l’esempio dell’artigiano, 64 + 15 + 80 + 19 = 178 cm. Il risultato è M/L a 74 € oppure 82 € secondo la larghezza del prodotto. Sopra 260 cm il server risponde `422 harness_outside_tariff`. La tariffa usa importi netti in EUR. PrestaShop calcola l’IVA a partire dal contesto fiscale del carrello, secondo DZ-239. Il primo rilascio usa il checkout EUR.

## API e durata del preventivo

`POST /api/products/{id_product}/harness-quote` riceve `color` e `measurements`, con `neck`, `length`, `torso` e `chest` come numeri JSON. Gli estremi configurati sono inclusivi e gli incrementi partono dal minimo. Il WebService inoltra la richiesta al controller autenticato `harnessquote` del modulo. La risposta `data.quote` contiene prodotto, misure, colore, unità, somma, fascia, larghezza, importo in euro, `currency`, note e `token` con `expiresAt`. L’endpoint usa `Cache-Control: no-store`.

Il riferimento del preventivo dura 15 minuti. Il modulo verifica firma, scadenza, prodotto, negozio, configurazione, misure e importo ricalcolato all’aggiunta. Il carrello accetta `harness: { color, measurements, quoteToken }`. Il modulo genera le note da questi dati verificati. Dopo l’aggiunta il preventivo accettato è conservato sulla personalizzazione nativa e il suo prezzo rimane associato alla riga. Una nuova configurazione deve partire da un nuovo preventivo. I campi prezzo e note del browser non determinano l’importo o le note della pettorina.

Il prezzo nativo è applicato per `id_customization` e l’ordine conserva una copia della configurazione. Il checkout usa prezzo e totale nativi, inclusa l’IVA. La conferma confronta identità, impronta delle scelte e importi con lo snapshot del pagamento. Le note usano il formato `Pettorina su misura — Colore: #fff; Collo: 64 cm; Torace: 80 cm; Petto: 19 cm; Dorso: 15 cm; Biothane: 25 mm; Fascia: M/L`.

## Configurazione e collaudo

La vendita richiede PrestaShop 9, modulo webserviceapi 1.1.10 con upgrade completato e WebService e frontend aggiornati. Configurare e ricontrollare la cache della scheda dei prodotti abilitati. La guida va pubblicata e referenziata in `guideImageUrl`. Per il primo rilascio scegliere i prodotti, i colori e i limiti effettivi per ciascuna misura. I prodotti con combinazioni native richiedono un contratto aggiuntivo per identificare la combinazione. Anche eventuali soglie per singole taglie richiedono specifiche aggiuntive.

PrestaShop può disattivare la personalizzazione nativa se viene eliminato l’ultimo campo di personalizzazione del negozio. In questo caso il preventivo resta indisponibile. Salvare nuovamente la configurazione della pettorina attiva per riabilitare la funzione.

Prima di abilitare i primi prodotti, provare in staging le soglie 120, 190 e 260 cm, il rifiuto oltre 260, due personalizzazioni distinte dello stesso prodotto, variazioni di quantità, rimozione, IVA e un buono sconto PrestaShop. Verificare che gli importi in checkout, Stripe e ordine coincidano con il carrello e che larghezza e misure siano leggibili in back office. Riconciliare i carrelli già aperti per i prodotti scelti.
