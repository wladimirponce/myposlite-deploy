<?php

declare(strict_types=1);

require_once __DIR__ . '/FlowClient.php';
require_once __DIR__ . '/Correo.php';

/**
 * Gestión de suscripciones por local (vigencia independiente por cada local) vía pago directo en Flow.
 *
 * Precios base POR LOCAL — Valores 2027 (más IVA, cobro directo en CLP en Flow):
 * - mensual: $14.990 + IVA = $17.838 CLP / mes (+30 días)
 * - anual:   $149.900 + IVA = $178.381 CLP / año (+365 días · 2 meses gratis)
 *
 * Reglas:
 * - El primer local de una empresa nueva parte con 30 días de prueba gratis (trial).
 * - Los locales adicionales (2°, 3°, etc.) tienen su propia vigencia independiente y parten
 *   con 3 días de gracia (mora) para realizar su pago en Flow sin afectar al resto de locales.
 * - Al vencer el plazo vigente de un local, entra en mora durante 3 días de gracia.
 * - Pasados los 3 días de mora, ese local pasa a `suspendida` y se bloquea su operación
 *   hasta confirmar el pago en Flow (otros locales vigentes de la misma empresa siguen operando).
 * - En cada renovación se puede elegir libremente entre 1 mes (+30 días) o 1 año (+365 días).
 * - Las empresas marcadas como `es_demo = 1` nunca se bloquean ni se les cobra.
 */
const DIAS_GRACIA_MORA = 3;

const PLANES_MYPOSLITE = [
    'mensual' => [
        'codigo' => 'mensual',
        'nombre' => 'Plan Mensual por Local (30 días)',
        'neto' => 14990,
        'iva' => 2848,
        'total_clp' => 17838,
        'dias_periodo' => 30,
        'descripcion' => '$14.990 + IVA / mes por local ($17.838 IVA incl.) · Tarifa 2027',
    ],
    'anual' => [
        'codigo' => 'anual',
        'nombre' => 'Plan Anual por Local (1 año · 2 meses gratis)',
        'neto' => 149900,
        'iva' => 28481,
        'total_clp' => 178381,
        'dias_periodo' => 365,
        'descripcion' => '$149.900 + IVA / año por local ($178.381 IVA incl. · 2 meses gratis) · Tarifa 2027',
    ],
];

function urlPublicaLite(): string
{
    $url = trim((string) (getenv('MYPOSLITE_PUBLIC_URL') ?: ''));
    if ($url === '') {
        $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:5177';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $url = $scheme . '://' . $host;
    }
    return rtrim($url, '/');
}

/**
 * Garantiza que la tabla `suscripciones_local` y la columna `suscripcion_pagos.local_codigo`
 * existan aunque la migración 044 aún no se haya ejecutado manualmente en el servidor.
 */
function asegurarEsquemaSuscripcionLocal(PDO $db): void
{
    static $asegurado = false;
    if ($asegurado) {
        return;
    }
    try {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS suscripciones_local (
                empresa_id BIGINT UNSIGNED NOT NULL,
                local_codigo VARCHAR(24) NOT NULL,
                plan_codigo ENUM('mensual', 'anual') NOT NULL DEFAULT 'mensual',
                estado ENUM('trial', 'activa', 'mora', 'suspendida', 'cancelada') NOT NULL DEFAULT 'trial',
                trial_hasta DATETIME(6) NOT NULL,
                periodo_actual_hasta DATETIME(6) NULL,
                ultimo_pago_en DATETIME(6) NULL,
                creado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                actualizado_en DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
                PRIMARY KEY (empresa_id, local_codigo),
                KEY idx_susc_local_estado (estado, periodo_actual_hasta),
                FOREIGN KEY (empresa_id, local_codigo) REFERENCES locales (empresa_id, codigo)
            ) ENGINE=InnoDB"
        );
        $db->exec('ALTER TABLE suscripcion_pagos ADD COLUMN IF NOT EXISTS local_codigo VARCHAR(24) NULL AFTER empresa_id');
    } catch (Throwable) {
        // Si ya existe o el usuario BD no tiene permiso DDL, continuar normalmente.
    }
    $asegurado = true;
}

/**
 * Garantiza que un local tenga su registro independiente en `suscripciones_local`.
 * - Primer local de la empresa: hereda `suscripciones_empresa` si existía, o parte con 30 días de trial gratis.
 * - Local adicional (2°, 3°, etc.): parte con `trial_hasta = UTC_TIMESTAMP(6)` (3 días de gracia para activar su pago).
 */
