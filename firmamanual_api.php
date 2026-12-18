<?php
/**
 * API de la FIRMA MANUAL (firmamanual.php). Independiente del circuito:
 * no crea tramites, documentos ni correos. El PDF vive en storage/tmp
 * (nombre aleatorio, 1 hora) solo para estampar los sellos.
 *
 * Operaciones:
 *   POST op=subir     (multipart: pdf)        -> {ok, id, paginas, firmas}
 *   POST op=preparar  {id, pagina, posicion, nombre, cedula} -> {ok, bytesB64}
 *   POST op=completar {id, firmaHex}          -> {ok, firmas}
 *   GET  op=ver|descargar&d=ID                -> el PDF (inline / adjunto)
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/eqr/publico.php';
require_once __DIR__ . '/includes/eqr/fir_flujo.php';   // firRectLibre()

const FM_DIR = __DIR__ . '/storage/tmp';
const FM_MAX_BYTES = 15 * 1024 * 1024;
const FM_MAX_FIRMAS = 10;
const FM_VIDA_SEG = 3600;

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function fmJson(array $d, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

function fmId(?string $id): ?string
{
    return (is_string($id) && preg_match('/^fm_[0-9a-f]{16}$/', $id)) ? $id : null;
}

function fmRutas(string $id): array
{
    return ['pdf' => FM_DIR . "/$id.pdf", 'state' => FM_DIR . "/$id.state.json",
            'info' => FM_DIR . "/$id.info.json"];
}

/** Borra los documentos manuales con mas de una hora. */
function fmLimpiar(): void
{
    foreach ((glob(FM_DIR . '/fm_*') ?: []) as $f) {
        if (@filemtime($f) < time() - FM_VIDA_SEG) { @unlink($f); }
    }
}

$db = getDB();
$op = (string)($_GET['op'] ?? $_POST['op'] ?? '');

// ------------------------------------------------- ver / descargar (GET)
if ($op === 'ver' || $op === 'descargar') {
    $id = fmId($_GET['d'] ?? null);
    $r = $id ? fmRutas($id) : null;
    if (!$r || !is_file($r['pdf'])) { http_response_code(404); exit('El documento ya no está disponible (duran 1 hora). Súbalo de nuevo.'); }
    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($r['pdf']));
    header('Content-Disposition: ' . ($op === 'ver' ? 'inline' : 'attachment') . '; filename="documento_firmado.pdf"');
    readfile($r['pdf']);
    exit;
}

// ------------------------------------------------------- POST con CSRF
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { fmJson(['ok' => false, 'mensaje' => 'POST requerido'], 405); }
$esMultipart = ($op === 'subir');
$body = $esMultipart ? $_POST : (json_decode((string)file_get_contents('php://input'), true) ?: []);
if (!$esMultipart && $op === '') { $op = (string)($body['op'] ?? ''); }
if (!eqrPubCsrfOk($body['csrf'] ?? null)) {
    fmJson(['ok' => false, 'mensaje' => 'Su sesión caducó: recargue la página.'], 403);
}

