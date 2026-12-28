<?php
/**
 * Reportes del panel (admin/eqr_reportes.php). Solo LECTURA.
 *
 * Todos devuelven la misma estructura, asi la pagina, el Excel (CSV) y el PDF
 * se arman igual para cualquiera de ellos:
 *   ['resumen' => [etiqueta => numero], 'grupos' => [titulo => [etiqueta => numero]],
 *    'columnas' => [..], 'filas' => [[..], ..], 'nota' => texto]
 * Para agregar un reporte: una entrada en eqrReportes() y su funcion.
 */
require_once __DIR__ . '/flujo.php';

/** Catalogo: clave => [titulo, descripcion, usa periodo, funcion]. */
function eqrReportes(): array
{
    return [
        'salidas' => ['Salidas del edificio', 'Cuántos equipos salieron, quién los sacó y por qué.', true, 'eqrRepSalidas'],
        'fuera' => ['Equipos fuera ahora', 'Qué equipos constan fuera de las instalaciones hoy.', false, 'eqrRepFuera'],
        'movimientos' => ['Movimientos de custodia', 'Asignaciones, traspasos, devoluciones y reposiciones.', true, 'eqrRepMovimientos'],
        'inventario' => ['Equipos por área', 'Dónde está cada equipo rentado y quién lo tiene.', false, 'eqrRepInventario'],
        'pendientes' => ['Firmas pendientes', 'Quién falta por firmar y cuántos días lleva.', false, 'eqrRepPendientes'],
        'formularios' => ['Formularios solicitados', 'Cuántas solicitudes entraron, por tipo y estado.', true, 'eqrRepFormularios'],
    ];
}

/** Fecha AAAA-MM-DD valida, o el valor por defecto. */
function eqrRepFecha(string $v, string $defecto): string
{
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : $defecto;
}

function eqrRepDia(?string $f): string
{
    return $f ? date('d/m/Y', strtotime($f)) : '';
}

/** Cuenta por etiqueta, de mayor a menor. */
function eqrRepContar(array $valores): array
{
    $c = array_count_values($valores);
    arsort($c);
    return $c;
}

/** Las areas se escriben a mano: se unifican mayusculas y espacios al agrupar. */
function eqrRepArea(?string $a): string
{
    $a = mb_strtoupper(trim((string)preg_replace('/\s+/u', ' ', (string)$a)));
    return $a !== '' ? $a : 'SIN ÁREA REGISTRADA';
}

function eqrRepEquipo(array $r): string
{
    return trim($r['marca'] . ' ' . $r['modelo']) ?: 'Bien institucional';
}

/** Serie visible: los bienes institucionales llevan una interna sin utilidad. */
function eqrRepSerie(array $r): string
{
    return $r['contrato'] === EQR_CONTRATO_BIENES ? '' : (string)$r['serie'];
}

