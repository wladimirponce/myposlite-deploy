<?php

declare(strict_types=1);

require_once __DIR__ . '/FlowClient.php';
require_once __DIR__ . '/Correo.php';

/**
 * Gestión de suscripciones recurrentes automáticas (Flow PAC) y pagos directos de MyPOS Lite.
 *
 * Precios base por sucursal (IVA incluido para cobro directo en CLP en Flow):
 * - mensual: $10.000 + IVA = $11.900 CLP / mes
 * - anual:   $100.000 + IVA = $119.000 CLP / año (2 meses gratis)
 *
 * Todas las empresas nuevas parten con 30 días de prueba gratis (trial).
 * Las empresas marcadas como `es_demo = 1` nunca se bloquean.
 */
const PLANES_MYPOSLITE = [
    'mensual' => [
        'codigo' => 'mensual',
        'nombre' => 'Plan Mensual MyPOS Lite',
        'neto' => 10000,
        'iva' => 1900,
        'total_clp' => 11900,
        'flow_interval' => 3, // Mensual en Flow
        'flow_interval_count' => 1,
        'dias_periodo' => 30,
        'descripcion' => '$10.000 + IVA / mes por sucursal ($11.900 IVA incl.)',
    ],
    'anual' => [
        'codigo' => 'anual',
        'nombre' => 'Plan Anual MyPOS Lite (2 meses gratis)',
        'neto' => 100000,
        'iva' => 19000,
        'total_clp' => 119000,
        'flow_interval' => 4, // Anual en Flow
        'flow_interval_count' => 1,
        'dias_periodo' => 365,
        'descripcion' => '$100.000 + IVA / año por sucursal ($119.000 IVA incl. · 2 meses gratis)',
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

function flowPlanIdPara(string $planCodigo): string
{
    $prefijo = trim((string) (getenv('MYPOSLITE_FLOW_PLAN_PREFIX') ?: 'myposlite-v1'));
    return $prefijo . '-' . $planCodigo;
}

/** Garantiza que la empresa tenga un registro de suscripción (30 días de prueba al iniciar). */
function asegurarSuscripcionEmpresa(PDO $db, string $empresaId): array
{
    $stmt = $db->prepare('SELECT * FROM suscripciones_empresa WHERE empresa_id = ?');
    $stmt->execute([$empresaId]);
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($fila) {
        return $fila;
    }

    $db->prepare(
        "INSERT IGNORE INTO suscripciones_empresa (empresa_id, plan_codigo, estado, trial_hasta)
         VALUES (?, 'mensual', 'trial', UTC_TIMESTAMP(6) + INTERVAL 30 DAY)"
    )->execute([$empresaId]);

    $stmt->execute([$empresaId]);
    $fila = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$fila) {
        throw new RuntimeException('No se pudo inicializar la suscripción de la empresa.');
    }
    return $fila;
}

/** Cuenta sucursales activas para calcular el valor total si tiene más de 1 local. */
function contarSucursalesEmpresa(PDO $db, string $empresaId): int
{
    $stmt = $db->prepare('SELECT COUNT(*) FROM locales WHERE empresa_id = ?');
    $stmt->execute([$empresaId]);
    return max(1, (int) $stmt->fetchColumn());
}

/** Estado consolidado de la suscripción de una empresa para mostrar en el panel y validar vigencia. */
function estadoSuscripcionEmpresa(PDO $db, string $empresaId): array
{
    $susc = asegurarSuscripcionEmpresa($db, $empresaId);
    $empStmt = $db->prepare('SELECT razon_social, rut, es_demo FROM empresas WHERE id = ?');
    $empStmt->execute([$empresaId]);
    $emp = $empStmt->fetch(PDO::FETCH_ASSOC) ?: ['razon_social' => '', 'rut' => '', 'es_demo' => 0];
    $esDemo = (bool) ($emp['es_demo'] ?? false);

    $ahora = time();
    $trialTs = strtotime((string) $susc['trial_hasta'] . ' UTC') ?: $ahora;
    $periodoTs = !empty($susc['periodo_actual_hasta'])
        ? (strtotime((string) $susc['periodo_actual_hasta'] . ' UTC') ?: 0)
        : 0;
    $vigenteHastaTs = max($trialTs, $periodoTs);
    $diasRestantes = (int) ceil(($vigenteHastaTs - $ahora) / 86400);

    $estado = (string) $susc['estado'];
    // Evaluar vencimiento automático si no es demo
    if (!$esDemo && $estado === 'trial' && $ahora > $trialTs) {
        $diasVencido = (int) floor(($ahora - $trialTs) / 86400);
        $estado = $diasVencido >= 5 ? 'suspendida' : 'mora';
    } elseif (!$esDemo && $estado === 'activa' && $periodoTs > 0 && $ahora > $periodoTs) {
        $diasVencido = (int) floor(($ahora - $periodoTs) / 86400);
        $estado = $diasVencido >= 5 ? 'suspendida' : 'mora';
    }

    $sucursales = contarSucursalesEmpresa($db, $empresaId);
    $planes = [];
    foreach (PLANES_MYPOSLITE as $cod => $plan) {
        $planes[$cod] = $plan + [
            'sucursales' => $sucursales,
            'total_empresa_clp' => $plan['total_clp'] * $sucursales,
        ];
    }

    $pagosStmt = $db->prepare(
        'SELECT id, tipo, plan_codigo, commerce_order, flow_order, monto_clp, estado, detalle, creado_en, pagado_en
         FROM suscripcion_pagos
         WHERE empresa_id = ?
         ORDER BY id DESC LIMIT 20'
    );
    $pagosStmt->execute([$empresaId]);
    $pagos = array_map(static fn (array $p): array => ['id' => (string) $p['id']] + $p, $pagosStmt->fetchAll(PDO::FETCH_ASSOC));

    $flow = new FlowClient();

    return [
        'esDemo' => $esDemo,
        'planCodigo' => (string) $susc['plan_codigo'],
        'estado' => $estado,
        'trialHasta' => (string) $susc['trial_hasta'],
        'periodoActualHasta' => $susc['periodo_actual_hasta'],
        'vigenteHasta' => gmdate('Y-m-d H:i:s', $vigenteHastaTs),
        'diasRestantes' => max(0, $diasRestantes),
        'enTrial' => $estado === 'trial',
        'requierePago' => !$esDemo && in_array($estado, ['mora', 'suspendida'], true),
        'bloqueada' => !$esDemo && $estado === 'suspendida',
        'tieneTarjeta' => !empty($susc['tarjeta_ultimos4']),
        'tarjetaTipo' => $susc['tarjeta_tipo'],
        'tarjetaUltimos4' => $susc['tarjeta_ultimos4'],
        'suscripcionActivaFlow' => !empty($susc['flow_subscription_id']) && in_array($estado, ['trial', 'activa'], true),
        'ultimoPagoEn' => $susc['ultimo_pago_en'],
        'sucursales' => $sucursales,
        'flowConfigurado' => $flow->estaConfigurado(),
        'flowModo' => $flow->modo(),
        'planes' => $planes,
        'pagos' => $pagos,
    ];
}

/**
 * Paso 1 del pago recurrente automático: crea el cliente en Flow (si no existe)
 * y genera el enlace seguro para que el cliente enrole su tarjeta.
 */
function iniciarEnrolamientoTarjetaFlow(PDO $db, string $empresaId, string $correoUsuario, string $planCodigo = 'mensual'): array
{
    if (!isset(PLANES_MYPOSLITE[$planCodigo])) {
        throw new InvalidArgumentException('Plan inválido. Seleccione mensual o anual.');
    }

    $susc = asegurarSuscripcionEmpresa($db, $empresaId);
    $empStmt = $db->prepare('SELECT razon_social FROM empresas WHERE id = ?');
    $empStmt->execute([$empresaId]);
    $razonSocial = (string) ($empStmt->fetchColumn() ?: 'Empresa ' . $empresaId);

    $flow = new FlowClient();
    $customerId = (string) ($susc['flow_customer_id'] ?? '');

    if ($customerId === '') {
        $respCust = $flow->createCustomer($razonSocial, $correoUsuario, 'lite-emp-' . $empresaId);
        $customerId = (string) ($respCust['customerId'] ?? '');
        if ($customerId === '') {
            throw new FlowApiException('Flow no entregó identificador de cliente.', 502);
        }
        $db->prepare('UPDATE suscripciones_empresa SET flow_customer_id = ?, plan_codigo = ? WHERE empresa_id = ?')
            ->execute([$customerId, $planCodigo, $empresaId]);
    } else {
        $db->prepare('UPDATE suscripciones_empresa SET plan_codigo = ? WHERE empresa_id = ?')
            ->execute([$planCodigo, $empresaId]);
    }

    $urlReturn = urlPublicaLite() . '/api/flow-webhook.php?retorno=tarjeta&plan=' . rawurlencode($planCodigo);
    $respReg = $flow->registerCard($customerId, $urlReturn);
    $token = (string) ($respReg['token'] ?? '');
    $url = (string) ($respReg['url'] ?? '');
    if ($token === '' || $url === '') {
        throw new FlowApiException('Flow no entregó enlace para enrolar tarjeta.', 502);
    }

    $commerceOrder = 'ENR-' . $empresaId . '-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
    $db->prepare(
        "INSERT INTO suscripcion_pagos (empresa_id, tipo, plan_codigo, commerce_order, flow_token, monto_clp, estado, detalle)
         VALUES (?, 'enrolamiento', ?, ?, ?, 0, 'pendiente', 'Enrolamiento de tarjeta para pago automático')"
    )->execute([$empresaId, $planCodigo, $commerceOrder, $token]);

    return [
        'token' => $token,
        'redirectUrl' => $url . '?token=' . rawurlencode($token),
    ];
}

/**
 * Asegura que el plan exista en Flow (lo crea automáticamente si todavía no existe)
 * y crea la suscripción recurrente para el cliente.
 */
function activarSuscripcionRecurrenteFlow(PDO $db, string $empresaId, string $planCodigo): array
{
    if (!isset(PLANES_MYPOSLITE[$planCodigo])) {
        throw new InvalidArgumentException('Plan inválido. Seleccione mensual o anual.');
    }

    $susc = asegurarSuscripcionEmpresa($db, $empresaId);
    $customerId = (string) ($susc['flow_customer_id'] ?? '');
    if ($customerId === '' || empty($susc['tarjeta_ultimos4'])) {
        throw new RuntimeException('Primero debes enrolar una tarjeta para activar el cobro automático.', 409);
    }

    $flow = new FlowClient();
    $plan = PLANES_MYPOSLITE[$planCodigo];
    $sucursales = contarSucursalesEmpresa($db, $empresaId);
    $montoTotal = $plan['total_clp'] * $sucursales;
    $planId = flowPlanIdPara($planCodigo) . ($sucursales > 1 ? '-s' . $sucursales : '');
    $urlCallback = urlPublicaLite() . '/api/flow-webhook.php?evento=suscripcion';

    // Verificar si el plan ya existe en Flow; si no, crearlo automáticamente.
    $planExiste = false;
    try {
        $flow->getPlan($planId);
        $planExiste = true;
    } catch (FlowApiException) {
        $planExiste = false;
    }

    if (!$planExiste) {
        $nombrePlan = $plan['nombre'] . ($sucursales > 1 ? " ({$sucursales} sucursales)" : '');
        $flow->createPlan(
            $planId,
            $nombrePlan,
            $montoTotal,
            $plan['flow_interval'],
            $plan['flow_interval_count'],
            0,
            $urlCallback
        );
    }

    // Calcular días restantes del mes gratis para respetar el trial sin cobrar antes de tiempo.
    $ahora = time();
    $trialTs = strtotime((string) $susc['trial_hasta'] . ' UTC') ?: $ahora;
    $diasTrialRestantes = max(0, (int) ceil(($trialTs - $ahora) / 86400));

    // Si ya tenía una suscripción distinta en Flow, cancelarla al fin de período antes de crear la nueva.
    if (!empty($susc['flow_subscription_id']) && (string) $susc['flow_plan_id'] !== $planId) {
        try {
            $flow->cancelSubscription((string) $susc['flow_subscription_id'], true);
        } catch (Throwable) {
            // Continuar aunque la anterior ya estuviera cancelada
        }
    }

    $respSub = $flow->createSubscription($planId, $customerId, $diasTrialRestantes > 0 ? $diasTrialRestantes : null);
    $subId = (string) ($respSub['subscriptionId'] ?? '');
    if ($subId === '') {
        throw new FlowApiException('Flow no devolvió el identificador de la suscripción.', 502);
    }

    $nuevoEstado = $diasTrialRestantes > 0 ? 'trial' : 'activa';
    $periodoHasta = !empty($respSub['period_end'])
        ? gmdate('Y-m-d H:i:s', strtotime((string) $respSub['period_end']) ?: ($ahora + $plan['dias_periodo'] * 86400))
        : gmdate('Y-m-d H:i:s', $ahora + ($diasTrialRestantes > 0 ? $diasTrialRestantes : $plan['dias_periodo']) * 86400);

    $db->prepare(
        'UPDATE suscripciones_empresa
         SET plan_codigo = ?, estado = ?, flow_plan_id = ?, flow_subscription_id = ?,
             periodo_actual_hasta = ?, ultimo_pago_en = IF(? = 0, UTC_TIMESTAMP(6), ultimo_pago_en)
         WHERE empresa_id = ?'
    )->execute([$planCodigo, $nuevoEstado, $planId, $subId, $periodoHasta, $diasTrialRestantes, $empresaId]);

    $commerceOrder = 'SUB-' . $empresaId . '-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
    $db->prepare(
        "INSERT INTO suscripcion_pagos (empresa_id, tipo, plan_codigo, commerce_order, flow_order, monto_clp, estado, detalle, pagado_en)
         VALUES (?, 'suscripcion', ?, ?, ?, ?, 'pagado', ?, UTC_TIMESTAMP(6))"
    )->execute([
        $empresaId,
        $planCodigo,
        $commerceOrder,
        $subId,
        $diasTrialRestantes > 0 ? 0 : $montoTotal,
        $diasTrialRestantes > 0
            ? "Suscripción automática activada (cobro tras {$diasTrialRestantes} días de prueba)"
            : 'Suscripción automática activada en Flow',
    ]);

    return [
        'subscriptionId' => $subId,
        'estado' => $nuevoEstado,
        'periodoActualHasta' => $periodoHasta,
    ];
}

/**
 * Paso 2 del enrolamiento: Flow devuelve un token tras registrar la tarjeta.
 * Confirma el enrolamiento y activa automáticamente la suscripción recurrente.
 */
function confirmarEnrolamientoTarjetaFlow(PDO $db, string $token, ?string $planCodigo = null): array
{
    $flow = new FlowClient();
    $resp = $flow->getRegisterStatus($token);
    $status = (int) ($resp['status'] ?? 0);
    $customerId = (string) ($resp['customerId'] ?? '');

    $stmt = $db->prepare('SELECT empresa_id, plan_codigo FROM suscripciones_empresa WHERE flow_customer_id = ? LIMIT 1');
    $stmt->execute([$customerId]);
    $susc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$susc) {
        // Fallback: buscar por token en suscripcion_pagos
        $stmtPago = $db->prepare('SELECT empresa_id, plan_codigo FROM suscripcion_pagos WHERE flow_token = ? ORDER BY id DESC LIMIT 1');
        $stmtPago->execute([$token]);
        $susc = $stmtPago->fetch(PDO::FETCH_ASSOC);
    }

    if (!$susc) {
        throw new RuntimeException('No se encontró la empresa asociada al enrolamiento de tarjeta.', 404);
    }

    $empresaId = (string) $susc['empresa_id'];
    $planUsar = ($planCodigo !== null && isset(PLANES_MYPOSLITE[$planCodigo]))
        ? $planCodigo
        : (string) ($susc['plan_codigo'] ?: 'mensual');

    if ($status !== 1) {
        $db->prepare("UPDATE suscripcion_pagos SET estado = 'rechazado', detalle = 'Enrolamiento cancelado o rechazado en Flow' WHERE flow_token = ?")
            ->execute([$token]);
        return ['ok' => false, 'empresaId' => $empresaId, 'mensaje' => 'No se completó el enrolamiento de la tarjeta en Flow.'];
    }

    $cardType = is_string($resp['creditCardType'] ?? null) ? trim($resp['creditCardType']) : 'Tarjeta';
    $last4 = is_string($resp['last4CardDigits'] ?? null) ? trim($resp['last4CardDigits']) : '****';

    $db->prepare('UPDATE suscripciones_empresa SET tarjeta_tipo = ?, tarjeta_ultimos4 = ? WHERE empresa_id = ?')
        ->execute([$cardType, $last4, $empresaId]);
    $db->prepare("UPDATE suscripcion_pagos SET estado = 'pagado', detalle = ?, pagado_en = UTC_TIMESTAMP(6) WHERE flow_token = ?")
        ->execute(["Tarjeta {$cardType} terminada en {$last4} enrolada", $token]);

    // Activar la suscripción recurrente de inmediato si aún no tiene una activa
    $subInfo = activarSuscripcionRecurrenteFlow($db, $empresaId, $planUsar);

    return [
        'ok' => true,
        'empresaId' => $empresaId,
        'tarjetaTipo' => $cardType,
        'tarjetaUltimos4' => $last4,
        'suscripcion' => $subInfo,
        'mensaje' => "Tarjeta {$cardType} ****{$last4} enrolada y suscripción automática activada.",
    ];
}

