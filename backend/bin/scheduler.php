<?php

declare(strict_types=1);

require __DIR__ . '/../config/database.php';
require __DIR__ . '/../src/Emision.php';
require __DIR__ . '/../src/Suscripcion.php';

/**
 * Programador de tareas de MyPOS Lite.
 * - Modo daemon (Docker):  php backend/bin/scheduler.php
 * - Modo cron (cPanel):    php backend/bin/scheduler.php --once
 *
 * Usa un bloqueo exclusivo en MariaDB (GET_LOCK) para que dos ejecuciones nunca
 * se superpongan ni dupliquen envíos al SII o correos.
 */
$soloUnaVez = in_array('--once', $argv ?? [], true) || getenv('MYPOSLITE_SCHEDULER_ONCE') === '1';

function ejecutarCicloScheduler(): void
{
    $database = conectarBaseLite();
    $lockName = 'myposlite:scheduler:lock';
    $lockStmt = $database->prepare('SELECT GET_LOCK(?, 0)');
    $lockStmt->execute([$lockName]);
    if ((int) $lockStmt->fetchColumn() !== 1) {
        fwrite(STDOUT, gmdate(DATE_ATOM) . " scheduler: otra ejecución en curso, se omite este ciclo\n");
        return;
    }

    try {
        $database->query('SELECT 1')->fetchColumn();
        fwrite(STDOUT, gmdate(DATE_ATOM) . " scheduler: MariaDB disponible\n");
        $database->exec('DELETE FROM intentos_sesion WHERE expira_en <= UNIX_TIMESTAMP() LIMIT 1000');

        // 1. Boletas de venta: arma lotes, reintenta los pendientes y consulta su resultado en el SII.
        $empresas = $database->query(
            "SELECT DISTINCT empresa_id FROM dte_documentos WHERE ambiente = 'produccion' AND origen <> 'certificacion'
             AND estado IN ('preparado', 'pendiente', 'enviado')"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($empresas as $empresa) {
            $resumen = enviarBoletasPendientesDte($database, (string) $empresa);
            if ($resumen['lotes'] + $resumen['enviados'] + $resumen['pendientes'] + $resumen['consultados'] > 0 || $resumen['errores']) {
                fwrite(STDOUT, gmdate(DATE_ATOM) . " scheduler: boletas de la empresa $empresa " . json_encode($resumen, JSON_UNESCAPED_UNICODE) . "\n");
            }
        }

        // 2. Suscripciones recurrentes Flow: sincroniza estados y vencimientos.
        try {
            $suscResumen = sincronizarSuscripcionesFlow($database);
            if ($suscResumen['actualizadas'] > 0 || $suscResumen['errores'] > 0) {
                fwrite(STDOUT, gmdate(DATE_ATOM) . ' scheduler: suscripciones ' . json_encode($suscResumen) . "\n");
            }
        } catch (Throwable $suscErr) {
            fwrite(STDERR, gmdate(DATE_ATOM) . ' scheduler: error en suscripciones: ' . $suscErr->getMessage() . "\n");
        }

        // 3. Correos: avisos de trámites detenidos, informes diarios y cola SMTP con reintentos.
        avisarTramitesDetenidosCorreo($database);
        require_once __DIR__ . '/../src/InformeDiario.php';
        revisarInformesDiariosCorreo($database);
        $correos = entregarCorreosPendientes($database, 50);
        if (array_sum($correos) > 0) {
            fwrite(STDOUT, gmdate(DATE_ATOM) . ' scheduler: correos ' . json_encode($correos) . "\n");
        }
    } finally {
        $rel = $database->prepare('SELECT RELEASE_LOCK(?)');
        $rel->execute([$lockName]);
        unset($database);
    }
}

while (true) {
    try {
        ejecutarCicloScheduler();
    } catch (Throwable $error) {
        fwrite(STDERR, gmdate(DATE_ATOM) . ' scheduler: error en ciclo (' . $error::class . '): ' . $error->getMessage() . "\n");
    }

    if ($soloUnaVez) {
        break;
    }
    sleep(60);
}
