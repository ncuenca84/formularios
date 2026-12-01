<?php
/**
 * FIRMA LIBRE: el admin sube cualquier PDF, define hasta 4 firmantes y elige
 * en que pagina y zona va el sello de cada uno. El circuito es el mismo de
 * los formularios (fir_): enlaces personales por correo, uno por uno.
 *
 *  Paso 1: subir el PDF (se valida que sea firmable) -> storage/tmp/fpl_*.pdf
 *  Paso 2: titulo + firmantes + posiciones, con el PDF a la vista
 *  Crear : fir_documentos (formulario_id = 0) y directo a la firma 1
 */
require __DIR__ . '/eqr_common.php';
if (!eqrMigrado()) { header('Location: eqr_migrar.php'); exit; }
require_once __DIR__ . '/../includes/eqr/fir_flujo.php';

$db = getDB();
try { $db->query("SELECT pagina FROM fir_firmas LIMIT 1"); }
catch (Throwable $e) { header('Location: eqr_migrar.php'); exit; }

const FPL_TMP_DIR = __DIR__ . '/../storage/tmp';
const FPL_MAX_BYTES = 15 * 1024 * 1024;

$posiciones = [
    'arriba-izquierda' => 'Arriba izquierda', 'arriba-centro' => 'Arriba centro', 'arriba-derecha' => 'Arriba derecha',
    'medio-izquierda' => 'Al medio, izquierda', 'medio-centro' => 'Al medio, centro', 'medio-derecha' => 'Al medio, derecha',
    'abajo-izquierda' => 'Abajo izquierda', 'abajo-centro' => 'Abajo centro', 'abajo-derecha' => 'Abajo derecha',
];

/** Limpieza oportunista de archivos temporales viejos (> 24 h). */
foreach ((glob(FPL_TMP_DIR . '/fpl_*.pdf') ?: []) as $viejo) {
    if (@filemtime($viejo) < time() - 86400) { @unlink($viejo); }
}

$errores = [];
$paso = 1;
$tmpId = '';
$titulo = '';
$insp = null;