/** Pago único alternativo vía Flow (Webpay, Servipag, Mach, etc.) sin enrolar tarjeta. */
function iniciarPagoUnicoFlow(PDO $db, string $empresaId, string $correoUsuario, string $planCodigo): array
{
    if (!isset(PLANES_MYPOSLITE[$planCodigo])) {
        throw new InvalidArgumentException('Plan inválido. Seleccione mensual o anual.');
    }

    asegurarSuscripcionEmpresa($db, $empresaId);
    $plan = PLANES_MYPOSLITE[$planCodigo];
    $sucursales = contarSucursalesEmpresa($db, $empresaId);
    $montoTotal = $plan['total_clp'] * $sucursales;

    $commerceOrder = 'MYL-' . $empresaId . '-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
    $asunto = $plan['nombre'] . ($sucursales > 1 ? " ({$sucursales} sucursales)" : '');
    $base = urlPublicaLite();

    $flow = new FlowClient();
    $resp = $flow->createPayment(
        $commerceOrder,
        $correoUsuario,
        $montoTotal,
        $asunto,
        $base . '/api/flow-webhook.php?evento=pago',
        $base . '/api/flow-webhook.php?retorno=pago',
        ['empresa_id' => $empresaId, 'plan_codigo' => $planCodigo]
    );

    $token = (string) ($resp['token'] ?? '');
    $url = (string) ($resp['url'] ?? '');
    $flowOrder = isset($resp['flowOrder']) ? (string) $resp['flowOrder'] : null;
    if ($token === '' || $url === '') {
        throw new FlowApiException('Flow no entregó URL de pago.', 502);
    }

    $db->prepare(
        "INSERT INTO suscripcion_pagos (empresa_id, tipo, plan_codigo, commerce_order, flow_order, flow_token, monto_clp, estado, detalle)
         VALUES (?, 'pago_unico', ?, ?, ?, ?, ?, 'pendiente', ?)"
    )->execute([$empresaId, $planCodigo, $commerceOrder, $flowOrder, $token, $montoTotal, $asunto]);

    return [
        'token' => $token,
        'commerceOrder' => $commerceOrder,
        'redirectUrl' => $url . '?token=' . rawurlencode($token),
    ];
}

