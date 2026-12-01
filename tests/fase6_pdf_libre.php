<?php
/** Prueba de punta a punta: FIRMA LIBRE de un PDF subido (fase 6). */
declare(strict_types=1);
require __DIR__ . '/guard.php';
require 'vendor/autoload.php';
require 'includes/eqr/fir_flujo.php';
require 'config/fir_schema.php';
use Dompdf\Dompdf;
use Dompdf\Options;

$db = getDB();
$SCR = PRUEBAS_TMP;
firMigrar($db);
pruebasGenerarCertsValidos();

// ---- limpiar datos de corridas anteriores ----
$prev = $db->query("SELECT id, codigo FROM fir_documentos WHERE titulo LIKE 'PRUEBA LIBRE%'")->fetchAll();
foreach ($prev as $p) {
    $db->exec("DELETE FROM fir_firmas WHERE documento_id = " . (int)$p['id']);
    $db->exec("DELETE FROM eqr_notificaciones WHERE documento_id = " . (int)$p['id']);
    $db->exec("DELETE FROM fir_documentos WHERE id = " . (int)$p['id']);
    exec('rm -rf ' . escapeshellarg(firDocDir($p['codigo'])));
}

echo "== 1. PDF de 3 páginas y su inspección ==\n";
$html = '<html><body><h1>PRUEBA LIBRE — página 1</h1><p>Texto de prueba.</p>
    <div style="page-break-before:always"><h1>Página 2</h1></div>
    <div style="page-break-before:always"><h1>Página 3</h1></div></body></html>';
$opt = new Options();
$opt->set('defaultFont', 'Helvetica');
$dp = new Dompdf($opt);
$dp->loadHtml($html);
$dp->setPaper('A4', 'portrait');
$dp->render();
$pdf = $dp->output();

$signer = new PdfSigner();
$insp = $signer->inspeccionar($pdf);
ok(count($insp['paginas']) === 3, '3 páginas detectadas');
ok(abs($insp['paginas'][1]['ancho'] - 595.28) < 2 && abs($insp['paginas'][1]['alto'] - 841.89) < 2,
   'tamaño A4 leído (' . $insp['paginas'][1]['ancho'] . ' x ' . $insp['paginas'][1]['alto'] . ' pt)');

echo "== 2. PDFs NO firmables se rechazan con mensaje claro ==\n";
try { $signer->inspeccionar('esto no es un pdf'); ok(false, 'un no-PDF no debe pasar'); }
catch (Throwable $e) { ok(mb_stripos($e->getMessage(), 'no es un PDF') !== false, 'archivo que no es PDF'); }

$cifrado = preg_replace('/trailer\s*<</', "trailer\n<< /Encrypt 9 0 R ", $pdf, 1);
try { $signer->inspeccionar($cifrado); ok(false, 'un PDF cifrado no debe pasar'); }
catch (Throwable $e) { ok(mb_stripos($e->getMessage(), 'protegido') !== false, 'PDF con contraseña rechazado'); }

$conForm = preg_replace('/\/Type\s*\/Catalog/', '/Type /Catalog /AcroForm 999 0 R', $pdf, 1);
try { $signer->inspeccionar($conForm); ok(false, 'un PDF con AcroForm no debe pasar'); }
catch (Throwable $e) { ok(mb_stripos($e->getMessage(), 'formulario') !== false, 'PDF con campos/firmas previas rechazado'); }

$sinTrailer = substr($pdf, 0, strpos($pdf, 'trailer')) . "startxref\n99\n%%EOF\n";
try { $signer->inspeccionar($sinTrailer); ok(false, 'formato comprimido no debe pasar'); }
catch (Throwable $e) { ok(mb_stripos($e->getMessage(), 'comprimido') !== false, 'formato xref-stream rechazado con guía (imprimir a PDF)'); }

