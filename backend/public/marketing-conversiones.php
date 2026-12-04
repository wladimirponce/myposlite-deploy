<?php

declare(strict_types=1);

/**
 * Entrega a la fábrica de marketing (marketing/fabrica/collector.py) los registros, pagos y
 * eventos de landing con su origen, para saber qué publicación trajo a cada cliente.
 *
 * Protegido con MYPOSLITE_MARKETING_TOKEN (cabecera Authorization: Bearer <token> o X-Marketing-Token).
 * No entrega datos personales: solo id de empresa, fechas, montos y códigos de origen.
 *
 * GET /api/marketing-conversiones.php?desde=2026-12-01
 */
require __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responderMarketing(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

$tokenEsperado = (string) getenv('MYPOSLITE_MARKETING_TOKEN');
// Algunos Apache de cPanel descartan Authorization: se acepta también X-Marketing-Token.
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
$tokenRecibido = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : (string) ($_SERVER['HTTP_X_MARKETING_TOKEN'] ?? '');
if (strlen($tokenEsperado) < 32 || !hash_equals($tokenEsperado, $tokenRecibido)) {
    responderMarketing(401, ['error' => 'No autorizado.']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    responderMarketing(405, ['error' => 'Método no disponible.']);
}

$desde = (string) ($_GET['desde'] ?? '');
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) !== 1) {
    $desde = gmdate('Y-m-d', time() - 90 * 86400);
}

try {
    $db = conectarBaseLite();

    // Registros: todas las empresas reales nuevas, con o sin origen (sin origen = "directo").
    // empresas no guarda fecha de alta; la da la suscripción de prueba que crea registro.php.
    $registros = $db->prepare(
        "SELECT e.id AS empresa_id, DATE_FORMAT(s.alta, '%Y-%m-%dT%H:%i:%sZ') AS fecha, e.rubro,
                o.ref, o.utm_source, o.utm_medium, o.utm_campaign, o.utm_content, o.sitio
         FROM empresas e
         JOIN (SELECT empresa_id, MIN(creado_en) AS alta FROM suscripciones_local GROUP BY empresa_id) s
           ON s.empresa_id = e.id
         LEFT JOIN marketing_origenes o ON o.empresa_id = e.id
         WHERE e.es_demo = 0 AND s.alta >= ?
         ORDER BY e.id"
    );
    $registros->execute([$desde]);

    $pagos = $db->prepare(
        "SELECT p.id AS pago_id, p.empresa_id, DATE_FORMAT(p.pagado_en, '%Y-%m-%dT%H:%i:%sZ') AS fecha,
                p.monto_clp, p.plan_codigo, o.ref, o.utm_source, o.utm_content
         FROM suscripcion_pagos p
         LEFT JOIN marketing_origenes o ON o.empresa_id = p.empresa_id
         WHERE p.estado = 'pagado' AND p.pagado_en >= ?
         ORDER BY p.id"
    );
    $pagos->execute([$desde]);

    $eventos = $db->prepare(
        "SELECT DATE_FORMAT(dia, '%Y-%m-%d') AS dia, tipo, ref, utm_source, utm_content, sitio, COUNT(*) AS n
         FROM marketing_eventos
         WHERE dia >= ?
         GROUP BY dia, tipo, ref, utm_source, utm_content, sitio
         ORDER BY dia"
    );
    $eventos->execute([$desde]);

    responderMarketing(200, [
        'desde' => $desde,
        'generado' => gmdate('Y-m-d\TH:i:s\Z'),
        'registros' => $registros->fetchAll(PDO::FETCH_ASSOC),
        'pagos' => $pagos->fetchAll(PDO::FETCH_ASSOC),
        'eventos' => $eventos->fetchAll(PDO::FETCH_ASSOC),
    ]);
} catch (Throwable $e) {
    error_log('MyPOS Lite marketing-conversiones: ' . $e::class . ' ' . $e->getMessage());
    responderMarketing(500, ['error' => 'No se pudieron leer las conversiones.']);
}
