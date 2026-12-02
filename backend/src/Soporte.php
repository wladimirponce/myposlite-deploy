<?php

declare(strict_types=1);

require_once __DIR__ . '/Emision.php';
require_once __DIR__ . '/Correo.php';

/**
 * Centro de soporte y ayuda en línea de MyPOS Lite.
 * - Recibe peticiones generales del cliente (carga de folios, soporte técnico, pagos, consultas)
 *   y pedidos contextuales del expediente tributario (sin certificados, claves ni CAF).
 * - Envía notificación por correo al buzón interno configurado en MYPOSLITE_SOPORTE_EMAIL
 *   (y a usuarios marcados con soporte = 1) sin exponer jamás ese correo al cliente.
 */
const TRAMITES_SOPORTE = [
    'folios',
    'pos_tecnico',
    'facturacion_pagos',
    'consulta_general',
    'certificacion_boletas',
    'etapa_2',
    'cambio_proveedor',
    'emision',
];

const ETIQUETAS_TRAMITE_SOPORTE = [
    'folios' => 'Solicitud de carga de folios / CAF',
    'pos_tecnico' => 'Soporte técnico / POS / Impresora',
    'facturacion_pagos' => 'Plan, suscripción o pagos',
    'consulta_general' => 'Consulta general',
    'certificacion_boletas' => 'Certificación de boletas SII',
    'etapa_2' => 'Facturas, guías y notas SII',
    'cambio_proveedor' => 'Cambio de proveedor DTE',
    'emision' => 'Emisión de documentos',
];

/**
 * Devuelve el correo interno de operaciones/soporte desde variable de entorno.
 * Nunca se expone en respuestas HTTP ni al frontend.
 */
function correoDestinoSoporteInterno(): string
{
    $correo = strtolower(trim((string) (getenv('MYPOSLITE_SOPORTE_EMAIL') ?: 'wladimirponce@gmail.com')));
    return filter_var($correo, FILTER_VALIDATE_EMAIL) ? $correo : 'wladimirponce@gmail.com';
}