echo "== 3. Circuito completo: 2 firmantes, páginas y zonas distintas ==\n";
$firmantes = [
    ['nombre' => 'FIRMANTE VALIDO UNO', 'cedula' => '1710000009', 'correo' => 'uno@arconel.gob.ec',
     'cargo' => 'Analista', 'pagina' => 1, 'posicion' => 'abajo-izquierda'],
    ['nombre' => 'FIRMANTE VALIDO DOS', 'cedula' => '1710000017', 'correo' => 'dos@arconel.gob.ec',
     'cargo' => '', 'pagina' => 3, 'posicion' => 'arriba-derecha'],
];
$r = firCrearPdfLibre($db, 'PRUEBA LIBRE fase 6', $firmantes, $pdf);
ok(str_starts_with($r['codigo'], 'PDF-'), 'código asignado: ' . $r['codigo']);
$doc = firDocumentoPorId($db, $r['documento_id']);
ok((int)$doc['formulario_id'] === 0, 'documento libre (formulario_id = 0)');
$fs = firFirmasDe($db, $r['documento_id']);
ok((int)$fs[0]['pagina'] === 1 && (int)$fs[1]['pagina'] === 3
   && $fs[0]['firma_rect'] !== null && $fs[1]['firma_rect'] !== null,
   'página y recuadro guardados por firmante');

$ctx = firFirmaPorToken($db, $r['token']);
ok($ctx !== null && firTokenProblema($ctx['firma'], $ctx['documento']) === null, 'token de la firma 1 listo');
$prep = firPrepararFirma($ctx['documento'], $ctx['firma']);
$hex = firmaCli('valido1.p12', $prep['bytesB64'], 'sigL1.der');
$rr = firCompletarFirma($db, $ctx['documento'], $ctx['firma'], $hex, 'prueba:libre1');
ok($rr['ok'] && !$rr['completo'], 'firma 1 aceptada (sello en la página 1, abajo izquierda)'
    . ($rr['ok'] ? '' : ' — ' . implode(' / ', $rr['errores'])));

$f2 = firFirmaPendiente($db, $r['documento_id']);
$tk2 = firTokenNuevo($db, (int)$f2['id']);
$ctx = firFirmaPorToken($db, $tk2['token']);
$prep = firPrepararFirma($ctx['documento'], $ctx['firma']);
$hex = firmaCli('valido2.p12', $prep['bytesB64'], 'sigL2.der');
$rr = firCompletarFirma($db, $ctx['documento'], $ctx['firma'], $hex, 'prueba:libre2');
ok($rr['ok'] && $rr['completo'], 'firma 2 aceptada (sello en la página 3, arriba derecha): COMPLETO'
    . ($rr['ok'] ? '' : ' — ' . implode(' / ', $rr['errores'])));

echo "== 4. Los sellos quedaron DONDE se pidió ==\n";
$final = (string)file_get_contents(firDocPath($r['codigo']));
foreach ($fs as $f) {
    $rc = array_map('floatval', explode(' ', (string)$f['firma_rect']));
    $pat = sprintf('/Rect [%.2f %.2f %.2f %.2f]', $rc[0], $rc[1], $rc[2], $rc[3]);
    ok(strpos($final, $pat) !== false, 'recuadro exacto del firmante ' . $f['orden'] . ' presente en el PDF');
}
preg_match_all('/\/P (\d+) 0 R/', $final, $mp);
ok(count(array_unique($mp[1])) === 2, 'los dos sellos apuntan a páginas DISTINTAS');

$res = (new CmsVerifier())->verificarDocumento($final, null, '1710000017');
ok($res['ok'] && $res['firmas'] === 2, 'verificación del servidor: 2 firmas íntegras y cubriendo el archivo');

exec('command -v pdfsig >/dev/null 2>&1', $o0, $rcPs);
if ($rcPs === 0) {
    exec('pdfsig ' . escapeshellarg(firDocPath($r['codigo'])) . ' 2>&1', $oPs);
    $txt = implode("\n", $oPs);
    ok(strpos($txt, 'Signature #2') !== false
       && substr_count($txt, 'Signature is Valid') === 2, 'pdfsig (Poppler) ve las 2 firmas válidas');
}

copy(firDocPath($r['codigo']), "$SCR/pdf_libre_firmado.pdf");
echo "\nTODO PASÓ (firma libre de PDFs). Resultado: $SCR/pdf_libre_firmado.pdf\n";
