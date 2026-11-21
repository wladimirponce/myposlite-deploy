<?php

declare(strict_types=1);

require __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $db = conectarBaseLite();
    $db->query('SELECT 1')->fetchColumn();
    echo json_encode(['servicio' => 'myposlite', 'estado' => 'disponible'], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('MyPOS Lite health: ' . $error::class . ' ' . $error->getMessage());
    http_response_code(503);
    echo json_encode(['servicio' => 'myposlite', 'estado' => 'no_disponible'], JSON_THROW_ON_ERROR);
}
