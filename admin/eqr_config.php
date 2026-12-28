<?php
/** Configuracion del modulo: dominio de correo, dias del enlace, URL base y cuenta SMTP de envio. */
require __DIR__ . '/eqr_common.php';
if (!eqrMigrado()) { header('Location: eqr_migrar.php'); exit; }
require_once __DIR__ . '/../includes/eqr/Notificador.php';

$db = getDB();
$resultadoPrueba = null;
$erroresSmtp = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    eqrCsrfVerificar();
    $accion = (string)($_POST['accion'] ?? '');

    if ($accion === 'guardar') {
        $valores = [
            'eqr_dominio_correo' => strtolower(trim((string)($_POST['eqr_dominio_correo'] ?? 'arconel.gob.ec'))),
            'eqr_dias_token' => (string)max(1, min(90, (int)($_POST['eqr_dias_token'] ?? 15))),
            'eqr_url_base' => rtrim(trim((string)($_POST['eqr_url_base'] ?? '')), '/'),
        ];
        $stmt = $db->prepare("INSERT INTO configuracion (clave, valor) VALUES (?, ?)
                              ON DUPLICATE KEY UPDATE valor = VALUES(valor)");
        foreach ($valores as $k => $v) { $stmt->execute([$k, $v]); }
        eqrFlash('Configuración guardada.');
        header('Location: eqr_config.php');
        exit;
    }

    if ($accion === 'guardar_smtp') {
        $r = (new Notificador())->actualizarConfig($_POST);
        if ($r['ok']) {
            // La clave no se registra; solo quien cambio la cuenta y a cual.
            eqrBitacora(null, null, 'smtp_actualizado', ['host' => trim((string)$_POST['host']),
                'usuario' => trim((string)$_POST['usuario']), 'remitente' => trim((string)$_POST['remitente'])]);
            eqrFlash('Cuenta de envío actualizada: el servidor de correo aceptó los datos. Envíe un correo de prueba para confirmar que llega.');
            header('Location: eqr_config.php');
            exit;
        }
        $erroresSmtp = $r['errores'];
    }

    if ($accion === 'probar_correo') {
        $para = trim((string)($_POST['correo_prueba'] ?? ''));
        if (!filter_var($para, FILTER_VALIDATE_EMAIL)) {
            $resultadoPrueba = ['ok' => false, 'error' => 'Escriba un correo de destino válido.'];
        } else {
            $resultadoPrueba = (new Notificador())->correoPrueba($db, $para);
        }
    }
}

$cfg = getAllConfig();
$notif = new Notificador();
$smtp = $notif->datosVisibles();
if ($erroresSmtp) {   // conservar lo tecleado (menos la clave)
    foreach (['host', 'puerto', 'seguridad', 'usuario', 'remitente', 'nombre'] as $k) {
        $smtp[$k] = (string)($_POST[$k] ?? '');
    }
}

$ultimas = $db->query("SELECT * FROM eqr_notificaciones ORDER BY id DESC LIMIT 15")->fetchAll();

eqrHeader('Configuración del módulo', 'config');
?>
<div class="row g-3">
<div class="col-lg-6">
    <div class="card p-4 mb-3">
        <h6>Parámetros del módulo</h6>
        <form method="post">
            <?= eqrCsrfCampo() ?>
            <input type="hidden" name="accion" value="guardar">
            <div class="mb-3">
                <label class="form-label">Dominio de correo institucional permitido</label>
                <input name="eqr_dominio_correo" class="form-control"
                       value="<?= e($cfg['eqr_dominio_correo'] ?? 'arconel.gob.ec') ?>">
                <div class="form-text">Los firmantes solo pueden tener correos de este dominio.</div>
            </div>
            <div class="mb-3">
                <label class="form-label">Días de validez del enlace de firma</label>
                <input name="eqr_dias_token" type="number" min="1" max="90" class="form-control"
                       value="<?= e($cfg['eqr_dias_token'] ?? '15') ?>">
            </div>
            <div class="mb-3">
                <label class="form-label">URL base del sistema</label>
                <input name="eqr_url_base" class="form-control" placeholder="https://formularios.arconel.gob.ec"
                       value="<?= e($cfg['eqr_url_base'] ?? '') ?>">
                <div class="form-text"><strong>Obligatoria para los enlaces de firma</strong> que van en los
                    correos y para el QR de verificación de las actas.</div>
            </div>
            <button class="btn btn-success"><i class="bi bi-save"></i> Guardar</button>
        </form>
    </div>
</div>

