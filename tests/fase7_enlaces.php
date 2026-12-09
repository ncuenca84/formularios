<?php
/**
 * Fase 7: robustez de los ENLACES de firma.
 *  - Autoservicio de reenvío por cédula (regenera token + reinicia intentos).
 *  - Envío del enlace de la 1ª firma al administrador/delegado.
 * CLI local; usa datos de prueba (TEST-7%, CONTRATO-PRUEBA-F7) y los borra.
 */
declare(strict_types=1);
require __DIR__ . '/guard.php';
require 'includes/eqr/flujo.php';
require 'includes/eqr/fir_flujo.php';
require_once 'config/eqr_schema.php';
require_once 'config/fir_schema.php';
$db = getDB();
eqrMigrar($db);
firMigrar($db);

// ---------- 0. datos de prueba limpios ----------
$db->exec("DELETE FROM eqr_firmas WHERE tramite_id IN (SELECT id FROM eqr_tramites WHERE equipo_id IN (SELECT id FROM eqr_equipos WHERE codigo_interno LIKE 'TEST-7%'))");
$db->exec("DELETE FROM eqr_bitacora WHERE equipo_id IN (SELECT id FROM eqr_equipos WHERE codigo_interno LIKE 'TEST-7%')");
$db->exec("DELETE FROM eqr_notificaciones WHERE tramite_id IN (SELECT id FROM eqr_tramites WHERE equipo_id IN (SELECT id FROM eqr_equipos WHERE codigo_interno LIKE 'TEST-7%'))");
$db->exec("DELETE FROM eqr_tramites WHERE equipo_id IN (SELECT id FROM eqr_equipos WHERE codigo_interno LIKE 'TEST-7%')");
$db->exec("DELETE FROM eqr_equipos WHERE codigo_interno LIKE 'TEST-7%'");
$db->exec("DELETE FROM eqr_contratos WHERE numero = 'CONTRATO-PRUEBA-F7'");
exec("rm -rf storage/actas/TRM-*");

$ADMIN = '1710000009'; $ANT = '1710000017'; $NUE = '1710000025';
foreach ([$ADMIN, $ANT, $NUE] as $c) {
    if (!eqrValidarCedula($c)) { echo "cédula de prueba inválida: $c\n"; exit(1); }
}

$textos = require 'config/eqr_textos_default.php';
$db->prepare("INSERT INTO eqr_contratos (numero, proceso, objeto, proveedor, total_equipos,
    admin_nombre, admin_cedula, admin_cargo, admin_correo, admin_calidad,
    texto_compromisos, texto_consideraciones, texto_aceptacion, activo)
    VALUES ('CONTRATO-PRUEBA-F7','PROC-F7','ARRENDAMIENTO F7','PROVEEDOR F7',5,
    'Administrador F7','$ADMIN','Director TIC','admin.f7@arconel.gob.ec',
    'Administrador del Contrato', ?, ?, ?, 0)")
   ->execute([$textos['compromisos'], $textos['consideraciones'], $textos['aceptacion']]);
$contratoId = (int)$db->lastInsertId();
$contrato = $db->query("SELECT * FROM eqr_contratos WHERE id = $contratoId")->fetch();

$db->prepare("INSERT INTO eqr_equipos (contrato_id, codigo_interno, tipo, marca, modelo, serie, estado,
    custodio_cedula, custodio_nombre, custodio_correo, custodio_cargo, custodio_area)
    VALUES (?, 'TEST-7001', 'Portátil', 'HP', 'ProBook', 'SERIE-F7-1', 'asignado',
    '$ANT', 'Custodio Anterior F7', 'anterior.f7@arconel.gob.ec', 'Analista', 'DTIC')")
   ->execute([$contratoId]);
$equipo = $db->query("SELECT * FROM eqr_equipos WHERE id = " . (int)$db->lastInsertId())->fetch();