$cargaTmp = function (string $id) use (&$errores) {
    if (!preg_match('/^fpl_[0-9a-f]{16}$/', $id) || !is_file(FPL_TMP_DIR . "/$id.pdf")) {
        $errores[] = 'El PDF subido ya no está disponible (los temporales duran 24 horas). Súbalo de nuevo.';
        return null;
    }
    return (string)file_get_contents(FPL_TMP_DIR . "/$id.pdf");
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    eqrCsrfVerificar();
    $accion = (string)($_POST['accion'] ?? '');
    $titulo = trim((string)($_POST['titulo'] ?? ''));

    if ($accion === 'subir') {
        $f = $_FILES['pdf'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $errores[] = 'Seleccione el archivo PDF a firmar.';
        } elseif ((int)$f['size'] > FPL_MAX_BYTES) {
            $errores[] = 'El PDF supera el tamaño máximo (15 MB).';
        } else {
            $bytes = (string)file_get_contents($f['tmp_name']);
            try {
                $insp = (new PdfSigner())->inspeccionar($bytes);
                @mkdir(FPL_TMP_DIR, 0775, true);
                $tmpId = 'fpl_' . bin2hex(random_bytes(8));
                file_put_contents(FPL_TMP_DIR . "/$tmpId.pdf", $bytes);
                if ($titulo === '') {
                    $titulo = preg_replace('/\.pdf$/i', '', (string)$f['name']);
                }
                $paso = 2;
            } catch (Throwable $ex) {
                $errores[] = 'Este PDF no se puede firmar: ' . $ex->getMessage();
            }
        }
    } elseif ($accion === 'crear') {
        $tmpId = (string)($_POST['tmp'] ?? '');
        $bytes = $cargaTmp($tmpId);
        if ($bytes !== null) {
            try { $insp = (new PdfSigner())->inspeccionar($bytes); }
            catch (Throwable $ex) { $errores[] = 'El PDF ya no es firmable: ' . $ex->getMessage(); }
        }
        if ($titulo === '') { $errores[] = 'Escriba un título para el documento (aparece en los correos).'; }

        $firmantes = [];
        if (!$errores) {
            for ($i = 1; $i <= 4; $i++) {
                $nom = trim((string)($_POST["f{$i}_nombre"] ?? ''));
                $ced = preg_replace('/\D/', '', (string)($_POST["f{$i}_cedula"] ?? ''));
                $cor = trim((string)($_POST["f{$i}_correo"] ?? ''));
                if ($nom === '' && $ced === '' && $cor === '') { continue; }   // fila vacia
                if (strlen($ced) === 9 && eqrValidarCedula('0' . $ced)) { $ced = '0' . $ced; }
                if ($nom === '') { $errores[] = "Firmante $i: falta el nombre."; }
                if (!eqrValidarCedula($ced)) { $errores[] = "Firmante $i: la cédula no es válida (su firma se valida contra ella)."; }
                if ($cor === '' || !filter_var($cor, FILTER_VALIDATE_EMAIL)) { $errores[] = "Firmante $i: falta un correo válido (ahí llega su enlace de firma)."; }
                $pag = (int)($_POST["f{$i}_pagina"] ?? 1);
                $pos = (string)($_POST["f{$i}_posicion"] ?? '');
                if ($insp && !isset($insp['paginas'][$pag])) { $errores[] = "Firmante $i: el PDF no tiene la página $pag."; }
                if (!isset($posiciones[$pos])) { $errores[] = "Firmante $i: elija la posición del sello."; }
                $firmantes[] = ['nombre' => $nom, 'cedula' => $ced, 'correo' => $cor,
                    'cargo' => trim((string)($_POST["f{$i}_cargo"] ?? '')),
                    'pagina' => $pag, 'posicion' => $pos];
            }
            if (!$firmantes) { $errores[] = 'Defina al menos un firmante.'; }
            $cedulas = array_column($firmantes, 'cedula');
            if (count($cedulas) !== count(array_unique($cedulas))) {
                $errores[] = 'Dos firmantes tienen la misma cédula.';
            }
            // dos sellos no pueden caer en el mismo lugar de la misma pagina
            $lugares = array_map(fn($f) => $f['pagina'] . '|' . $f['posicion'], $firmantes);
            if (count($lugares) !== count(array_unique($lugares))) {
                $errores[] = 'Dos firmantes tienen el sello en la MISMA página y posición: sepárelos.';
            }
        }

        if (!$errores) {
            try {
                $r = firCrearPdfLibre($db, $titulo, $firmantes, $bytes);
                @unlink(FPL_TMP_DIR . "/$tmpId.pdf");
                eqrBitacora(null, null, 'fir_pdf_libre_creado',
                    ['codigo' => $r['codigo'], 'titulo' => $titulo, 'firmantes' => count($firmantes)]);
                // correo al primer firmante con su enlace (por si no es usted)
                $doc = firDocumentoPorId($db, $r['documento_id']);
                $f1 = firFirmasDe($db, $r['documento_id'])[0];
                (new Notificador())->notificarTurnoDoc($db, $doc, $f1,
                    eqrUrlFirma($r['token']), (string)$f1['token_expira']);
                // y directo a la pantalla de firma del primer firmante
                header('Location: ../firmar.php?t=' . $r['token']);
                exit;
            } catch (Throwable $ex) {
                $errores[] = 'No se pudo crear el documento: ' . $ex->getMessage();
            }
        }
        if ($tmpId !== '' && is_file(FPL_TMP_DIR . "/$tmpId.pdf")) { $paso = 2; }
    }
}

eqrHeader('Firmar un PDF', 'pdf_libre');
?>
<?php if ($errores): ?>
    <div class="alert alert-danger"><?php foreach ($errores as $er): ?><div><?= e($er) ?></div><?php endforeach; ?></div>
<?php endif; ?>

<?php if ($paso === 1): ?>
<div class="card p-4" style="max-width:760px">
    <h6>Paso 1 de 2: suba el PDF a firmar</h6>
    <p class="text-muted small">Sirve para firmar en línea <strong>cualquier PDF</strong> (memorandos,
        informes, oficios) con el mismo circuito de los formularios: cada firmante recibe su enlace
        personal por correo, firma con su archivo .p12 y el sello (estilo FirmaEC) se estampa en la
        página y posición que usted elija. El PDF no debe estar protegido con contraseña ni tener
        firmas o campos de formulario previos.</p>
    <form method="post" enctype="multipart/form-data">
        <?= eqrCsrfCampo() ?>
        <input type="hidden" name="accion" value="subir">
        <div class="mb-3">
            <label class="form-label">Archivo PDF * <span class="text-muted">(máx. 15 MB)</span></label>
            <input type="file" name="pdf" class="form-control" accept="application/pdf,.pdf" required>
        </div>
        <div class="mb-3">
            <label class="form-label">Título del documento</label>
            <input name="titulo" class="form-control" maxlength="200" value="<?= e($titulo) ?>"
                   placeholder="Ej: Informe técnico de noviembre (si lo deja vacío, se usa el nombre del archivo)">
        </div>
        <button class="btn btn-success"><i class="bi bi-upload"></i> Subir y continuar</button>
    </form>
