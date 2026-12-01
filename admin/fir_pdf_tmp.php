<?php
/** Vista previa (solo admin) del PDF temporal subido en fir_pdf_nuevo.php. */
require __DIR__ . '/eqr_common.php';

$f = (string)($_GET['f'] ?? '');
if (!preg_match('/^fpl_[0-9a-f]{16}$/', $f)) { http_response_code(400); exit('Identificador no válido.'); }
$ruta = __DIR__ . '/../storage/tmp/' . $f . '.pdf';
if (!is_file($ruta)) { http_response_code(404); exit('El PDF temporal ya no existe. Súbalo de nuevo.'); }

header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($ruta));
header('Content-Disposition: inline; filename="vista_previa.pdf"');
header('X-Content-Type-Options: nosniff');
readfile($ruta);
