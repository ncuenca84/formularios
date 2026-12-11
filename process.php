<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/eqr/fir_flujo.php';

use Dompdf\Dompdf;
use Dompdf\Options;

// Nombres de los formularios
$nombresFormulario = [
    1 => 'Acuerdo de Confidencialidad con Terceros',
    2 => 'Solicitud de Acceso a Sistemas para Terceros',
    3 => 'Solicitud de Acceso a Sistemas Informaticos',
    4 => 'Habilitacion de Acceso VPN Externos',
    5 => 'Privilegios Especiales Directorio Activo',
    6 => 'Accesos Especiales Internet',
    7 => 'Autorizacion de Salida de Equipo de Computo',
    8 => 'Solicitud de Cuenta Adicional de Correo Electronico',
    9 => 'Acuerdo de Responsabilidad de Permisos QUIPUX',
];

$tipoFormulario = (int)($_POST['tipo_formulario'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $tipoFormulario < 1 || $tipoFormulario > 9) {
    echo '<script>window.location.href="index.php";</script>';
    exit;
}

// Validar campos obligatorios segun tipo
$errores = validarPorTipo($tipoFormulario, $_POST);

// Preparar datos
$config = getAllConfig();
$codigo = generarCodigoSolicitud();
$fecha = date('d/m/Y');

// Firmantes del circuito de firma en linea (formularios 1 a 6)
$firmantes = [];
if ($tipoFormulario >= 1 && $tipoFormulario <= 9 && $tipoFormulario !== 7) {
    [$firmantes, $erroresFirmantes] = firFirmantesPorTipo($tipoFormulario, $_POST, $config,
        getConfig('eqr_dominio_correo', 'arconel.gob.ec'));
    $errores = array_merge($errores, $erroresFirmantes);
}

if (!empty($errores)) {
    // Los errores se muestran EN el formulario y lo tecleado se conserva.
    formGuardarErrores($errores, $_POST);
    echo "<script>window.location.href='forms/form{$tipoFormulario}.php';</script>";
    exit;
}

// Sanitizar todos los campos POST
$datos = array_map(function ($v) {
    return is_string($v) ? sanitizar($v) : $v;
}, $_POST);

$datos['codigo'] = $codigo;
$datos['fecha'] = $fecha;
$datos['tipo_formulario'] = $nombresFormulario[$tipoFormulario];

// Extraer nombre y correo segun tipo de formulario para la BD
$datosDB = extraerDatosPrincipales($tipoFormulario, $datos);

// Obtener logos como data URI
$logoDataUri = getLogoDataUri('logo_path');
$logoSecundarioDataUri = getLogoDataUri('logo_secundario_path');

// Obtener metadatos del encabezado institucional para este formulario
$meta = getFormularioMeta($tipoFormulario);

// Generar HTML del PDF usando el template correspondiente
$templateFile = __DIR__ . "/templates/pdf_form{$tipoFormulario}.php";
if (!file_exists($templateFile)) {
    $_SESSION['mensaje'] = 'Template PDF no encontrado.';
    $_SESSION['tipo_mensaje'] = 'error';
    header('Location: index.php');
    exit;
}

// Pagina final con los recuadros de firma reservados (formularios 1-6)
$paginaFirmasHtml = $firmantes
    ? firPaginaFirmasHtml($codigo, array_map(
        fn($f, $i) => $f + ['orden' => $i + 1], $firmantes, array_keys($firmantes)),
        $config['color_primario'] ?? '#003366')
    : '';

$html = require $templateFile;

// Configurar DomPDF
$options = new Options();
$options->set('isHtml5ParserEnabled', true);
$options->set('isRemoteEnabled', true);
$options->set('defaultFont', 'Helvetica');
$options->set('isFontSubsettingEnabled', true);

$dompdf = new Dompdf($options);
$dompdf->loadHtml($html);
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$pdfBytes = $dompdf->output();

if ($firmantes) {
    // ---- FLUJO NUEVO (formularios 1-6): firma en linea ----
    // El PDF se guarda UNA sola vez fuera de la carpeta publica; el
    // solicitante pasa directo a firmarlo y los demas reciben su enlace.
    try {
        $datosDB['pdf_path'] = 'storage/documentos/' . $codigo . '/doc.pdf';
        guardarSolicitud($datosDB);
        $solicitudId = (int)getDB()->lastInsertId();

        $r = firCrearDocumento(getDB(), $codigo, $tipoFormulario,
            $nombresFormulario[$tipoFormulario], $solicitudId ?: null, $firmantes, $pdfBytes);
        echo "<script>window.location.href='/firmar.php?t={$r['token']}';</script>";
        exit;
    } catch (Throwable $ex) {
        formGuardarErrores(['No se pudo crear el documento: ' . $ex->getMessage()], $_POST);
        echo "<script>window.location.href='forms/form{$tipoFormulario}.php';</script>";
        exit;
    }
}

// ---- FLUJO ANTERIOR (solo respaldo, p. ej. tipo 7 heredado) ----
$pdfDir = __DIR__ . '/assets/uploads/pdfs';
if (!is_dir($pdfDir)) {
    mkdir($pdfDir, 0755, true);
}
$pdfFilename = "formulario{$tipoFormulario}_{$codigo}.pdf";
file_put_contents("{$pdfDir}/{$pdfFilename}", $pdfBytes);

$datosDB['pdf_path'] = "assets/uploads/pdfs/{$pdfFilename}";
guardarSolicitud($datosDB);

$resultado = [
    'codigo' => $codigo,
    'tipo_formulario' => $nombresFormulario[$tipoFormulario],
    'nombre' => $datosDB['nombre_completo'] ?? '',
    'pdf_path' => "assets/uploads/pdfs/{$pdfFilename}",
];
$config = getAllConfig();
require __DIR__ . '/resultado.php';
exit;


/**
 * Validacion por tipo de formulario
 */
function validarPorTipo(int $tipo, array $post): array
{
    $errores = [];

    switch ($tipo) {
        case 1:
            if (empty($post['institucion_receptor'])) $errores[] = 'El nombre de la institucion es obligatorio.';
            if (empty($post['nombre_receptor'])) $errores[] = 'El nombre del receptor es obligatorio.';
            if (empty($post['cargo_receptor'])) $errores[] = 'El cargo del receptor es obligatorio.';
            if (empty($post['cedula_receptor'])) $errores[] = 'La cedula del receptor es obligatoria.';
            if (!empty($post['correo']) && !filter_var($post['correo'], FILTER_VALIDATE_EMAIL)) $errores[] = 'Correo invalido.';
            break;

        case 2:
            if (empty($post['institucion'])) $errores[] = 'La institucion es obligatoria.';
            if (empty($post['solicitante_nombres'])) $errores[] = 'Los nombres del solicitante son obligatorios.';
            if (empty($post['solicitante_nro_doc'])) $errores[] = 'El numero de documento es obligatorio.';
            if (!empty($post['correo']) && !filter_var(trim($post['correo']), FILTER_VALIDATE_EMAIL)) $errores[] = 'Correo invalido.';
            if (empty($post['sistema_servicio'])) $errores[] = 'El sistema/servicio solicitado es obligatorio.';
            break;

        case 3:
            if (empty($post['autorizador_nombre'])) $errores[] = 'El nombre del autorizador es obligatorio.';
            if (empty($post['nombre1'])) $errores[] = 'El primer nombre es obligatorio.';
            if (empty($post['apellido1'])) $errores[] = 'El primer apellido es obligatorio.';
            if (empty($post['cedula'])) $errores[] = 'La cedula es obligatoria.';
            break;

        case 4:
            if (empty($post['tipo_usuario'])) $errores[] = 'Indique si es personal externo o de la ARCONEL.';
            if (empty($post['institucion'])) $errores[] = 'La institucion es obligatoria.';
            if (empty($post['nombre_completo'])) $errores[] = 'El nombre completo es obligatorio.';
            if (empty($post['cedula'])) $errores[] = 'La cedula es obligatoria.';
            if (!empty($post['correo']) && !filter_var(trim($post['correo']), FILTER_VALIDATE_EMAIL)) $errores[] = 'Correo invalido.';
            if (empty($post['equipo1_nombre'])) $errores[] = 'Indique al menos un equipo o sistema al que requiere acceder.';
            if (empty($post['justificacion'])) $errores[] = 'La justificacion es obligatoria.';
            break;

        case 5:
            if (empty($post['nombre_completo'])) $errores[] = 'El nombre completo es obligatorio.';
            if (empty($post['cedula'])) $errores[] = 'La cedula es obligatoria.';
            if (!empty($post['correo']) && !filter_var(trim($post['correo']), FILTER_VALIDATE_EMAIL)) $errores[] = 'Correo invalido.';
            if (empty($post['justificacion'])) $errores[] = 'La justificacion es obligatoria.';
            break;

        case 6:
            if (empty($post['nombre_completo'])) $errores[] = 'El nombre completo es obligatorio.';
            if (empty($post['cedula'])) $errores[] = 'La cedula es obligatoria.';
            if (!empty($post['correo']) && !filter_var(trim($post['correo']), FILTER_VALIDATE_EMAIL)) $errores[] = 'Correo invalido.';
            if (empty($post['justificacion'])) $errores[] = 'La justificacion es obligatoria.';
            break;

        case 7:
            if (empty($post['nombre_completo'])) $errores[] = 'El nombre completo es obligatorio.';
            if (empty($post['cedula'])) $errores[] = 'La cedula es obligatoria.';
            if (empty($post['cargo'])) $errores[] = 'El cargo es obligatorio.';
            if (empty($post['area'])) $errores[] = 'La coordinacion/direccion es obligatoria.';
            if (!empty($post['correo']) && !filter_var(trim($post['correo']), FILTER_VALIDATE_EMAIL)) $errores[] = 'Correo invalido.';
            if (empty($post['equipo_tipo'])) $errores[] = 'El tipo de equipo es obligatorio.';
            if (empty($post['equipo_marca'])) $errores[] = 'La marca del equipo es obligatoria.';
            if (empty($post['equipo_serie'])) $errores[] = 'El numero de serie del equipo es obligatorio.';
            if (empty($post['motivo_salida'])) $errores[] = 'El motivo de la salida es obligatorio.';
            if (empty($post['fecha_salida'])) $errores[] = 'La fecha de salida es obligatoria.';
            if (empty($post['autorizador_nombre'])) $errores[] = 'El nombre del jefe inmediato es obligatorio.';
            if (empty($post['autorizador_cedula'])) $errores[] = 'La cedula del jefe inmediato es obligatoria.';
            break;

        case 8:
            if (empty($post['nombre_completo'])) $errores[] = 'El nombre completo es obligatorio.';
            if (empty($post['cedula'])) $errores[] = 'La cedula es obligatoria.';
            if (empty($post['cargo'])) $errores[] = 'El cargo es obligatorio.';
            if (empty($post['area'])) $errores[] = 'El departamento/direccion es obligatorio.';
            if (empty($post['cuenta_sugerida'])) $errores[] = 'El nombre sugerido para la nueva cuenta es obligatorio.';
            if (empty($post['justificacion'])) $errores[] = 'La justificacion es obligatoria.';
            break;

        case 9:
            if (empty($post['nombre_completo'])) $errores[] = 'El nombre del servidor habilitado es obligatorio.';
            if (empty($post['cedula'])) $errores[] = 'La cedula del servidor es obligatoria.';
            if (empty($post['area'])) $errores[] = 'La Coordinacion/Direccion es obligatoria.';
            if (!empty($post['correo']) && !filter_var(trim($post['correo']), FILTER_VALIDATE_EMAIL)) $errores[] = 'Correo del servidor invalido.';
            if (empty($post['autorizador_nombre'])) $errores[] = 'El nombre del jefe inmediato (Coordinador/Director) es obligatorio.';
            if (empty($post['autorizador_cedula'])) $errores[] = 'La cedula del jefe inmediato es obligatoria.';
            $selPerm = firQuipuxPermisosSeleccionados($post);
            if (!$selPerm) {
                $errores[] = 'Seleccione al menos un permiso del sistema QUIPUX.';
            } else {
                foreach ($selPerm as $k => $info) {
                    if (trim((string)($post['justif_' . $k] ?? '')) === '') {
                        $errores[] = 'Escriba la justificacion del permiso: ' . $info[0] . '.';
                    }
                }
            }
            break;
    }

    return $errores;
}

/**
 * Extrae nombre, cedula, correo, cargo, area para guardar en la BD
 */
function extraerDatosPrincipales(int $tipo, array $datos): array
{
    $base = [
        'codigo' => $datos['codigo'],
        'fecha' => $datos['fecha'],
        'tipo_formulario' => $datos['tipo_formulario'],
    ];

    switch ($tipo) {
        case 1:
            return array_merge($base, [
                'nombre_completo' => $datos['nombre_receptor'] ?? '',
                'cedula' => $datos['cedula_receptor'] ?? '',
                'correo' => $datos['correo'] ?? '',
                'cargo' => $datos['cargo_receptor'] ?? '',
                'area' => $datos['institucion_receptor'] ?? '',
            ]);

        case 2:
            return array_merge($base, [
                'nombre_completo' => ($datos['solicitante_nombres'] ?? '') . ' ' . ($datos['solicitante_apellidos'] ?? ''),
                'cedula' => $datos['solicitante_nro_doc'] ?? '',
                'correo' => $datos['correo'] ?? '',
                'cargo' => $datos['solicitante_cargo'] ?? '',
                'area' => $datos['institucion'] ?? '',
            ]);

        case 3:
            $nombre = trim(($datos['nombre1'] ?? '') . ' ' . ($datos['nombre2'] ?? '') . ' ' . ($datos['apellido1'] ?? '') . ' ' . ($datos['apellido2'] ?? ''));
            return array_merge($base, [
                'nombre_completo' => $nombre,
                'cedula' => $datos['cedula'] ?? '',
                'correo' => ($datos['correo_usuario'] ?? '') . '@arconel.gob.ec',
                'cargo' => $datos['cargo'] ?? '',
                'area' => $datos['coordinacion_direccion'] ?? '',
            ]);

        case 4:
        case 5:
        case 6:
        case 7:
        case 8:
        case 9:
            return array_merge($base, [
                'nombre_completo' => $datos['nombre_completo'] ?? '',
                'cedula' => $datos['cedula'] ?? '',
                'correo' => $datos['correo'] ?? '',
                'cargo' => $datos['cargo'] ?? $datos['estado_empleado'] ?? '',
                'area' => $datos['area'] ?? '',
            ]);
    }

    return $base;
}