function asegurarSuscripcionLocal(PDO $db, string $empresaId, string $localCodigo): array
{
    asegurarEsquemaSuscripcionLocal($db);

    $stmt = $db->prepare('SELECT * FROM suscripciones_local WHERE empresa_id = ? AND local_codigo = ?');
    $stmt->execute([$empresaId, $localCodigo]);
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($fila) {
        return $fila;
    }

    $cntStmt = $db->prepare('SELECT COUNT(*) FROM suscripciones_local WHERE empresa_id = ?');
    $cntStmt->execute([$empresaId]);
    $yaTieneLocales = ((int) $cntStmt->fetchColumn()) > 0;

    if (!$yaTieneLocales) {
        // Primer local: intentar heredar vigencia previa de suscripciones_empresa (migración transparente)
        $legacy = null;
        try {
            $legStmt = $db->prepare(
                'SELECT plan_codigo, estado, trial_hasta, periodo_actual_hasta, ultimo_pago_en
                 FROM suscripciones_empresa WHERE empresa_id = ?'
            );
            $legStmt->execute([$empresaId]);
            $legacy = $legStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable) {
            $legacy = null;
        }

        if ($legacy) {
            $db->prepare(
                'INSERT IGNORE INTO suscripciones_local
                 (empresa_id, local_codigo, plan_codigo, estado, trial_hasta, periodo_actual_hasta, ultimo_pago_en)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $empresaId,
                $localCodigo,
                $legacy['plan_codigo'],
                $legacy['estado'],
                $legacy['trial_hasta'],
                $legacy['periodo_actual_hasta'],
                $legacy['ultimo_pago_en'],
            ]);
        } else {
            $db->prepare(
                "INSERT IGNORE INTO suscripciones_local (empresa_id, local_codigo, plan_codigo, estado, trial_hasta)
                 VALUES (?, ?, 'mensual', 'trial', UTC_TIMESTAMP(6) + INTERVAL 30 DAY)"
            )->execute([$empresaId, $localCodigo]);
        }
    } else {
        // Local adicional (2°, 3°, etc.): vigencia independiente con 3 días de gracia para pagar
        $db->prepare(
            "INSERT IGNORE INTO suscripciones_local (empresa_id, local_codigo, plan_codigo, estado, trial_hasta)
             VALUES (?, ?, 'mensual', 'mora', UTC_TIMESTAMP(6))"
        )->execute([$empresaId, $localCodigo]);
    }

    $stmt->execute([$empresaId, $localCodigo]);
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$fila) {
        throw new RuntimeException('No se pudo inicializar la suscripción del local.');
    }
    return $fila;
}

/**
 * Calcula el estado vigente de un local específico (ideal para sesión y guardias de API).
 *
 * @return array{
 *   esDemo: bool,
 *   localCodigo: string,
 *   localNombre: string,
 *   planCodigo: string,
 *   estado: string,
 *   trialHasta: string,
 *   periodoActualHasta: ?string,
 *   vigenteHasta: string,
 *   diasRestantes: int,
 *   diasGraciaRestantes: int,
 *   enTrial: bool,
 *   requierePago: bool,
 *   bloqueada: bool,
 *   ultimoPagoEn: ?string
 * }
 */
