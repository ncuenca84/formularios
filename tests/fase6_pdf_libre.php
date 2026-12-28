<?php
/**
 * Prueba del núcleo de la FIRMA MANUAL de PDFs (firmamanual.php / _api.php):
 * inspección de PDFs subidos, posiciones de la cuadrícula, firma en la página
 * y zona elegidas, firmas encadenadas (varias personas) y verificación.
 * No usa base de datos: ejercita exactamente lo que hace firmamanual_api.php.
 */
declare(strict_types=1);
require __DIR__ . '/guard.php';
require 'vendor/autoload.php';
require 'includes/eqr/fir_flujo.php';   // firRectLibre()
use Dompdf\Dompdf;
use Dompdf\Options;

$SCR = PRUEBAS_TMP;
pruebasGenerarCertsValidos();
@mkdir("$SCR/fm", 0775, true);
array_map('unlink', glob("$SCR/fm/*") ?: []);

/** Firma el PDF temporal igual que firmamanual_api.php (preparar/firmar/completar). */
function fmFirmarArchivo(string $pdfPath, string $statePath, int $pagina, $posicion,
                         array $pag, string $cert, string $nombre, string $cedula): void
{
    // $posicion puede ser una zona del grid (texto) o un recuadro DIBUJADO
    // (arreglo [x1,y1,x2,y2] en puntos PDF), como lo manda firmamanual.js.
    $rect = is_array($posicion) ? firRectDesdeCliente($pag, $posicion) : firRectLibre($pag, $posicion);
    if ($rect === null) { throw new RuntimeException('recuadro inválido'); }
    $signer = new PdfSigner();
    $prep = $signer->preparar($pdfPath, $statePath, [
        'nombre' => $nombre, 'cedula' => $cedula, 'rol' => 'firmante',
        'pagina' => $pagina, 'rect' => $rect,
        'qrMatrix' => eqrQrSelloFirma(['nombre' => $nombre]),
    ]);
    $hex = firmaCli($cert, base64_encode($prep['bytesAFirmar']), 'fm_' . bin2hex(random_bytes(3)) . '.der');
    $signed = $signer->completar($statePath, $hex);
    // verificacion como en la API: integridad + cobertura + continuidad
    $ver = new CmsVerifier();
    $nuevo = (string)file_get_contents($signed);
    $anterior = (string)file_get_contents($pdfPath);
    $firmas = $ver->extraerFirmas($nuevo);
    $vi = $ver->verificarIntegridad($nuevo, end($firmas));
    [$a, $la, $b, $lb] = $firmas[count($firmas) - 1]['byteRange'];
    if (!$vi['ok'] || ($b + $lb !== strlen($nuevo)) || strncmp($nuevo, $anterior, strlen($anterior)) !== 0) {
        throw new RuntimeException('verificación falló');
    }
    $signer->aceptar($statePath, $signed, $pdfPath);
}

echo "== 1. Inspección de un PDF de 2 páginas ==\n";
$opt = new Options(); $opt->set('defaultFont', 'Helvetica');
$dp = new Dompdf($opt);
$dp->loadHtml('<h1>DOC MANUAL p1</h1><p>texto</p><div style="page-break-before:always"><h1>p2</h1></div>');
$dp->setPaper('A4', 'portrait'); $dp->render();
$pdf = $dp->output();
$signer = new PdfSigner();
$insp = $signer->inspeccionar($pdf, true);
ok(count($insp['paginas']) === 2, '2 páginas detectadas');

echo "== 2. Rechazo claro de PDFs no firmables ==\n";
try { $signer->inspeccionar('xx', true); ok(false, 'no-PDF'); }
catch (Throwable $e) { ok(mb_stripos($e->getMessage(), 'no es un PDF') !== false, 'archivo que no es PDF'); }
try { $signer->inspeccionar(preg_replace('/trailer\s*<</', "trailer\n<< /Encrypt 9 0 R ", $pdf, 1), true); ok(false, 'cifrado'); }
catch (Throwable $e) { ok(mb_stripos($e->getMessage(), 'protegido') !== false, 'PDF cifrado rechazado'); }

echo "== 3. firRectLibre: la cuadrícula ubica bien el sello ==\n";
$p1 = $insp['paginas'][1];
$abIzq = firRectLibre($p1, 'abajo-izquierda');
$arDer = firRectLibre($p1, 'arriba-derecha');
ok($abIzq[0] < $arDer[0] && $abIzq[1] < $arDer[1], 'abajo-izquierda queda a la izquierda y más abajo que arriba-derecha');
ok($arDer[2] <= $p1['ancho'] + 1 && $arDer[3] <= $p1['alto'] + 1, 'el sello no se sale de la página');
try { firRectLibre($p1, 'no-existe'); ok(false, 'posición inválida'); }
catch (Throwable $e) { ok(true, 'posición inválida rechazada'); }

