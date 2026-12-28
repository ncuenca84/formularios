<?php
/**
 * Fase 10: reportes del panel. Los datos de prueba van en el año 2001 y dentro
 * de una transaccion que se deshace al final: no quedan en la base.
 */
declare(strict_types=1);
require __DIR__ . '/guard.php';
require 'includes/functions.php';
require 'includes/eqr/reportes.php';
use Dompdf\Dompdf;
$db = getDB();
require_once 'config/eqr_schema.php';
eqrMigrar($db);
$db->beginTransaction();

$ins = function (string $tabla, array $d) use ($db): int {
    $db->prepare("INSERT INTO $tabla (" . implode(',', array_keys($d)) . ') VALUES (' . implode(',', array_fill(0, count($d), '?')) . ')')
       ->execute(array_values($d));
    return (int)$db->lastInsertId();
};
$antesFuera = eqrRepFuera($db)['resumen']['Equipos fuera'];
$antesInv = eqrRepInventario($db)['resumen'];
$antesPend = eqrRepPendientes($db)['resumen'];

$con = $ins('eqr_contratos', ['numero' => 'CONTRATO-PRUEBA-F10']);
$bien = (int)$db->query("SELECT id FROM eqr_contratos WHERE numero = " . $db->quote(EQR_CONTRATO_BIENES))->fetchColumn();
$eq = fn($n, $c = null, $x = []) => $ins('eqr_equipos', $x + ['contrato_id' => $c ?? $con, 'codigo_interno' => "TEST-R$n",
    'marca' => $c ? '' : 'DELL', 'modelo' => $c ? '' : 'L5420', 'serie' => "F10-$n", 'estado' => 'asignado', 'custodio_area' => 'dtic ']);
$a = $eq(1); $b = $eq(2, null, ['custodio_area' => 'DTIC']); $i = $eq(3, $bien); $eq(4, null, ['estado' => 'retirado']);
$k = 0;
$tr = function (string $tipo, int $e, array $x = []) use ($ins, $con, &$k): int {
    return $ins('eqr_tramites', $x + ['codigo' => 'TRM-F10-' . ++$k, 'tipo' => $tipo, 'equipo_id' => $e, 'contrato_id' => $con,
        'estado' => 'completado', 'completado_en' => '2001-03-10 10:00:00', 'entrega_nombre' => 'ANA', 'entrega_area' => 'DTIC']);
};

echo "== 1. Salidas ==\n";
$s = fn($e, $f, $x = []) => $tr('salida', $e, $x + ['salida_fecha' => $f, 'salida_motivo' => 'Teletrabajo']);
$s1 = $s($a, '2001-03-01', ['salida_retorno_registrado' => '2001-03-05 09:00:00']);
$s2 = $s($a, '2001-03-31', ['salida_retorno_registrado' => '2001-04-02 09:00:00', 'entrega_area' => ' dtic']);
$s3 = $s($i, '2001-03-15', ['salida_motivo' => 'Comisión']);
$s($b, '2001-04-01');                                  // fuera del periodo
$s($b, '2001-03-10', ['estado' => 'en_firma']);        // sin firmas completas: no salio
$ins('eqr_bitacora', ['tramite_id' => $s2, 'accion' => 'retorno_registrado', 'usuario' => 'sistema:plazo_vencido']);
eqrFlujoBitacora($db, $a, $s1, 'salida_qr_consulta', ['autorizada' => true, 'motivo' => ''], 'porteria');
eqrFlujoBitacora($db, $a, $s2, 'salida_qr_consulta', ['autorizada' => false, 'motivo' => 'VENCIÓ'], 'porteria');
$r = eqrRepSalidas($db, '2001-03-01', '2001-03-31');
ok($r['resumen'] === ['Salidas autorizadas' => 3, 'Equipos distintos' => 2, 'Siguen fuera' => 1, 'Con QR consultado' => 1],
   'cuenta el período con ambos extremos, sin trámites incompletos');
ok($r['grupos']['Por área'] === ['DTIC' => 3], 'une áreas escritas distinto');
ok($r['grupos']['Por propiedad'] === ['Rentado' => 2, 'Institucional' => 1], 'separa rentados e institucionales');
$ret = array_column($r['filas'], 8);
ok($ret === ['Registrado el 05/03/2001', 'Sigue fuera', 'Cerrada al vencer el plazo'], 'distingue retorno registrado, abierto y cierre automático');
ok(eqrRepSalidas($db, '1999-01-01', '1999-12-31')['filas'] === [], 'período vacío');

