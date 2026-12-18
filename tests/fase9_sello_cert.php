<?php
/**
 * Fase 9: el SELLO visible de la firma muestra el nombre del CERTIFICADO (.p12),
 * no lo que se escribió en el formulario. No usa base de datos.
 */
declare(strict_types=1);
require __DIR__ . '/guard.php';
require 'vendor/autoload.php';
require 'includes/eqr/flujo.php';       // eqrNombreParaSello, eqrPrepararFirma, eqrRectsFirma
use Dompdf\Dompdf; use Dompdf\Options;

$SCR = PRUEBAS_TMP;
pruebasGenerarCertsValidos();

echo "== 1. eqrNombreParaSello: usa el certificado, respalda con el formulario ==\n";
ok(eqrNombreParaSello('NIXON PATRICIO CUENCA GUAMAN', 'Cuenca') === 'NIXON PATRICIO CUENCA GUAMAN', 'usa el nombre del certificado');
ok(eqrNombreParaSello('', 'Cuenca') === 'Cuenca', 'certificado vacío -> respaldo del formulario');
ok(eqrNombreParaSello("  JUAN   CARLOS\tBOLAÑOS\n", 'x') === 'JUAN CARLOS BOLAÑOS', 'limpia espacios y saltos');
ok(mb_strlen(eqrNombreParaSello(str_repeat('A', 200), 'x')) === 120, 'recorta a 120 caracteres');

echo "== 2. El sello estampado lleva el nombre del certificado, el QR se mantiene ==\n";
$o = new Options(); $o->set('defaultFont', 'Helvetica');
$dp = new Dompdf($o);
$dp->loadHtml('<h1>Documento de prueba del sello</h1><p>La firma va abajo.</p>');
$dp->setPaper('A4', 'portrait'); $dp->render();
$doc = "$SCR/sello_cert.pdf"; $st = "$SCR/sello_cert.state.json";
file_put_contents($doc, $dp->output());

$nombreCert = 'NIXON PATRICIO CUENCA GUAMAN';   // nombre que trae el certificado
$nombreFormulario = 'Cuenca';                   // lo que se escribió en el formulario
$rects = eqrRectsFirma();
$signer = new PdfSigner();
$prep = $signer->preparar($doc, $st, [
    'nombre' => eqrNombreParaSello($nombreCert, $nombreFormulario), 'cedula' => '1710000009', 'rol' => 'firmante',
    'rect' => $rects[1]['rect'],
    'qrMatrix' => eqrQrSelloFirma(['nombre' => $nombreFormulario]),   // el QR NO cambia
]);
$hex = firmaCli('valido1.p12', base64_encode($prep['bytesAFirmar']), 'sello_cert.der');
$signed = $signer->completar($st, $hex);
$signer->aceptar($st, $signed, $doc);

exec('pdftotext ' . escapeshellarg($doc) . ' - 2>/dev/null', $out);
$txt = implode("\n", $out);
// El sello envuelve el nombre largo en varias líneas: se normalizan los espacios.
$norm = trim((string)preg_replace('/\s+/', ' ', $txt));
ok(strpos($norm, 'NIXON PATRICIO CUENCA GUAMAN') !== false, 'el sello MUESTRA el nombre del certificado');
ok(!preg_match('/Firmado electr.nicamente por: Cuenca\b/i', $norm), 'el sello NO usa el nombre tecleado en el formulario');

echo "\nTODO PASÓ (nombre del sello tomado del certificado).\n";
