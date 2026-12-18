<?php
/**
 * Flujo de tramites y circuito de firmas del modulo de Equipos Rentados.
 *
 * Reglas (seccion 3.2 del plan, NO cambiar sin consultar):
 *  - Solo el administrador del contrato crea tramites, desde el panel.
 *  - Firma 1 = administrador, al crear. Los demas firman uno por uno, en orden.
 *  - El custodio cambia SOLO al completarse la ultima firma (en transaccion).
 *  - Tokens de 32 bytes; en BD solo su hash SHA-256. Se invalidan al usarse,
 *    al rechazar, al anular o al reenviar.
 *  - El acta se genera una vez y nunca se regenera: solo crece con firmas.
 */

require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/PdfSigner.php';
require_once __DIR__ . '/CmsVerifier.php';
require_once __DIR__ . '/Notificador.php';
require_once __DIR__ . '/acta_pdf.php';

date_default_timezone_set('America/Guayaquil');

const EQR_MAX_INTENTOS_FIRMA = 8;

/** Valida una cedula ecuatoriana (10 digitos, modulo 10). Compartida con el admin. */
if (!function_exists('eqrValidarCedula')) {
    function eqrValidarCedula(string $c): bool
    {
        if (!preg_match('/^\d{10}$/', $c)) { return false; }
        $prov = (int)substr($c, 0, 2);
        if (($prov < 1 || $prov > 24) && $prov !== 30) { return false; }
        if ((int)$c[2] > 5) { return false; }
        $suma = 0;
        for ($i = 0; $i < 9; $i++) {
            $d = (int)$c[$i];
            if ($i % 2 === 0) { $d *= 2; if ($d > 9) { $d -= 9; } }
            $suma += $d;
        }
        return ((10 - ($suma % 10)) % 10) === (int)$c[9];
    }
}

/** Roles de firma por tipo de tramite: orden => [rol, prefijo de datos en el tramite]. */
function eqrRolesTramite(string $tipo): array
{
    return match ($tipo) {
        'asignacion' => [1 => ['administrador', 'admin_contrato_'], 2 => ['nuevo_custodio', 'recibe_']],
        'traspaso'   => [1 => ['administrador', 'admin_contrato_'], 2 => ['custodio_anterior', 'entrega_'],
                         3 => ['nuevo_custodio', 'recibe_']],
        'devolucion' => [1 => ['administrador', 'admin_contrato_'], 2 => ['custodio', 'entrega_']],
        'reposicion' => [1 => ['administrador', 'admin_contrato_'], 2 => ['nuevo_custodio', 'recibe_']],
        'salida'     => [1 => ['custodio', 'entrega_'], 2 => ['jefe_inmediato', 'jefe_']],
        default => throw new InvalidArgumentException('Tipo de trámite no soportado.'),
    };
}

