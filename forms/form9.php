<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/eqr/fir_flujo.php';   // firPermisosQuipux()

$config = getAllConfig();
$colorPrimario = $config['color_primario'] ?? '#003366';
$titulo = 'Acuerdo de Responsabilidad para la Asignación de Permisos en QUIPUX';
$permisos = firPermisosQuipux();

$aiqNombre = trim((string)($config['aiq_nombre'] ?? ''));
$dgda = [
    'nombre' => (string)($config['dgda_nombre'] ?? ''),
    'cedula' => (string)($config['dgda_cedula'] ?? ''),
    'cargo'  => (string)($config['dgda_cargo'] ?? ''),
    'correo' => (string)($config['dgda_correo'] ?? ''),
];

renderHeadHtml($titulo, $colorPrimario);
renderHeader($config, $titulo);
renderFormErroresYPrevios();
?>

<div class="container mb-5">
    <div class="row justify-content-center">
        <div class="col-lg-10">
            <div class="form-card">
                <div class="card-header" style="background: #1F6FEB;">
                    <i class="bi bi-folder-check"></i> <?= $titulo ?>
                </div>
                <div class="card-body">
                    <form action="/process.php" method="POST" novalidate>
                        <input type="hidden" name="tipo_formulario" value="9">

                        <!-- SERVIDOR / USUARIO HABILITADO -->
                        <div class="section-title"><i class="bi bi-person"></i> SERVIDOR PÚBLICO / TRABAJADOR HABILITADO</div>
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Coordinación / Dirección <span class="text-danger">*</span></label>
                                <input type="text" name="area" class="form-control" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Apellidos y Nombres <span class="text-danger">*</span></label>
                                <input type="text" name="nombre_completo" class="form-control" required>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">Cédula <span class="text-danger">*</span></label>
                                <input type="text" name="cedula" class="form-control" data-solo-numeros maxlength="13" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">Cargo</label>
                                <input type="text" name="cargo" class="form-control">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">Correo institucional <span class="text-danger">*</span></label>
                                <input type="email" name="correo" class="form-control" required
                                       placeholder="nombre.apellido@arconel.gob.ec">
                                <small class="text-muted">Ahí le llegará su enlace para firmar en línea.</small>
                            </div>
                        </div>

                        <!-- PERMISOS SOLICITADOS -->
                        <div class="section-title"><i class="bi bi-ui-checks"></i> PERMISOS SOLICITADOS Y JUSTIFICACIÓN</div>
                        <p class="text-muted small mb-2">Marque los permisos que necesita y escriba la justificación de cada uno.
                            Los permisos con la etiqueta <span class="badge bg-warning text-dark">Requiere DGDA</span>
                            agregan automáticamente la firma de la Dirección de Gestión Documental y Archivo.</p>
                        <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <thead><tr>
                                <th style="width:36px"></th><th>Permiso</th><th style="width:48%">Justificación</th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($permisos as $k => [$label, $reqDgda]): ?>
                                <tr>
                                    <td class="text-center">
                                        <input class="form-check-input" type="checkbox" name="permiso_<?= $k ?>" value="1" id="p_<?= $k ?>"<?= $reqDgda ? ' data-dgda="1"' : '' ?>>
                                    </td>
                                    <td>
                                        <label for="p_<?= $k ?>" class="mb-0"><strong><?= strtoupper($k) ?>)</strong> <?= htmlspecialchars($label) ?></label>
                                        <?php if ($reqDgda): ?> <span class="badge bg-warning text-dark">Requiere DGDA</span><?php endif; ?>
                                    </td>
                                    <td>
                                        <input type="text" name="justif_<?= $k ?>" class="form-control form-control-sm"
                                               placeholder="Justificación del permiso">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>

                        <!-- CIRCUITO DE FIRMAS (informativo) -->
                        <div class="consideraciones mt-2">
                            <strong>Firmas de responsabilidad (en orden):</strong>
                            <ol class="mb-0" style="padding-left:18px">
                                <li>El servidor habilitado (usted).</li>
                                <li>Su Coordinador/a o Director/a (jefe inmediato superior).</li>
                                <li>Validación del Administrador Institucional de Quipux (AIQ)<?= $aiqNombre !== '' ? ': ' . htmlspecialchars($aiqNombre) : '' ?>.</li>
                                <li>Validación de la Dirección de Gestión Documental y Archivo (DGDA), <strong>solo si</strong> marcó un permiso que la requiere.</li>
                            </ol>
                        </div>

                        <!-- VALIDACIÓN DGDA (aparece solo si un permiso la requiere) -->
                        <div class="section-title dgda-sec" style="display:none"><i class="bi bi-archive"></i> VALIDACIÓN — DIRECCIÓN DE GESTIÓN DOCUMENTAL Y ARCHIVO (DGDA)</div>
                        <div class="dgda-sec" style="display:none">
                            <p class="text-muted small"><i class="bi bi-info-circle"></i> Uno de los permisos marcados requiere la validación de la DGDA.
                                Estos datos vienen prellenados con la dirección registrada; si cambió de titular y aún no se actualizó en el
                                sistema, <strong>corríjalos aquí</strong> para que el enlace de firma llegue a la persona correcta.</p>
                            <div class="row">
                                <div class="col-md-5 mb-3">
                                    <label class="form-label">Apellidos y Nombres</label>
                                    <input type="text" name="firma_dgda_nombre" class="form-control" value="<?= htmlspecialchars($dgda['nombre']) ?>">
                                </div>
                                <div class="col-md-3 mb-3">
                                    <label class="form-label">Cédula</label>
                                    <input type="text" name="firma_dgda_cedula" class="form-control" data-solo-numeros maxlength="13" value="<?= htmlspecialchars($dgda['cedula']) ?>">
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label class="form-label">Cargo</label>
                                    <input type="text" name="firma_dgda_cargo" class="form-control" value="<?= htmlspecialchars($dgda['cargo'] ?: 'Director/a de Gestión Documental y Archivo') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">Correo institucional</label>
                                    <input type="email" name="firma_dgda_correo" class="form-control" value="<?= htmlspecialchars($dgda['correo']) ?>"
                                           placeholder="nombre.apellido@arconel.gob.ec">
                                    <small class="text-muted">Ahí le llegará su enlace para firmar en línea.</small>
                                </div>
                            </div>
                        </div>

                        <!-- JEFE INMEDIATO -->
                        <div class="section-title"><i class="bi bi-pen"></i> COORDINADOR/A — DIRECTOR/A (JEFE INMEDIATO SUPERIOR)</div>
                        <p class="text-muted small"><i class="bi bi-pencil-fill"></i> Autoriza y valida la necesidad del permiso solicitado.</p>
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">Apellidos y Nombres <span class="text-danger">*</span></label>
                                <input type="text" name="autorizador_nombre" class="form-control" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">Cédula <span class="text-danger">*</span></label>
                                <input type="text" name="autorizador_cedula" class="form-control" data-solo-numeros maxlength="13" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">Cargo</label>
                                <input type="text" name="autorizador_cargo" class="form-control" placeholder="Ej: Coordinador/a de Área">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">Correo del jefe inmediato <span class="text-danger">*</span></label>
                                <input type="email" name="autorizador_correo" class="form-control" required
                                       placeholder="nombre.apellido@arconel.gob.ec">
                                <small class="text-muted">Ahí le llegará su enlace para firmar en línea.</small>
                            </div>
                        </div>

                        <hr class="my-4">
                        <div class="d-flex justify-content-between align-items-center">
                            <small class="text-muted"><i class="bi bi-shield-lock"></i> Los datos serán tratados de forma confidencial.</small>
                            <button type="submit" class="btn btn-primary btn-lg">
                                <i class="bi bi-pen"></i> Continuar y firmar en línea
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var dgdaChecks = document.querySelectorAll('input[data-dgda="1"]');
    var secciones = document.querySelectorAll('.dgda-sec');
    function actualizar() {
        var requiere = false;
        dgdaChecks.forEach(function (c) { if (c.checked) { requiere = true; } });
        secciones.forEach(function (s) { s.style.display = requiere ? '' : 'none'; });
    }
    dgdaChecks.forEach(function (c) { c.addEventListener('change', actualizar); });
    actualizar();
})();
</script>

<?php renderFooterHtml($config['nombre_institucion'] ?? 'ARCONEL'); ?>
