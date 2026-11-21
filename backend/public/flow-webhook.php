<?php

declare(strict_types=1);

/**
 * Endpoint público para callbacks (webhooks) y retornos de navegador de Flow.cl.
 * Nunca confía ciegamente en el payload recibido: siempre consulta el estado real
 * directamente a la API firmada de Flow antes de activar o extender una suscripción.
 */
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/Suscripcion.php';

header('Cache-Control: no-store');

$token = trim((string) ($_POST['token'] ?? $_GET['token'] ?? ''));
$evento = trim((string) ($_GET['evento'] ?? ''));
$retorno = trim((string) ($_GET['retorno'] ?? ''));
$plan = isset($_GET['plan']) && is_string($_GET['plan']) ? trim($_GET['plan']) : null;
$baseUrl = urlPublicaLite();

try {
    $db = conectarBaseLite();

    // 1. Retorno del navegador del cliente tras enrolar tarjeta en Flow
    if ($retorno === 'tarjeta') {
        $estadoRedir = 'error';
        if ($token !== '') {
            try {
                $res = confirmarEnrolamientoTarjetaFlow($db, $token, $plan);
                $estadoRedir = !empty($res['ok']) ? 'tarjeta_ok' : 'tarjeta_error';
            } catch (Throwable $e) {
                error_log('MyPOS Lite Flow retorno tarjeta: ' . $e->getMessage());
            }
        }
        header('Location: ' . $baseUrl . '/?flow_estado=' . rawurlencode($estadoRedir) . '#suscripcion', true, 303);
        exit;
    }

    // 2. Retorno del navegador del cliente tras pago único en Flow
    if ($retorno === 'pago') {
        $estadoRedir = 'error';
        if ($token !== '') {
            try {
                $res = confirmarPagoUnicoFlow($db, $token);
                $estadoRedir = !empty($res['ok']) ? 'pago_ok' : 'pago_error';
            } catch (Throwable $e) {
                error_log('MyPOS Lite Flow retorno pago: ' . $e->getMessage());
            }
        }
        header('Location: ' . $baseUrl . '/?flow_estado=' . rawurlencode($estadoRedir) . '#suscripcion', true, 303);
        exit;
    }

    // 3. Webhook servidor-a-servidor de Flow (pago único o cobro recurrente de suscripción)
    header('Content-Type: application/json; charset=utf-8');
    if ($evento === 'pago' && $token !== '') {
        $res = confirmarPagoUnicoFlow($db, $token);
        http_response_code(200);
        echo json_encode(['ok' => true, 'estado' => $res['estado'] ?? 'procesado']);
        exit;
    }

    if ($evento === 'suscripcion') {
        // Sincronizar suscripciones activas con Flow tras notificación de cobro recurrente
        $res = sincronizarSuscripcionesFlow($db);
        http_response_code(200);
        echo json_encode(['ok' => true, 'sincronizado' => $res['actualizadas']]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Evento o token faltante.']);
} catch (Throwable $e) {
    error_log('MyPOS Lite flow-webhook: ' . $e::class . ' ' . $e->getMessage());
    if ($retorno !== '') {
        header('Location: ' . $baseUrl . '/?flow_estado=error#suscripcion', true, 303);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['error' => 'Error interno al procesar notificación de pago.']);
}
