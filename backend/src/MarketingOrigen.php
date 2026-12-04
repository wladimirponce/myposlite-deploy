<?php

declare(strict_types=1);

/**
 * Rastreo de origen de marketing (Fase 1 del sistema de publicidad, ver marketing/README.md).
 *
 * El origen llega desde la landing o un enlace de publicación (?ref=fiado&utm_source=ig...),
 * el navegador lo guarda y lo envía al registrarse. Aquí solo se valida y se guarda.
 * Nada de esto puede romper un registro: quien llama debe envolverlo en try/catch.
 */

const MARKETING_EVENTOS = ['visita', 'clic_registro', 'whatsapp'];

/** Limpia el origen recibido; devuelve null si no trae nada útil. */
function normalizarOrigenMarketing(mixed $entrada): ?array
{
    if (is_string($entrada)) {
        $entrada = trim($entrada);
        if ($entrada === '' || strlen($entrada) > 2000) {
            return null;
        }
        try {
            $entrada = json_decode($entrada, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }
    if (!is_array($entrada)) {
        return null;
    }
    $limpio = static function (mixed $v, string $patron, int $max): ?string {
        if (!is_string($v)) {
            return null;
        }
        $v = strtolower(trim($v));
        return ($v !== '' && strlen($v) <= $max && preg_match($patron, $v) === 1) ? $v : null;
    };
    $origen = [
        'ref' => $limpio($entrada['ref'] ?? null, '/^[a-z0-9][a-z0-9_-]*$/', 40),
        'utm_source' => $limpio($entrada['utm_source'] ?? null, '/^[a-z0-9._-]+$/', 80),
        'utm_medium' => $limpio($entrada['utm_medium'] ?? null, '/^[a-z0-9._-]+$/', 80),
        'utm_campaign' => $limpio($entrada['utm_campaign'] ?? null, '/^[a-z0-9._-]+$/', 80),
        'utm_content' => $limpio($entrada['utm_content'] ?? null, '/^[a-z0-9._-]+$/', 80),
        'sitio' => $limpio($entrada['sitio'] ?? null, '/^[a-z0-9.-]+$/', 80),
    ];
    $primer = $entrada['primer_contacto'] ?? null;
    $origen['primer_contacto'] = null;
    if (is_numeric($primer)) {
        $seg = (int) floor(((float) $primer) / 1000);
        if ($seg > time() - 400 * 86400 && $seg <= time() + 300) {
            $origen['primer_contacto'] = gmdate('Y-m-d H:i:s', $seg);
        }
    }
    foreach (['ref', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content'] as $k) {
        if ($origen[$k] !== null) {
            return $origen;
        }
    }
    return null;
}

function guardarOrigenEmpresa(PDO $db, int $empresaId, mixed $entrada): bool
{
    $origen = normalizarOrigenMarketing($entrada);
    if ($origen === null) {
        return false;
    }
    $db->prepare(
        'INSERT IGNORE INTO marketing_origenes
            (empresa_id, ref, utm_source, utm_medium, utm_campaign, utm_content, sitio, primer_contacto)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $empresaId, $origen['ref'], $origen['utm_source'], $origen['utm_medium'],
        $origen['utm_campaign'], $origen['utm_content'], $origen['sitio'], $origen['primer_contacto'],
    ]);
    return true;
}

/**
 * Registra un evento anónimo de la landing. Un mismo visitante cuenta una vez por tipo y día;
 * si ese día llegó primero sin código y luego con uno, el evento queda con el código.
 */
function registrarEventoMarketing(PDO $db, array $entrada): bool
{
    $tipo = (string) ($entrada['tipo'] ?? '');
    $visitante = (string) ($entrada['visitante'] ?? '');
    if (!in_array($tipo, MARKETING_EVENTOS, true) || preg_match('/^[a-zA-Z0-9-]{8,64}$/', $visitante) !== 1) {
        return false;
    }
    $origen = normalizarOrigenMarketing($entrada) ?? [];
    $sitio = is_string($entrada['sitio'] ?? null) && preg_match('/^[a-z0-9.-]{1,80}$/', $entrada['sitio']) === 1
        ? $entrada['sitio'] : null;
    $db->prepare(
        'INSERT INTO marketing_eventos (tipo, ref, utm_source, utm_content, sitio, visitante_hash, dia)
         VALUES (?, ?, ?, ?, ?, ?, UTC_DATE())
         ON DUPLICATE KEY UPDATE
            utm_source = IF(ref IS NULL, VALUES(utm_source), utm_source),
            utm_content = IF(ref IS NULL, VALUES(utm_content), utm_content),
            ref = COALESCE(ref, VALUES(ref)),
            sitio = COALESCE(sitio, VALUES(sitio))'
    )->execute([
        $tipo, $origen['ref'] ?? null, $origen['utm_source'] ?? null, $origen['utm_content'] ?? null,
        $sitio, hash('sha256', 'mkt-visitante:' . $visitante),
    ]);
    return true;
}
