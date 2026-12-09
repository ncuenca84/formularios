<?php
/**
 * Autoservicio PÚBLICO para recuperar un enlace de firma que ya no sirve
 * (vencido, reemplazado, o bloqueado por intentos). La persona escribe su
 * cédula y, si tiene una firma pendiente, le llega un enlace NUEVO a su
 * correo institucional YA REGISTRADO (nunca a uno que escriba aquí).
 *
 * Respuesta siempre genérica: no revela si la cédula tiene o no trámites.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/eqr/publico.php';
require_once __DIR__ . '/includes/eqr/fir_flujo.php';

header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; " .
       "base-uri 'none'; form-action 'self'");
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

$e = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$db = getDB();
$mensaje = null;
$tipoMsg = 'info';
$cedulaPrev = trim((string)($_GET['c'] ?? ''));   // la pasa firmar.php para precargar

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!eqrPubCsrfOk($_POST['csrf'] ?? null)) {
        $mensaje = 'Su sesión caducó: recargue la página e inténtelo de nuevo.';
        $tipoMsg = 'error';
    } elseif (eqrPubIpBloqueada($db, 'reenvio_solicitado', 8)) {
        $mensaje = 'Demasiadas solicitudes desde su conexión. Espere unos minutos e inténtelo de nuevo.';
        $tipoMsg = 'error';
    } else {
        $cedulaPrev = trim((string)($_POST['cedula'] ?? ''));
        eqrPubIntentoFallido($db, 'reenvio_solicitado', ['cedula_len' => strlen(preg_replace('/\D/', '', $cedulaPrev))]);
        eqrReenviarEnlacePorCedula($db, $cedulaPrev);   // resultado NO se revela
        // Mensaje genérico a propósito (no filtra si la cédula tiene trámites).
        $mensaje = 'Si existe una firma pendiente a su nombre, le enviamos un enlace NUEVO a su '
                 . 'correo institucional. Revise su bandeja de entrada (y la carpeta de no deseados). '
                 . 'El enlace anterior deja de funcionar. Si no le llega en unos minutos, comuníquese con la DTIC.';
        $tipoMsg = 'ok';
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Recuperar enlace de firma — ARCONEL</title>
<link rel="stylesheet" href="assets/css/firma.css">
</head>
<body>
<div class="caja">
    <h1>Recuperar su enlace de firma</h1>
    <p class="sub">Si su enlace de firma ya no funciona (venció, se reemplazó por uno más nuevo o se
        bloqueó por varios intentos), escriba su cédula y le enviaremos uno <strong>nuevo</strong> a su
        <strong>correo institucional registrado</strong>. Por seguridad, el enlace solo llega a ese
        correo, nunca a uno distinto.</p>

    <?php if ($mensaje !== null): ?>
        <div class="alerta <?= $e($tipoMsg) ?>"><?= $e($mensaje) ?></div>
    <?php endif; ?>

    <?php if ($tipoMsg !== 'ok'): ?>
    <form method="post">
        <?= eqrPubCsrfCampo() ?>
        <div class="campo">
            <label for="cedula">Su número de cédula</label>
            <input type="text" id="cedula" name="cedula" inputmode="numeric" maxlength="10"
                   autocomplete="off" required value="<?= $e($cedulaPrev) ?>">
        </div>
        <button type="submit" class="primario">Enviarme un enlace nuevo</button>
    </form>
    <?php endif; ?>

    <p class="nota" style="margin-top:18px">
        Este reenvío sirve para las actas de equipos y para los formularios en firma. Si usted ya
        firmó, o todavía no es su turno, no se envía nada (el documento sigue su curso normal).
    </p>
</div>
</body>
</html>
