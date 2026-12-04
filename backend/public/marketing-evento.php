<?php

declare(strict_types=1);

/**
 * Recibe eventos anónimos de las landings (visita, clic a registrarse, clic a WhatsApp).
 * Público y sin sesión: solo acepta orígenes conocidos y guarda como máximo un evento
 * por visitante, tipo y día. Siempre responde 204 para no filtrar nada al navegador.
 */
require __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../src/MarketingOrigen.php';

const MARKETING_ORIGENES_PERMITIDOS = [
    'https://solovende.cl',
    'https://www.solovende.cl',
    'https://mypos.cl',
    'https://www.mypos.cl',
];

$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
// En desarrollo (sin URL pública https) también se aceptan páginas servidas desde localhost.
$esDesarrollo = !str_starts_with((string) getenv('MYPOSLITE_PUBLIC_URL'), 'https://');
$permitido = in_array($origin, MARKETING_ORIGENES_PERMITIDOS, true)
    || ($esDesarrollo && preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', $origin) === 1);
if ($permitido) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
}
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$permitido) {
    http_response_code($_SERVER['REQUEST_METHOD'] !== 'POST' ? 405 : 403);
    exit;
}

try {
    $raw = (string) file_get_contents('php://input', false, null, 0, 4096);
    $entrada = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
    if (is_array($entrada)) {
        $entrada['sitio'] = parse_url($origin, PHP_URL_HOST) ?: null;
        registrarEventoMarketing(conectarBaseLite(), $entrada);
    }
} catch (Throwable $e) {
    error_log('MyPOS Lite marketing-evento: ' . $e::class . ' ' . $e->getMessage());
}
http_response_code(204);
