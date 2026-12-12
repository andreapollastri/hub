# hub.ap.it

L'hub dei prodotti e dei progetti di Andrea Pollastri: una pagina statica in italiano, pubblicata su Netlify.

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
- `data-t`: terminal (`A` deploy, `B` sicurezza, `C` AI, `D` dati, `E` altri), usato dai filtri
- `data-cod`: codice di 3 caratteri
- `data-serv`: colonna "Servizio", massimo 26 caratteri
- `data-st`: colonna "Stato", massimo 11 caratteri
- il nome (`.n`) può avere al massimo 13 caratteri

Le alette mostrano lettere senza accento, cifre e `. - / : @`.
Il tabellone ha un'altezza minima calcolata su 15 righe: se il numero cambia, aggiorna il `15` in `.rows` dentro `assets/hub.css`.

Ricordati anche dei dati strutturati: aggiungi la voce all'elenco `ItemList` nel blocco JSON-LD in testa a `index.html` e aggiorna `numberOfItems`.

## SEO e anteprime dei link

- In `<head>`: titolo, description, Open Graph e Twitter Card, più un blocco JSON-LD con `WebSite`, `CollectionPage`, `Person` e l'elenco dei progetti.
- Se cambi il titolo della pagina, aggiorna anche `tools/og.html` e rigenera `og.png`:

```bash
python3 -m http.server 8080
npx playwright screenshot --viewport-size=1200,630 http://localhost:8080/tools/og.html og.png
```

- Quando modifichi i contenuti, aggiorna `lastmod` in `sitemap.xml`.

## Deploy

Collega il repo a Netlify senza comando di build (publish directory: `.`), poi aggiungi il dominio personalizzato `hub.ap.it`.

## Anteprima in locale

```bash
python3 -m http.server 8080
```

## Crediti

Carattere: [Archivo](https://github.com/Omnibus-Type/Archivo) di Omnibus-Type, licenza SIL Open Font License 1.1.