echo "== 3b. firRectDesdeCliente: el recuadro DIBUJADO se valida y recorta ==\n";
$px1 = $p1['x0'] + $p1['ancho']; $py1 = $p1['y0'] + $p1['alto'];
// recuadro normal dentro de la hoja -> se respeta
$rc = firRectDesdeCliente($p1, [100, 100, 300, 180]);
ok($rc !== null && $rc[0] >= $p1['x0'] && $rc[2] <= $px1 + 0.5 && $rc[3] <= $py1 + 0.5, 'recuadro normal aceptado y dentro de la página');
ok(($rc[2] - $rc[0]) >= 119 && ($rc[3] - $rc[1]) >= 39, 'tamaño mínimo garantizado');
// esquinas invertidas -> se normaliza igual
$rinv = firRectDesdeCliente($p1, [300, 180, 100, 100]);
ok($rinv !== null && abs($rinv[0] - $rc[0]) < 0.01 && abs($rinv[2] - $rc[2]) < 0.01, 'esquinas invertidas dan el mismo rectángulo');
// recuadro que se sale por la derecha/arriba -> recortado a la hoja
$rfuera = firRectDesdeCliente($p1, [$px1 - 50, $py1 - 20, $px1 + 400, $py1 + 400]);
ok($rfuera !== null && $rfuera[2] <= $px1 + 0.5 && $rfuera[3] <= $py1 + 0.5, 'recuadro desbordado se recorta a la página');
// toque mínimo -> crece al mínimo legible
$rmini = firRectDesdeCliente($p1, [200, 200, 205, 203]);
ok($rmini !== null && ($rmini[2] - $rmini[0]) >= 119 && ($rmini[3] - $rmini[1]) >= 39, 'un recuadro diminuto se agranda al mínimo');
// basura -> null (el API responde "dibuje el recuadro")
ok(firRectDesdeCliente($p1, 'xx') === null, 'rect no-arreglo rechazado');
ok(firRectDesdeCliente($p1, [1, 2, 'a', 4]) === null, 'rect con valor no numérico rechazado');
ok(firRectDesdeCliente($p1, [1, 2, 3]) === null, 'rect incompleto rechazado');

echo "== 4. Firmas de 2 personas en páginas y zonas distintas ==\n";
$doc = "$SCR/fm/manual.pdf";
$st = "$SCR/fm/manual.state.json";
file_put_contents($doc, $pdf);
// primera firma: en un RECUADRO DIBUJADO libre (como Adobe/FirmaEC), no una zona fija
$dibujo = [90.0, 110.0, 320.0, 185.0];
fmFirmarArchivo($doc, $st, 1, $dibujo, $insp['paginas'][1], 'valido1.p12', 'FIRMANTE VALIDO UNO', '1710000009');
ok(count((new CmsVerifier())->extraerFirmas((string)file_get_contents($doc))) === 1, 'primera firma estampada en recuadro dibujado');
fmFirmarArchivo($doc, $st, 2, 'arriba-derecha', $insp['paginas'][2], 'valido2.p12', 'FIRMANTE VALIDO DOS', '1710000017');
$final = (string)file_get_contents($doc);
ok(count((new CmsVerifier())->extraerFirmas($final)) === 2, 'segunda firma apilada (2 en total)');
preg_match_all('/\/P (\d+) 0 R/', $final, $mp);
ok(count(array_unique($mp[1])) === 2, 'los dos sellos quedaron en páginas DISTINTAS');

echo "== 5. Cadena: re-subir el PDF firmado y agregar una 3ª firma ==\n";
// esto es lo que permite 'permitirFirmados' en inspeccionar()
$insp2 = $signer->inspeccionar($final, true);
ok(isset($insp2['paginas'][1]), 're-inspección de un PDF ya firmado: OK (firmas previas permitidas)');
try { $signer->inspeccionar($final, false); ok(false, 'sin permitir, un firmado se rechaza'); }
catch (Throwable $e) { ok(true, 'sin permitirFirmados, un PDF ya firmado se rechaza (uso normal del circuito)'); }
fmFirmarArchivo($doc, $st, 1, 'arriba-centro', $insp2['paginas'][1], 'valido3.p12', 'FIRMANTE VALIDO TRES', '1710000025');
$tres = (string)file_get_contents($doc);
ok(count((new CmsVerifier())->extraerFirmas($tres)) === 3, 'tercera firma encadenada (3 en total)');

echo "== 6. Validación final con pdfsig (Poppler) ==\n";
exec('command -v pdfsig >/dev/null 2>&1', $o0, $rcPs);
if ($rcPs === 0) {
    exec('pdfsig ' . escapeshellarg($doc) . ' 2>&1', $oPs);
    $txt = implode("\n", $oPs);
    ok(substr_count($txt, 'Signature is Valid') === 3 && strpos($txt, 'Signature #3') !== false,
       'pdfsig ve las 3 firmas válidas');
    ok(strpos($txt, 'Total document signed') !== false, 'la última firma cubre todo el documento');
} else {
    echo "  (pdfsig no disponible: se omite)\n";
}

copy($doc, "$SCR/pdf_libre_firmado.pdf");
echo "\nTODO PASÓ (firma manual de PDFs). Resultado: $SCR/pdf_libre_firmado.pdf\n";