echo "== 2. Fuera ahora ==\n";
$s($b, '2099-01-01');   // autorizada a futuro: aun no sale
ok(eqrRepFuera($db)['resumen']['Equipos fuera'] - $antesFuera === 2, 'solo las abiertas que ya empezaron');

echo "== 3. Movimientos ==\n";
$tr('asignacion', $a, ['fecha_acta' => '2001-02-15', 'recibe_nombre' => 'LUIS']);   // firmada en marzo, acta de febrero
$tr('devolucion', $a);
$tr('traspaso', $a, ['estado' => 'anulado']);
$m = eqrRepMovimientos($db, '2001-02-01', '2001-02-28');
ok($m['resumen']['Total'] === 1 && $m['resumen']['Asignación'] === 1, 'usa la fecha del acta, no la de la firma');
$m = eqrRepMovimientos($db, '2001-03-01', '2001-03-31');
ok($m['resumen']['Total'] === 1 && $m['filas'][0][6] === 'ANA' && $m['filas'][0][7] === 'DTIC', 'devolución: del funcionario a la DTIC, sin anulados');

echo "== 4. Inventario ==\n";
$inv = eqrRepInventario($db)['resumen'];
ok($inv['Total'] - $antesInv['Total'] === 2, 'sin retirados ni bienes institucionales');

echo "== 5. Firmas pendientes ==\n";
$p = $tr('traspaso', $a, ['estado' => 'en_firma', 'created_at' => '2001-01-01 00:00:00']);
$f = fn($o, $e, $x = []) => $ins('eqr_firmas', $x + ['tramite_id' => $p, 'orden' => $o, 'rol' => 'custodio', 'cedula' => '1', 'nombre' => "F10 FIRMANTE $o", 'estado' => $e]);
$f(1, 'firmado', ['fecha_firma' => date('Y-m-d H:i:s', strtotime('-7 days'))]);
$f(2, 'pendiente', ['token_expira' => '2001-01-01 00:00:00']);
$f(3, 'en_espera');
$r = eqrRepPendientes($db);
ok($r['resumen']['Firmas pendientes'] - $antesPend['Firmas pendientes'] === 1, 'solo a quien le toca');
$fila = array_values(array_filter($r['filas'], fn($x) => $x[1] === 'F10 FIRMANTE 2'))[0];
ok(in_array($fila[0], [6, 7, 8], true) && $fila[6] === 'VENCIDO', 'los días corren desde la firma anterior; enlace vencido marcado');

echo "== 6. Formularios ==\n";
$ins('solicitudes', ['codigo' => 'SOL-F10-1', 'nombre_completo' => 'O&#039;Neil', 'cedula' => '1', 'correo' => 'x', 'cargo' => '', 'area' => 'TI &amp; Redes',
    'tipo_formulario' => 'VPN', 'fecha_solicitud' => '2001-03-31 23:30:00', 'estado' => 'aprobada']);
$r = eqrRepFormularios($db, '2001-03-01', '2001-03-31');
ok($r['resumen']['Aprobada'] === 1, 'incluye el último día completo');
ok($r['filas'][0][2] === "O'Neil" && $r['filas'][0][3] === 'TI & Redes', 'textos sin códigos HTML');

echo "== 7. Excel y PDF ==\n";
$csv = eqrRepCsv(['columnas' => ['A', 'B'], 'filas' => [['=1+1', 'Ñandú;x'], [5, 'ok']]]);
ok($csv === "\xEF\xBB\xBFA;B\n'=1+1;\"Ñandú;x\"\n5;ok\n", 'CSV con acentos, separador escapado y fórmulas neutralizadas');
foreach (eqrReportes() as $clave => [$titulo, , $per, $fn]) {
    $r = $per ? $fn($db, '2001-01-01', '2001-12-31') : $fn($db);
    foreach ($r['filas'] as $x) { if (count($x) !== count($r['columnas'])) { ok(false, "$clave: columnas descuadradas"); } }
    $pdf = new Dompdf();
    $pdf->loadHtml(eqrRepPdfHtml($r, $titulo, 'Prueba', [], '', 'Prueba'));
    $pdf->setPaper('A4', 'landscape');
    $pdf->render();
    ok(str_starts_with($pdf->output(), '%PDF') && count($r['filas']) > 0, "$clave: datos y PDF");
}
ok(eqrRepFecha('2026-02-31', 'x') === 'x' && eqrRepFecha('2026-02-28', 'x') === '2026-02-28', 'fechas imposibles descartadas');

$db->rollBack();
echo "\nTODO PASÓ (reportes).\n";