function eqrRepSalidas(PDO $db, string $desde, string $hasta): array
{
    $st = $db->prepare("SELECT t.*, e.codigo_interno, e.marca, e.modelo, e.serie, c.numero contrato,
            EXISTS(SELECT 1 FROM eqr_bitacora b WHERE b.tramite_id = t.id AND b.accion = 'retorno_registrado'
                   AND b.usuario = 'sistema:plazo_vencido') cierre_automatico,
            EXISTS(SELECT 1 FROM eqr_bitacora b WHERE b.tramite_id = t.id AND b.accion = 'salida_qr_consulta'
                   AND b.detalle LIKE '%\"autorizada\":%true%') qr_consultado
        FROM eqr_tramites t JOIN eqr_equipos e ON e.id = t.equipo_id JOIN eqr_contratos c ON c.id = e.contrato_id
        WHERE t.tipo = 'salida' AND t.estado = 'completado'
          AND COALESCE(t.salida_fecha, DATE(t.completado_en)) BETWEEN ? AND ?
        ORDER BY COALESCE(t.salida_fecha, DATE(t.completado_en)), t.id");
    $st->execute([$desde, $hasta]);
    $filas = $equipos = $motivos = $areas = $propiedad = [];
    $fuera = $qr = 0;
    foreach ($st as $r) {
        if ($r['qr_consultado']) { $qr++; }
        if ($r['salida_retorno_registrado'] === null) {
            $retorno = 'Sigue fuera';
            $fuera++;
        } else {
            $retorno = $r['cierre_automatico'] ? 'Cerrada al vencer el plazo'
                : 'Registrado el ' . eqrRepDia($r['salida_retorno_registrado']);
        }
        $equipos[$r['equipo_id']] = true;
        $motivos[] = trim((string)$r['salida_motivo']) ?: 'Sin motivo';
        $areas[] = eqrRepArea($r['entrega_area']);
        $propiedad[] = $r['contrato'] === EQR_CONTRATO_BIENES ? 'Institucional' : 'Rentado';
        $filas[] = [eqrRepDia($r['salida_fecha'] ?: $r['completado_en']), $r['codigo_interno'], eqrRepEquipo($r),
            eqrRepSerie($r), (string)$r['entrega_nombre'], (string)$r['entrega_area'], (string)$r['salida_motivo'],
            eqrRepDia($r['salida_fecha_retorno']) ?: 'Indefinido', $retorno,
            $r['qr_consultado'] ? 'Sí' : 'No', $r['codigo']];
    }
    return [
        'resumen' => ['Salidas autorizadas' => count($filas), 'Equipos distintos' => count($equipos), 'Siguen fuera' => $fuera, 'Con QR consultado' => $qr],
        'grupos' => ['Por motivo' => eqrRepContar($motivos), 'Por área' => eqrRepContar($areas),
                     'Por propiedad' => eqrRepContar($propiedad)],
        'columnas' => ['Fecha de salida', 'Código', 'Equipo', 'Serie', 'Funcionario', 'Área', 'Motivo', 'Retorno previsto', 'Retorno', 'QR consultado', 'Trámite'],
        'filas' => $filas,
        'nota' => 'Cuenta las salidas autorizadas con todas sus firmas, según su fecha de salida. "Cerrada al vencer el plazo" '
            . 'significa que el sistema la cerró solo en la fecha prevista: nadie confirmó que el equipo haya regresado. '
            . '"QR consultado" indica que alguien escaneó el código del acta mientras la salida estaba autorizada, como hace portería.',
    ];
}

function eqrRepFuera(PDO $db): array
{
    $filas = $areas = [];
    $indefinidas = 0;
    foreach ($db->query("SELECT t.*, e.codigo_interno, e.marca, e.modelo, e.serie, c.numero contrato,
            GREATEST(0, DATEDIFF(CURDATE(), COALESCE(t.salida_fecha, DATE(t.completado_en)))) dias
        FROM eqr_tramites t JOIN eqr_equipos e ON e.id = t.equipo_id JOIN eqr_contratos c ON c.id = e.contrato_id
        WHERE t.tipo = 'salida' AND t.estado = 'completado' AND t.salida_retorno_registrado IS NULL
          AND COALESCE(t.salida_fecha, DATE(t.completado_en)) <= CURDATE()
        ORDER BY dias DESC, t.id") as $r) {
        if (!$r['salida_fecha_retorno']) { $indefinidas++; }
        $areas[] = eqrRepArea($r['entrega_area']);
        $filas[] = [$r['codigo_interno'], eqrRepEquipo($r), eqrRepSerie($r), (string)$r['entrega_nombre'], (string)$r['entrega_area'],
            (string)$r['entrega_correo'], (string)$r['salida_lugar'], eqrRepDia($r['salida_fecha'] ?: $r['completado_en']),
            (int)$r['dias'], eqrRepDia($r['salida_fecha_retorno']) ?: 'Indefinido', $r['codigo']];
    }
    return [
        'resumen' => ['Equipos fuera' => count($filas), 'Sin fecha de retorno' => $indefinidas],
        'grupos' => ['Por área' => eqrRepContar($areas)],
        'columnas' => ['Código', 'Equipo', 'Serie', 'Funcionario', 'Área', 'Correo', 'Lugar', 'Salió el', 'Días fuera', 'Retorno previsto', 'Trámite'],
        'filas' => $filas,
        'nota' => 'Los que no tienen fecha de retorno siguen en esta lista hasta que se registre su retorno a mano en el trámite.',
    ];
}

function eqrRepMovimientos(PDO $db, string $desde, string $hasta): array
{
    $tipos = ['asignacion' => 'Asignación', 'traspaso' => 'Traspaso', 'devolucion' => 'Devolución', 'reposicion' => 'Reposición'];
    $st = $db->prepare("SELECT t.*, e.codigo_interno, e.marca, e.modelo, e.serie
        FROM eqr_tramites t JOIN eqr_equipos e ON e.id = t.equipo_id
        WHERE t.tipo IN ('asignacion','traspaso','devolucion','reposicion') AND t.estado = 'completado'
          AND COALESCE(t.fecha_acta, DATE(t.completado_en)) BETWEEN ? AND ?
        ORDER BY COALESCE(t.fecha_acta, DATE(t.completado_en)), t.id");
    $st->execute([$desde, $hasta]);
    $filas = [];
    $n = array_fill_keys(array_values($tipos), 0);
    foreach ($st as $r) {
        $n[$tipos[$r['tipo']]]++;
        $filas[] = [eqrRepDia($r['fecha_acta'] ?: $r['completado_en']), eqrRepDia($r['completado_en']), $tipos[$r['tipo']],
            $r['codigo_interno'], eqrRepEquipo($r), (string)$r['serie'],
            in_array($r['tipo'], ['asignacion', 'reposicion'], true) ? 'DTIC' : (string)$r['entrega_nombre'],
            $r['tipo'] === 'devolucion' ? 'DTIC' : (string)$r['recibe_nombre'],
            (string)($r['tipo'] === 'devolucion' ? $r['entrega_area'] : $r['recibe_area']), $r['codigo']];
    }
    return [
        'resumen' => ['Total' => count($filas)] + $n,
        'grupos' => [],
        'columnas' => ['Fecha del acta', 'Firmas completas', 'Movimiento', 'Código', 'Equipo', 'Serie', 'Entrega', 'Recibe', 'Área', 'Trámite'],
        'filas' => $filas,
        'nota' => 'El período se compara con la fecha del acta. "Firmas completas" es el día real de la última firma. No incluye la carga inicial.',
    ];
}

function eqrRepInventario(PDO $db): array
{
    $estados = ['asignado' => 'Asignado', 'en_stock' => 'En stock', 'en_reparacion' => 'En reparación'];
    $st = $db->prepare("SELECT e.*, c.numero contrato FROM eqr_equipos e JOIN eqr_contratos c ON c.id = e.contrato_id
        WHERE e.estado <> 'retirado' AND c.numero <> ? ORDER BY e.codigo_interno");
    $st->execute([EQR_CONTRATO_BIENES]);
    $filas = $areas = [];
    $n = array_fill_keys(array_values($estados), 0);
    foreach ($st as $r) {
        $n[$estados[$r['estado']]]++;
        if ($r['estado'] === 'asignado') { $areas[] = eqrRepArea($r['custodio_area']); }
        $filas[] = [$r['codigo_interno'], eqrRepEquipo($r), $r['serie'], $estados[$r['estado']], (string)$r['custodio_nombre'],
            (string)$r['custodio_area'], (string)$r['custodio_correo'], $r['fuera_instalaciones'] ? 'Sí' : 'No', $r['contrato']];
    }
    return [
        'resumen' => ['Total' => count($filas)] + $n,
        'grupos' => ['Asignados por área' => eqrRepContar($areas)],
        'columnas' => ['Código', 'Equipo', 'Serie', 'Estado', 'Custodio', 'Área', 'Correo', 'Fuera del edificio', 'Contrato'],
        'filas' => $filas,
        'nota' => 'Situación actual de los equipos rentados. No incluye los retirados ni los bienes propios de la institución.',
    ];
}

function eqrRepPendientes(PDO $db): array
{
    // El turno empieza con la firma anterior; si no hay, cuando se creo el documento.
    $filas = $personas = [];
    $viejas = 0;
    $consultas = [
        "SELECT t.codigo, CONCAT('Acta: ', t.tipo) documento, f.nombre, f.correo, f.token_expira,
                COALESCE((SELECT MAX(p.fecha_firma) FROM eqr_firmas p WHERE p.tramite_id = t.id AND p.estado = 'firmado'), t.created_at) desde
         FROM eqr_firmas f JOIN eqr_tramites t ON t.id = f.tramite_id
         WHERE f.estado = 'pendiente' AND t.estado IN ('borrador','en_firma')",
        "SELECT d.codigo, d.titulo documento, f.nombre, f.correo, f.token_expira,
                COALESCE((SELECT MAX(p.fecha_firma) FROM fir_firmas p WHERE p.documento_id = d.id AND p.estado = 'firmado'), d.created_at) desde
         FROM fir_firmas f JOIN fir_documentos d ON d.id = f.documento_id
         WHERE f.estado = 'pendiente' AND d.estado IN ('borrador','en_firma')",
    ];
    foreach ($consultas as $sql) {
        foreach ($db->query("SELECT x.*, GREATEST(0, DATEDIFF(CURDATE(), x.desde)) dias,
                                    x.token_expira < NOW() vencido FROM ($sql) x") as $r) {
            if ($r['dias'] > 5) { $viejas++; }
            $personas[] = $r['nombre'];
            $filas[] = [(int)$r['dias'], $r['nombre'], $r['correo'], str_replace(
                ['asignacion', 'devolucion', 'reposicion'], ['asignación', 'devolución', 'reposición'], $r['documento']),
                $r['codigo'], eqrRepDia($r['desde']),
                $r['token_expira'] === null ? 'Sin enlace (firma en el panel)' : ($r['vencido'] ? 'VENCIDO' : 'Vigente')];
        }
    }
    usort($filas, fn($a, $b) => [$b[0], $a[4]] <=> [$a[0], $b[4]]);
    return [
        'resumen' => ['Firmas pendientes' => count($filas), 'Con más de 5 días' => $viejas],
        'grupos' => ['Por persona' => eqrRepContar($personas)],
        'columnas' => ['Días esperando', 'Falta la firma de', 'Correo', 'Documento', 'Código', 'Desde', 'Enlace'],
        'filas' => $filas,
        'nota' => 'Solo aparece a quien le toca firmar ahora. Si el enlace está vencido, reenvíelo desde Trámites o Formularios en firma.',
    ];
}

function eqrRepFormularios(PDO $db, string $desde, string $hasta): array
{
    $estados = ['pendiente' => 'Pendiente', 'aprobada' => 'Aprobada', 'rechazada' => 'Rechazada'];
    $st = $db->prepare("SELECT * FROM solicitudes WHERE fecha_solicitud >= ? AND fecha_solicitud < DATE_ADD(?, INTERVAL 1 DAY)
                        ORDER BY fecha_solicitud, id");
    $st->execute([$desde, $hasta]);
    $filas = $tipos = $areas = [];
    $n = array_fill_keys(array_values($estados), 0);
    foreach ($st as $r) {
        $estado = $estados[$r['estado']] ?? 'Pendiente';
        $n[$estado]++;
        // process.php guarda estos textos ya escapados para HTML
        $t = fn($k) => html_entity_decode((string)$r[$k], ENT_QUOTES, 'UTF-8');
        $tipos[] = $t('tipo_formulario');
        $areas[] = eqrRepArea($t('area'));
        $filas[] = [eqrRepDia($r['fecha_solicitud']), $t('tipo_formulario'), $t('nombre_completo'), $t('area'), $t('correo'), $estado, $r['codigo']];
    }
    return [
        'resumen' => ['Solicitudes' => count($filas)] + $n,
        'grupos' => ['Por formulario' => eqrRepContar($tipos), 'Por área' => eqrRepContar($areas)],
        'columnas' => ['Fecha', 'Formulario', 'Solicitante', 'Área', 'Correo', 'Estado', 'Código'],
        'filas' => $filas,
        'nota' => '"Aprobada" significa que el documento reunió todas sus firmas.',
    ];
}

/** CSV que Excel abre directo (UTF-8 con BOM, separado por punto y coma). */
function eqrRepCsv(array $rep): string
{
    // Un texto que empieza con = + - @ se ejecutaria como formula en Excel.
    $seguro = fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
    $f = fopen('php://temp', 'r+');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, $rep['columnas'], ';', '"', '');
    foreach ($rep['filas'] as $fila) { fputcsv($f, array_map($seguro, $fila), ';', '"', ''); }
    rewind($f);
    return (string)stream_get_contents($f);
}

/** HTML del PDF (horizontal) de cualquier reporte. */
function eqrRepPdfHtml(array $rep, string $titulo, string $periodo, array $config, string $logo, string $usuario): string
{
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($config['color_primario'] ?? '')) ? $config['color_primario'] : '#003366';
    $h = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
        @page { margin: 14mm 12mm 16mm; } body { font-family: Helvetica, sans-serif; font-size: 8pt; color: #222; }
        table { width: 100%; border-collapse: collapse; } h1 { font-size: 13pt; margin: 2px 0; color: ' . $color . '; }
        .d th { background: ' . $color . '; color: #fff; text-align: left; } .d th, .d td { border: 1px solid #ccc; padding: 3px 4px; vertical-align: top; }
        .d tr { page-break-inside: avoid; } .n { font-size: 15pt; font-weight: bold; color: ' . $color . '; }
        .g { margin: 8px 0; } .nota { color: #555; font-size: 7.5pt; margin: 8px 0; }</style></head><body>
        <table><tr>' . ($logo !== '' ? '<td style="width:90px"><img src="' . $logo . '" style="max-height:45px;max-width:85px"></td>' : '') . '
        <td>' . $e($config['nombre_institucion'] ?? 'ARCONEL') . '<h1>' . $e($titulo) . '</h1>' . $e($periodo) . '</td>
        <td style="text-align:right">Generado el ' . date('d/m/Y H:i') . '<br>por ' . $e($usuario) . '</td></tr></table>
        <table style="margin:10px 0"><tr>';
    foreach ($rep['resumen'] as $k => $v) { $h .= '<td><span class="n">' . $e($v) . '</span><br>' . $e($k) . '</td>'; }
    $h .= '</tr></table>';
    foreach ($rep['grupos'] as $t => $g) {
        if (!$g) { continue; }
        $h .= '<div class="g"><strong>' . $e($t) . ':</strong> '
            . implode(' · ', array_map(fn($k, $v) => $e($k) . ' (' . $v . ')', array_keys($g), $g)) . '</div>';
    }
    $h .= '<table class="d"><thead><tr>' . implode('', array_map(fn($c) => '<th>' . $e($c) . '</th>', $rep['columnas'])) . '</tr></thead><tbody>';
    foreach ($rep['filas'] as $fila) { $h .= '<tr>' . implode('', array_map(fn($v) => '<td>' . $e($v) . '</td>', $fila)) . '</tr>'; }
    if (!$rep['filas']) { $h .= '<tr><td colspan="' . count($rep['columnas']) . '">Sin registros.</td></tr>'; }
    return $h . '</tbody></table><p class="nota">' . $e($rep['nota']) . '</p></body></html>';
}
