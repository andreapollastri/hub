/* Compone le alette statiche dell'immagine Open Graph. */
document.querySelectorAll('.og-board .row').forEach(row => {
  [['cod', 3], ['name', 13], ['serv', 26]].forEach(([key, len]) => {
    const fld = document.createElement('span');
    const text = (row.dataset[key] || '').toUpperCase();
    fld.className = 'fld f-' + key;
    for (let i = 0; i < len; i++) {
      const c = document.createElement('span');
      const b = document.createElement('b');
      c.className = 'c';
      b.textContent = (text[i] || '').trim();
      c.appendChild(b);
      fld.appendChild(c);
    }
    row.appendChild(fld);
  });
});
