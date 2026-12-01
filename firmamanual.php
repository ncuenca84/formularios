<?php
/**
 * FIRMA MANUAL de documentos PDF: firmamanual.php (pagina publica).
 *
 * Apartado INDEPENDIENTE del circuito de tramites: aqui no hay correos,
 * enlaces ni registros de documentos. La persona sube su PDF, elige la
 * pagina y la zona donde ira el sello, firma con su archivo .p12 en su
 * propio navegador (la clave jamas sale de el) y descarga el resultado.
 * Pueden firmar varias personas seguidas sobre el mismo documento.
 *
 * El PDF vive de forma TEMPORAL en el servidor (storage/tmp, 1 hora) solo
 * para estampar el sello por actualizacion incremental; luego se borra.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/eqr/publico.php';

header("Content-Security-Policy: default-src 'none'; script-src 'self'; worker-src 'self' blob:; " .
       "style-src 'self'; connect-src 'self'; frame-src 'self'; img-src 'self' blob: data:; " .
       "base-uri 'none'; form-action 'self'");
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

$e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Firma manual de PDF — ARCONEL</title>
<link rel="stylesheet" href="assets/css/firma.css">
<link rel="stylesheet" href="assets/css/firmamanual.css">
</head>
<body data-csrf="<?= $e(eqrPubCsrfToken()) ?>">
<div class="caja fm-caja">
    <h1>Firma manual de documentos PDF</h1>
    <p class="sub">Suba un PDF, elija dónde va el sello y fírmelo con su archivo de firma
        electrónica (<strong>.p12</strong>). Su archivo y su clave se procesan únicamente en este
        navegador; jamás se envían al servidor. Pueden firmar varias personas seguidas y al final
        se descarga el PDF firmado (valídelo en FirmaEC). El documento se elimina del servidor
        automáticamente en una hora.</p>

    <div id="mensajes" class="alerta info oculto"></div>

    <!-- PASO 1: SUBIR -->
    <div id="pasoSubir">
        <h2>1. Documento</h2>
        <div class="campo">
            <label for="pdf">Archivo PDF (máx. 15 MB, sin contraseña)</label>
            <input type="file" id="pdf" accept="application/pdf,.pdf">
        </div>
        <button id="btnSubir" type="button" class="primario">Continuar</button>
    </div>

    <!-- PASO 2: POSICION + FIRMA -->
    <div id="pasoFirmar" class="oculto">
        <h2>2. ¿Dónde va el sello?</h2>
        <div class="fm-fila">
            <div class="campo fm-campo-pagina">
                <label for="pagina">Página</label>
                <select id="pagina"></select>
            </div>
            <div class="fm-herramientas">
                <button id="btnBorrarRecuadro" type="button" class="fm-sec" disabled>Quitar recuadro</button>
            </div>
        </div>
        <p class="nota">Con el mouse (o el dedo), <strong>arrastre sobre la hoja</strong> para dibujar el
            recuadro donde quiere que aparezca su firma, igual que en Adobe Acrobat o FirmaEC. Puede
            volver a dibujarlo las veces que quiera, cambiar de página y estirar el tamaño. Si solo
            toca un punto, se coloca un recuadro del tamaño estándar.</p>

        <div id="lienzoCont" class="fm-lienzo">
            <canvas id="lienzo"></canvas>
            <div id="recuadro" class="fm-recuadro oculto" aria-hidden="true">
                <span class="fm-recuadro-txt">Su firma</span>
                <i class="fm-tirador"></i>
            </div>
            <div id="lienzoCargando" class="fm-cargando">Cargando la hoja…</div>
        </div>
        <p id="estadoRecuadro" class="nota"></p>

        <h2>3. Firmar</h2>
        <div class="campo">
            <label for="p12">Su archivo de firma electrónica (.p12 / .pfx)</label>
            <input type="file" id="p12" accept=".p12,.pfx">
        </div>
        <div class="campo">
            <label for="clave">Clave del archivo de firma</label>
            <input type="password" id="clave" autocomplete="off">
        </div>
        <button id="btnFirmar" type="button" class="primario">Firmar donde dibujé el recuadro</button>

        <div id="resultado" class="fm-resultado oculto">
            <p id="resumenFirmas"></p>
            <a id="btnDescargar" class="fm-boton-descarga" href="#" download>Descargar el PDF firmado</a>
            <button id="btnOtra" type="button">Agregar OTRA firma (siguiente persona)</button>
            <button id="btnNuevo" type="button">Firmar otro documento</button>
        </div>
    </div>
</div>
<script src="assets/vendor/pdfjs/pdf.min.js"></script>
<script src="assets/js/firma.bundle.js"></script>
<script src="assets/js/firmamanual.js"></script>
</body>
</html>
