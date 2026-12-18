<?php
/**
 * PDF Template: Acuerdo de Responsabilidad para la Asignación de Permisos
 * en el Sistema de Gestión Documental QUIPUX (formulario 9, GTIC.PA.FO.07).
 * La página de firmas se añade dinámicamente con $paginaFirmasHtml.
 */

$colorPrimario = $config['color_primario'] ?? '#003366';
$institucion = htmlspecialchars($config['nombre_institucion'] ?? 'AGENCIA DE REGULACION Y CONTROL DE ELECTRICIDAD');
$encabezadoInstitucional = renderPdfEncabezadoInstitucional($config, $meta, $logoDataUri, $logoSecundarioDataUri);
$codigo = htmlspecialchars($datos['codigo']);
$fecha = $datos['fecha'];
$d = array_map(function ($v) { return htmlspecialchars($v ?? ''); }, $datos);

// Permisos marcados (clave => [label, dgda]) y si alguno requiere DGDA
$sel = firQuipuxPermisosSeleccionados($datos);
$requiereDgda = firQuipuxRequiereDGDA($datos);

$filasPermisos = '';
foreach ($sel as $k => [$label, $dgda]) {
    $just = htmlspecialchars((string)($datos['justif_' . $k] ?? ''));
    $filasPermisos .= '<tr>'
        . '<td style="text-align:center;font-weight:bold;">' . strtoupper($k) . '</td>'
        . '<td>' . htmlspecialchars($label) . ($dgda ? ' <span style="color:#9a6700;">(requiere validación DGDA)</span>' : '') . '</td>'
        . '<td>' . nl2br($just) . '</td>'
        . '</tr>';
}
if ($filasPermisos === '') {
    $filasPermisos = '<tr><td colspan="3" style="text-align:center;color:#888;">Sin permisos seleccionados</td></tr>';
}

ob_start();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
    @page { margin: 42mm 15mm 28mm 15mm; }
    body { font-family: 'Helvetica', sans-serif; font-size: 9.3pt; color: #333; line-height: 1.45; }
    .seccion { color: <?= $colorPrimario ?>; font-size: 9.5pt; font-weight: bold; border-bottom: 2px solid <?= $colorPrimario ?>; padding-bottom: 3px; margin: 12px 0 6px; }
    .dt { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
    .dt td { padding: 5px 8px; border: 1px solid #ddd; font-size: 9pt; }
    .dt .lb { background: #eef2f7; font-weight: 600; color: <?= $colorPrimario ?>; width: 28%; }
    .pm { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
    .pm th { background: <?= $colorPrimario ?>; color: #fff; font-size: 8.5pt; padding: 5px 6px; border: 1px solid #bbb; }
    .pm td { padding: 5px 6px; border: 1px solid #ccc; font-size: 8.7pt; vertical-align: top; }
    .texto { font-size: 8.5pt; text-align: justify; margin: 6px 0; }
    .consideraciones { font-size: 8pt; text-align: justify; margin: 8px 0; padding: 8px; background: #f8f9fa; border-left: 3px solid <?= $colorPrimario ?>; }
    .consideraciones li { margin-bottom: 4px; }
</style>
</head>
<body>

<?= $encabezadoInstitucional ?>

<p class="texto"><strong>Objeto.-</strong> Regular la asignación y uso de permisos especiales en el Sistema de
Gestión Documental – Quipux, definiendo las responsabilidades y compromisos de los usuarios y autoridades
que intervienen en su autorización y utilización.</p>

<div class="seccion">Datos del servidor habilitado</div>
<table class="dt">
    <tr><td class="lb">Coordinación/Dirección:</td><td><?= $d['area'] ?></td>
        <td class="lb">Fecha de solicitud:</td><td><?= $fecha ?></td></tr>
    <tr><td class="lb">Apellidos y Nombres:</td><td><?= $d['nombre_completo'] ?></td>
        <td class="lb">Cédula:</td><td><?= $d['cedula'] ?></td></tr>
    <tr><td class="lb">Cargo:</td><td><?= $d['cargo'] ?></td>
        <td class="lb">Correo:</td><td><?= $d['correo'] ?></td></tr>
</table>

<div class="seccion">Permisos solicitados</div>
<table class="pm">
    <thead><tr><th style="width:8%">#</th><th style="width:42%">Permiso</th><th style="width:50%">Justificación</th></tr></thead>
    <tbody><?= $filasPermisos ?></tbody>
</table>
<?php if ($requiereDgda): ?>
<p class="texto" style="color:#9a6700;"><strong>Nota:</strong> entre los permisos solicitados consta al menos uno
que debe ser validado por la Dirección de Gestión Documental y Archivo (DGDA), por lo que su firma forma
parte del presente acuerdo.</p>
<?php endif; ?>

<div class="seccion">Responsabilidad de los usuarios y compromiso</div>
<div class="consideraciones">
<ul style="margin:0;padding-left:15px;">
    <li>Los accesos asignados se utilizarán exclusivamente para fines institucionales y en el marco de las
        funciones del usuario, garantizando la confidencialidad, integridad y disponibilidad de la información,
        sin compartir, delegar ni transferir credenciales a terceros.</li>
    <li>Cuando los permisos permitan visualizar información de otras unidades o reasignar trámites fuera de la
        unidad, el usuario limitará dichas acciones a las unidades previamente autorizadas por su jefe inmediato.</li>
    <li>El uso indebido de los accesos podrá derivar en responsabilidad administrativa, conforme a la normativa
        vigente de control interno, gestión documental y régimen disciplinario.</li>
    <li>La habilitación de accesos por parte de la DTIC se limita al ámbito técnico; el uso de los permisos es
        responsabilidad exclusiva de los usuarios habilitados y de las áreas solicitantes.</li>
    <li>El jefe inmediato superior es responsable de validar la necesidad del permiso, autorizar y supervisar su
        uso adecuado dentro de su unidad de gestión.</li>
</ul>
</div>

<?= $paginaFirmasHtml ?? '' ?>

</body>
</html>
<?php
return ob_get_clean();
