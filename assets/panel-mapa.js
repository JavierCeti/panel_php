// Explorador de rutas del panel: Leaflet + OpenStreetMap, rutas por calle con
// OSRM (si no responde, línea recta punteada). Se elige un viaje en la lista,
// tocando su línea o con «Ver» en la tabla; se resalta y se muestra su ficha.
(function () {
  'use strict';
  var box = document.getElementById('mapa');
  var source = document.getElementById('mapa-datos');
  var list = document.getElementById('mapa-lista');
  var detail = document.getElementById('mapa-detalle');
  if (!box || !source || !list || !detail || !window.L) return;

  var rides = JSON.parse(source.textContent);
  var colors = { ACTIVO: '#4f46e5', LLENO: '#d97706', PASADO: '#94a3b8', CANCELADO: '#dc2626' };
  var labels = { ACTIVO: 'Activo', LLENO: 'Lleno', PASADO: 'Ya salió', CANCELADO: 'Cancelado' };
  var selected = null;
  var HIGHLIGHT = '#e3176a';

  // Canvas con tolerancia: las líneas se pueden tocar aunque no se le atine exacto.
  var map = L.map(box, { scrollWheelZoom: false, renderer: L.canvas({ padding: 0.5, tolerance: 10 }) });
  // Borde blanco de la ruta elegida, para que resalte sobre el mapa.
  var casing = L.polyline([], { color: '#fff', weight: 12, opacity: 0.95, interactive: false });
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; colaboradores de <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
  }).addTo(map);
  map.on('click', function () { map.scrollWheelZoom.enable(); });

  // Todo el texto viene de usuarios: se arma con nodos, nunca con innerHTML.
  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }
  function seats(n) { return n === 1 ? '1 lugar libre' : n + ' lugares libres'; }
  function plain(text) { return text.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }

  var all = L.latLngBounds([]);
  rides.forEach(function (ride) {
    ride.color = colors[ride.state] || '#4f46e5';
    ride.line = L.polyline([ride.from, ride.to], { color: ride.color, weight: 4, opacity: 0.75, dashArray: '6 8' }).addTo(map);
    ride.start = L.circleMarker(ride.from, { radius: 5, color: '#fff', weight: 2, fillColor: ride.color, fillOpacity: 1 }).addTo(map);
    ride.end = L.circleMarker(ride.to, { radius: 5, color: ride.color, weight: 3, fillColor: '#fff', fillOpacity: 1 }).addTo(map);
    ride.line.bindTooltip(ride.origin + ' → ' + ride.destination, { sticky: true, direction: 'top', opacity: 0.95 });
    [ride.line, ride.start, ride.end].forEach(function (layer) {
      layer.on('click', function (ev) { L.DomEvent.stopPropagation(ev); select(selected === ride ? null : ride); });
      layer.on('mouseover', function () { if (selected !== ride) ride.line.setStyle({ weight: 7 }); });
      layer.on('mouseout', function () { if (selected !== ride) ride.line.setStyle({ weight: 4 }); });
    });
    all.extend(ride.from).extend(ride.to);
  });

  function fitAll() { map.fitBounds(all, { padding: [28, 28], maxZoom: 15 }); }
  // Con la ficha abierta (a la derecha en pantallas anchas) se deja su espacio.
  function fitRide(ride) {
    var wide = window.matchMedia('(min-width: 901px)').matches;
    map.fitBounds(ride.line.getBounds().extend(ride.from).extend(ride.to), {
      paddingTopLeft: [40, 40], paddingBottomRight: [wide ? 330 : 40, 40], maxZoom: 16
    });
  }
  fitAll();

  // ── Lista ──────────────────────────────────────────
  rides.forEach(function (ride) {
    var item = el('li');
    var button = el('button', 'viaje-item');
    button.type = 'button';
    var dot = el('i', 'punto ' + ride.state.toLowerCase());
    var text = el('span', 'viaje-txt');
    text.appendChild(el('strong', null, ride.origin + ' → ' + ride.destination));
    text.appendChild(el('small', null, ride.driver + ' · ' + ride.when));
    button.appendChild(dot);
    button.appendChild(text);
    if (ride.pending) {
      var badge = el('b', 'pend', String(ride.pending));
      badge.title = 'Solicitudes pendientes';
      button.appendChild(badge);
    }
    button.addEventListener('click', function () { select(selected === ride ? null : ride); });
    item.appendChild(button);
    ride.item = item;
    ride.search = plain(ride.origin + ' ' + ride.destination + ' ' + ride.driver);
    list.appendChild(item);
  });
  var filter = document.querySelector('[data-buscar-viaje]');
  if (filter) {
    filter.addEventListener('input', function () {
      var q = plain(filter.value.trim());
      rides.forEach(function (ride) { ride.item.hidden = q !== '' && ride.search.indexOf(q) === -1; });
    });
  }

  // ── Selección ──────────────────────────────────────
  function select(ride) {
    selected = ride;
    rides.forEach(function (r) {
      var isIt = r === ride;
      var on = !ride || isIt;
      var color = isIt ? HIGHLIGHT : r.color;
      r.line.setStyle({ color: color, opacity: ride ? (isIt ? 1 : 0.1) : 0.75, weight: isIt ? 7 : 4 });
      r.start.setStyle({ fillColor: color, opacity: on ? 1 : 0.12, fillOpacity: on ? 1 : 0.12 }).setRadius(isIt ? 9 : 5);
      r.end.setStyle({ color: color, opacity: on ? 1 : 0.12, fillOpacity: on ? 1 : 0.12 }).setRadius(isIt ? 9 : 5);
      r.item.classList.toggle('activo', isIt);
    });
    if (!ride) {
      map.removeLayer(casing);
      detail.hidden = true;
      fitAll();
      return;
    }
    casing.setLatLngs(ride.line.getLatLngs()).addTo(map);
    casing.bringToFront();
    ride.line.bringToFront();
    ride.start.bringToFront();
    ride.end.bringToFront();
    fitRide(ride);
    var top = ride.item.offsetTop - list.offsetTop;
    if (top < list.scrollTop || top > list.scrollTop + list.clientHeight - 40) list.scrollTop = top - 8;
    showDetail(ride);
  }

  function showDetail(ride) {
    detail.textContent = '';
    var head = el('div', 'detalle-cab');
    var title = el('div', 'detalle-ruta');
    title.appendChild(el('strong', null, ride.origin));
    title.appendChild(el('span', 'detalle-flecha', '↓'));
    title.appendChild(el('strong', null, ride.destination));
    var close = el('button', 'icono-btn', '×');
    close.type = 'button';
    close.title = 'Ver todos';
    close.setAttribute('aria-label', 'Cerrar y ver todos');
    close.addEventListener('click', function () { select(null); });
    head.appendChild(title);
    head.appendChild(close);
    detail.appendChild(head);

    var state = el('span', 'estado ' + ride.state.toLowerCase());
    state.appendChild(el('i'));
    state.appendChild(document.createTextNode(labels[ride.state] || ride.state));
    detail.appendChild(state);

    var rows = [
      ['Conductor', ride.driver + (ride.major ? ' · ' + ride.major : '')],
      ['Salida', ride.when + (ride.repeats ? ' (se repite)' : '')],
      ['Recorrido', ride.distance || 'calculando…'],
      ['Lugares', seats(ride.seats)],
      ['Solicitudes', ride.requests + (ride.pending ? ' · ' + ride.pending + ' pendiente' + (ride.pending === 1 ? '' : 's') : '')],
      ['Pasajeros', ride.passengers.length ? ride.passengers.join(', ') : 'Ninguno aún']
    ];
    var dl = el('dl');
    rows.forEach(function (row) {
      dl.appendChild(el('dt', null, row[0]));
      var dd = el('dd', null, row[1]);
      if (row[0] === 'Recorrido') ride.distanceNode = dd;
      dl.appendChild(dd);
    });
    detail.appendChild(dl);
    detail.hidden = false;
  }

  // Botones «Ver» de la tabla de viajes.
  var byId = {};
  rides.forEach(function (ride) { byId[ride.id] = ride; });
  document.querySelectorAll('[data-ver-viaje]').forEach(function (button) {
    var ride = byId[button.getAttribute('data-ver-viaje')];
    if (!ride) { button.hidden = true; return; }
    button.addEventListener('click', function () {
      select(ride);
      box.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
  });

  // ── Rutas por calle (una a la vez: OSRM público limita peticiones) ─────
  var queue = Promise.resolve();
  rides.forEach(function (ride) {
    queue = queue.then(function () { return road(ride); }).then(function (route) {
      if (!route) {
        ride.distance = 'sin ruta por calle (línea recta)';
      } else {
        ride.line.setLatLngs(route.points).setStyle({ dashArray: null });
        ride.distance = (route.meters / 1000).toFixed(1) + ' km · ~' + Math.max(1, Math.round(route.seconds / 60)) + ' min en auto';
      }
      if (ride.distanceNode) ride.distanceNode.textContent = ride.distance;
      if (selected === ride) {
        casing.setLatLngs(route ? route.points : [ride.from, ride.to]);
        fitRide(ride);
      }
    });
  });

  function road(ride) {
    var key = 'ruta2:' + ride.from.join(',') + ';' + ride.to.join(',');
    try {
      var cached = sessionStorage.getItem(key);
      if (cached) return Promise.resolve(JSON.parse(cached));
    } catch (e) { /* sin almacenamiento */ }
    var url = 'https://router.project-osrm.org/route/v1/driving/' +
      ride.from[1] + ',' + ride.from[0] + ';' + ride.to[1] + ',' + ride.to[0] +
      '?overview=full&geometries=geojson';
    return fetch(url).then(function (r) { return r.ok ? r.json() : null; }).then(function (data) {
      var route = data && data.routes && data.routes[0];
      if (!route) return null;
      var result = {
        points: route.geometry.coordinates.map(function (c) { return [c[1], c[0]]; }),
        meters: route.distance,
        seconds: route.duration
      };
      try { sessionStorage.setItem(key, JSON.stringify(result)); } catch (e) { /* lleno */ }
      return result;
    }).catch(function () { return null; });
  }
})();