function pedirAyudaSoporte(PDO $db, string $empresa, string $usuario, array $input): array
{
    $tramite = $input['tramite'] ?? null;
    $paso = is_string($input['paso'] ?? null) ? trim($input['paso']) : '';
    $mensaje = is_string($input['mensaje'] ?? null) ? trim($input['mensaje']) : '';
    $telefono = is_string($input['telefono'] ?? null) ? trim($input['telefono']) : '';

    if (!in_array($tramite, TRAMITES_SOPORTE, true)) {
        throw new InvalidArgumentException('Seleccione el tipo de solicitud.');
    }
    if ($paso === '') {
        $paso = ETIQUETAS_TRAMITE_SOPORTE[$tramite] ?? $tramite;
    }
    if (mb_strlen($paso) > 80) {
        $paso = mb_substr($paso, 0, 80);
    }
    if ($mensaje === '' || mb_strlen($mensaje) > 2000) {
        throw new InvalidArgumentException('Cuéntenos qué necesita, en hasta 2.000 caracteres.');
    }
    if (mb_strlen($telefono) > 40) {
        throw new InvalidArgumentException('El teléfono de contacto puede tener hasta 40 caracteres.');
    }

    $abiertas = $db->prepare("SELECT COUNT(*) FROM soporte_solicitudes WHERE empresa_id = ? AND estado = 'abierta'");
    $abiertas->execute([$empresa]);
    if ((int) $abiertas->fetchColumn() >= 10) {
        throw new RuntimeException('Hay 10 solicitudes sin responder: soporte las verá antes de recibir más.', 409);
    }

    $empresaDatos = $db->prepare('SELECT razon_social FROM empresas WHERE id = ?');
    $empresaDatos->execute([$empresa]);
    $razonSocial = (string) ($empresaDatos->fetchColumn() ?: ('Empresa #' . $empresa));
    $rut = rutEmpresaDte($db, $empresa);

    $usrDatos = $db->prepare('SELECT nombre, correo FROM usuarios WHERE id = ?');
    $usrDatos->execute([$usuario]);
    $autor = $usrDatos->fetch(PDO::FETCH_ASSOC) ?: ['nombre' => 'Usuario', 'correo' => ''];

    $esDte = in_array($tramite, ['certificacion_boletas', 'etapa_2', 'cambio_proveedor', 'emision'], true);
    $expediente = ['alertas' => []];
    if ($esDte) {
        try {
            $expediente = estadoDte($db, $empresa);
        } catch (Throwable) {
            $expediente = ['alertas' => []];
        }
    }

    $contexto = [
        'empresa' => ['razonSocial' => $razonSocial, 'rut' => $rut],
        'tramite' => $tramite,
        'paso' => $paso,
        'expediente' => $expediente,
    ];

    $db->prepare(
        'INSERT INTO soporte_solicitudes (empresa_id, tramite, paso, telefono_contacto, mensaje, contexto, usuario_id)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $empresa,
        $tramite,
        $paso,
        $telefono !== '' ? $telefono : null,
        $mensaje,
        json_encode($contexto, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        $usuario,
    ]);
    $id = (string) $db->lastInsertId();

    // Destinatarios internos: buzón configurado en MYPOSLITE_SOPORTE_EMAIL + usuarios marcados con soporte = 1
    $destinatarios = [];
    $correoInterno = correoDestinoSoporteInterno();
    if ($correoInterno !== '') {
        $destinatarios[$correoInterno] = true;
    }
    $equipo = $db->query('SELECT correo FROM usuarios WHERE soporte AND activo')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($equipo as $c) {
        $limpio = strtolower(trim((string) $c));
        if (filter_var($limpio, FILTER_VALIDATE_EMAIL)) {
            $destinatarios[$limpio] = true;
        }
    }

    $etiqueta = ETIQUETAS_TRAMITE_SOPORTE[$tramite] ?? $tramite;
    $asunto = "[Soporte MyPOS Lite #{$id}] {$razonSocial} ({$rut}) - {$etiqueta}";
    $cuerpo = "Nueva petición de soporte en MyPOS Lite:\n\n"
        . "Ticket: #{$id}\n"
        . "Empresa: {$razonSocial}\n"
        . "RUT: {$rut}\n"
        . "Solicitante: {$autor['nombre']} ({$autor['correo']})\n"
        . ($telefono !== '' ? "Teléfono/WhatsApp: {$telefono}\n" : '')
        . "Categoría: {$etiqueta}\n"
        . "Asunto/Paso: {$paso}\n\n"
        . "Mensaje del cliente:\n{$mensaje}\n\n"
        . "Puedes responder desde la bandeja «Soporte de Lite» o directamente al correo del cliente ({$autor['correo']}).";

    foreach (array_keys($destinatarios) as $correoDestino) {
        encolarCorreo($db, $empresa, 'soporte', $correoDestino, $asunto, $cuerpo, "soporte:pedido:{$id}:{$correoDestino}");
    }

    return ['id' => $id, 'estado' => 'abierta'];
}

/** Solicitudes de la empresa con su respuesta, más recientes primero. */
function solicitudesEmpresaSoporte(PDO $db, string $empresa): array
{
    $query = $db->prepare(
        'SELECT s.id, s.tramite, s.paso, s.telefono_contacto, s.mensaje, s.estado, s.respuesta, s.creada_en, s.respondida_en, u.nombre AS autor
         FROM soporte_solicitudes s
         JOIN usuarios u ON u.id = s.usuario_id
         WHERE s.empresa_id = ?
         ORDER BY s.id DESC LIMIT 50'
    );
    $query->execute([$empresa]);
    return array_map(static fn (array $f): array => ['id' => (string) $f['id']] + $f, $query->fetchAll(PDO::FETCH_ASSOC));
}