$datos = [
    'entrega_cedula' => $ANT, 'entrega_nombre' => 'Custodio Anterior F7',
    'entrega_correo' => 'anterior.f7@arconel.gob.ec', 'entrega_cargo' => 'Analista', 'entrega_area' => 'DTIC',
    'recibe_cedula' => $NUE, 'recibe_nombre' => 'Custodio Nuevo F7',
    'recibe_correo' => 'nuevo.f7@arconel.gob.ec', 'recibe_cargo' => 'Especialista', 'recibe_area' => 'DTIC',
    'motivo' => 'F7', 'estado_fisico_reportado' => 'Bueno', 'accesorios' => 'Cargador',
];
$tramiteId = eqrCrearTramite($db, 'traspaso', $equipo, $contrato, $datos, 'admin:f7');
$tramite = eqrTramitePorId($db, $tramiteId);
echo "== Trámite F7 creado (" . $tramite['codigo'] . ") ==\n";
$f1 = eqrFirmaPendiente($db, $tramiteId);
ok($f1 && (int)$f1['orden'] === 1 && $f1['rol'] === 'administrador', 'orden 1 = administrador, pendiente');
ok($f1['token_hash'] === null, 'la 1ª firma arranca SIN token (se firma en el panel)');

echo "== 1. Enviar el enlace de la 1ª firma al administrador (punto 3) ==\n";
eqrEnviarEnlacePrimeraFirma($db, $tramite, 'admin:f7');   // el correo falla (SMTP), el token NO
$f1 = eqrFirmaPendiente($db, $tramiteId);
ok($f1['token_hash'] !== null, 'la 1ª firma AHORA tiene token (enlace para el administrador)');
$bitAdmin = (int)$db->query("SELECT COUNT(*) FROM eqr_bitacora WHERE tramite_id = $tramiteId AND accion='enlace_admin_enviado'")->fetchColumn();
ok($bitAdmin === 1, 'queda registrado en la bitácora (enlace_admin_enviado)');

echo "== 2. Autoservicio de reenvío por cédula: regenera token y REINICIA intentos (punto 2) ==\n";
// simular intentos fallidos acumulados en la 1ª firma
$db->prepare("UPDATE eqr_firmas SET intentos_fallidos = 5 WHERE id = ?")->execute([(int)$f1['id']]);
$hashAntes = $db->query("SELECT token_hash FROM eqr_firmas WHERE id = " . (int)$f1['id'])->fetchColumn();
$res = eqrReenviarEnlacePorCedula($db, $ADMIN);
ok($res['cedula_ok'] === true, 'cédula válida aceptada');
$f1n = $db->query("SELECT * FROM eqr_firmas WHERE id = " . (int)$f1['id'])->fetch();
ok($f1n['token_hash'] !== null && $f1n['token_hash'] !== $hashAntes, 'el token se regeneró (enlace nuevo, el anterior muere)');
ok((int)$f1n['intentos_fallidos'] === 0, 'los intentos fallidos se reiniciaron a 0');

echo "== 3. No reenvía a quien NO está en su turno ==\n";
// el nuevo custodio (orden 3) está 'en_espera': no debe recibir enlace
$f3 = $db->query("SELECT * FROM eqr_firmas WHERE tramite_id = $tramiteId AND cedula = '$NUE'")->fetch();
ok($f3 && $f3['estado'] === 'en_espera' && $f3['token_hash'] === null, 'el 3er firmante está en espera, sin token');
$res = eqrReenviarEnlacePorCedula($db, $NUE);
$f3b = $db->query("SELECT * FROM eqr_firmas WHERE id = " . (int)$f3['id'])->fetch();
ok($f3b['token_hash'] === null, 'a quien está en espera NO se le genera enlace');

echo "== 4. Cédula inválida: no hace nada ==\n";
$res = eqrReenviarEnlacePorCedula($db, '0000000000');
ok($res['cedula_ok'] === false && $res['enviados'] === 0, 'cédula inválida rechazada sin enviar nada');

echo "== 5. Enviar enlace al admin ya no aplica si la 1ª firma no está pendiente ==\n";
$db->prepare("UPDATE eqr_firmas SET estado = 'firmado' WHERE id = ?")->execute([(int)$f1['id']]);
$r = eqrEnviarEnlacePrimeraFirma($db, eqrTramitePorId($db, $tramiteId), 'admin:f7');
ok($r['ok'] === false && strpos((string)$r['error'], 'ya no está pendiente') !== false,
   'si el administrador ya firmó, el botón no reenvía');

echo "\nTODO PASÓ (robustez de enlaces de firma).\n";
