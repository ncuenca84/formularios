<?php
/** Entrega el PDF (acta de equipo o formulario) al firmante con token vigente. */
declare(strict_types=1);
require_once __DIR__ . '/includes/eqr/flujo.php';
require_once __DIR__ . '/includes/eqr/fir_flujo.php';

$db = getDB();
$token = (string)($_GET['t'] ?? '');

// El acta NO se entrega como descarga directa: solo para la vista previa de la
// página de firma, que pide el PDF con esta cabecera (así nadie puede bajar el
// PDF, firmarlo por fuera en FirmaEC y romper el circuito). La copia oficial se
// recibe por correo cuando el trámite se completa.
if (($_SERVER['HTTP_X_ACTA_PREVIEW'] ?? '') !== '1') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('El acta solo puede verse desde la página de firma. Cuando el trámite se complete, recibirá el acta final por correo.');
}

$path = null;
$codigo = null;
if (($ctx = eqrFirmaPorToken($db, $token)) !== null) {
    if ($ctx['tramite']['estado'] === 'anulado') { http_response_code(403); exit('El trámite fue anulado.'); }
    $path = eqrRutaActaAbs($ctx['tramite']);
    $codigo = $ctx['tramite']['codigo'];
} elseif (($ctx = firFirmaPorToken($db, $token)) !== null) {
    if ($ctx['documento']['estado'] === 'anulado') { http_response_code(403); exit('El documento fue anulado.'); }
    $path = firDocPath($ctx['documento']['codigo']);
    $codigo = $ctx['documento']['codigo'];
} else {
    http_response_code(403);
    exit('Enlace no válido.');
}

if (!is_file($path)) {
    http_response_code(404);
    exit('Documento no encontrado.');
}
header('Content-Type: application/pdf');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="' .
       preg_replace('/[^A-Za-z0-9\-]/', '_', (string)$codigo) . '.pdf"');
readfile($path);