switch ($op) {
    case 'subir':
        if (eqrPubIpBloqueada($db, 'fm_subida', 30)) {
            fmJson(['ok' => false, 'mensaje' => 'Demasiados documentos desde su conexión. Espere unos minutos.'], 429);
        }
        $f = $_FILES['pdf'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            fmJson(['ok' => false, 'mensaje' => 'Seleccione el archivo PDF.']);
        }
        if ((int)$f['size'] > FM_MAX_BYTES) {
            fmJson(['ok' => false, 'mensaje' => 'El PDF supera el tamaño máximo (15 MB).']);
        }
        $bytes = (string)file_get_contents($f['tmp_name']);
        try {
            // permitirFirmados: acepta tambien PDFs ya firmados AQUI mismo,
            // para que varias personas firmen una tras otra.
            $insp = (new PdfSigner())->inspeccionar($bytes, true);
        } catch (Throwable $ex) {
            fmJson(['ok' => false, 'mensaje' => 'Este PDF no se puede firmar: ' . $ex->getMessage()]);
        }
        $firmasPrevias = count((new CmsVerifier())->extraerFirmas($bytes));
        fmLimpiar();
        @mkdir(FM_DIR, 0775, true);
        $id = 'fm_' . bin2hex(random_bytes(8));
        $r = fmRutas($id);
        file_put_contents($r['pdf'], $bytes);
        file_put_contents($r['info'], json_encode(['paginas' => $insp['paginas'], 'firmas' => $firmasPrevias]));
        eqrFlujoBitacora($db, null, null, 'fm_subida',
            ['paginas' => count($insp['paginas']), 'firmas_previas' => $firmasPrevias, 'kb' => (int)(strlen($bytes) / 1024)],
            'publico');
        fmJson(['ok' => true, 'id' => $id, 'paginas' => count($insp['paginas']), 'firmas' => $firmasPrevias]);

    case 'preparar':
        $id = fmId($body['id'] ?? null);
        $r = $id ? fmRutas($id) : null;
        if (!$r || !is_file($r['pdf'])) { fmJson(['ok' => false, 'mensaje' => 'El documento ya no está disponible (duran 1 hora). Súbalo de nuevo.']); }
        $info = json_decode((string)file_get_contents($r['info']), true) ?: [];
        if ((int)($info['firmas'] ?? 0) >= FM_MAX_FIRMAS) {
            fmJson(['ok' => false, 'mensaje' => 'El documento ya tiene el máximo de firmas (' . FM_MAX_FIRMAS . ').']);
        }
        $pagina = (int)($body['pagina'] ?? 0);
        $posicion = (string)($body['posicion'] ?? '');
        $nombre = trim(mb_substr((string)($body['nombre'] ?? ''), 0, 120));
        $cedula = preg_replace('/\D/', '', (string)($body['cedula'] ?? ''));
        if ($nombre === '') { fmJson(['ok' => false, 'mensaje' => 'No se pudo leer el nombre del certificado.']); }
        if (!isset($info['paginas'][$pagina])) { fmJson(['ok' => false, 'mensaje' => "El documento no tiene la página $pagina."]); }
        $pag = $info['paginas'][$pagina];
        // El navegador manda el recuadro que la persona DIBUJÓ sobre la hoja
        // (puntos PDF). Si falta (versión vieja del navegador), se cae al grid.
        $rect = isset($body['rect']) ? firRectDesdeCliente($pag, $body['rect']) : null;
        if (isset($body['rect']) && $rect === null) {
            fmJson(['ok' => false, 'mensaje' => 'Dibuje el recuadro de la firma sobre la hoja antes de firmar.']);
        }
        try {
            if ($rect === null) { $rect = firRectLibre($pag, $posicion); }
            $prep = (new PdfSigner())->preparar($r['pdf'], $r['state'], [
                'nombre' => $nombre, 'cedula' => $cedula, 'rol' => 'firmante',
                'pagina' => $pagina, 'rect' => $rect,
                'qrMatrix' => eqrQrSelloFirma(['nombre' => $nombre]),
            ]);
            fmJson(['ok' => true, 'bytesB64' => base64_encode($prep['bytesAFirmar'])]);
        } catch (Throwable $ex) {
            fmJson(['ok' => false, 'mensaje' => 'No se pudo preparar la firma: ' . $ex->getMessage()], 500);
        }

    case 'completar':
        $id = fmId($body['id'] ?? null);
        $r = $id ? fmRutas($id) : null;
        if (!$r || !is_file($r['pdf']) || !is_file($r['state'])) {
            fmJson(['ok' => false, 'mensaje' => 'El documento ya no está disponible. Súbalo de nuevo.']);
        }
        $firmaHex = (string)($body['firmaHex'] ?? '');
        if ($firmaHex === '' || !preg_match('/^[0-9a-fA-F]+$/', $firmaHex)) {
            fmJson(['ok' => false, 'mensaje' => 'Firma ausente o inválida.']);
        }
        try {
            $signer = new PdfSigner();
            $signed = $signer->completar($r['state'], $firmaHex);
            $nuevo = (string)file_get_contents($signed);
            $anterior = (string)file_get_contents($r['pdf']);

            // Verificacion: integridad de la firma nueva, cobertura total y
            // continuidad incremental. (Sin cedula esperada: aqui cada quien
            // firma con su propio certificado.)
            $ver = new CmsVerifier();
            $firmas = $ver->extraerFirmas($nuevo);
            $ultima = end($firmas);
            $vi = $ultima ? $ver->verificarIntegridad($nuevo, $ultima) : ['ok' => false, 'error' => 'sin firmas'];
            [$a, $lenA, $b, $lenB] = $ultima ? $ultima['byteRange'] : [0, 0, 0, 0];
            $cubre = $ultima && ($b + $lenB === strlen($nuevo));
            $continua = strncmp($nuevo, $anterior, strlen($anterior)) === 0 && strlen($nuevo) > strlen($anterior);
            if (!$vi['ok'] || !$cubre || !$continua) {
                @unlink($signed);
                eqrFlujoBitacora($db, null, null, 'fm_firma_rechazada',
                    ['error' => $vi['error'] ?? 'cobertura/continuidad'], 'publico');
                fmJson(['ok' => false, 'mensaje' => 'La firma fue rechazada por la verificación del servidor: '
                    . ($vi['ok'] ? 'el archivo firmado no es consistente.' : (string)$vi['error'])]);
            }
            $signer->aceptar($r['state'], $signed, $r['pdf']);
            $info = json_decode((string)file_get_contents($r['info']), true) ?: [];
            $info['firmas'] = count($firmas);
            file_put_contents($r['info'], json_encode($info));
            $cert = $ver->datosCert((string)$vi['certPem']);
            eqrFlujoBitacora($db, null, null, 'fm_firma_aceptada',
                ['firmas' => count($firmas), 'cn' => $cert['cn'] ?? ''], 'publico');
            fmJson(['ok' => true, 'firmas' => count($firmas),
                'mensaje' => 'Firma estampada. El documento tiene ' . count($firmas) . ' firma(s).']);
        } catch (Throwable $ex) {
            fmJson(['ok' => false, 'mensaje' => 'Error al completar la firma: ' . $ex->getMessage()], 500);
        }

    default:
        fmJson(['ok' => false, 'mensaje' => 'Operación desconocida.'], 400);
}
