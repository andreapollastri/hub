# hub.ap.it

L'hub dei prodotti e dei progetti di Andrea Pollastri: una pagina statica in italiano, pubblicata su Netlify.

Il sito è questa cartella (`website/`). Il resto del repository è la piattaforma Hub, che non la usa: vedi il [README alla radice](../README.md).

Il concept è un aeroporto: la pagina si apre su un tabellone "Partenze" a palette, dove ogni riga è un sito.
Sotto, la segnaletica porta ai terminal (l'elenco completo con le descrizioni), a "Sicurezza e dati", "Per chi", "Connettori" e "Arrivi" (chi sono e contatti).

## Struttura

- `index.html`: tutto il contenuto
- `assets/hub.css`: stile (un solo carattere, Archivo variabile, servito da questo dominio)
- `assets/hub.js`: tabellone a palette, filtri, ricerca, orologio, suono
- `assets/nojs.css`: senza JavaScript nasconde il tabellone e lascia l'elenco dei terminal
- `og.png`: immagine per le anteprime dei link (1200×630); il suo modello è in `tools/og.html`
- `favicon.svg`, `favicon.ico`, `apple-touch-icon.png`, `robots.txt`, `sitemap.xml`
- `netlify.toml`: cartella di pubblicazione e header di sicurezza

Nessun build step, nessuna dipendenza, nessuna risorsa di terze parti (niente cookie, tracker o font esterni).

## Aggiungere o modificare un prodotto

Il tabellone legge le sue righe dall'elenco dei terminal in `index.html`: basta aggiungere una voce `<a class="gate">`.

```html
<li id="esempio"><a class="gate" href="https://esempio.web.ap.it/"
       data-o="16" data-t="A" data-cod="ESM" data-serv="Cosa fa in breve" data-st="Open source"
       target="_blank" rel="noopener" aria-describedby="nt">
  <span class="g">A5</span><h3 class="n">Esempio</h3>
  <p class="d">Descrizione completa.</p>
  <span class="u">…esempio.web.ap.it</span></a></li>
```

- `id`: ancora condivisibile (`hub.ap.it/#esempio` apre la pagina sulla voce e la evidenzia)
- `target`, `rel`, `aria-describedby`: i siti si aprono in una nuova scheda, e chi usa uno screen reader viene avvisato
- `data-o`: posizione nel tabellone
- `data-t`: terminal (`A` deploy, `B` sicurezza, `C` AI, `D` dati, `E` SaaS e piattaforme, `F` altri), usato dai filtri
- `data-cod`: codice di 3 caratteri
- `data-serv`: colonna "Servizio", massimo 26 caratteri
- `data-st`: colonna "Stato", massimo 11 caratteri
- il nome (`.n`) può avere al massimo 13 caratteri

Le alette mostrano lettere senza accento, cifre e `. - / : @`.
Il tabellone riserva lo spazio per le sue righe prima di comporle: se il numero di voci cambia, aggiorna `--n` in `.rows` dentro `assets/hub.css`.

### Voci senza sito (in progress)

Per un progetto che non ha ancora un sito usa un `<div>` al posto del link e l'etichetta di stato al posto dell'indirizzo:

```html
<li id="esempio"><div class="gate" data-o="16" data-t="E" data-cod="ESM" data-serv="Cosa fa in breve" data-st="In progress">
  <span class="g">E4</span><h3 class="n">Esempio</h3>
  <p class="d">Descrizione.</p>
  <span class="u wip">In progress</span></div></li>
```

Sul tabellone la riga compare con lo stato in giallo e non è cliccabile. Quando il sito è online, trasforma il `<div>` in un link come nell'esempio sopra.

Ricordati anche dei dati strutturati (solo per le voci che hanno un sito): aggiungi la voce all'elenco `ItemList` nel blocco JSON-LD in testa a `index.html` e aggiorna `numberOfItems`.

## SEO e anteprime dei link

- In `<head>`: titolo, description, Open Graph e Twitter Card, più un blocco JSON-LD con `WebSite`, `CollectionPage`, `Person` e l'elenco dei progetti.
- Se cambi il titolo della pagina, aggiorna anche `tools/og.html` e rigenera `og.png` (da questa cartella):

```bash
python3 -m http.server 8080
npx playwright screenshot --viewport-size=1200,630 http://localhost:8080/tools/og.html og.png
```

- Quando modifichi i contenuti, aggiorna `lastmod` in `sitemap.xml`.

## Deploy

Collega il repo a Netlify senza comando di build, con **Base directory** `website` (nelle impostazioni di build del sito): la cartella di pubblicazione e gli header arrivano dal `netlify.toml` di questa cartella. Poi aggiungi il dominio personalizzato `hub.ap.it`.

Senza quella Base directory Netlify leggerebbe il `netlify.toml` alla radice del repository, che è della documentazione della piattaforma (hub.web.ap.it), e pubblicherebbe quella.

Netlify pubblica solo quando cambia qualcosa in `website/`, non a ogni commit della piattaforma.

## Anteprima in locale

Da questa cartella:

```bash
python3 -m http.server 8080
```

## Crediti

Carattere: [Archivo](https://github.com/Omnibus-Type/Archivo) di Omnibus-Type, licenza SIL Open Font License 1.1.
