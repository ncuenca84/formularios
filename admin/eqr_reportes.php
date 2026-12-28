<?php
/** Reportes: en pantalla, en Excel (CSV) y en PDF. Las consultas viven en includes/eqr/reportes.php. */
require __DIR__ . '/eqr_common.php';
if (!eqrMigrado()) { header('Location: eqr_migrar.php'); exit; }
require_once __DIR__ . '/../includes/eqr/reportes.php';

use Dompdf\Dompdf;
use Dompdf\Options;

$reportes = eqrReportes();
$q = fn($k) => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
$clave = isset($reportes[$q('r')]) ? $q('r') : 'salidas';
[$titulo, , $usaPeriodo, $funcion] = $reportes[$clave];

$desde = eqrRepFecha($q('desde'), date('Y-m-01'));
$hasta = eqrRepFecha($q('hasta'), date('Y-m-d'));
if ($desde > $hasta) { [$desde, $hasta] = [$hasta, $desde]; }

$rep = $usaPeriodo ? $funcion(getDB(), $desde, $hasta) : $funcion(getDB());
$periodo = $usaPeriodo ? 'Del ' . eqrRepDia($desde) . ' al ' . eqrRepDia($hasta) : 'Situación al ' . date('d/m/Y');
$archivo = 'reporte_' . $clave . '_' . ($usaPeriodo ? $desde . '_a_' . $hasta : date('Y-m-d'));

if ($q('formato') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $archivo . '.csv"');
    echo eqrRepCsv($rep);
    exit;
}
if ($q('formato') === 'pdf') {
    $o = new Options();
    $o->set('defaultFont', 'Helvetica');
    $pdf = new Dompdf($o);
    $pdf->loadHtml(eqrRepPdfHtml($rep, $titulo, $periodo, getAllConfig(), getLogoDataUri('logo_path'),
        (string)($_SESSION['admin_nombre'] ?? '')));
    $pdf->setPaper('A4', 'landscape');
    $pdf->render();
    $pdf->getCanvas()->page_text(740, 570, 'Página {PAGE_NUM} de {PAGE_COUNT}', null, 7, [.4, .4, .4]);
    $pdf->stream($archivo . '.pdf', ['Attachment' => true]);
    exit;
}

$url = fn(array $x) => 'eqr_reportes.php?' . http_build_query($x + ['r' => $clave] + ($usaPeriodo ? ['desde' => $desde, 'hasta' => $hasta] : []));
$atajos = [
    'Este mes' => [date('Y-m-01'), date('Y-m-d')],
    'Mes anterior' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    'Este año' => [date('Y-01-01'), date('Y-m-d')],
];

eqrHeader('Reportes', 'reportes');
?>
<ul class="nav nav-pills mb-3 gap-1">
    <?php foreach ($reportes as $k => $r): ?>
        <li class="nav-item"><a class="nav-link <?= $k === $clave ? 'active' : 'bg-white' ?>"
            href="<?= e('eqr_reportes.php?' . http_build_query(['r' => $k, 'desde' => $desde, 'hasta' => $hasta])) ?>"><?= e($r[0]) ?></a></li>
    <?php endforeach; ?>
</ul>

<div class="card p-3 mb-3">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
        <div>
            <h5 class="mb-1"><?= e($titulo) ?></h5>
            <div class="text-muted small"><?= e($reportes[$clave][1]) ?> <?= e($periodo) ?>.</div>
        </div>
        <?php if ($usaPeriodo): ?>
        <form method="get" class="d-flex flex-wrap align-items-end gap-2">
            <input type="hidden" name="r" value="<?= e($clave) ?>">
            <div><label class="form-label small mb-0" for="desde">Desde</label>
                <input type="date" id="desde" name="desde" class="form-control form-control-sm" value="<?= e($desde) ?>"></div>
            <div><label class="form-label small mb-0" for="hasta">Hasta</label>
                <input type="date" id="hasta" name="hasta" class="form-control form-control-sm" value="<?= e($hasta) ?>"></div>
            <button class="btn btn-sm btn-success">Consultar</button>
            <?php foreach ($atajos as $t => [$d, $h]): ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e($url(['desde' => $d, 'hasta' => $h])) ?>"><?= e($t) ?></a>
            <?php endforeach; ?>
        </form>
        <?php endif; ?>
        <div class="d-flex gap-2">
            <a class="btn btn-sm btn-outline-success" href="<?= e($url(['formato' => 'csv'])) ?>"><i class="bi bi-file-earmark-excel"></i> Excel</a>
            <a class="btn btn-sm btn-outline-danger" href="<?= e($url(['formato' => 'pdf'])) ?>"><i class="bi bi-file-earmark-pdf"></i> PDF</a>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <?php foreach ($rep['resumen'] as $k => $v): ?>
        <div class="col-6 col-md"><div class="card p-3 h-100"><div class="stat"><?= (int)$v ?></div><small class="text-muted"><?= e($k) ?></small></div></div>
    <?php endforeach; ?>
</div>

<?php if (array_filter($rep['grupos'])): ?>
<div class="row g-3 mb-3">
    <?php foreach (array_filter($rep['grupos']) as $t => $g): $max = max($g); ?>
        <div class="col-lg"><div class="card p-3 h-100">
            <h6><?= e($t) ?></h6>
            <?php foreach (array_slice($g, 0, 10, true) as $k => $v): ?>
                <div class="d-flex justify-content-between small"><span><?= e((string)$k) ?></span><strong class="ms-2"><?= (int)$v ?></strong></div>
                <div class="progress mb-2" style="height:6px"><div class="progress-bar bg-success" style="width:<?= (int)round($v * 100 / $max) ?>%"></div></div>
            <?php endforeach; ?>
            <?php if (count($g) > 10): ?><div class="small text-muted">y <?= count($g) - 10 ?> más; están en el detalle.</div><?php endif; ?>
        </div></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card p-3">
    <?php if (!$rep['filas']): ?>
        <p class="text-muted mb-2">No hay registros<?= $usaPeriodo ? ' en ese período' : '' ?>.</p>
    <?php else: ?>
        <div class="table-responsive"><table class="table table-sm table-hover">
            <thead><tr><?php foreach ($rep['columnas'] as $c): ?><th><?= e($c) ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($rep['filas'] as $fila): ?>
                <tr><?php foreach ($fila as $v): ?><td><?= e((string)$v) ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
    <p class="text-muted small mb-0"><i class="bi bi-info-circle"></i> <?= e($rep['nota']) ?></p>
</div>
<?php eqrFooter();
