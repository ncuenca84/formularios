<?php
/** Fase 8: Formulario 9 (Acuerdo de permisos QUIPUX) — circuito variable. */
declare(strict_types=1);
require __DIR__ . '/guard.php';
require 'vendor/autoload.php';
require 'includes/eqr/fir_flujo.php';
require 'config/fir_schema.php';
use Dompdf\Dompdf; use Dompdf\Options;
$db = getDB();
$SCR = PRUEBAS_TMP;
foreach (firMigrar($db) as $l) {}          // idempotente (crea config/meta del form 9)
pruebasGenerarCertsValidos();

$db->exec("DELETE FROM fir_firmas WHERE documento_id IN (SELECT id FROM fir_documentos WHERE codigo LIKE 'TEST-Q%')");
$db->exec("DELETE FROM eqr_notificaciones WHERE documento_id IN (SELECT id FROM fir_documentos WHERE codigo LIKE 'TEST-Q%')");
$db->exec("DELETE FROM fir_documentos WHERE codigo LIKE 'TEST-Q%'");
exec('rm -rf storage/documentos/TEST-Q*');

// Autoridades de prueba (cédulas que casan con los certificados válidos)
$config = array_merge(getAllConfig(), [
    'aiq_nombre' => 'Juan Carlos Bolaños Tarapues', 'aiq_cedula' => '1710000025',
    'aiq_cargo' => 'Administrador Institucional de Quipux', 'aiq_correo' => 'aiq@arconel.gob.ec',
    'dgda_nombre' => 'Directora DGDA', 'dgda_cedula' => '1710000009',
    'dgda_cargo' => 'Directora de Gestión Documental', 'dgda_correo' => 'dgda@arconel.gob.ec',
]);

$base = [
    'nombre_completo' => 'Servidor Habilitado QUIPUX', 'cedula' => '1710000009',
    'correo' => 'servidor@arconel.gob.ec', 'cargo' => 'Analista', 'area' => 'Secretaría General',
    'autorizador_nombre' => 'Jefe Inmediato', 'autorizador_cedula' => '1710000017',
    'autorizador_correo' => 'jefe@arconel.gob.ec', 'autorizador_cargo' => 'Director',
];

echo "== 1. Detección de DGDA según permisos marcados ==\n";
ok(firQuipuxRequiereDGDA(['permiso_a' => '1', 'permiso_c' => '1']) === false, 'permisos sin DGDA: no requiere DGDA');
ok(firQuipuxRequiereDGDA(['permiso_a' => '1', 'permiso_b' => '1']) === true, 'un permiso DGDA (b): requiere DGDA');
ok(count(firQuipuxPermisosSeleccionados(['permiso_a' => '1', 'permiso_m' => '1'])) === 2, 'dos permisos seleccionados');

echo "== 2. Circuito SIN DGDA = 3 firmantes (solicitante, jefe, AIQ) ==\n";
$postSin = $base + ['permiso_a' => '1', 'justif_a' => 'uso de listas'];
[$fs, $es] = firFirmantesPorTipo(9, $postSin, $config, 'arconel.gob.ec');
ok(!$es, 'sin errores');
ok(count($fs) === 3, 'tres firmantes');
ok($fs[0]['rol'] === 'solicitante' && $fs[1]['rol'] === 'jefe_inmediato' && $fs[2]['rol'] === 'aiq', 'orden: solicitante, jefe, AIQ');
ok($fs[2]['nombre'] === 'Juan Carlos Bolaños Tarapues', 'el AIQ es la autoridad fija configurada');

echo "== 3. Circuito CON permiso DGDA = 4 firmantes (+DGDA) ==\n";
$postCon = $base + ['permiso_b' => '1', 'justif_b' => 'necesito ver la bandeja'];
[$fc, $ec] = firFirmantesPorTipo(9, $postCon, $config, 'arconel.gob.ec');
ok(!$ec && count($fc) === 4, 'cuatro firmantes');
ok($fc[3]['rol'] === 'dgda', 'el 4º firmante es la DGDA');
ok($fc[3]['nombre'] === 'Directora DGDA', 'sin override, la DGDA sale del panel (Autoridades)');

