// Búsqueda instantánea en las tablas del panel.
(function () {
  'use strict';
  document.querySelectorAll('[data-buscar]').forEach(function (input) {
    var card = input.closest('.tarjeta');
    var table = card && card.querySelector('table[data-buscable]');
    if (!table) return;
    var rows = Array.prototype.slice.call(table.tBodies[0].rows);
    var empty = document.createElement('p');
    empty.className = 'sin-resultados';
    empty.textContent = 'Nada coincide con la búsqueda.';
    empty.hidden = true;
    table.parentNode.appendChild(empty);
    var normalize = function (text) {
      return text.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    };
    input.addEventListener('input', function () {
      var q = normalize(input.value.trim());
      var shown = 0;
      rows.forEach(function (row) {
        var match = !q || normalize(row.textContent).indexOf(q) !== -1;
        row.hidden = !match;
        if (match) shown++;
      });
      empty.hidden = shown > 0;
    });
  });
})();
