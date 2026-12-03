// Mapa de viajes del panel: Leaflet + OpenStreetMap, rutas por calle con OSRM
// (si OSRM no responde, se dibuja una línea recta punteada).
(function () {
  'use strict';
  var box = document.getElementById('mapa');
  var source = document.getElementById('mapa-datos');
  if (!box || !source || !window.L) return;

  var rides = JSON.parse(source.textContent);
  var colors = { ACTIVO: '#2e7d32', LLENO: '#e65100', PASADO: '#7a7f99', CANCELADO: '#c62828' };
  var labels = { ACTIVO: 'Activo', LLENO: 'Lleno', PASADO: 'Ya salió', CANCELADO: 'Cancelado' };

  var map = L.map(box, { scrollWheelZoom: false });
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; colaboradores de <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
  }).addTo(map);
  map.on('click', function () { map.scrollWheelZoom.enable(); });

  // El texto viene de usuarios: se arma con nodos, nunca con innerHTML.
  function popup(ride) {
    var root = document.createElement('div');
    var title = document.createElement('strong');
    title.textContent = ride.origin + ' → ' + ride.destination;
    root.appendChild(title);
    [ride.driver, ride.when, (ride.seats === 1 ? '1 lugar libre' : ride.seats + ' lugares libres') + ' · ' + (labels[ride.state] || ride.state)].forEach(function (text) {
      root.appendChild(document.createElement('br'));
      root.appendChild(document.createTextNode(text));
    });
    return root;
  }

  var bounds = L.latLngBounds([]);
  // Una ruta a la vez: el servidor público de OSRM limita las peticiones.
  var queue = Promise.resolve();
  rides.forEach(function (ride) {
    var color = colors[ride.state] || '#3f51b5';
    var line = L.polyline([ride.from, ride.to], { color: color, weight: 4, opacity: 0.8, dashArray: '6 8' })
      .bindPopup(popup(ride)).addTo(map);
    L.circleMarker(ride.from, { radius: 6, color: '#fff', weight: 2, fillColor: color, fillOpacity: 1 })
      .bindPopup(popup(ride)).addTo(map);
    L.circleMarker(ride.to, { radius: 6, color: color, weight: 3, fillColor: '#fff', fillOpacity: 1 })
      .bindPopup(popup(ride)).addTo(map);
    bounds.extend(ride.from).extend(ride.to);
    queue = queue.then(function () { return road(ride); }).then(function (points) {
      if (points) line.setLatLngs(points).setStyle({ dashArray: null });
    });
  });
  map.fitBounds(bounds, { padding: [24, 24], maxZoom: 15 });

  function road(ride) {
    var key = 'ruta:' + ride.from.join(',') + ';' + ride.to.join(',');
    try {
      var cached = sessionStorage.getItem(key);
      if (cached) return Promise.resolve(JSON.parse(cached));
    } catch (e) { /* sin almacenamiento */ }
    var url = 'https://router.project-osrm.org/route/v1/driving/' +
      ride.from[1] + ',' + ride.from[0] + ';' + ride.to[1] + ',' + ride.to[0] +
      '?overview=full&geometries=geojson';
    return fetch(url).then(function (r) { return r.ok ? r.json() : null; }).then(function (data) {
      var coords = data && data.routes && data.routes[0] && data.routes[0].geometry.coordinates;
      if (!coords) return null;
      var points = coords.map(function (c) { return [c[1], c[0]]; });
      try { sessionStorage.setItem(key, JSON.stringify(points)); } catch (e) { /* lleno */ }
      return points;
    }).catch(function () { return null; });
  }
})();