function resumenSuscripcionLocal(PDO $db, string $empresaId, string $localCodigo): array
{
    $susc = asegurarSuscripcionLocal($db, $empresaId, $localCodigo);

    $infoStmt = $db->prepare(
        'SELECT e.es_demo, l.nombre AS local_nombre
         FROM empresas e
         JOIN locales l ON l.empresa_id = e.id AND l.codigo = ?
         WHERE e.id = ?'
    );
    $infoStmt->execute([$localCodigo, $empresaId]);
    $info = $infoStmt->fetch(PDO::FETCH_ASSOC) ?: ['es_demo' => 0, 'local_nombre' => $localCodigo];
    $esDemo = (bool) ($info['es_demo'] ?? false);
    $localNombre = (string) ($info['local_nombre'] ?: $localCodigo);

    $ahora = time();
    $trialTs = strtotime((string) $susc['trial_hasta'] . ' UTC') ?: $ahora;
    $periodoTs = !empty($susc['periodo_actual_hasta'])
        ? (strtotime((string) $susc['periodo_actual_hasta'] . ' UTC') ?: 0)
        : 0;
    $vigenteHastaTs = max($trialTs, $periodoTs);
    $diasRestantes = max(0, (int) ceil(($vigenteHastaTs - $ahora) / 86400));
    $diasGraciaRestantes = 0;

    if ($esDemo) {
        $estado = $periodoTs >= $trialTs && $periodoTs > 0 ? 'activa' : 'trial';
    } elseif ($ahora <= $vigenteHastaTs) {
        $estado = $periodoTs >= $trialTs && $periodoTs > 0 ? 'activa' : 'trial';
    } else {
        $diasVencido = (int) floor(($ahora - $vigenteHastaTs) / 86400);
        if ($diasVencido >= DIAS_GRACIA_MORA) {
            $estado = 'suspendida';
            $diasGraciaRestantes = 0;
        } else {
            $estado = 'mora';
            $diasGraciaRestantes = max(1, DIAS_GRACIA_MORA - $diasVencido);
        }
    }

    if (!$esDemo && $estado !== (string) $susc['estado']) {
        $db->prepare('UPDATE suscripciones_local SET estado = ? WHERE empresa_id = ? AND local_codigo = ?')
            ->execute([$estado, $empresaId, $localCodigo]);
    }

    return [
        'esDemo' => $esDemo,
        'localCodigo' => $localCodigo,
        'localNombre' => $localNombre,
        'planCodigo' => (string) $susc['plan_codigo'],
        'estado' => $estado,
        'trialHasta' => (string) $susc['trial_hasta'],
        'periodoActualHasta' => $susc['periodo_actual_hasta'] ?: null,
        'vigenteHasta' => gmdate('Y-m-d H:i:s', $vigenteHastaTs),
        'diasRestantes' => $diasRestantes,
        'diasGraciaRestantes' => $diasGraciaRestantes,
        'enTrial' => $estado === 'trial',
        'requierePago' => !$esDemo && in_array($estado, ['mora', 'suspendida'], true),
        'bloqueada' => !$esDemo && $estado === 'suspendida',
        'ultimoPagoEn' => $susc['ultimo_pago_en'] ?: null,
    ];
}

/** Indica si un local específico está suspendido (vencido hace 3 o más días y no es demo). */
function localSuscripcionBloqueada(PDO $db, string $empresaId, string $localCodigo): bool
{
    return resumenSuscripcionLocal($db, $empresaId, $localCodigo)['bloqueada'];
}

/** Estado consolidado del local activo + listado de vigencia de todos los locales de la empresa. */
function estadoSuscripcionLocal(PDO $db, string $empresaId, string $localCodigo): array
{
    $resumenActivo = resumenSuscripcionLocal($db, $empresaId, $localCodigo);

    // Listar todos los locales de la empresa con su estado individual
    $locStmt = $db->prepare('SELECT codigo, nombre FROM locales WHERE empresa_id = ? ORDER BY nombre, codigo');
    $locStmt->execute([$empresaId]);
    $localesEstado = [];
    foreach ($locStmt->fetchAll(PDO::FETCH_ASSOC) as $loc) {
        $cod = (string) $loc['codigo'];
        $localesEstado[] = ($cod === $localCodigo)
            ? $resumenActivo
            : resumenSuscripcionLocal($db, $empresaId, $cod);
    }

    $planes = [];
    foreach (PLANES_MYPOSLITE as $cod => $plan) {
        $planes[$cod] = $plan;
    }

    $pagosStmt = $db->prepare(
        'SELECT p.id, p.local_codigo, l.nombre AS local_nombre, p.tipo, p.plan_codigo,
                p.commerce_order, p.flow_order, p.monto_clp, p.estado, p.detalle, p.creado_en, p.pagado_en
         FROM suscripcion_pagos p
         LEFT JOIN locales l ON l.empresa_id = p.empresa_id AND l.codigo = p.local_codigo
         WHERE p.empresa_id = ?
         ORDER BY p.id DESC LIMIT 25'
    );
    $pagosStmt->execute([$empresaId]);
    $pagos = array_map(
        static fn (array $p): array => ['id' => (string) $p['id']] + $p,
        $pagosStmt->fetchAll(PDO::FETCH_ASSOC)
    );

    $flow = new FlowClient();

    return $resumenActivo + [
        'diasGraciaMora' => DIAS_GRACIA_MORA,
        'flowConfigurado' => $flow->estaConfigurado(),
        'flowModo' => $flow->modo(),
        'planes' => $planes,
        'locales' => $localesEstado,
        'pagos' => $pagos,
    ];
}

