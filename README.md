# hub.ap.it

L'hub di tutti i progetti e prodotti di Andrea Pollastri: un sito statico in italiano, pubblicato su Netlify.

## Struttura

- `index.html`: tutta la pagina (HTML, CSS e JS inline, nessun build step)
- `favicon.svg`, `robots.txt`, `sitemap.xml`
- `netlify.toml`: cartella di pubblicazione e header di sicurezza (CSP, HSTS, ecc.)

## Aggiungere o modificare un prodotto

Le card dei prodotti sono generate dall'array `P` nello script in fondo a `index.html`:
nome, URL, categoria (`infra`, `sec`, `ai`, `data`), colore, icona, tagline e descrizione.
Cipi ha una sezione dedicata in evidenza; 127001.it, misterdev.it e cernusco.city stanno nella sezione "Altri progetti".

## Deploy

Collega il repo a Netlify senza comando di build (publish directory: `.`), poi aggiungi il dominio personalizzato `hub.ap.it`.

## Anteprima in locale

```bash
python3 -m http.server 8080
```