/** Bitacora con usuario explicito (sirve en paginas publicas y admin). */
function eqrFlujoBitacora(PDO $db, ?int $equipoId, ?int $tramiteId, string $accion,
                          array $detalle, string $usuario): void
{
    $stmt = $db->prepare("INSERT INTO eqr_bitacora (equipo_id, tramite_id, accion, detalle, usuario, ip)
                          VALUES (?, ?, ?, ?, ?, ?)");
    $stmt->execute([$equipoId, $tramiteId, $accion,
        json_encode($detalle, JSON_UNESCAPED_UNICODE), $usuario, $_SERVER['REMOTE_ADDR'] ?? null]);
}

/** Codigo unico TRM-AAAAMMDD-XXXX. */
function eqrGenerarCodigoTramite(PDO $db): string
{
    for ($i = 0; $i < 20; $i++) {
        $codigo = 'TRM-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        $stmt = $db->prepare("SELECT 1 FROM eqr_tramites WHERE codigo = ?");
        $stmt->execute([$codigo]);
        if (!$stmt->fetch()) { return $codigo; }
    }
    throw new RuntimeException('No se pudo generar un código de trámite único.');
}

/** ¿El equipo tiene un tramite de custodia abierto (borrador o en firma)? */
function eqrTramiteAbierto(PDO $db, int $equipoId): ?array
{
    $stmt = $db->prepare("SELECT id, codigo, tipo, estado FROM eqr_tramites
                          WHERE equipo_id = ? AND tipo IN ('asignacion','traspaso','devolucion','reposicion')
                          AND estado IN ('borrador','en_firma') LIMIT 1");
    $stmt->execute([$equipoId]);
    return $stmt->fetch() ?: null;
}

/**
 * Crea el tramite en estado BORRADOR: fila en eqr_tramites, firmas en orden
 * (la 1 'pendiente' para el administrador, el resto 'en_espera') y el acta PDF.
 * Devuelve el id del tramite. Todo o nada.
 */
function eqrCrearTramite(PDO $db, string $tipo, array $equipo, array $contrato,
                         array $datos, string $usuarioAdmin): int
{
    $roles = eqrRolesTramite($tipo);
    $codigo = eqrGenerarCodigoTramite($db);
    $delegado = trim((string)($contrato['delegado_cedula'] ?? '')) !== '';

    $tramite = [
        'codigo' => $codigo, 'tipo' => $tipo,
        'equipo_id' => (int)$equipo['id'], 'contrato_id' => (int)$contrato['id'],
        'estado' => 'borrador',
        'entrega_cedula' => $datos['entrega_cedula'] ?? null,
        'entrega_nombre' => $datos['entrega_nombre'] ?? null,
        'entrega_correo' => $datos['entrega_correo'] ?? null,
        'entrega_cargo' => $datos['entrega_cargo'] ?? null,
        'entrega_area' => $datos['entrega_area'] ?? null,
        'recibe_cedula' => $datos['recibe_cedula'] ?? null,
        'recibe_nombre' => $datos['recibe_nombre'] ?? null,
        'recibe_correo' => $datos['recibe_correo'] ?? null,
        'recibe_cargo' => $datos['recibe_cargo'] ?? null,
        'recibe_area' => $datos['recibe_area'] ?? null,
        // Quien firma por la DTIC: el DELEGADO vigente si el contrato tiene uno
        // (delegacion por memorando, solo actas de gestion); si no, el
        // administrador del contrato. Se copia al tramite (regla 3.1): un
        // cambio posterior no altera tramites en curso ni actas emitidas.
        'admin_contrato_nombre' => $delegado ? $contrato['delegado_nombre'] : $contrato['admin_nombre'],
        'admin_contrato_cedula' => $delegado ? $contrato['delegado_cedula'] : $contrato['admin_cedula'],
        'admin_contrato_cargo' => $delegado ? $contrato['delegado_cargo'] : $contrato['admin_cargo'],
        'admin_contrato_correo' => $delegado ? $contrato['delegado_correo'] : $contrato['admin_correo'],
        'admin_contrato_calidad' => $delegado
            ? 'Delegado del Administrador del Contrato'
              . (trim((string)($contrato['delegado_memorando'] ?? '')) !== ''
                 ? ' — ' . trim((string)$contrato['delegado_memorando']) : '')
            : $contrato['admin_calidad'],
        // Fecha que lleva el CUERPO del acta ("a los ... dias de ..."): la
        // elige el admin por temas contractuales; vacia = fecha de creacion.
        // Los sellos de firma siempre llevan la fecha real de cada firma.
        'fecha_acta' => $datos['fecha_acta'] ?? null,
        'motivo' => $datos['motivo'] ?? null,
        'estado_fisico_reportado' => $datos['estado_fisico_reportado'] ?? null,
        'accesorios' => $datos['accesorios'] ?? null,
        'observaciones' => $datos['observaciones'] ?? null,
        // Solo salidas (formulario 7)
        'jefe_cedula' => $datos['jefe_cedula'] ?? null,
        'jefe_nombre' => $datos['jefe_nombre'] ?? null,
        'jefe_correo' => $datos['jefe_correo'] ?? null,
        'jefe_cargo' => $datos['jefe_cargo'] ?? null,
        'salida_motivo' => $datos['salida_motivo'] ?? null,
        'salida_fecha' => $datos['salida_fecha'] ?? null,
        'salida_fecha_retorno' => $datos['salida_fecha_retorno'] ?? null,
        'salida_lugar' => $datos['salida_lugar'] ?? null,
        'solicitud_id' => $datos['solicitud_id'] ?? null,
        'verif_token' => $datos['verif_token'] ?? null,
        'creado_por' => $usuarioAdmin,
    ];

    $db->beginTransaction();
    try {
        $cols = implode(', ', array_keys($tramite));
        $ph = implode(', ', array_map(fn($k) => ":$k", array_keys($tramite)));
        $db->prepare("INSERT INTO eqr_tramites ($cols) VALUES ($ph)")->execute($tramite);
        $tramiteId = (int)$db->lastInsertId();

        $firmantes = [];
        $insF = $db->prepare("INSERT INTO eqr_firmas (tramite_id, orden, rol, cedula, nombre, correo, cargo, estado)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($roles as $orden => [$rol, $pref]) {
            $f = [
                'orden' => $orden, 'rol' => $rol,
                'cedula' => (string)($tramite[$pref . 'cedula'] ?? ''),
                'nombre' => (string)($tramite[$pref . 'nombre'] ?? ''),
                'correo' => (string)($tramite[$pref . 'correo'] ?? ''),
                'cargo' => (string)($tramite[$pref . 'cargo'] ?? ''),
            ];
            $insF->execute([$tramiteId, $orden, $rol, $f['cedula'], $f['nombre'], $f['correo'], $f['cargo'],
                            $orden === 1 ? 'pendiente' : 'en_espera']);
            $firmantes[] = $f;
        }

        // Acta: una sola vez. Si algo falla, rollback y se borra la carpeta.
        $tramiteCompleto = $tramite + ['id' => $tramiteId, 'created_at' => date('Y-m-d H:i:s')];
        $acta = eqrGenerarActa($tramiteCompleto, $equipo, $contrato, $firmantes);
        $rel = 'storage/actas/' . basename(eqrActaDir($codigo)) . '/acta.pdf';
        $db->prepare("UPDATE eqr_tramites SET pdf_original = ?, pdf_actual = ?, hash_actual = ? WHERE id = ?")
           ->execute([$rel, $rel, $acta['hash'], $tramiteId]);

        eqrFlujoBitacora($db, (int)$equipo['id'], $tramiteId, 'tramite_creado',
            ['codigo' => $codigo, 'tipo' => $tipo], $usuarioAdmin);
        $db->commit();
        return $tramiteId;
    } catch (Throwable $ex) {
        $db->rollBack();
        $dir = eqrActaDir($codigo);
        @unlink($dir . '/acta.pdf'); @unlink($dir . '/v0.pdf'); @unlink($dir . '/acta.state.json'); @rmdir($dir);
        throw $ex;
    }
}

function eqrTramitePorId(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("SELECT t.*, e.codigo_interno equipo_codigo, e.marca equipo_marca,
                                 e.modelo equipo_modelo, e.serie equipo_serie, e.estado equipo_estado
                          FROM eqr_tramites t JOIN eqr_equipos e ON e.id = t.equipo_id WHERE t.id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function eqrFirmasDeTramite(PDO $db, int $tramiteId): array
{
    $stmt = $db->prepare("SELECT * FROM eqr_firmas WHERE tramite_id = ? ORDER BY orden");
    $stmt->execute([$tramiteId]);
    return $stmt->fetchAll();
}

/** La firma cuyo turno esta activo (estado 'pendiente'). */
function eqrFirmaPendiente(PDO $db, int $tramiteId): ?array
{
    $stmt = $db->prepare("SELECT * FROM eqr_firmas WHERE tramite_id = ? AND estado = 'pendiente'
                          ORDER BY orden LIMIT 1");
    $stmt->execute([$tramiteId]);
    return $stmt->fetch() ?: null;
}

// =====================================================================
//  Tokens de firma
// =====================================================================

/** Crea un token nuevo para la firma (invalida el anterior) y lo devuelve EN CLARO. */
function eqrTokenNuevo(PDO $db, int $firmaId): array
{
    $token = bin2hex(random_bytes(32));
    $dias = max(1, (int)getConfig('eqr_dias_token', '15'));
    $expira = date('Y-m-d H:i:s', time() + $dias * 86400);
    $db->prepare("UPDATE eqr_firmas SET token_hash = ?, token_expira = ?, intentos_fallidos = 0 WHERE id = ?")
       ->execute([hash('sha256', $token), $expira, $firmaId]);
    return ['token' => $token, 'expira' => $expira];
}

function eqrUrlFirma(string $token): string
{
    $base = rtrim(trim(getConfig('eqr_url_base')), '/');
    if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
        // Respaldo si falta la URL base en la configuracion: el dominio actual.
        $base = 'https://' . $_SERVER['HTTP_HOST'];
    }
    return $base . '/firmar.php?t=' . $token;
}

/** Busca la firma por token en claro. Devuelve firma + tramite o null. */
function eqrFirmaPorToken(PDO $db, string $token): ?array
{
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) { return null; }
    $stmt = $db->prepare("SELECT * FROM eqr_firmas WHERE token_hash = ? LIMIT 1");
    $stmt->execute([hash('sha256', $token)]);
    $firma = $stmt->fetch();
    if (!$firma) { return null; }
    $tramite = eqrTramitePorId($db, (int)$firma['tramite_id']);
    if (!$tramite) { return null; }
    return ['firma' => $firma, 'tramite' => $tramite];
}

/** Valida que el token este vigente y sea el turno de esa firma. Devuelve ?string error. */
function eqrTokenProblema(array $firma, array $tramite): ?string
{
    if ($tramite['estado'] === 'anulado') { return 'El trámite fue anulado por el administrador.'; }
    if ($tramite['estado'] === 'rechazado') { return 'El trámite fue rechazado y ya no admite firmas.'; }
    if ($tramite['estado'] === 'completado') { return 'El trámite ya se completó: el acta tiene todas sus firmas.'; }
    if ($firma['estado'] === 'firmado') { return 'Usted ya firmó esta acta. Gracias.'; }
    if ($firma['estado'] === 'rechazado') { return 'Usted rechazó este trámite.'; }
    if ($firma['estado'] !== 'pendiente') { return 'Todavía no es su turno de firma. Recibirá un nuevo aviso cuando lo sea.'; }
    if ($firma['token_expira'] !== null && strtotime($firma['token_expira']) < time()) {
        return 'El enlace de firma venció. Solicite al administrador del contrato que se lo reenvíe.';
    }
    if ((int)$firma['intentos_fallidos'] >= EQR_MAX_INTENTOS_FIRMA) {
        return 'Se superó el número de intentos permitidos. Solicite al administrador un nuevo enlace.';
    }
    return null;
}

// =====================================================================
//  Preparar / completar una firma (nucleo criptografico)
// =====================================================================

function eqrRutaActaAbs(array $tramite): string
{
    return eqrActaPath($tramite['codigo']);
}

/**
 * Matriz del QR del sello visible (estilo FirmaEC): contiene los datos del
 * firmante y la referencia oficial de validacion www.firmadigital.gob.ec
 * (el sitio de FirmaEC del MINTEL).
 */
function eqrQrSelloFirma(array $firma): array
{
    $texto = "FIRMADO POR: " . mb_strtoupper($firma['nombre']) . "\n"
        . "RAZON: \nLOCALIZACION: \n"
        . "FECHA: " . date('c') . "\n"
        . "VALIDAR CON: www.firmadigital.gob.ec";
    $opts = new \chillerlan\QRCode\QROptions([
        'addQuietzone' => true,
        'quietzoneSize' => 2,
        'eccLevel' => \chillerlan\QRCode\Common\EccLevel::L,
    ]);
    $qr = new \chillerlan\QRCode\QRCode($opts);
    $qr->addByteSegment($texto);
    return $qr->getQRMatrix()->getMatrix(true);
}

/** Prepara la firma del firmante de turno. Devuelve bytes a firmar (B64). */
/**
 * Nombre que se muestra en el SELLO visible de la firma. Viene del CERTIFICADO
 * (.p12) del firmante —el nombre legal completo—, no de lo que se escribió en el
 * formulario. Si por algún motivo no llega el nombre del certificado, se usa el
 * del formulario como respaldo.
 */
function eqrNombreParaSello(?string $certCn, string $nombreFormulario): string
{
    $cn = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)$certCn);
    $cn = trim((string)preg_replace('/\s+/', ' ', (string)$cn));
    return $cn !== '' ? mb_substr($cn, 0, 120) : $nombreFormulario;
}

function eqrPrepararFirma(array $tramite, array $firma, ?string $certCn = null): array
{
    $rects = eqrRectsFirma();
    $signer = new PdfSigner();
    $prep = $signer->preparar(eqrRutaActaAbs($tramite), eqrActaStatePath($tramite['codigo']), [
        'nombre' => eqrNombreParaSello($certCn, (string)$firma['nombre']), 'cedula' => $firma['cedula'],
        'rol' => $firma['rol'], 'rect' => $rects[(int)$firma['orden']]['rect'],
        'qrMatrix' => eqrQrSelloFirma($firma),   // el QR se mantiene igual
    ]);
    return ['bytesB64' => base64_encode($prep['bytesAFirmar'])];
}

/**
 * Recibe la firma CMS del navegador, la inserta, VERIFICA (seccion 4.4) y,
 * si pasa, la acepta y avanza el circuito. Si es la ultima, aplica el cambio
 * de custodio en una transaccion y envia la alerta de cierre.
 *
 * @return array ['ok'=>bool,'mensaje'=>,'errores'=>[],'advertencias'=>[],'completo'=>bool]
 */
function eqrCompletarFirma(PDO $db, array $tramite, array $firma, string $firmaHex, string $actor): array
{
    $statePath = eqrActaStatePath($tramite['codigo']);
    $actaPath = eqrRutaActaAbs($tramite);
    $signer = new PdfSigner();
    $verifier = new CmsVerifier();

    $signed = $signer->completar($statePath, $firmaHex);
    $anterior = (string)file_get_contents($actaPath);
    $res = $verifier->verificarDocumento((string)file_get_contents($signed), $anterior,
                                         $firma['cedula']);
    if (!$res['ok']) {
        @unlink($signed);
        $db->prepare("UPDATE eqr_firmas SET intentos_fallidos = intentos_fallidos + 1 WHERE id = ?")
           ->execute([(int)$firma['id']]);
        eqrFlujoBitacora($db, (int)$tramite['equipo_id'], (int)$tramite['id'], 'firma_rechazada_verificacion',
            ['orden' => $firma['orden'], 'errores' => $res['errores']], $actor);
        return ['ok' => false, 'mensaje' => 'La firma fue RECHAZADA por la verificación del servidor.',
                'errores' => $res['errores'], 'advertencias' => $res['advertencias'], 'completo' => false];
    }

    $signer->aceptar($statePath, $signed, $actaPath);
    $hash = hash_file('sha256', $actaPath);
    $cert = $res['cert'];

    // El token NO se borra al firmar: el enlace sigue sirviendo (hasta su
    // vencimiento) para ver el acta y el estado, pero ya no permite firmar
    // de nuevo porque la firma queda en estado 'firmado'.
    $db->prepare("UPDATE eqr_firmas SET estado = 'firmado', fecha_firma = NOW(),
                    cert_cn = ?, cert_serial = ?, cert_emisor = ?, cert_desde = ?, cert_hasta = ?,
                    cadena_validada = ?, hash_resultante = ?, ip = ?, user_agent = ?
                  WHERE id = ?")
       ->execute([
            $cert['cn'] ?? '', (string)($cert['serial'] ?? ''), $cert['emisor'] ?? '',
            !empty($cert['desde']) ? date('Y-m-d H:i:s', strtotime($cert['desde'])) : null,
            !empty($cert['hasta']) ? date('Y-m-d H:i:s', strtotime($cert['hasta'])) : null,
            0, $hash,
            $_SERVER['REMOTE_ADDR'] ?? null, substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            (int)$firma['id'],
        ]);
    $db->prepare("UPDATE eqr_tramites SET hash_actual = ?, estado = IF(estado='borrador','en_firma',estado) WHERE id = ?")
       ->execute([$hash, (int)$tramite['id']]);
    eqrFlujoBitacora($db, (int)$tramite['equipo_id'], (int)$tramite['id'], 'firma_aceptada',
        ['orden' => $firma['orden'], 'rol' => $firma['rol'], 'cn' => $cert['cn'] ?? ''], $actor);

    // ¿hay siguiente firmante?
    $stmt = $db->prepare("SELECT * FROM eqr_firmas WHERE tramite_id = ? AND estado = 'en_espera' ORDER BY orden LIMIT 1");
    $stmt->execute([(int)$tramite['id']]);
    $siguiente = $stmt->fetch();

    $advertencias = $res['advertencias'];
    if ($siguiente) {
        $db->prepare("UPDATE eqr_firmas SET estado = 'pendiente' WHERE id = ?")->execute([(int)$siguiente['id']]);
        $tk = eqrTokenNuevo($db, (int)$siguiente['id']);
        $notif = new Notificador();
        $r = $notif->notificarTurno($db, eqrTramitePorId($db, (int)$tramite['id']), $siguiente,
                                    eqrUrlFirma($tk['token']), $tk['expira']);
        if (!$r['ok']) {
            $advertencias[] = 'El correo al siguiente firmante (' . $siguiente['correo'] . ') no se pudo enviar: '
                . $r['error'] . ' Puede reenviar el enlace desde la bandeja de trámites.';
        }
        return ['ok' => true, 'mensaje' => 'Firma aceptada. El enlace pasó al siguiente firmante: ' . $siguiente['nombre'] . '.',
                'errores' => [], 'advertencias' => $advertencias, 'completo' => false];
    }

    // Ultima firma: cerrar el tramite y aplicar el cambio de custodio (transaccion)
    eqrCerrarTramiteCompleto($db, (int)$tramite['id'], $actor);
    $tramiteFinal = eqrTramitePorId($db, (int)$tramite['id']);
    $firmas = eqrFirmasDeTramite($db, (int)$tramite['id']);
    $notif = new Notificador();
    $r = $notif->notificarCierre($db, $tramiteFinal, $firmas, $actaPath);
    if (!$r['ok']) {
        $advertencias[] = 'El acta quedó completa, pero algún correo de cierre no se pudo enviar: ' . $r['error'];
    }
    return ['ok' => true, 'mensaje' => 'Acta completada con todas sus firmas. El cambio de custodio quedó aplicado.',
            'errores' => [], 'advertencias' => $advertencias, 'completo' => true];
}

/**
 * Transaccion de cierre: tramite completado + cambio de custodio + bitacora.
 * asignacion/traspaso: el equipo pasa al "recibe". devolucion: vuelve a stock.
 */
function eqrCerrarTramiteCompleto(PDO $db, int $tramiteId, string $actor): void
{
    $db->beginTransaction();
    try {
        $t = eqrTramitePorId($db, $tramiteId);
        $db->prepare("UPDATE eqr_tramites SET estado = 'completado', completado_en = NOW() WHERE id = ?")
           ->execute([$tramiteId]);
        if (in_array($t['tipo'], ['asignacion', 'traspaso', 'reposicion'], true)) {
            $db->prepare("UPDATE eqr_equipos SET estado = 'asignado',
                            custodio_cedula = ?, custodio_nombre = ?, custodio_correo = ?,
                            custodio_cargo = ?, custodio_area = ? WHERE id = ?")
               ->execute([$t['recibe_cedula'], $t['recibe_nombre'], $t['recibe_correo'],
                          $t['recibe_cargo'], $t['recibe_area'], (int)$t['equipo_id']]);
            if ($t['recibe_cedula']) {
                $db->prepare("INSERT INTO eqr_personas (cedula, nombres, correo, cargo, area)
                              VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE nombres=VALUES(nombres),
                              correo=VALUES(correo), cargo=VALUES(cargo), area=VALUES(area)")
                   ->execute([$t['recibe_cedula'], $t['recibe_nombre'], $t['recibe_correo'],
                              $t['recibe_cargo'], $t['recibe_area']]);
            }
        } elseif ($t['tipo'] === 'devolucion') {
            $db->prepare("UPDATE eqr_equipos SET estado = 'en_stock', fuera_instalaciones = 0,
                            custodio_cedula = NULL, custodio_nombre = NULL, custodio_correo = NULL,
                            custodio_cargo = NULL, custodio_area = NULL WHERE id = ?")
               ->execute([(int)$t['equipo_id']]);
        } elseif ($t['tipo'] === 'salida') {
            // El custodio NO cambia: solo queda la marca de fuera de instalaciones
            $db->prepare("UPDATE eqr_equipos SET fuera_instalaciones = 1,
                            fecha_retorno_estimada = ? WHERE id = ?")
               ->execute([$t['salida_fecha_retorno'] ?: null, (int)$t['equipo_id']]);
            if (!empty($t['solicitud_id'])) {
                $db->prepare("UPDATE solicitudes SET estado = 'aprobada' WHERE id = ?")
                   ->execute([(int)$t['solicitud_id']]);
            }
        }
        eqrFlujoBitacora($db, (int)$t['equipo_id'], $tramiteId, 'tramite_completado',
            ['codigo' => $t['codigo'], 'tipo' => $t['tipo']], $actor);
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollBack();
        throw $ex;
    }
}

// =====================================================================
//  Rechazo, anulacion, reenvio, descarte de borrador
// =====================================================================

function eqrRechazarFirma(PDO $db, array $tramite, array $firma, string $motivo, string $actor): void
{
    $db->beginTransaction();
    try {
        // El token se conserva: al reabrir el enlace vera "Usted rechazó este trámite".
        $db->prepare("UPDATE eqr_firmas SET estado = 'rechazado', motivo_rechazo = ?,
                        fecha_firma = NOW() WHERE id = ?")
           ->execute([$motivo, (int)$firma['id']]);
        $db->prepare("UPDATE eqr_tramites SET estado = 'rechazado', motivo_rechazo_anulacion = ? WHERE id = ?")
           ->execute(['Rechazado por ' . $firma['nombre'] . ': ' . $motivo, (int)$tramite['id']]);
        eqrFlujoBitacora($db, (int)$tramite['equipo_id'], (int)$tramite['id'], 'tramite_rechazado',
            ['orden' => $firma['orden'], 'motivo' => $motivo], $actor);
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollBack();
        throw $ex;
    }
    if (!empty($tramite['solicitud_id'])) {
        $db->prepare("UPDATE solicitudes SET estado = 'rechazada' WHERE id = ?")
           ->execute([(int)$tramite['solicitud_id']]);
    }
    (new Notificador())->notificarRechazo($db, $tramite, $firma, $motivo);
}

function eqrAnularTramite(PDO $db, array $tramite, string $motivo, string $actor): void
{
    $db->prepare("UPDATE eqr_tramites SET estado = 'anulado', motivo_rechazo_anulacion = ? WHERE id = ?")
       ->execute([$motivo, (int)$tramite['id']]);
    $db->prepare("UPDATE eqr_firmas SET token_hash = NULL, token_expira = NULL
                  WHERE tramite_id = ? AND estado IN ('pendiente','en_espera')")
       ->execute([(int)$tramite['id']]);
    if (!empty($tramite['solicitud_id'])) {
        $db->prepare("UPDATE solicitudes SET estado = 'rechazada' WHERE id = ?")
           ->execute([(int)$tramite['solicitud_id']]);
    }
    eqrFlujoBitacora($db, (int)$tramite['equipo_id'], (int)$tramite['id'], 'tramite_anulado',
        ['motivo' => $motivo], $actor);
}

/** Reenvia el enlace al firmante de turno (token nuevo; el anterior muere). */
function eqrReenviarEnlace(PDO $db, array $tramite, string $actor): array
{
    $firma = eqrFirmaPendiente($db, (int)$tramite['id']);
    if (!$firma) { return ['ok' => false, 'error' => 'No hay un firmante de turno en este trámite.']; }
    if ($firma['rol'] === 'administrador') {
        return ['ok' => false, 'error' => 'La firma pendiente es del administrador: fírmela desde el panel (Firmar como administrador).'];
    }
    $tk = eqrTokenNuevo($db, (int)$firma['id']);
    eqrFlujoBitacora($db, (int)$tramite['equipo_id'], (int)$tramite['id'], 'enlace_reenviado',
        ['orden' => $firma['orden'], 'correo' => $firma['correo']], $actor);
    $r = (new Notificador())->notificarTurno($db, $tramite, $firma, eqrUrlFirma($tk['token']), $tk['expira']);
    return $r['ok']
        ? ['ok' => true, 'error' => null, 'correo' => $firma['correo']]
        : ['ok' => false, 'error' => $r['error'], 'correo' => $firma['correo']];
}

/**
 * Envía por correo al ADMINISTRADOR/DELEGADO el enlace para que firme la
 * PRIMERA firma a distancia, en vez de exigir su .p12 en el panel. Útil cuando
 * quien opera el panel no es el administrador del contrato. Solo aplica si esa
 * primera firma sigue pendiente y sin firmar.
 */
function eqrEnviarEnlacePrimeraFirma(PDO $db, array $tramite, string $actor): array
{
    if (!in_array($tramite['estado'], ['borrador', 'en_firma'], true)) {
        return ['ok' => false, 'error' => 'El trámite ya no admite la firma del administrador.'];
    }
    $firma = eqrFirmaPendiente($db, (int)$tramite['id']);
    if (!$firma || (int)$firma['orden'] !== 1 || $firma['rol'] !== 'administrador') {
        return ['ok' => false, 'error' => 'La primera firma (del administrador del contrato) ya no está pendiente.'];
    }
    if (trim((string)$firma['correo']) === '') {
        return ['ok' => false, 'error' => 'El administrador/delegado no tiene un correo registrado en el acta para enviarle el enlace.'];
    }
    $tk = eqrTokenNuevo($db, (int)$firma['id']);
    eqrFlujoBitacora($db, (int)$tramite['equipo_id'], (int)$tramite['id'], 'enlace_admin_enviado',
        ['correo' => $firma['correo']], $actor);
    $r = (new Notificador())->notificarTurno($db, $tramite, $firma, eqrUrlFirma($tk['token']), $tk['expira']);
    return $r['ok']
        ? ['ok' => true, 'error' => null, 'correo' => $firma['correo']]
        : ['ok' => false, 'error' => $r['error'], 'correo' => $firma['correo']];
}

// =====================================================================
//  Salida de equipo (formulario 7 publico)
// =====================================================================

/**
 * Numero del contrato INTERNO bajo el que se registran los equipos de
 * propiedad de la institucion (no arrendados) cuando tramitan una salida.
 * Lo siembra la migracion con activo=0: no interfiere con tramites de
 * custodia ni con actas y pagos del contrato de arrendamiento.
 */
const EQR_CONTRATO_BIENES = 'BIENES-ARCONEL';

function eqrContratoBienes(PDO $db): ?array
{
    $stmt = $db->prepare("SELECT * FROM eqr_contratos WHERE numero = ?");
    $stmt->execute([EQR_CONTRATO_BIENES]);
    return $stmt->fetch() ?: null;
}

/**
 * Busca o crea el registro "sombra" de un EQUIPO INSTITUCIONAL (no
 * arrendado) para tramitar su salida, a nombre del solicitante.
 * El funcionario solo aporta el codigo del bien; sus datos personales son
 * los del propio circuito de firma. Si el bien ya salio antes, se reutiliza
 * su registro (y queda un mini-inventario de bienes que han salido).
 *
 * @param array $sol ['cedula','nombre','correo','cargo','area'] del solicitante
 * @return array ['equipo'=>array,'contrato'=>array] o ['error'=>string]
 */
function eqrEquipoBienInstitucional(PDO $db, string $codigoBien, array $sol): array
{
    $codigo = mb_strtoupper(trim($codigoBien));
    if ($codigo === '' || mb_strlen($codigo) > 30) {
        return ['error' => 'Escriba el código del bien (consta en el sticker de inventario del equipo, máx. 30 caracteres).'];
    }
    if (!preg_match('/^[A-Z0-9ÑÁÉÍÓÚ][A-Z0-9ÑÁÉÍÓÚ\.\-\/ ]*$/u', $codigo)) {
        return ['error' => 'El código del bien solo puede tener letras, números, puntos, guiones o barras.'];
    }
    $contrato = eqrContratoBienes($db);
    if (!$contrato) {
        return ['error' => 'Falta ejecutar la migración del módulo (registro de bienes institucionales). Avise a la DTIC.'];
    }

    // Tambien por serie: si alguien escribe la serie de un equipo rentado
    // en la opcion de bienes, se le indica usar la otra opcion.
    $stmt = $db->prepare("SELECT * FROM eqr_equipos WHERE codigo_interno = ? OR serie = ? LIMIT 1");
    $stmt->execute([$codigo, $codigo]);
    $eq = $stmt->fetch();

    if ($eq && (int)$eq['contrato_id'] !== (int)$contrato['id']) {
        return ['error' => 'Ese código o serie corresponde a un equipo RENTADO del inventario: use la opción "Equipo rentado" con su cédula.'];
    }
    if ($eq) {
        // El registro existe de una salida anterior: si tiene una salida en
        // curso o vigente, no se toca (ni se cambia su custodio).
        if (($problema = eqrSalidaProblema($db, $eq)) !== null) {
            return ['error' => $problema];
        }
        $db->prepare("UPDATE eqr_equipos SET estado = 'asignado',
                        custodio_cedula = ?, custodio_nombre = ?, custodio_correo = ?,
                        custodio_cargo = ?, custodio_area = ? WHERE id = ?")
           ->execute([$sol['cedula'], $sol['nombre'], $sol['correo'],
                      (string)($sol['cargo'] ?? ''), (string)($sol['area'] ?? ''), (int)$eq['id']]);
    } else {
        $db->prepare("INSERT INTO eqr_equipos (contrato_id, codigo_interno, tipo, marca, modelo,
                        serie, cargador_entregado, estado,
                        custodio_cedula, custodio_nombre, custodio_correo, custodio_cargo, custodio_area,
                        observaciones)
                      VALUES (?, ?, 'Equipo institucional (no arrendado)', '', '', ?, 0, 'asignado',
                              ?, ?, ?, ?, ?, 'Registrado automáticamente por el formulario 7 (salida de bien institucional).')")
           ->execute([(int)$contrato['id'], $codigo, 'BIEN-' . $codigo,
                      $sol['cedula'], $sol['nombre'], $sol['correo'],
                      (string)($sol['cargo'] ?? ''), (string)($sol['area'] ?? '')]);
        $id = (int)$db->lastInsertId();
        eqrFlujoBitacora($db, $id, null, 'bien_institucional_registrado',
            ['codigo' => $codigo], 'formulario7:' . $sol['cedula']);
    }
    $db->prepare("INSERT INTO eqr_personas (cedula, nombres, correo, cargo, area)
                  VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE nombres=VALUES(nombres),
                  correo=VALUES(correo), cargo=VALUES(cargo), area=VALUES(area)")
       ->execute([$sol['cedula'], $sol['nombre'], $sol['correo'],
                  (string)($sol['cargo'] ?? ''), (string)($sol['area'] ?? '')]);

    $stmt = $db->prepare("SELECT * FROM eqr_equipos WHERE codigo_interno = ?");
    $stmt->execute([$codigo]);
    return ['equipo' => $stmt->fetch(), 'contrato' => $contrato];
}

/**
 * Verifica el par cedula + equipo SIN revelar informacion de terceros.
 * El equipo se identifica por su CODIGO INTERNO (REN-....) o por su NUMERO
 * DE SERIE: el funcionario normalmente conoce la serie (consta en su acta
 * de entrega y en el equipo), no el codigo interno del inventario.
 * Devuelve el equipo si esta a nombre de esa cedula, o null.
 */
function eqrEquipoDeCustodio(PDO $db, string $cedula, string $codigo): ?array
{
    $cedula = preg_replace('/\D/', '', $cedula);
    $codigo = strtoupper(trim($codigo));
    if ($cedula === '' || $codigo === '') { return null; }
    $stmt = $db->prepare("SELECT * FROM eqr_equipos
                          WHERE (codigo_interno = ? OR serie = ?)
                            AND custodio_cedula = ? AND estado = 'asignado' LIMIT 1");
    $stmt->execute([$codigo, $codigo, $cedula]);
    return $stmt->fetch() ?: null;
}

/** ¿Hay una salida abierta (borrador o en firma) para el equipo? */
function eqrSalidaAbierta(PDO $db, int $equipoId): bool
{
    $stmt = $db->prepare("SELECT 1 FROM eqr_tramites WHERE equipo_id = ? AND tipo = 'salida'
                          AND estado IN ('borrador','en_firma') LIMIT 1");
    $stmt->execute([$equipoId]);
    return (bool)$stmt->fetch();
}

/**
 * ¿Por que NO puede salir el equipo? (null = puede). Mensajes para el
 * propio custodio, que ya demostro el par cedula+codigo.
 */
function eqrSalidaProblema(PDO $db, array $equipo): ?string
{
    // Primero se cierran las salidas con plazo vencido: si la anterior ya
    // vencio, el equipo volvio solo al estado normal y puede salir de nuevo.
    if (eqrCerrarSalidasVencidas($db) > 0) {
        $stmt = $db->prepare("SELECT fuera_instalaciones FROM eqr_equipos WHERE id = ?");
        $stmt->execute([(int)$equipo['id']]);
        $equipo['fuera_instalaciones'] = $stmt->fetchColumn();
    }
    if (!empty($equipo['fuera_instalaciones'])) {
        return 'El equipo ya consta como fuera de las instalaciones. Si ya retornó, pida a la DTIC registrar el retorno antes de una nueva salida.';
    }
    if (eqrTramiteAbierto($db, (int)$equipo['id'])) {
        return 'El equipo tiene un trámite de custodia en curso (asignación, traspaso o devolución). Debe cerrarse antes de autorizar una salida.';
    }
    if (eqrSalidaAbierta($db, (int)$equipo['id'])) {
        return 'Ya existe una autorización de salida en trámite para este equipo. Revise su correo o pida a la DTIC reenviar el enlace de firma.';
    }
    return null;
}

/**
 * Crea el tramite de SALIDA (formulario 7): tramite + acta + token del
 * custodio para que firme de inmediato. Devuelve ['tramite_id'=>, 'token'=>].
 */
function eqrCrearSalida(PDO $db, array $equipo, array $contrato, array $datos, ?int $solicitudId): array
{
    $datos['solicitud_id'] = $solicitudId;
    // Token del QR de validacion en porteria: nace con el acta (que nunca se regenera)
    $datos['verif_token'] = bin2hex(random_bytes(16));
    $tramiteId = eqrCrearTramite($db, 'salida', $equipo, $contrato, $datos,
        'formulario7:' . $datos['entrega_cedula']);
    $firma = eqrFirmaPendiente($db, $tramiteId);
    $tk = eqrTokenNuevo($db, (int)$firma['id']);
    return ['tramite_id' => $tramiteId, 'token' => $tk['token']];
}

/** URL de la pagina de validacion en porteria (QR del acta de salida). */
function eqrUrlVerificacionSalida(string $token): string
{
    $base = rtrim(trim(getConfig('eqr_url_base')), '/');
    if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
        $base = 'https://' . $_SERVER['HTTP_HOST'];
    }
    return $base . '/salida_qr.php?v=' . $token;
}

/**
 * Estado de una salida para el GUARDIA (pagina del QR).
 * Devuelve ['encontrada'=>bool, 'autorizada'=>bool, 'motivo'=>string, 'tramite'=>?array]
 * La salida esta AUTORIZADA solo si: todas las firmas estan (completado),
 * el retorno NO se registro aun, y hoy cae dentro del periodo autorizado.
 */
function eqrEstadoSalidaQr(PDO $db, string $token): array
{
    if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
        return ['encontrada' => false, 'autorizada' => false, 'motivo' => 'Código no válido.', 'tramite' => null];
    }
    $stmt = $db->prepare("SELECT t.*, e.codigo_interno equipo_codigo, e.marca equipo_marca,
                                 e.modelo equipo_modelo, e.serie equipo_serie
                          FROM eqr_tramites t JOIN eqr_equipos e ON e.id = t.equipo_id
                          WHERE t.verif_token = ? AND t.tipo = 'salida' LIMIT 1");
    $stmt->execute([$token]);
    $t = $stmt->fetch();
    if (!$t) {
        return ['encontrada' => false, 'autorizada' => false, 'motivo' => 'Código no válido.', 'tramite' => null];
    }

    $hoy = date('Y-m-d');
    $motivo = null;
    if (in_array($t['estado'], ['borrador', 'en_firma'], true)) {
        $motivo = 'La autorización aún NO tiene todas las firmas.';
    } elseif ($t['estado'] === 'rechazado') {
        $motivo = 'La autorización fue RECHAZADA.';
    } elseif ($t['estado'] === 'anulado') {
        $motivo = 'La autorización fue ANULADA.';
    } elseif ($t['salida_fecha_retorno'] && $hoy > $t['salida_fecha_retorno']) {
        // Antes que el chequeo de retorno: una salida vencida se cierra sola,
        // y el guardia debe ver "VENCIÓ", no "ya registró su retorno".
        $motivo = 'La autorización VENCIÓ el ' . date('d/m/Y', strtotime($t['salida_fecha_retorno'])) . '.';
    } elseif ($t['salida_retorno_registrado'] !== null) {
        $motivo = 'El equipo ya registró su RETORNO: esta autorización ya se usó.';
    } elseif ($t['salida_fecha'] && $hoy < $t['salida_fecha']) {
        $motivo = 'La autorización aún no está vigente: inicia el ' . date('d/m/Y', strtotime($t['salida_fecha'])) . '.';
    }

    return [
        'encontrada' => true,
        'autorizada' => $motivo === null,
        'motivo' => $motivo ?? 'Salida autorizada y vigente.',
        'tramite' => $t,
    ];
}

/**
 * Cierra AUTOMATICAMENTE las salidas cuyo plazo de retorno ya vencio:
 * pasada la fecha estimada de retorno, el equipo vuelve solo al estado
 * normal, sin tramite de ingreso (decision del usuario, 2026-11-19).
 * Las salidas con retorno "indefinido" (sin fecha) no se tocan.
 * Devuelve cuantas salidas cerro. Es barata: no hace nada si no hay vencidas.
 */
function eqrCerrarSalidasVencidas(PDO $db): int
{
    $stmt = $db->query("SELECT t.* FROM eqr_tramites t
                        WHERE t.tipo = 'salida' AND t.estado = 'completado'
                          AND t.salida_retorno_registrado IS NULL
                          AND t.salida_fecha_retorno IS NOT NULL
                          AND t.salida_fecha_retorno < CURDATE()");
    $n = 0;
    foreach ($stmt->fetchAll() as $t) {
        eqrRegistrarRetorno($db, $t, 'sistema:plazo_vencido');
        $n++;
    }
    return $n;
}

/** Registra el retorno del equipo de una salida completada (boton del admin). */
function eqrRegistrarRetorno(PDO $db, array $tramite, string $actor): void
{
    if ($tramite['tipo'] !== 'salida' || $tramite['estado'] !== 'completado'
        || $tramite['salida_retorno_registrado'] !== null) {
        throw new RuntimeException('Este trámite no tiene un retorno pendiente de registrar.');
    }
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE eqr_tramites SET salida_retorno_registrado = NOW() WHERE id = ?")
           ->execute([(int)$tramite['id']]);
        $db->prepare("UPDATE eqr_equipos SET fuera_instalaciones = 0, fecha_retorno_estimada = NULL WHERE id = ?")
           ->execute([(int)$tramite['equipo_id']]);
        eqrFlujoBitacora($db, (int)$tramite['equipo_id'], (int)$tramite['id'], 'retorno_registrado',
            ['codigo' => $tramite['codigo']], $actor);
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollBack();
        throw $ex;
    }
}

/** Descarta un borrador (sin firmas): borra tramite, firmas y acta. */
function eqrDescartarBorrador(PDO $db, array $tramite, string $actor): void
{
    if ($tramite['estado'] !== 'borrador') {
        throw new RuntimeException('Solo se puede descartar un trámite en borrador.');
    }
    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM eqr_firmas WHERE tramite_id = ?")->execute([(int)$tramite['id']]);
        eqrFlujoBitacora($db, (int)$tramite['equipo_id'], (int)$tramite['id'], 'borrador_descartado',
            ['codigo' => $tramite['codigo']], $actor);
        $db->prepare("DELETE FROM eqr_tramites WHERE id = ?")->execute([(int)$tramite['id']]);
        $db->commit();
    } catch (Throwable $ex) {
        $db->rollBack();
        throw $ex;
    }
    $dir = eqrActaDir($tramite['codigo']);
    foreach (['acta.pdf', 'v0.pdf', 'acta.state.json', 'acta.pdf.prep'] as $f) { @unlink("$dir/$f"); }
    @rmdir($dir);
}