function esSoporte(PDO $db, string $usuario): bool
{
    $query = $db->prepare('SELECT soporte FROM usuarios WHERE id = ? AND activo');
    $query->execute([$usuario]);
    return (bool) $query->fetchColumn();
}

/** Bandeja de soporte: solicitudes de todas las empresas, primero las abiertas. */
function bandejaSoporte(PDO $db): array
{
    $query = $db->query(
        "SELECT s.id, s.empresa_id, e.razon_social, s.tramite, s.paso, s.telefono_contacto, s.mensaje, s.contexto, s.estado, s.respuesta, s.creada_en,
                s.respondida_en, u.nombre AS autor, u.correo
         FROM soporte_solicitudes s
         JOIN empresas e ON e.id = s.empresa_id
         JOIN usuarios u ON u.id = s.usuario_id
         ORDER BY s.estado = 'abierta' DESC, s.id DESC LIMIT 100"
    );
    return array_map(static fn (array $f): array => [
        'id' => (string) $f['id'],
        'empresaId' => (string) $f['empresa_id'],
        'contexto' => json_decode((string) $f['contexto'], true),
    ] + array_diff_key($f, ['contexto' => true, 'empresa_id' => true]), $query->fetchAll(PDO::FETCH_ASSOC));
}

function responderSoporte(PDO $db, string $usuario, array $input): array
{
    $id = $input['id'] ?? null;
    $respuesta = is_string($input['respuesta'] ?? null) ? trim($input['respuesta']) : '';
    $cerrar = ($input['cerrar'] ?? false) === true;
    if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,19}$/D', $id) || $respuesta === '' || mb_strlen($respuesta) > 2000) {
        throw new InvalidArgumentException('Escriba la respuesta, en hasta 2.000 caracteres.');
    }
    $cambio = $db->prepare(
        "UPDATE soporte_solicitudes SET respuesta = ?, estado = ?, respondida_por = ?, respondida_en = CURRENT_TIMESTAMP(6)
         WHERE id = ? AND estado <> 'cerrada'"
    );
    $cambio->execute([$respuesta, $cerrar ? 'cerrada' : 'respondida', $usuario, $id]);
    if ($cambio->rowCount() === 0) {
        throw new RuntimeException('La solicitud no existe o ya está cerrada.', 404);
    }
    // Aviso a quien pidió la ayuda, con la respuesta; una vez por respuesta.
    $quien = $db->prepare(
        'SELECT s.empresa_id, s.paso, u.correo, (SELECT COUNT(*) FROM correo_envios c WHERE c.empresa_id = s.empresa_id
                AND c.clave LIKE CONCAT(\'soporte:respuesta:\', s.id, \':%\')) AS previas
         FROM soporte_solicitudes s JOIN usuarios u ON u.id = s.usuario_id WHERE s.id = ?'
    );
    $quien->execute([$id]);
    if ($fila = $quien->fetch(PDO::FETCH_ASSOC)) {
        encolarCorreo(
            $db,
            (string) $fila['empresa_id'],
            'soporte',
            $fila['correo'],
            'Soporte respondió tu solicitud en MyPOS Lite',
            "Asunto: {$fila['paso']}\n\n$respuesta\n\nPuedes ver el historial en MyPOS Lite -> Soporte.",
            'soporte:respuesta:' . $id . ':' . ((int) $fila['previas'] + 1)
        );
    }
    return ['id' => $id, 'estado' => $cerrar ? 'cerrada' : 'respondida'];
}

/** Expediente vigente de una empresa, solo mientras tenga una solicitud sin cerrar. */
function expedienteSoporte(PDO $db, string $empresa): array
{
    $query = $db->prepare("SELECT 1 FROM soporte_solicitudes WHERE empresa_id = ? AND estado <> 'cerrada' LIMIT 1");
    $query->execute([$empresa]);
    if ($query->fetchColumn() === false) {
        throw new RuntimeException('Esa empresa no tiene solicitudes de ayuda abiertas.', 404);
    }
    return estadoDte($db, $empresa);
}