/**
 * Pago directo vía Flow (Webpay, Servipag, Mach, etc.) por 1 mes (+30 días) o 1 año (+365 días)
 * para un local específico ($14.990 + IVA = $17.838 o $149.900 + IVA = $178.381 · Valores 2027).
 */
function iniciarPagoUnicoFlow(PDO $db, string $empresaId, string $localCodigo, string $correoUsuario, string $planCodigo): array
{
    if (!isset(PLANES_MYPOSLITE[$planCodigo])) {
        throw new InvalidArgumentException('Plan inválido. Seleccione mensual o anual.');
    }

    $locStmt = $db->prepare('SELECT nombre FROM locales WHERE empresa_id = ? AND codigo = ?');
    $locStmt->execute([$empresaId, $localCodigo]);
    $localNombre = $locStmt->fetchColumn();
    if ($localNombre === false) {
        throw new InvalidArgumentException('El local seleccionado no pertenece a esta empresa.');
    }

    asegurarSuscripcionLocal($db, $empresaId, $localCodigo);
    $plan = PLANES_MYPOSLITE[$planCodigo];
    $montoTotal = $plan['total_clp'];

    $commerceOrder = 'MYL-' . $empresaId . '-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
    $asunto = $plan['nombre'] . ' · Local: ' . (string) $localNombre;
    $base = urlPublicaLite();

    $flow = new FlowClient();
    $resp = $flow->createPayment(
        $commerceOrder,
        $correoUsuario,
        $montoTotal,
        $asunto,
        $base . '/api/flow-webhook.php?evento=pago',
        $base . '/api/flow-webhook.php?retorno=pago',
        ['empresa_id' => $empresaId, 'local_codigo' => $localCodigo, 'plan_codigo' => $planCodigo]
    );

    $token = (string) ($resp['token'] ?? '');
    $url = (string) ($resp['url'] ?? '');
    $flowOrder = isset($resp['flowOrder']) ? (string) $resp['flowOrder'] : null;
    if ($token === '' || $url === '') {
        throw new FlowApiException('Flow no entregó URL de pago.', 502);
    }

    $db->prepare(
        "INSERT INTO suscripcion_pagos (empresa_id, local_codigo, tipo, plan_codigo, commerce_order, flow_order, flow_token, monto_clp, estado, detalle)
         VALUES (?, ?, 'pago_unico', ?, ?, ?, ?, ?, 'pendiente', ?)"
    )->execute([$empresaId, $localCodigo, $planCodigo, $commerceOrder, $flowOrder, $token, $montoTotal, $asunto]);

    return [
        'token' => $token,
        'commerceOrder' => $commerceOrder,
        'localCodigo' => $localCodigo,
        'redirectUrl' => $url . '?token=' . rawurlencode($token),
    ];
}

/**
 * Confirma un pago directo de Flow (llamado tanto por webhook como por retorno del navegador).
 * Suma +30 días (mensual) o +365 días (anual) a MAX(ahora, periodo_actual_hasta, trial_hasta)
 * del local correspondiente.
 */
