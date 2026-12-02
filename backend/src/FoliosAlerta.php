<?php

declare(strict_types=1);

/**
 * Utilidades compartidas para determinar quién gestiona los folios CAF de una empresa
 * (el propio cliente o el equipo de soporte) y generar alertas de folios bajos en la UI/correo.
 */

function nombreTipoDteFolios(int $tipoDte): string
{
    return match ($tipoDte) {
        33 => 'Factura Electrónica',
        39 => 'Boleta Electrónica',
        41 => 'Boleta Exenta Electrónica',
        52 => 'Guía de Despacho Electrónica',
        61 => 'Nota de Crédito Electrónica',
        default => "DTE Tipo {$tipoDte}",
    };
}

/**
 * Indica quién cargó el último CAF de producción para una empresa y tipo de DTE:
 * - 'soporte' si el usuario que lo cargó tiene `usuarios.soporte = 1`
 * - 'cliente' si lo cargó un usuario del comercio (`usuarios.soporte = 0`)
 * - null si aún no existen CAFs de producción para ese tipo
 */
function origenUltimoCafProduccion(PDO $db, string $empresaId, int $tipoDte): ?string
{
    $stmt = $db->prepare(
        "SELECT u.soporte
         FROM dte_cafs c
         JOIN usuarios u ON u.id = c.cargado_por
         WHERE c.empresa_id = ? AND c.ambiente = 'produccion' AND c.tipo = ?
         ORDER BY c.id DESC
         LIMIT 1"
    );
    $stmt->execute([$empresaId, $tipoDte]);
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$fila) {
        return null;
    }
    return !empty($fila['soporte']) ? 'soporte' : 'cliente';
}

/**
 * Correos de los administradores activos de la empresa (para avisos de folios autogestionados).
 *
 * @return string[]
 */
function correosAdministradoresEmpresa(PDO $db, string $empresaId): array
{
    $stmt = $db->prepare(
        "SELECT DISTINCT u.correo
         FROM membresias m
         JOIN usuarios u ON u.id = m.usuario_id AND u.activo = 1
         WHERE m.empresa_id = ? AND m.activa = 1 AND m.rol_codigo = 'administrador'"
    );
    $stmt->execute([$empresaId]);
    $correos = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $c) {
        $limpio = strtolower(trim((string) $c));
        if (filter_var($limpio, FILTER_VALIDATE_EMAIL)) {
            $correos[$limpio] = true;
        }
    }
    return array_keys($correos);
}

/**
 * Devuelve alertas de folios bajos en producción SOLO para tipos de DTE cuyo último CAF
 * fue cargado por el cliente (si lo cargó soporte, soporte recibe el aviso y no se molesta al cliente).
 *
 * @return array<int, array{tipo: int, nombre: string, disponibles: int, diasCobertura: int, critico: bool}>
 */
function alertasFoliosBajosCliente(PDO $db, string $empresaId): array
{
    $empStmt = $db->prepare('SELECT es_demo FROM empresas WHERE id = ?');
    $empStmt->execute([$empresaId]);
    if ((bool) $empStmt->fetchColumn()) {
        return [];
    }

    $tiposStmt = $db->prepare(
        "SELECT tipo, COALESCE(SUM(GREATEST(0, hasta - siguiente + 1)), 0) AS disponibles
         FROM dte_cafs
         WHERE empresa_id = ? AND ambiente = 'produccion'
         GROUP BY tipo"
    );
    $tiposStmt->execute([$empresaId]);
    $filas = $tiposStmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$filas) {
        return [];
    }

    $alertas = [];
    foreach ($filas as $fila) {
        $tipoDte = (int) $fila['tipo'];
        $disponibles = (int) $fila['disponibles'];

        // Solo mostrar aviso al cliente si el último CAF lo cargó el propio cliente
        if (origenUltimoCafProduccion($db, $empresaId, $tipoDte) !== 'cliente') {
            continue;
        }

        // Estimación liviana de consumo diario en los últimos 60 días
        $stmtDocs = $db->prepare(
            "SELECT COUNT(*) AS total, MIN(creado_en) AS primero
             FROM dte_documentos
             WHERE empresa_id = ? AND ambiente = 'produccion' AND tipo = ?
               AND creado_en >= UTC_TIMESTAMP() - INTERVAL 60 DAY"
        );
        $stmtDocs->execute([$empresaId, $tipoDte]);
        $docs = $stmtDocs->fetch(PDO::FETCH_ASSOC);
        $totalDocs = (int) ($docs['total'] ?? 0);
        $promedioDiario = 10.0;
        if ($totalDocs >= 10 && !empty($docs['primero'])) {
            $dias = max(7.0, min(60.0, (time() - strtotime((string) $docs['primero'])) / 86400.0));
            $promedioDiario = max(1.0, $totalDocs / $dias);
        }

        $diasCobertura = (int) floor($disponibles / $promedioDiario);
        if ($diasCobertura > 15 && $disponibles > 200) {
            continue;
        }

        $alertas[] = [
            'tipo' => $tipoDte,
            'nombre' => nombreTipoDteFolios($tipoDte),
            'disponibles' => $disponibles,
            'diasCobertura' => max(0, $diasCobertura),
            'critico' => $disponibles <= 50,
        ];
    }

    return $alertas;
}
