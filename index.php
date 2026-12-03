<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

$apk = config()['apk'] ?? [];
$file = basename((string) ($apk['file'] ?? ''));
$available = $file !== '' && is_file(__DIR__ . '/apk/' . $file);
$sizeMb = $available ? round(filesize(__DIR__ . '/apk/' . $file) / 1048576, 1) : null;
$version = (string) ($apk['version'] ?? '');
$sha = (string) ($apk['sha256'] ?? '');
$downloadUrl = $available ? 'apk/' . rawurlencode($file) : null;

/** Botón principal de descarga (o aviso si aún no hay APK). */
function download_button(?string $url, string $version, ?float $sizeMb, string $extraClass = ''): string
{
    if ($url === null) {
        return '<span class="boton boton-grande deshabilitado ' . e($extraClass) . '" aria-disabled="true">Muy pronto en Android</span>';
    }
    $meta = trim(($version !== '' ? 'v' . $version : '') . ($sizeMb !== null ? ' · ' . $sizeMb . ' MB' : ''));
    return '<a class="boton boton-grande ' . e($extraClass) . '" href="' . e($url) . '" download>'
        . '<svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22"><path fill="currentColor" d="M17.6 9.48l1.84-3.18a.38.38 0 00-.66-.38l-1.86 3.22a11.5 11.5 0 00-9.84 0L5.22 5.92a.38.38 0 00-.66.38L6.4 9.48A10.8 10.8 0 001 18h22a10.8 10.8 0 00-5.4-8.52zM7 15.25a1.25 1.25 0 110-2.5 1.25 1.25 0 010 2.5zm10 0a1.25 1.25 0 110-2.5 1.25 1.25 0 010 2.5z"/></svg>'
        . '<span>Descargar para Android<small>' . e($meta) . '</small></span></a>';
}
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>CURides · Comparte el camino a la uni</title>
<meta name="description" content="CURides conecta a estudiantes de la UdeG que van al mismo campus a la misma hora. Compara horarios, ve la ruta y el punto de encuentro, y coordínense por chat.">
<meta name="theme-color" content="#163c74">
<meta property="og:title" content="CURides · Comparte el camino a la uni">
<meta property="og:description" content="Encuentra con quién viajar a tu centro universitario según tu horario. Piloto para Android.">
<meta property="og:image" content="https://curides.site/assets/apple-touch-icon.png">
<meta property="og:type" content="website">
<link rel="icon" type="image/png" href="assets/favicon.png">
<link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
<link rel="stylesheet" href="assets/landing.css">
</head>
<body>

<header class="barra-sitio">
  <a class="marca" href="#inicio" aria-label="CURides, inicio">
    <span class="logo-tile"><img src="assets/logo.png" alt="" width="32" height="32"></span>
    <span>CURides</span>
  </a>
  <nav aria-label="Secciones">
    <a href="#funciones">Funciones</a>
    <a href="#como-funciona">Cómo funciona</a>
    <a href="#preguntas">Preguntas</a>
  </nav>
  <a class="boton boton-chico" href="#descargar">Descargar</a>
</header>