echo "== 3b. La DGDA es EDITABLE en el formulario (override del panel) ==\n";
$postOverride = $postCon + [
    'firma_dgda_nombre' => 'Catherine Verónica Hidalgo Albán', 'firma_dgda_cedula' => '1710000033',
    'firma_dgda_correo' => 'catherine.hidalgo@arconel.gob.ec', 'firma_dgda_cargo' => 'Directora DGDA',
];
[$fo, $eo] = firFirmantesPorTipo(9, $postOverride, $config, 'arconel.gob.ec');
ok(!$eo && $fo[3]['nombre'] === 'Catherine Verónica Hidalgo Albán' && $fo[3]['cedula'] === '1710000033',
   'lo escrito en el formulario reemplaza a la DGDA del panel (no detiene el trámite)');

echo "== 4. Errores de configuración de autoridades ==\n";
$sinAiq = array_merge($config, ['aiq_correo' => '']);
[, $e1] = firFirmantesPorTipo(9, $postSin, $sinAiq, 'arconel.gob.ec');
ok((bool)preg_grep('/Administrador Institucional de Quipux/', $e1), 'falta AIQ: error claro');
$sinDgda = array_merge($config, ['dgda_correo' => '']);
[, $e2] = firFirmantesPorTipo(9, $postCon, $sinDgda, 'arconel.gob.ec');
ok((bool)preg_grep('/DGDA/', $e2), 'permiso requiere DGDA pero falta configurarla: error claro');

echo "== 5. De punta a punta: PDF real + firma de los 4 ==\n";
$codigo = 'TEST-Q' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
$datos = array_map('strval', $postCon) + [
    'codigo' => $codigo, 'fecha' => date('d/m/Y'),
    'tipo_formulario' => 'Acuerdo de Responsabilidad de Permisos QUIPUX',
    'permiso_a' => '1', 'justif_a' => 'administrar listas',   // además de permiso_b (DGDA)
];
$meta = getFormularioMeta(9);
ok(($meta['codigo_doc'] ?? '') === 'GTIC.PA.FO.07', 'metadatos del form 9 sembrados (código en el encabezado)');
$logoDataUri = getLogoDataUri('logo_path');
$logoSecundarioDataUri = getLogoDataUri('logo_secundario_path');
$conOrden = []; foreach ($fc as $i => $f) { $conOrden[] = $f + ['orden' => $i + 1]; }
$paginaFirmasHtml = firPaginaFirmasHtml($codigo, $conOrden, $config['color_primario'] ?? '#003366');
$html = require 'templates/pdf_form9.php';
$o = new Options(); $o->set('isHtml5ParserEnabled', true); $o->set('defaultFont', 'Helvetica');
$pdf = new Dompdf($o); $pdf->loadHtml($html); $pdf->setPaper('A4', 'portrait'); $pdf->render();
$bytes = $pdf->output();
ok(strlen($bytes) > 3000, 'PDF del formulario 9 generado');

$r = firCrearDocumento($db, $codigo, 9, 'Acuerdo de Responsabilidad de Permisos QUIPUX', null, $fc, $bytes);
$docId = (int)$r['documento_id'];
$certs = ['1710000009' => 'valido1.p12', '1710000017' => 'valido2.p12', '1710000025' => 'valido3.p12'];
$tok = $r['token'];
for ($i = 1; $i <= 4; $i++) {
    $ctx = firFirmaPorToken($db, $tok);
    $ced = $ctx['firma']['cedula'];
    $cert = $certs[$ced] ?? 'valido1.p12';   // la DGDA (1710000009) reusa valido1
    $prep = firPrepararFirma($ctx['documento'], $ctx['firma']);
    $hex = firmaCli($cert, $prep['bytesB64'], "q_$i.der");
    $rr = firCompletarFirma($db, $ctx['documento'], $ctx['firma'], $hex, 'firmante:' . $ced);
    ok($rr['ok'], "firma $i/4 (" . $ctx['firma']['rol'] . ") aceptada" . ($rr['completo'] ? ' (COMPLETO)' : ''));
    if ($i < 4) { $fp = firFirmaPendiente($db, $docId); $tok = firTokenNuevo($db, (int)$fp['id'])['token']; }
}
$doc = firDocumentoPorId($db, $docId);
ok($doc['estado'] === 'completado', 'documento QUIPUX completado con sus 4 firmas');
copy(firDocPath($codigo), "$SCR/form9_quipux_firmado.pdf");

echo "\nTODO PASÓ (Formulario 9 — permisos QUIPUX). Resultado: $SCR/form9_quipux_firmado.pdf\n";
