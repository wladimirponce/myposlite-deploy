<?php

declare(strict_types=1);

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../config/session.php';
require __DIR__ . '/../src/AccesoMaestros.php';
require __DIR__ . '/../src/Suscripcion.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responder(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    responder(405, ['error' => 'Método no disponible.']);
}
if ($method === 'POST' && ($_SERVER['HTTP_X_MYPOSLITE_REQUEST'] ?? '') !== '1') {
    responder(403, ['error' => 'Solicitud no autorizada.']);
}

try {
    ['db' => $db, 'empresa' => $empresa, 'usuario' => $usuario, 'permisos' => $permisos] = contextoAutorizado();

    if ($method === 'GET') {
        if (!array_intersect(['empresa.configurar', 'operacion.consultar', 'ventas.operar'], $permisos)) {
            responder(403, ['error' => 'No tiene permiso para consultar el plan de la empresa.']);
        }
        $estado = estadoSuscripcionEmpresa($db, $empresa);
        $estado['puedeGestionar'] = in_array('empresa.configurar', $permisos, true);
        responder(200, $estado);
    }

    if (!in_array('empresa.configurar', $permisos, true)) {
        responder(403, ['error' => 'Solo el administrador de la empresa puede gestionar el plan y los pagos.']);
    }

    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) {
        responder(413, ['error' => 'Solicitud demasiado grande.']);
    }
    $input = json_decode($raw !== '' ? $raw : '{}', true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        responder(400, ['error' => 'Solicitud inválida.']);
    }

    $accion = is_string($input['accion'] ?? null) ? $input['accion'] : '';
    $planCodigo = is_string($input['plan'] ?? null) ? $input['plan'] : 'mensual';

    $correoStmt = $db->prepare('SELECT correo FROM usuarios WHERE id = ?');
    $correoStmt->execute([$usuario]);
    $correoUsuario = (string) ($correoStmt->fetchColumn() ?: '');

    if ($accion === 'enrolar_tarjeta') {
        responder(200, iniciarEnrolamientoTarjetaFlow($db, $empresa, $correoUsuario, $planCodigo));
    }

    if ($accion === 'activar_recurrente') {
        responder(200, activarSuscripcionRecurrenteFlow($db, $empresa, $planCodigo));
    }

    if ($accion === 'pago_unico') {
        responder(200, iniciarPagoUnicoFlow($db, $empresa, $correoUsuario, $planCodigo));
    }

    if ($accion === 'cancelar') {
        responder(200, cancelarSuscripcionFlow($db, $empresa));
    }

    responder(400, ['error' => 'Acción de suscripción no soportada.']);
} catch (FlowNoConfiguradoException $e) {
    responder(503, ['error' => $e->getMessage()]);
} catch (FlowApiException $e) {
    error_log('MyPOS Lite Flow API: ' . $e->getMessage());
    responder(502, ['error' => 'No se pudo completar la operación con Flow. Intente nuevamente en unos minutos.']);
} catch (InvalidArgumentException $e) {
    responder(422, ['error' => $e->getMessage()]);
} catch (JsonException) {
    responder(400, ['error' => 'JSON inválido.']);
} catch (Throwable $e) {
    if ($e instanceof RuntimeException && in_array($e->getCode(), [404, 409], true)) {
        responder($e->getCode(), ['error' => $e->getMessage()]);
    }
    error_log('MyPOS Lite suscripcion: ' . $e::class . ' ' . $e->getMessage());
    responder(500, ['error' => 'No se pudo procesar la gestión de suscripción.']);
}
