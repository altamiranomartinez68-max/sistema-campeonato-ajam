<?php
// guardar_grupos_octavos.php — Configuración protegida de Series A y B con fixture interno automático
require_once 'security.php';
lidam_require_admin();

require_once 'conexion.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: gestionar_octavos.php');
    exit();
}

$gestion_id   = (int)($_POST['gestion_id'] ?? 0);
$categoria_id = (int)($_POST['categoria_id'] ?? 0);
$url_retorno  = "gestionar_octavos.php?gestion={$gestion_id}&categoria={$categoria_id}";

lidam_verify_csrf($url_retorno);

$grupo_a = isset($_POST['grupo_a']) && is_array($_POST['grupo_a']) ? array_map('intval', $_POST['grupo_a']) : [];
$grupo_b = isset($_POST['grupo_b']) && is_array($_POST['grupo_b']) ? array_map('intval', $_POST['grupo_b']) : [];

if ($gestion_id <= 0 || $categoria_id <= 0) {
    $_SESSION['mensaje'] = 'Error de contexto: Gestión o Categoría no válidas.';
    $_SESSION['tipo_alerta'] = 'danger';
    header('Location: gestionar_octavos.php');
    exit();
}

if (count($grupo_a) !== 4 || count($grupo_b) !== 4) {
    $_SESSION['mensaje'] = 'Error: Debe seleccionar exactamente 4 equipos para cada serie.';
    $_SESSION['tipo_alerta'] = 'danger';
    header('Location: ' . $url_retorno);
    exit();
}

$todos_los_equipos = array_filter(array_merge($grupo_a, $grupo_b), fn($id) => $id > 0);
if (count($todos_los_equipos) !== 8) {
    $_SESSION['mensaje'] = 'Error: Asegúrese de rellenar todos los casilleros de las series.';
    $_SESSION['tipo_alerta'] = 'warning';
    header('Location: ' . $url_retorno);
    exit();
}

if (count(array_unique($todos_los_equipos)) !== 8) {
    $_SESSION['mensaje'] = 'Error de duplicidad: Un equipo no puede ser asignado a múltiples cupos.';
    $_SESSION['tipo_alerta'] = 'danger';
    header('Location: ' . $url_retorno);
    exit();
}

// Validar que los 8 clubes realmente pertenezcan a la categoría y gestión seleccionadas
$placeholders = implode(',', array_fill(0, 8, '?'));
$stmt_val = $pdo->prepare(
    "SELECT COUNT(*) FROM equipos WHERE gestion_id = ? AND categoria_id = ? AND id IN ({$placeholders})"
);
$stmt_val->execute(array_merge([$gestion_id, $categoria_id], array_values($todos_los_equipos)));
if ((int)$stmt_val->fetchColumn() !== 8) {
    $_SESSION['mensaje'] = 'Error: Todos los clubes seleccionados deben pertenecer a la categoría y gestión activas.';
    $_SESSION['tipo_alerta'] = 'danger';
    header('Location: ' . $url_retorno);
    exit();
}

try {
    $pdo->beginTransaction();

    // Limpiar cualquier configuración y partidos previos de Fase Final para evitar duplicados huérfanos
    $delete_grupos = $pdo->prepare("DELETE FROM octavos_series WHERE gestion_id = :gest AND categoria_id = :cat");
    $delete_grupos->execute(['gest' => $gestion_id, 'cat' => $categoria_id]);

    $delete_partidos = $pdo->prepare("DELETE FROM partidos_fase_final WHERE gestion_id = :gest AND categoria_id = :cat");
    $delete_partidos->execute(['gest' => $gestion_id, 'cat' => $categoria_id]);

    $insert_miembro = $pdo->prepare(
        "INSERT INTO octavos_series (gestion_id, categoria_id, `grupo`, equipo_id)
         VALUES (:gest, :cat, :grupo, :eq_id)"
    );
    foreach ($grupo_a as $equipo_id) {
        $insert_miembro->execute(['gest' => $gestion_id, 'cat' => $categoria_id, 'grupo' => 'A', 'eq_id' => $equipo_id]);
    }
    foreach ($grupo_b as $equipo_id) {
        $insert_miembro->execute(['gest' => $gestion_id, 'cat' => $categoria_id, 'grupo' => 'B', 'eq_id' => $equipo_id]);
    }

    // Round Robin de 4 equipos (Jornadas 1, 2 y 4; Jornada 3 queda libre para interseries)
    $patron_fechas = [
        1 => [[0, 3], [1, 2]],
        2 => [[0, 2], [3, 1]],
        4 => [[0, 1], [2, 3]],
    ];

    $insert_partido = $pdo->prepare(
        "INSERT INTO partidos_fase_final
         (gestion_id, categoria_id, fase, numero_fecha, equipo_local_id, equipo_visitante_id, estado)
         VALUES (:gest, :cat, 'octavos_interno', :fecha, :loc, :vis, 'programado')"
    );

    foreach ($patron_fechas as $jornada => $emparejamientos) {
        foreach ($emparejamientos as $pareja) {
            $insert_partido->execute([
                'gest'  => $gestion_id,
                'cat'   => $categoria_id,
                'fecha' => $jornada,
                'loc'   => $grupo_a[$pareja[0]],
                'vis'   => $grupo_a[$pareja[1]],
            ]);
            $insert_partido->execute([
                'gest'  => $gestion_id,
                'cat'   => $categoria_id,
                'fecha' => $jornada,
                'loc'   => $grupo_b[$pareja[0]],
                'vis'   => $grupo_b[$pareja[1]],
            ]);
        }
    }

    $pdo->commit();
    $_SESSION['mensaje'] = '¡Series configuradas con éxito! Las jornadas internas 1, 2 y 4 se han generado automáticamente. La Jornada 3 queda libre para los interseries manuales.';
    $_SESSION['tipo_alerta'] = 'success';
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[L.I.D.A.M. guardar_grupos_octavos] ' . $e->getMessage());
    $_SESSION['mensaje'] = 'No se pudieron guardar las series. Intente nuevamente.';
    $_SESSION['tipo_alerta'] = 'danger';
}

header('Location: ' . $url_retorno);
exit();