</div>

<?php else: // paso 2
    $v = fn($k) => e((string)($_POST[$k] ?? ''));
    $nPag = count($insp['paginas']);
?>
<div class="row g-3">
    <div class="col-lg-6">
        <div class="card p-4">
            <h6>Paso 2 de 2: firmantes y posición de cada sello</h6>
            <p class="text-muted small mb-2">Documento de <strong><?= $nPag ?></strong> página<?= $nPag === 1 ? '' : 's' ?>.
                El firmante 1 firma de inmediato al crear; los demás reciben su enlace por correo, en orden.
                Quien inicia no puede rechazar; los demás sí.</p>
            <form method="post">
                <?= eqrCsrfCampo() ?>
                <input type="hidden" name="accion" value="crear">
                <input type="hidden" name="tmp" value="<?= e($tmpId) ?>">
                <div class="mb-3">
                    <label class="form-label">Título del documento *</label>
                    <input name="titulo" class="form-control" maxlength="200" required value="<?= e($titulo) ?>">
                </div>
                <?php for ($i = 1; $i <= 4; $i++): ?>
                <div class="border rounded p-2 mb-2">
                    <strong class="small text-success">Firmante <?= $i ?><?= $i === 1 ? ' (firma ya mismo)' : ($i === 2 ? '' : ' — opcional') ?></strong>
                    <div class="row g-2 mt-0">
                        <div class="col-md-4"><input name="f<?= $i ?>_nombre" class="form-control form-control-sm"
                               placeholder="Apellidos y nombres" value="<?= $v("f{$i}_nombre") ?>"></div>
                        <div class="col-md-2"><input name="f<?= $i ?>_cedula" class="form-control form-control-sm"
                               placeholder="Cédula" maxlength="10" inputmode="numeric" value="<?= $v("f{$i}_cedula") ?>"></div>
                        <div class="col-md-3"><input name="f<?= $i ?>_correo" type="email" class="form-control form-control-sm"
                               placeholder="Correo" value="<?= $v("f{$i}_correo") ?>"></div>
                        <div class="col-md-3"><input name="f<?= $i ?>_cargo" class="form-control form-control-sm"
                               placeholder="Cargo (opcional)" value="<?= $v("f{$i}_cargo") ?>"></div>
                        <div class="col-md-4"><label class="form-label small mb-0">Página del sello</label>
                            <input name="f<?= $i ?>_pagina" type="number" min="1" max="<?= $nPag ?>"
                                   class="form-control form-control-sm" value="<?= $v("f{$i}_pagina") ?: $nPag ?>"></div>
                        <div class="col-md-8"><label class="form-label small mb-0">Posición del sello</label>
                            <select name="f<?= $i ?>_posicion" class="form-select form-select-sm">
                                <?php $sel = (string)($_POST["f{$i}_posicion"] ?? 'abajo-izquierda'); ?>
                                <?php foreach ($posiciones as $k => $nom): ?>
                                    <option value="<?= e($k) ?>" <?= $k === $sel ? 'selected' : '' ?>><?= e($nom) ?></option>
                                <?php endforeach; ?>
                            </select></div>
                    </div>
                </div>
                <?php endfor; ?>
                <div class="mt-3">
                    <button class="btn btn-success"><i class="bi bi-pen"></i> Crear y pasar a la firma 1</button>
                    <a href="fir_pdf_nuevo.php" class="btn btn-outline-secondary">Empezar de nuevo</a>
                </div>
                <p class="text-muted small mt-2">Al crear, usted pasa a la pantalla de firma del firmante 1
                    (quien además recibe su enlace por correo). El sello mide 180 × 61 pt: revise en la
                    vista previa que la zona elegida esté libre de texto.</p>
            </form>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card p-2" style="height:80vh">
            <iframe src="fir_pdf_tmp.php?f=<?= e($tmpId) ?>" style="border:0;width:100%;height:100%"
                    title="Vista previa del PDF"></iframe>
        </div>
    </div>
</div>
<?php endif; ?>
<?php eqrFooter();