<main id="inicio">

  <!-- ── Hero ─────────────────────────────────────────────── -->
  <section class="hero">
    <div class="hero-texto">
      <p class="etiqueta">Piloto 2026 · Comunidad UdeG</p>
      <h1>Comparte el camino a&nbsp;la&nbsp;uni.</h1>
      <p class="lead">CURides conecta a estudiantes que van al mismo campus a la misma hora. Encuentra con quién viajar según tu horario, mira la ruta antes de pedir y coordínense por chat.</p>
      <div class="acciones">
        <?= download_button($downloadUrl, $version, $sizeMb) ?>
        <a class="boton boton-secundario" href="#como-funciona">Cómo funciona</a>
      </div>
      <ul class="sellos" aria-label="Datos clave">
        <li>Gratis durante el piloto</li>
        <li>Solo con correo universitario</li>
        <li>Sin rastreo GPS</li>
      </ul>
    </div>

    <div class="hero-visual" aria-hidden="true">
      <div class="telefono">
        <div class="pantalla">
          <div class="app-barra"><b>CURides</b><span class="pastilla">10/10</span></div>
          <div class="tarjeta-viaje">
            <div class="foto"><span>AL</span></div>
            <div class="tv-cuerpo">
              <div class="tv-nombre">Ana · Ing. Computación <span class="verificado">✔</span></div>
              <div class="chips">
                <span class="chip">mar · 14:00</span>
                <span class="chip">3 lugares</span>
                <span class="chip chip-match">Horario 100%</span>
              </div>
              <div class="ruta">
                <span class="punto origen"></span><span>CUCEI, puerta principal</span>
                <span class="linea"></span><span></span>
                <span class="punto destino"></span><span>Centro Histórico</span>
              </div>
            </div>
          </div>
          <div class="botones-swipe"><span class="no">✕</span><span class="si">♥</span></div>
        </div>
      </div>
      <div class="flotante flotante-1"><b>Match</b> con 3 personas de tu horario</div>
      <div class="flotante flotante-2">Punto de encuentro a <b>4 min</b> caminando</div>
    </div>
  </section>

  <!-- ── Funciones ────────────────────────────────────────── -->
  <section id="funciones" class="seccion">
    <h2>Todo lo que necesitas para no viajar solo</h2>
    <p class="sub">Pensado para trayectos de todos los días entre tu casa y tu centro universitario.</p>
    <div class="rejilla">
      <article class="funcion">
        <div class="icono" aria-hidden="true">📅</div>
        <h3>Tu horario hace match</h3>
        <p>Importa el PDF de tu horario del SIIAU en segundos. Te mostramos qué tan compatible eres con cada conductor según la hora en que entras y sales.</p>
      </article>
      <article class="funcion">
        <div class="icono" aria-hidden="true">📍</div>
        <h3>Punto de encuentro sugerido</h3>
        <p>Marca dónde vas a estar y te decimos en qué punto de la ruta subirte, cuánto caminar y a qué hora pasa el auto.</p>
      </article>
      <article class="funcion">
        <div class="icono" aria-hidden="true">🗺️</div>
        <h3>Mira la ruta antes de pedir</h3>
        <p>Mapa con el recorrido, las calles por donde pasa y una simulación del trayecto para que sepas exactamente a dónde vas.</p>
      </article>
      <article class="funcion">
        <div class="icono" aria-hidden="true">🎓</div>
        <h3>Solo comunidad universitaria</h3>
        <p>El registro pide tu correo institucional de la UdeG. Después de cada viaje hay reseñas y, si algo sale mal, puedes reportarlo.</p>
      </article>
      <article class="funcion">
        <div class="icono" aria-hidden="true">💬</div>
        <h3>Chat después del match</h3>
        <p>Cuando el conductor acepta, se abre un chat para ponerse de acuerdo sin compartir su número de teléfono.</p>
      </article>
      <article class="funcion">
        <div class="icono" aria-hidden="true">🔒</div>
        <h3>Tu privacidad primero</h3>
        <p>No rastreamos tu ubicación en tiempo real. De tu horario solo se usan días y horas, y puedes ocultarlo cuando quieras.</p>
      </article>
    </div>
  </section>

  <!-- ── Cómo funciona ────────────────────────────────────── -->
  <section id="como-funciona" class="seccion seccion-alterna">
    <h2>Así de fácil</h2>
    <ol class="pasos">
      <li>
        <span class="numero">1</span>
        <h3>Crea tu cuenta</h3>
        <p>Descarga la app y regístrate con tu correo <b>@alumnos.udg.mx</b> o <b>@academicos.udg.mx</b>.</p>
      </li>
      <li>
        <span class="numero">2</span>
        <h3>Agrega tu horario o tu viaje</h3>
        <p>Si buscas raite, importa tu horario. Si tienes auto, publica tu trayecto con lugares disponibles.</p>
      </li>
      <li>
        <span class="numero">3</span>
        <h3>Desliza, pide y coordina</h3>
        <p>Desliza a la derecha para solicitar. Si te aceptan, se abre el chat y quedan en el punto de encuentro.</p>
      </li>
    </ol>

    <div class="vitrina" aria-hidden="true">
      <div class="mini mini-mapa">
        <svg viewBox="0 0 320 220" role="presentation">
          <rect width="320" height="220" fill="var(--mapa-fondo)"/>
          <g stroke="var(--mapa-calle)" stroke-width="10" stroke-linecap="round" fill="none">
            <path d="M-10 60 H330"/><path d="M-10 150 H330"/><path d="M70 -10 V230"/><path d="M210 -10 V230"/>
            <path d="M-10 210 L330 20" stroke-width="7"/>
          </g>
          <path d="M40 190 L120 150 L210 150 L210 60 L280 40" stroke="#3f51b5" stroke-width="7" fill="none" stroke-linecap="round" stroke-linejoin="round"/>
          <path d="M160 100 L190 150" stroke="#e3176a" stroke-width="4" stroke-dasharray="7 6" fill="none"/>
          <circle cx="40" cy="190" r="9" fill="#2e7d32" stroke="#fff" stroke-width="3"/>
          <circle cx="280" cy="40" r="9" fill="#c62828" stroke="#fff" stroke-width="3"/>
          <circle cx="160" cy="100" r="9" fill="#1e63c6" stroke="#fff" stroke-width="3"/>
          <circle cx="190" cy="150" r="10" fill="#e3176a" stroke="#fff" stroke-width="3"/>
        </svg>
        <div class="leyenda"><b>Punto de encuentro sugerido</b><br>A 320 m de ti · el auto pasa a las 7:04</div>
      </div>
      <div class="mini mini-horario">
        <div class="mh-titulo">Horario <span class="porcentaje">85%</span></div>
        <ul>
          <li><span>Lun</span><i style="--d:.95"></i></li>
          <li><span>Mar</span><i style="--d:.8"></i></li>
          <li><span>Mié</span><i style="--d:.95"></i></li>
          <li><span>Jue</span><i style="--d:.7"></i></li>
          <li><span>Vie</span><i style="--d:.85"></i></li>
        </ul>
        <div class="leyenda">Entran y salen a horas parecidas casi toda la semana.</div>
      </div>
    </div>
  </section>

  <!-- ── Descargar ────────────────────────────────────────── -->
  <section id="descargar" class="seccion">
    <div class="descarga">
      <div>
        <h2>Descárgala para Android</h2>
        <p class="sub">Versión piloto. Instálala directo desde este sitio.</p>
        <?= download_button($downloadUrl, $version, $sizeMb) ?>
        <ol class="instalar">
          <li>Abre el archivo descargado y permite la instalación desde tu navegador cuando Android lo pida.</li>
          <li>Si aparece el aviso de <em>desarrollador no verificado</em>, elige permitir: es una versión de prueba firmada por el equipo.</li>
          <li>Al terminar, desactiva de nuevo <em>Instalar apps desconocidas</em> para tu navegador en Ajustes.</li>
        </ol>
        <?php if ($available && $sha !== ''): ?>
          <details class="verificar">
            <summary>Verificar el archivo (SHA-256)</summary>
            <code><?= e($sha) ?></code>
          </details>
        <?php endif; ?>
      </div>
      <div class="qr">
        <img src="assets/qr.png" alt="Código QR para abrir curides.site en tu celular" width="180" height="180">
        <p>¿Estás en la computadora? Escanéalo con tu celular.</p>
      </div>
    </div>
  </section>

  <!-- ── Preguntas ────────────────────────────────────────── -->
  <section id="preguntas" class="seccion seccion-alterna">
    <h2>Preguntas frecuentes</h2>
    <div class="faq">
      <details>
        <summary>¿Cuánto cuesta?</summary>
        <p>La app es gratuita durante el piloto. CURides no cobra por los viajes: si quieren cooperar para la gasolina, lo acuerdan entre ustedes.</p>
      </details>
      <details>
        <summary>¿Hay versión para iPhone?</summary>
        <p>Por ahora solo para Android.</p>
      </details>
      <details>
        <summary>¿Es seguro?</summary>
        <p>Solo pueden entrar personas con correo universitario, hay reseñas después de cada viaje y puedes reportar cualquier problema. Aun así, confirma la identidad de la otra persona, quedan en lugares públicos y nunca compartas tu domicilio en las notas o el chat. CURides no es un servicio de emergencias.</p>
      </details>
      <details>
        <summary>¿Quién puede ver mi horario?</summary>
        <p>Otras personas con cuenta en CURides ven los días y las horas en que entras y sales, nunca materias ni salones. Puedes ocultarlo en cualquier momento desde tu perfil.</p>
      </details>
      <details>
        <summary>¿Por qué dice «desarrollador no verificado»?</summary>
        <p>Porque es una versión piloto que se instala fuera de la Play Store. Puedes comprobar que el archivo es el original con su SHA-256 en la sección de descarga.</p>
      </details>
    </div>
  </section>
</main>

<footer class="pie">
  <div class="marca"><span class="logo-tile"><img src="assets/logo.png" alt="" width="24" height="24"></span><span>CURides</span></div>
  <p>Prototipo académico de movilidad universitaria compartida · Piloto 2026.</p>
  <p class="nota">CURides es un proyecto estudiantil independiente y no es un servicio oficial de la Universidad de Guadalajara.</p>
</footer>

</body>
</html>