function confirmarPagoUnicoFlow(PDO $db, string $token): array
{
    asegurarEsquemaSuscripcionLocal($db);

    $flow = new FlowClient();
    $resp = $flow->getPaymentStatus($token);
    $status = (int) ($resp['status'] ?? 1);
    $commerceOrder = (string) ($resp['commerceOrder'] ?? '');
    $flowOrder = (string) ($resp['flowOrder'] ?? '');

    $stmt = $db->prepare('SELECT * FROM suscripcion_pagos WHERE flow_token = ? OR commerce_order = ? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$token, $commerceOrder]);
    $pago = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$pago) {
        throw new RuntimeException('No se encontró la orden de pago asociada.', 404);
    }

    $empresaId = (string) $pago['empresa_id'];
    $localCodigo = is_string($pago['local_codigo'] ?? null) && trim($pago['local_codigo']) !== ''
        ? trim($pago['local_codigo'])
        : '';
    if ($localCodigo === '') {
        // Fallback para órdenes antiguas sin local_codigo: usar el primer local de la empresa
        $locStmt = $db->prepare('SELECT codigo FROM locales WHERE empresa_id = ? ORDER BY codigo ASC LIMIT 1');
        $locStmt->execute([$empresaId]);
        $localCodigo = (string) ($locStmt->fetchColumn() ?: 'casa-matriz');
    }

    $planCodigo = (string) $pago['plan_codigo'];
    $plan = PLANES_MYPOSLITE[$planCodigo] ?? PLANES_MYPOSLITE['mensual'];

    if ($status === 2) {
        if ((string) $pago['estado'] !== 'pagado') {
            $db->beginTransaction();
            try {
                $upd = $db->prepare(
                    "UPDATE suscripcion_pagos SET estado = 'pagado', flow_order = COALESCE(NULLIF(?, ''), flow_order), pagado_en = UTC_TIMESTAMP(6)
                     WHERE id = ? AND estado <> 'pagado'"
                );
                $upd->execute([$flowOrder, $pago['id']]);
                if ($upd->rowCount() === 1) {
                    $susc = asegurarSuscripcionLocal($db, $empresaId, $localCodigo);
                    $baseTs = max(
                        time(),
                        strtotime((string) ($susc['periodo_actual_hasta'] ?? '') . ' UTC') ?: 0,
                        strtotime((string) ($susc['trial_hasta'] ?? '') . ' UTC') ?: 0
                    );
                    $nuevoHasta = gmdate('Y-m-d H:i:s', $baseTs + $plan['dias_periodo'] * 86400);
                    $db->prepare(
                        "UPDATE suscripciones_local
                         SET plan_codigo = ?, estado = 'activa', periodo_actual_hasta = ?, ultimo_pago_en = UTC_TIMESTAMP(6)
                         WHERE empresa_id = ? AND local_codigo = ?"
                    )->execute([$planCodigo, $nuevoHasta, $empresaId, $localCodigo]);
                }
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        }
        return [
            'ok' => true,
            'estado' => 'pagado',
            'empresaId' => $empresaId,
            'localCodigo' => $localCodigo,
            'mensaje' => $planCodigo === 'anual'
                ? '¡Pago confirmado! Se sumó 1 año completo a la vigencia de este local.'
                : '¡Pago confirmado! Se sumaron 30 días a la vigencia de este local.',
        ];
    }

    $estadoLocal = match ($status) {
        3 => 'rechazado',
        4 => 'anulado',
        default => 'pendiente',
    };
    $db->prepare("UPDATE suscripcion_pagos SET estado = ?, flow_order = COALESCE(NULLIF(?, ''), flow_order) WHERE id = ?")
        ->execute([$estadoLocal, $flowOrder, $pago['id']]);

    return [
        'ok' => false,
        'estado' => $estadoLocal,
        'empresaId' => $empresaId,
        'localCodigo' => $localCodigo,
        'mensaje' => $estadoLocal === 'pendiente'
            ? 'El pago sigue pendiente de confirmación en Flow.'
            : 'El pago fue rechazado o cancelado en Flow.',
    ];
}

/**
 * Actualiza estados de mora (3 días de gracia) y suspensión por local en empresas no-demo.
 * Ejecutado periódicamente por backend/bin/scheduler.php.
 *
 * @return array{revisadas: int, actualizadas: int, errores: int}
 */
function sincronizarSuscripcionesFlow(PDO $db): array
{
    asegurarEsquemaSuscripcionLocal($db);

    $enMora = $db->exec(
        "UPDATE suscripciones_local s
         JOIN empresas e ON e.id = s.empresa_id AND e.es_demo = 0
         SET s.estado = 'mora'
         WHERE s.estado IN ('trial', 'activa')
           AND GREATEST(s.trial_hasta, COALESCE(s.periodo_actual_hasta, s.trial_hasta)) < UTC_TIMESTAMP(6)"
    );
    $suspendidas = $db->exec(
        sprintf(
            "UPDATE suscripciones_local s
             JOIN empresas e ON e.id = s.empresa_id AND e.es_demo = 0
             SET s.estado = 'suspendida'
             WHERE s.estado IN ('trial', 'activa', 'mora')
               AND GREATEST(s.trial_hasta, COALESCE(s.periodo_actual_hasta, s.trial_hasta)) < UTC_TIMESTAMP(6) - INTERVAL %d DAY",
            DIAS_GRACIA_MORA
        )
    );

    $actualizadas = (int) ($enMora ?: 0) + (int) ($suspendidas ?: 0);

    return [
        'revisadas' => $actualizadas,
        'actualizadas' => $actualizadas,
        'errores' => 0,
    ];
}
