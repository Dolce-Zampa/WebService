# Configuratore collana per prodotto e negozio

DZ-255 estende il modulo `webserviceapi` alla versione 1.1.6. Il tipo `necklace` riutilizza la tabella `webserviceapi_configurator`, la cui chiave è `(id_product, id_shop)`, e i form prodotto moderni e compatibili. Il contratto prezzi è definito in [necklace-pricing.md](necklace-pricing.md), preparato con DZ-267.

## Configurazione nel back office

Selezionare un singolo negozio, aprire la scheda Configuratore del prodotto e scegliere **Collana con ciondoli**. Inserire il JSON di [esempio](examples/necklace-configurator.json), sostituendo immagini, catalogo e ID delle combinazioni con i dati reali del prodotto. Gli ID 101–104 nell’esempio sono segnaposto.

Il tipo viene inserito nel JSON dal form. Il configuratore si può mantenere disattivato durante la preparazione del catalogo. Il salvataggio verifica sempre la sintassi JSON. L’attivazione verifica anche lo schema completo e le combinazioni effettive del prodotto nel negozio selezionato. La funzione collana richiede PrestaShop 9+, come il contratto prezzi. L’attivazione in contesto tutti i negozi o gruppo di negozi viene rifiutata, per mantenere una scelta esplicita per negozio.

## Campi del JSON

| Campo | Contenuto |
| --- | --- |
| `type` | `necklace` |
| `charms` | Lista non vuota dei ciondoli con `id` stringa stabile e unico, `label` non vuota e `image` |
| `charms[].promotionalPriceEur` | Prezzo promozionale facoltativo per un singolo ciondolo, da 0 a 2 €, con massimo due decimali |
| `tagShapes` | Lista delle forme abilitate, con `id` e `label`. Gli ID ammessi sono `bone`, `heart`, `round` |
| `letteringTypes` | Lista dei tipi di scritta abilitati, con `id` e `label`. Gli ID ammessi sono `silver`, `print`, `gold` |
| `nameMaxLength` | Intero positivo. Se omesso, viene impostato a 20 al salvataggio e in lettura |
| `combinations` | Oggetto con esattamente le chiavi `0`, `2`, `4`, `6`, ciascuna associata a un ID combinazione intero positivo e distinto |

Le immagini possono essere URL HTTP(S) o percorsi relativi alla radice, come `/img/charms/paw.png`. URL con credenziali, protocolli differenti, percorsi relativi senza slash iniziale e indirizzi che iniziano con `//` vengono rifiutati.

Le liste di forme e scritte possono abilitare tutte le opzioni dell’esempio o un sottoinsieme non vuoto. Le etichette sono configurabili. Le scelte non aggiungono supplementi. Il nome e la scelta di forma e scritta restano obbligatori anche con zero ciondoli e vengono validati nelle API di DZ-256.

Le combinazioni devono esistere per quel prodotto e negozio e avere impatto prezzo zero. Il supplemento viene calcolato per gli ID effettivamente scelti secondo DZ-267, comprese le ripetizioni. Non usare l’impatto condiviso della combinazione per memorizzare il supplemento.

Non sono introdotti campi o tabelle di magazzino per i ciondoli. Il prezzo normale resta 2 € per ciondolo. L’omissione del campo promozionale mantiene tale prezzo, mentre `0` rende gratuito quel ciondolo. `null`, percentuali e valori con frazioni di centesimo non sono ammessi dal contratto prezzi.

## Lettura e cache

Il controller PrestaShop `product` restituisce `configurator_active` e `configurator_json` per il negozio corrente. La ricerca per slug filtra anche negozio e lingua correnti.

Nel dettaglio prodotto WebService, la configurazione attiva è esposta sotto `associations.configurator` come oggetto JSON decodificato. La lettura filtra sempre prodotto, negozio e flag attivo. Un configuratore disattivato o assente non viene esposto e non viene sostituito con quello di un altro negozio.

Impostare `PS_SHOP_ID` nell’ambiente del WebService per il negozio servito, predefinito a 1. Questo valore viene inviato anche alle richieste PrestaShop tramite `id_shop`. `PS_BASE_URL` deve corrispondere al dominio o percorso del negozio, così anche i controller nativi del modulo usano il contesto corretto. La configurazione HTTP consente lo stesso parametro per altri client. Il negozio fa parte del contesto della cache dei prodotti e delle risposte HTTP di catalogo. La versione delle chiavi prodotto passa a `v5`, così le copie precedenti alla correzione della lettura per negozio non vengono riutilizzate.

Dopo un salvataggio riuscito, il modulo richiama il webhook di invalidazione prodotto esistente anche se il salvataggio avviene direttamente tramite `saveProductConfigurator`. I normali hook del prodotto continuano a invalidare anche categorie e altre informazioni aggiornate dal form. Come per gli altri aggiornamenti prodotto, devono essere configurati URL WebService, secret e abilitazione del webhook. Un errore di validazione non scrive il JSON né invalida la cache.

## Compatibilità e distribuzione

Il JSON del configuratore colori mantiene il contenuto originale se il tipo scelto resta quello esistente. La pettorina mantiene discriminatore e validazione già presenti. Entrambi i form includono ora anche l’opzione collana.

Aggiornare i file del modulo e avviare l’upgrade alla versione 1.1.6 dal back office. L’upgrade riusa l’installazione della tabella e dei form esistenti. Non occorre popolare nuovi cataloghi globali. Distribuire anche il WebService per la lettura per negozio e il nuovo contesto della cache.

La PR di DZ-255 è basata sul branch della PR DZ-267, che introduce il calcolatore condiviso. Revisionare la differenza rispetto a quel branch. Dopo l’integrazione di DZ-267, il target di DZ-255 può essere aggiornato a `master` senza cambiare il contratto.

## Verifiche

I test coprono esempio, default e limite del nome personalizzato, immagini e promozioni non valide, ID duplicati, scelte non valide, tutte le chiavi della mappatura, combinazioni di altro prodotto/negozio o con impatto diverso da zero, salvataggi moderni e compatibili, attivazione per negozio, lettura multi-negozio e aggiornamento della cache. Sono incluse regressioni dei configuratori esistente e pettorina, dei prezzi e delle personalizzazioni carrello.

Le prove automatiche eseguono il modulo con dipendenze PrestaShop simulate e la lettura WebService con SQLite e cache di test. Non sostituiscono una prova del form in un back office installato. In staging verificare salvataggio di bozza, attivazione dopo aver creato le quattro combinazioni, passaggio tra due negozi con cataloghi distinti e aggiornamento della risposta prodotto dopo modifica o disattivazione.

L’inserimento della selezione cliente, la generazione dell’anteprima e il checkout sono nelle issue successive.