<div class="col-lg-6">
    <div class="card p-4 mb-3">
        <h6>Cuenta que envía los correos</h6>
        <?php if (!$notif->configurado()): ?>
            <div class="alert alert-warning small">
                <strong>Correo sin configurar.</strong> Complete los datos de la cuenta. Mientras tanto, los
                trámites funcionan igual, pero sus correos quedan registrados como fallidos.
            </div>
        <?php endif; ?>
        <?php if ($erroresSmtp): ?>
            <div class="alert alert-danger small"><?php foreach ($erroresSmtp as $er): ?><div><?= e($er) ?></div><?php endforeach; ?></div>
        <?php endif; ?>
        <form method="post" class="row g-2 mb-4" autocomplete="off">
            <?= eqrCsrfCampo() ?>
            <input type="hidden" name="accion" value="guardar_smtp">
            <div class="col-md-6">
                <label class="form-label small" for="smtp_remitente">Correo remitente *</label>
                <input id="smtp_remitente" name="remitente" type="email" class="form-control form-control-sm" required
                       value="<?= e($smtp['remitente']) ?>">
                <div class="form-text">El que ven los funcionarios como remitente.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label small" for="smtp_nombre">Nombre del remitente</label>
                <input id="smtp_nombre" name="nombre" class="form-control form-control-sm" value="<?= e($smtp['nombre']) ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label small" for="smtp_usuario">Usuario de la cuenta *</label>
                <input id="smtp_usuario" name="usuario" class="form-control form-control-sm" required
                       value="<?= e($smtp['usuario']) ?>">
                <div class="form-text">Normalmente, el mismo correo remitente.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label small" for="smtp_clave">Clave de la cuenta</label>
                <input id="smtp_clave" name="clave" type="password" class="form-control form-control-sm" autocomplete="new-password"
                       placeholder="<?= $smtp['tiene_clave'] ? 'Guardada (en blanco = no cambiar)' : '' ?>">
                <div class="form-text">Obligatoria si cambia el usuario o el servidor.</div>
            </div>
            <div class="col-md-5">
                <label class="form-label small" for="smtp_host">Servidor de correo *</label>
                <input id="smtp_host" name="host" class="form-control form-control-sm" required
                       placeholder="app.arconel.gob.ec" value="<?= e($smtp['host']) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="smtp_puerto">Puerto *</label>
                <input id="smtp_puerto" name="puerto" type="number" min="1" max="65535" class="form-control form-control-sm" required
                       value="<?= e((string)$smtp['puerto']) ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label small" for="smtp_seguridad">Seguridad</label>
                <select id="smtp_seguridad" name="seguridad" class="form-select form-select-sm">
                    <option value="tls" <?= $smtp['seguridad'] !== 'ssl' ? 'selected' : '' ?>>STARTTLS (587)</option>
                    <option value="ssl" <?= $smtp['seguridad'] === 'ssl' ? 'selected' : '' ?>>SSL (465)</option>
                </select>
            </div>
            <div class="col-12">
                <button class="btn btn-success btn-sm"><i class="bi bi-save"></i> Verificar y guardar</button>
                <div class="form-text">Antes de guardar se inicia sesión en el correo con estos datos. Si falla,
                    no se cambia nada.</div>
            </div>
        </form>
        <form method="post" class="row g-2 align-items-end">
            <?= eqrCsrfCampo() ?>
            <input type="hidden" name="accion" value="probar_correo">
            <div class="col-8">
                <label class="form-label small">Enviar correo de prueba a:</label>
                <input name="correo_prueba" type="email" class="form-control form-control-sm"
                       placeholder="su.correo@arconel.gob.ec" required>
            </div>
            <div class="col-4">
                <button class="btn btn-outline-primary btn-sm"><i class="bi bi-envelope"></i> Probar</button>
            </div>
        </form>
        <?php if ($resultadoPrueba !== null): ?>
            <div class="alert alert-<?= $resultadoPrueba['ok'] ? 'success' : 'danger' ?> small mt-3 mb-0">
                <?= $resultadoPrueba['ok']
                    ? 'Correo de prueba enviado. Revise la bandeja de entrada (y la de spam).'
                    : 'Falló el envío: ' . e((string)$resultadoPrueba['error']) ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="card p-3">
        <h6>Últimos correos del módulo</h6>
        <?php if (!$ultimas): ?><p class="text-muted small mb-0">Sin envíos registrados.</p>
        <?php else: foreach ($ultimas as $n): ?>
            <div class="small border-bottom py-1">
                <?= $n['resultado'] === 'enviado'
                    ? '<span class="badge bg-success">enviado</span>'
                    : '<span class="badge bg-danger">fallido</span>' ?>
                <?= e($n['destinatario']) ?> — <?= e($n['asunto']) ?>
                <span class="text-muted"><?= e(substr((string)$n['fecha'], 0, 16)) ?></span>
            </div>
        <?php endforeach; endif; ?>
    </div>
</div>
</div>
<?php eqrFooter();
