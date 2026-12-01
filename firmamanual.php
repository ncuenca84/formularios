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

header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; " .
       "connect-src 'self'; frame-src 'self'; img-src 'self'; base-uri 'none'; form-action 'self'");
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

    <div id="mensajes" class="alerta info" style="display:none"></div>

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
    <div id="pasoFirmar" style="display:none">
        <h2>2. ¿Dónde va el sello?</h2>
        <div class="fm-fila">
            <div class="campo fm-campo-pagina">
                <label for="pagina">Página</label>
                <select id="pagina"></select>
            </div>
            <div class="campo">
                <label for="posicion">Posición en la página</label>
                <select id="posicion">
                    <option value="arriba-izquierda">Arriba, izquierda</option>
                    <option value="arriba-centro">Arriba, centro</option>
                    <option value="arriba-derecha">Arriba, derecha</option>
                    <option value="medio-izquierda">Al medio, izquierda</option>
                    <option value="medio-centro">Al medio, centro</option>
                    <option value="medio-derecha">Al medio, derecha</option>
                    <option value="abajo-izquierda" selected>Abajo, izquierda</option>
                    <option value="abajo-centro">Abajo, centro</option>
                    <option value="abajo-derecha">Abajo, derecha</option>
                </select>
            </div>
        </div>
        <p class="nota">El sello mide 180 × 61 puntos (como el de FirmaEC). Revise en la vista
            previa que la zona elegida esté libre de texto.</p>

        <h2>3. Firmar</h2>
        <div class="campo">
            <label for="p12">Su archivo de firma electrónica (.p12 / .pfx)</label>
            <input type="file" id="p12" accept=".p12,.pfx">
        </div>
        <div class="campo">
            <label for="clave">Clave del archivo de firma</label>
            <input type="password" id="clave" autocomplete="off">
        </div>
        <button id="btnFirmar" type="button" class="primario">Firmar en la posición elegida</button>

        <div id="resultado" class="fm-resultado" style="display:none">
            <p id="resumenFirmas"></p>
            <a id="btnDescargar" class="fm-boton-descarga" href="#" download>Descargar el PDF firmado</a>
            <button id="btnOtra" type="button">Agregar OTRA firma (siguiente persona)</button>
            <button id="btnNuevo" type="button">Firmar otro documento</button>
        </div>

        <h2>Documento</h2>
        <iframe id="marco" title="Vista previa del PDF"></iframe>
    </div>
</div>
<script src="assets/js/firma.bundle.js"></script>
<script src="assets/js/firmamanual.js"></script>
</body>
</html>
