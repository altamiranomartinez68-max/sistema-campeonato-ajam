<?php
// guardar_partido_octavos.php — Programación manual segura de partidos de Fase Final
require_once 'security.php';
lidam_require_admin();

require_once 'conexion.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: gestionar_octavos.php');
    exit();
}

$gestion_id          = (int)($_POST['gestion_id'] ?? 0);
$categoria_id        = (int)($_POST['categoria_id'] ?? 0);
$numero_fecha        = (int)($_POST['numero_fecha'] ?? 0);
$fase                = (string)($_POST['fase'] ?? '');
$equipo_local_id     = (int)($_POST['equipo_local_id'] ?? 0);
$equipo_visitante_id = (int)($_POST['equipo_visitante_id'] ?? 0);

$url_retorno = "gestionar_octavos.php?gestion={$gestion_id}&categoria={$categoria_id}";
lidam_verify_csrf($url_retorno);

if ($gestion_id <= 0 || $categoria_id <= 0 || !in_array($numero_fecha, [1, 2, 3, 4], true)) {
    $_SESSION['mensaje'] = 'Error: Parámetros del campeonato inválidos.';
    $_SESSION['tipo_alerta'] = 'danger';
    header('Location: ' . $url_retorno);
    exit();
}

if (!in_array($fase, ['octavos_interno', 'octavos_interserie'], true)) {
    $_SESSION['mensaje'] = 'Error: La fase de juego seleccionada no es válida.';
    $_SESSION['tipo_alerta'] = 'danger';
    header('Location: ' . $url_retorno);
    exit();
}

if ($equipo_local_id <= 0 || $equipo_visitante_id <= 0 || $equipo_local_id === $equipo_visitante_id) {
    $_SESSION['mensaje'] = 'Error de emparejamiento: Seleccione dos clubes distintos.';
    $_SESSION['tipo_alerta'] = 'warning';
    header('Location: ' . $url_retorno);
    exit();
}

// Validar pertenencia de ambos clubes a la categoría y gestión activas
$stmt_eq = $pdo->prepare(
    "SELECT COUNT(*) FROM equipos WHERE gestion_id = ? AND categoria_id = ? AND id IN (?, ?)"
);
$stmt_eq->execute([$gestion_id, $categoria_id, $equipo_local_id, $equipo_visitante_id]);
if ((int)$stmt_eq->fetchColumn() !== 2) {
    $_SESSION['mensaje'] = 'Error: Los clubes seleccionados no pertenecen a la categoría o gestión activa.';
    $_SESSION['tipo_alerta'] = 'danger';
    header('Location: ' . $url_retorno);
    exit();
}

// Evitar duplicados en la misma jornada (en cualquier orden local/visitante)
$check_stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM partidos_fase_final
     WHERE gestion_id = :gest AND categoria_id = :cat AND numero_fecha = :fecha
       AND ((equipo_local_id = :loc1 AND equipo_visitante_id = :vis1)
         OR (equipo_local_id = :vis2 AND equipo_visitante_id = :loc2))"
);
$check_stmt->execute([
    'gest'  => $gestion_id,
    'cat'   => $categoria_id,
    'fecha' => $numero_fecha,
    'loc1'  => $equipo_local_id,
    'vis1'  => $equipo_visitante_id,
    'vis2'  => $equipo_visitante_id,
    'loc2'  => $equipo_local_id,
]);

if ((int)$check_stmt->fetchColumn() > 0) {
    $_SESSION['mensaje'] = 'Advertencia: Este enfrentamiento ya se encuentra programado para esa jornada.';
    $_SESSION['tipo_alerta'] = 'warning';
    header('Location: ' . $url_retorno);
    exit();
}

try {
    $stmt = $pdo->prepare(
        "INSERT INTO partidos_fase_final
         (gestion_id, categoria_id, fase, numero_fecha, equipo_local_id, equipo_visitante_id, estado)
         VALUES (:gest, :cat, :fase, :fecha, :loc, :vis, 'programado')"
    );
    $stmt->execute([
        'gest'  => $gestion_id,
        'cat'   => $categoria_id,
        'fase'  => $fase,
        'fecha' => $numero_fecha,
        'loc'   => $equipo_local_id,
        'vis'   => $equipo_visitante_id,
    ]);

    $_SESSION['mensaje'] = "¡Partido programado y publicado con éxito para la Jornada {$numero_fecha}!";
    $_SESSION['tipo_alerta'] = 'success';
} catch (Exception $e) {
    error_log('[L.I.D.A.M. guardar_partido_octavos] ' . $e->getMessage());
    $_SESSION['mensaje'] = 'No se pudo registrar el encuentro. Intente nuevamente.';
    $_SESSION['tipo_alerta'] = 'danger';
}

header('Location: ' . $url_retorno);
exit();
