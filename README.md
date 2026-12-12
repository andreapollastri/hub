# hub.ap.it

L'hub dei prodotti e dei progetti di Andrea Pollastri: una pagina statica in italiano, pubblicata su Netlify.

Il concept è un aeroporto: la pagina si apre su un tabellone "Partenze" a palette, dove ogni riga è un sito.
Sotto, la segnaletica porta ai terminal (l'elenco completo con le descrizioni), a "Sicurezza e dati", "Per chi", "Connettori" e "Arrivi" (chi sono e contatti).

## Struttura

- `index.html`: tutto il contenuto
- `assets/hub.css`: stile (un solo carattere, Archivo variabile, servito da questo dominio)
- `assets/hub.js`: tabellone a palette, filtri, ricerca, orologio, suono
- `assets/nojs.css`: senza JavaScript nasconde il tabellone e lascia l'elenco dei terminal
- `og.png`, `favicon.svg`, `robots.txt`, `sitemap.xml`
- `netlify.toml`: cartella di pubblicazione e header di sicurezza

Nessun build step, nessuna dipendenza, nessuna risorsa di terze parti (niente cookie, tracker o font esterni).

## Aggiungere o modificare un prodotto

Il tabellone legge le sue righe dall'elenco dei terminal in `index.html`: basta aggiungere una voce `<a class="gate">`.

```html
<li><a class="gate" href="https://esempio.web.ap.it/"
       data-o="16" data-t="A" data-cod="ESM" data-serv="Cosa fa in breve" data-st="Open source">
  <span class="g">A5</span><span class="n">Esempio</span>
  <span class="d">Descrizione completa.</span>
  <span class="u">…esempio.web.ap.it</span></a></li>
```

- `data-o`: posizione nel tabellone
- `data-t`: terminal (`A` deploy, `B` sicurezza, `C` AI, `D` dati, `E` altri), usato dai filtri
- `data-cod`: codice di 3 caratteri
- `data-serv`: colonna "Servizio", massimo 26 caratteri
- `data-st`: colonna "Stato", massimo 11 caratteri
- il nome (`.n`) può avere al massimo 13 caratteri

Le alette mostrano lettere senza accento, cifre e `. - / : @`.
Il tabellone ha un'altezza minima calcolata su 15 righe: se il numero cambia, aggiorna il `15` in `.rows` dentro `assets/hub.css`.

## Deploy

Collega il repo a Netlify senza comando di build (publish directory: `.`), poi aggiungi il dominio personalizzato `hub.ap.it`.

## Anteprima in locale

```bash
python3 -m http.server 8080
```

## Crediti

Carattere: [Archivo](https://github.com/Omnibus-Type/Archivo) di Omnibus-Type, licenza SIL Open Font License 1.1.