/** Confirma un pago único de Flow (llamado tanto por webhook como por retorno del navegador). */
function confirmarPagoUnicoFlow(PDO $db, string $token): array
{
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
    $planCodigo = (string) $pago['plan_codigo'];
    $plan = PLANES_MYPOSLITE[$planCodigo] ?? PLANES_MYPOSLITE['mensual'];

    if ($status === 2) {
        // Idempotente: si ya estaba pagado, no vuelve a sumar días.
        if ((string) $pago['estado'] !== 'pagado') {
            $db->beginTransaction();
            try {
                $upd = $db->prepare(
                    "UPDATE suscripcion_pagos SET estado = 'pagado', flow_order = COALESCE(NULLIF(?, ''), flow_order), pagado_en = UTC_TIMESTAMP(6)
                     WHERE id = ? AND estado <> 'pagado'"
                );
                $upd->execute([$flowOrder, $pago['id']]);
                if ($upd->rowCount() === 1) {
                    $susc = asegurarSuscripcionEmpresa($db, $empresaId);
                    $baseTs = max(
                        time(),
                        strtotime((string) ($susc['periodo_actual_hasta'] ?? '') . ' UTC') ?: 0,
                        strtotime((string) ($susc['trial_hasta'] ?? '') . ' UTC') ?: 0
                    );
                    $nuevoHasta = gmdate('Y-m-d H:i:s', $baseTs + $plan['dias_periodo'] * 86400);
                    $db->prepare(
                        "UPDATE suscripciones_empresa
                         SET plan_codigo = ?, estado = 'activa', periodo_actual_hasta = ?, ultimo_pago_en = UTC_TIMESTAMP(6)
                         WHERE empresa_id = ?"
                    )->execute([$planCodigo, $nuevoHasta, $empresaId]);
                }
                $db->commit();
            } catch (Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        }
        return ['ok' => true, 'estado' => 'pagado', 'empresaId' => $empresaId, 'mensaje' => '¡Pago confirmado! Tu suscripción quedó activa.'];
    }

    $estadoLocal = match ($status) {
        3 => 'rechazado',
        4 => 'anulado',
        default => 'pendiente',
    };
    $db->prepare('UPDATE suscripcion_pagos SET estado = ?, flow_order = COALESCE(NULLIF(?, \'\'), flow_order) WHERE id = ?')
        ->execute([$estadoLocal, $flowOrder, $pago['id']]);

    return [
        'ok' => false,
        'estado' => $estadoLocal,
        'empresaId' => $empresaId,
        'mensaje' => $estadoLocal === 'pendiente'
            ? 'El pago sigue pendiente de confirmación en Flow.'
            : 'El pago fue rechazado o cancelado en Flow.',
    ];
}

/** Cancela la renovación automática en Flow (mantiene acceso hasta el fin del período ya pagado). */
function cancelarSuscripcionFlow(PDO $db, string $empresaId): array
{
    $susc = asegurarSuscripcionEmpresa($db, $empresaId);
    $subId = (string) ($susc['flow_subscription_id'] ?? '');
    if ($subId !== '') {
        $flow = new FlowClient();
        if ($flow->estaConfigurado()) {
            $flow->cancelSubscription($subId, true);
        }
    }
    $db->prepare("UPDATE suscripciones_empresa SET estado = 'cancelada', flow_subscription_id = NULL WHERE empresa_id = ?")
        ->execute([$empresaId]);

    return ['ok' => true, 'mensaje' => 'Se canceló la renovación automática. Mantendrás acceso hasta el término del período vigente.'];
}

/**
 * Sincroniza suscripciones recurrentes con Flow y actualiza estados de mora/suspensión.
 * Ejecutado periódicamente por backend/bin/scheduler.php.
 *
 * @return array{revisadas: int, actualizadas: int, errores: int}
 */
function sincronizarSuscripcionesFlow(PDO $db): array
{
    $resumen = ['revisadas' => 0, 'actualizadas' => 0, 'errores' => 0];
    $flow = new FlowClient();

    if ($flow->estaConfigurado()) {
        $stmt = $db->query(
            "SELECT empresa_id, flow_subscription_id, estado
             FROM suscripciones_empresa
             WHERE flow_subscription_id IS NOT NULL AND flow_subscription_id <> ''
               AND estado IN ('trial', 'activa', 'mora')
             LIMIT 50"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $resumen['revisadas']++;
            try {
                $info = $flow->getSubscription((string) $fila['flow_subscription_id']);
                // En Flow: status 1=activa, 2=trial/pendiente, 3=morosa, 4=cancelada
                $flowStatus = (int) ($info['status'] ?? 0);
                $nuevoEstado = match ($flowStatus) {
                    1 => 'activa',
                    2 => 'trial',
                    3 => 'mora',
                    4 => 'cancelada',
                    default => (string) $fila['estado'],
                };
                $periodEnd = !empty($info['period_end'])
                    ? gmdate('Y-m-d H:i:s', strtotime((string) $info['period_end']) ?: time())
                    : null;

                $db->prepare(
                    'UPDATE suscripciones_empresa
                     SET estado = ?, periodo_actual_hasta = COALESCE(?, periodo_actual_hasta)
                     WHERE empresa_id = ?'
                )->execute([$nuevoEstado, $periodEnd, $fila['empresa_id']]);
                $resumen['actualizadas']++;
            } catch (Throwable) {
                $resumen['errores']++;
            }
        }
    }

    // Marcar mora/suspendida en empresas no-demo cuyo período ya venció sin renovación
    $db->exec(
        "UPDATE suscripciones_empresa s
         JOIN empresas e ON e.id = s.empresa_id AND e.es_demo = 0
         SET s.estado = 'mora'
         WHERE s.estado IN ('trial', 'activa')
           AND GREATEST(s.trial_hasta, COALESCE(s.periodo_actual_hasta, s.trial_hasta)) < UTC_TIMESTAMP(6)"
    );
    $db->exec(
        "UPDATE suscripciones_empresa s
         JOIN empresas e ON e.id = s.empresa_id AND e.es_demo = 0
         SET s.estado = 'suspendida'
         WHERE s.estado = 'mora'
           AND GREATEST(s.trial_hasta, COALESCE(s.periodo_actual_hasta, s.trial_hasta)) < UTC_TIMESTAMP(6) - INTERVAL 5 DAY"
    );

    return $resumen;
}
