<?php
// gestionar_fixture.php
require_once 'security.php';
lidam_require_admin();
require_once 'conexion.php';

$mensaje = '';
$tipo_alerta = '';

if (isset($_SESSION['mensaje'])) {
    $mensaje = (string)$_SESSION['mensaje'];
    $tipo_alerta = (string)($_SESSION['tipo_alerta'] ?? 'info');
    unset($_SESSION['mensaje'], $_SESSION['tipo_alerta']);
}

// DETECTAR GESTIÓN Y CATEGORÍA DESDE LA URL O FORMULARIO
$gestiones_list = $pdo->query("SELECT * FROM gestiones ORDER BY id DESC")->fetchAll();
$categorias     = $pdo->query("SELECT * FROM categorias ORDER BY id ASC")->fetchAll();

$gestion_actual   = isset($_REQUEST['gestion_id']) ? (int)$_REQUEST['gestion_id'] : (isset($_GET['gestion']) ? (int)$_GET['gestion'] : (int)($gestiones_list[0]['id'] ?? 1));
$categoria_actual = isset($_REQUEST['categoria_id']) ? (int)$_REQUEST['categoria_id'] : (isset($_GET['categoria']) ? (int)$_GET['categoria'] : (int)($categorias[0]['id'] ?? 1));

$redirect_url = "gestionar_fixture.php?gestion={$gestion_actual}&categoria={$categoria_actual}";

// ==============================================================================
// 1. MOTOR DE GENERACIÓN INICIAL ROUND ROBIN
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'generar') {
    lidam_verify_csrf($redirect_url);

    $categoria_id    = (int)($_POST['categoria_id'] ?? 0);
    $gestion_id      = (int)($_POST['gestion_id'] ?? 0);
    $tipo_campeonato = (isset($_POST['tipo_campeonato']) && $_POST['tipo_campeonato'] === 'ida_vuelta') ? 'ida_vuelta' : 'ida';

    if ($categoria_id > 0 && $gestion_id > 0) {
        $check = $pdo->prepare("SELECT COUNT(*) FROM fechas WHERE categoria_id = ? AND gestion_id = ?");
        $check->execute([$categoria_id, $gestion_id]);

        if ((int)$check->fetchColumn() > 0) {
            $mensaje = "Esta categoría ya cuenta con un fixture activo. Utilice la opción de reorganización si agregó un equipo nuevo.";
            $tipo_alerta = "warning";
        } else {
            $stmt = $pdo->prepare("SELECT id FROM equipos WHERE categoria_id = ? AND gestion_id = ? ORDER BY id ASC");
            $stmt->execute([$categoria_id, $gestion_id]);
            $equipos = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $num_equipos = count($equipos);

            if ($num_equipos < 2) {
                $mensaje = "Se necesitan al menos 2 equipos inscritos en esta categoría para generar el calendario.";
                $tipo_alerta = "danger";
            } else {
                if ($num_equipos % 2 !== 0) {
                    $equipos[] = null;
                    $num_equipos++;
                }

                $total_fechas       = $num_equipos - 1;
                $partidos_por_fecha = (int)($num_equipos / 2);

                try {
                    $pdo->beginTransaction();
                    $partidos_guardados_ida = [];

                    $stmt_fecha   = $pdo->prepare("INSERT INTO fechas (numero_fecha, categoria_id, gestion_id) VALUES (?, ?, ?)");
                    $stmt_partido = $pdo->prepare("INSERT INTO partidos (fecha_id, equipo_local_id, equipo_visitante_id, estado, walkover) VALUES (?, ?, ?, 'programado', 'ninguno')");

                    // Primera rueda (Ida)
                    for ($i = 0; $i < $total_fechas; $i++) {
                        $num_jornada = $i + 1;
                        $stmt_fecha->execute([$num_jornada, $categoria_id, $gestion_id]);
                        $fecha_id = (int)$pdo->lastInsertId();
                        $partidos_guardados_ida[$i] = [];

                        for ($j = 0; $j < $partidos_por_fecha; $j++) {
                            $local     = $equipos[$j];
                            $visitante = $equipos[$num_equipos - 1 - $j];

                            if ($local !== null && $visitante !== null) {
                                $loc_final = ($i % 2 === 0) ? $local : $visitante;
                                $vis_final = ($i % 2 === 0) ? $visitante : $local;

                                $stmt_partido->execute([$fecha_id, $loc_final, $vis_final]);
                                $partidos_guardados_ida[$i][] = ['loc' => $loc_final, 'vis' => $vis_final];
                            }
                        }

                        $ultimo = array_pop($equipos);
                        array_splice($equipos, 1, 0, [$ultimo]);
                    }

                    // Segunda rueda (Vuelta)
                    if ($tipo_campeonato === 'ida_vuelta') {
                        for ($i = 0; $i < $total_fechas; $i++) {
                            $num_jornada_vuelta = $total_fechas + $i + 1;
                            $stmt_fecha->execute([$num_jornada_vuelta, $categoria_id, $gestion_id]);
                            $fecha_id_vuelta = (int)$pdo->lastInsertId();

                            foreach ($partidos_guardados_ida[$i] as $partido_ida) {
                                $stmt_partido->execute([$fecha_id_vuelta, $partido_ida['vis'], $partido_ida['loc']]);
                            }
                        }
                    }

                    $pdo->commit();
                    $mensaje = ($tipo_campeonato === 'ida_vuelta')
                        ? "¡Fixture de IDA Y VUELTA generado con éxito!"
                        : "¡Fixture de SOLO IDA generado con éxito!";
                    $tipo_alerta = "success";
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Error al generar fixture: ' . $e->getMessage());
                    $mensaje = "Ocurrió un error al generar el fixture. Intente nuevamente.";
                    $tipo_alerta = "danger";
                }
            }
        }
    }
}

// ==============================================================================
// 2. REORGANIZACIÓN DINÁMICA POR INCLUSIÓN DE NUEVO EQUIPO (IDA O IDA Y VUELTA)
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'reorganizar') {
    lidam_verify_csrf($redirect_url);

    $categoria_id    = (int)($_POST['categoria_id'] ?? 0);
    $gestion_id      = (int)($_POST['gestion_id'] ?? 0);
    $tipo_reorg      = (isset($_POST['modalidad_reorg']) && $_POST['modalidad_reorg'] === 'ida_vuelta') ? 'ida_vuelta' : 'ida';

    try {
        $pdo->beginTransaction();

        // 1. Identificar la última fecha con partidos ya jugados
        $sqlMax = "SELECT COALESCE(MAX(f.numero_fecha), 0) AS max_jugada
                   FROM fechas f
                   JOIN partidos p ON p.fecha_id = f.id
                   WHERE f.categoria_id = ? AND f.gestion_id = ? AND p.estado = 'finalizado'";
        $stmtMax = $pdo->prepare($sqlMax);
        $stmtMax->execute([$categoria_id, $gestion_id]);
        $ultima_jugada = (int)$stmtMax->fetchColumn();

        // 2. Borrar partidos 'programados' posteriores a la última fecha disputada
        $sqlDelFuturos = "DELETE p FROM partidos p
                          JOIN fechas f ON p.fecha_id = f.id
                          WHERE f.categoria_id = ? AND f.gestion_id = ?
                            AND p.estado = 'programado'
                            AND f.numero_fecha > ?";
        $stmtDel = $pdo->prepare($sqlDelFuturos);
        $stmtDel->execute([$categoria_id, $gestion_id, $ultima_jugada]);

        // 3. Eliminar fechas vacías posteriores que hayan quedado sin partidos
        $sqlCleanFechas = "DELETE f FROM fechas f
                           LEFT JOIN partidos p ON p.fecha_id = f.id
                           WHERE f.categoria_id = ? AND f.gestion_id = ?
                             AND f.numero_fecha > ? AND p.id IS NULL";
        $stmtClean = $pdo->prepare($sqlCleanFechas);
        $stmtClean->execute([$categoria_id, $gestion_id, $ultima_jugada]);

        // 4. Mapear partidos ya existentes (finalizados o programados en jornadas anteriores)
        $sqlExistentes = "SELECT p.equipo_local_id, p.equipo_visitante_id
                          FROM partidos p
                          JOIN fechas f ON p.fecha_id = f.id
                          WHERE f.categoria_id = ? AND f.gestion_id = ?";
        $stmtFin = $pdo->prepare($sqlExistentes);
        $stmtFin->execute([$categoria_id, $gestion_id]);
        $ya_jugados = $stmtFin->fetchAll();

        $enfrentamientos_no_dirigidos = [];
        $enfrentamientos_dirigidos    = [];
        foreach ($ya_jugados as $yj) {
            $loc_id = (int)$yj['equipo_local_id'];
            $vis_id = (int)$yj['equipo_visitante_id'];
            $e1 = min($loc_id, $vis_id);
            $e2 = max($loc_id, $vis_id);
            $enfrentamientos_no_dirigidos["{$e1}-{$e2}"] = true;
            $enfrentamientos_dirigidos["{$loc_id}-{$vis_id}"] = true;
        }

        // 5. Obtener el padrón total de clubes registrados (incluido el nuevo)
        $stmtEq = $pdo->prepare("SELECT id FROM equipos WHERE categoria_id = ? AND gestion_id = ? ORDER BY id ASC");
        $stmtEq->execute([$categoria_id, $gestion_id]);
        $todos_equipos = array_map('intval', $stmtEq->fetchAll(PDO::FETCH_COLUMN));

        // 6. Construir la lista de cruces que restan por jugarse
        $partidos_restantes = [];
        $total_eq = count($todos_equipos);
        for ($i = 0; $i < $total_eq; $i++) {
            for ($j = $i + 1; $j < $total_eq; $j++) {
                $a = $todos_equipos[$i];
                $b = $todos_equipos[$j];
                if ($tipo_reorg === 'ida_vuelta') {
                    if (!isset($enfrentamientos_dirigidos["{$a}-{$b}"])) {
                        $partidos_restantes[] = ['local' => $a, 'visitante' => $b];
                    }
                    if (!isset($enfrentamientos_dirigidos["{$b}-{$a}"])) {
                        $partidos_restantes[] = ['local' => $b, 'visitante' => $a];
                    }
                } else {
                    $e1 = min($a, $b);
                    $e2 = max($a, $b);
                    if (!isset($enfrentamientos_no_dirigidos["{$e1}-{$e2}"])) {
                        $partidos_restantes[] = ['local' => $a, 'visitante' => $b];
                    }
                }
            }
        }

        // 7. Empaquetar los cruces restantes en nuevas jornadas
        $numero_fecha_actual = $ultima_jugada + 1;
        $stmtF = $pdo->prepare("SELECT id FROM fechas WHERE numero_fecha = ? AND categoria_id = ? AND gestion_id = ?");
        $insF  = $pdo->prepare("INSERT INTO fechas (numero_fecha, categoria_id, gestion_id) VALUES (?, ?, ?)");
        $insP  = $pdo->prepare("INSERT INTO partidos (fecha_id, equipo_local_id, equipo_visitante_id, estado, walkover) VALUES (?, ?, ?, 'programado', 'ninguno')");

        $max_iter = 200;
        $iter     = 0;
        while (!empty($partidos_restantes) && $iter < $max_iter) {
            $iter++;
            $stmtF->execute([$numero_fecha_actual, $categoria_id, $gestion_id]);
            $fecha_id = $stmtF->fetchColumn();

            if (!$fecha_id) {
                $insF->execute([$numero_fecha_actual, $categoria_id, $gestion_id]);
                $fecha_id = (int)$pdo->lastInsertId();
            }

            $equipos_en_fecha  = [];
            $asignados_en_paso = 0;
            foreach ($partidos_restantes as $indice => $encuentro) {
                $loc = $encuentro['local'];
                $vis = $encuentro['visitante'];

                if (!in_array($loc, $equipos_en_fecha, true) && !in_array($vis, $equipos_en_fecha, true)) {
                    $insP->execute([$fecha_id, $loc, $vis]);
                    $equipos_en_fecha[] = $loc;
                    $equipos_en_fecha[] = $vis;
                    unset($partidos_restantes[$indice]);
                    $asignados_en_paso++;
                }
            }

            if ($asignados_en_paso === 0) {
                break;
            }

            $partidos_restantes = array_values($partidos_restantes);
            $numero_fecha_actual++;
        }

        $pdo->commit();
        $mensaje = "¡El nuevo equipo ha sido incorporado y el rol restante fue reorganizado exitosamente sin alterar ningún resultado previo!";
        $tipo_alerta = "success";
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Error al reorganizar fixture: ' . $e->getMessage());
        $mensaje = "Ocurrió un error al reorganizar el fixture. Intente nuevamente.";
        $tipo_alerta = "danger";
    }
}

// ==============================================================================
// 3. REINICIAR FIXTURE (BORRADO SEGURO CON O SIN ON DELETE CASCADE)
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'limpiar') {
    lidam_verify_csrf($redirect_url);

    $categoria_id = (int)($_POST['categoria_id'] ?? 0);
    $gestion_id   = (int)($_POST['gestion_id'] ?? 0);

    if ($categoria_id > 0 && $gestion_id > 0) {
        try {
            $pdo->beginTransaction();

            $stmtDelPartidos = $pdo->prepare("
                DELETE p FROM partidos p
                JOIN fechas f ON p.fecha_id = f.id
                WHERE f.categoria_id = ? AND f.gestion_id = ?
            ");
            $stmtDelPartidos->execute([$categoria_id, $gestion_id]);

            $stmtDelFechas = $pdo->prepare("DELETE FROM fechas WHERE categoria_id = ? AND gestion_id = ?");
            $stmtDelFechas->execute([$categoria_id, $gestion_id]);

            $pdo->commit();
            $mensaje = "Se ha reseteado el calendario y goles de la categoría para esta gestión.";
            $tipo_alerta = "info";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Error al limpiar fixture: ' . $e->getMessage());
            $mensaje = "No se pudo reiniciar el calendario. Intente nuevamente.";
            $tipo_alerta = "danger";
        }
    }
}

// ==============================================================================
// COMPROBACIONES DE ESTADO PARA LA UI
// ==============================================================================
$checkFechas = $pdo->prepare("SELECT COUNT(*) FROM fechas WHERE categoria_id = ? AND gestion_id = ?");
$checkFechas->execute([$categoria_actual, $gestion_actual]);
$existe_fixture = ((int)$checkFechas->fetchColumn() > 0);

$checkJugados = $pdo->prepare("SELECT COUNT(*) FROM partidos p
                               JOIN fechas f ON p.fecha_id = f.id
                               WHERE f.categoria_id = ? AND f.gestion_id = ? AND p.estado = 'finalizado'");
$checkJugados->execute([$categoria_actual, $gestion_actual]);
$total_jugados = (int)$checkJugados->fetchColumn();

$equiposSinFixture = [];
if ($existe_fixture) {
    $sqlDesfasados = "SELECT e.id, e.nombre FROM equipos e
                      WHERE e.categoria_id = ? AND e.gestion_id = ?
                      AND e.id NOT IN (
                          SELECT DISTINCT p.equipo_local_id FROM partidos p JOIN fechas f ON p.fecha_id = f.id WHERE f.categoria_id = ? AND f.gestion_id = ?
                          UNION
                          SELECT DISTINCT p.equipo_visitante_id FROM partidos p JOIN fechas f ON p.fecha_id = f.id WHERE f.categoria_id = ? AND f.gestion_id = ?
                      )";
    $stmtDes = $pdo->prepare($sqlDesfasados);
    $stmtDes->execute([
        $categoria_actual, $gestion_actual,
        $categoria_actual, $gestion_actual,
        $categoria_actual, $gestion_actual
    ]);
    $equiposSinFixture = $stmtDes->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>L.I.D.A.M. - Generador de Fixtures</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --gold: #c5a059;
            --gold-dark: #9e7f43;
            --dark-bg: #121212;
            --card-bg: #1e1e1e;
            --card-header-1: #262626;
            --card-header-2: #1a1a1a;
            --text-light: #f5f5f5;
            --text-soft: #d0d0d0;
            --text-muted-dark: #b8b8b8;
            --input-bg: #0f0f0f;
            --input-border: #3d3d3d;
            --line-dark: #2d2d2d;
        }

        body {
            background-color: var(--dark-bg);
            color: var(--text-light);
            font-family: 'Montserrat', sans-serif;
        }

        .custom-card {
            background-color: var(--card-bg);
            border: 1px solid var(--line-dark);
            border-radius: 12px;
            color: var(--text-light);
        }

        .card-header {
            background: linear-gradient(to right, var(--card-header-1), var(--card-header-2));
            border-bottom: 2px solid var(--gold);
            font-weight: 700;
            text-transform: uppercase;
            padding: 1.2rem;
            color: var(--text-light) !important;
        }

        .form-label { color: var(--text-soft) !important; }

        .form-select, .form-control {
            background-color: var(--input-bg);
            border: 1px solid var(--input-border);
            color: var(--text-light) !important;
            padding: 0.8rem;
        }

        .form-select:focus, .form-control:focus {
            background-color: var(--input-bg);
            color: var(--text-light) !important;
            border-color: var(--gold);
            box-shadow: 0 0 0 0.2rem rgba(197, 160, 89, 0.25);
        }

        .btn-gold {
            background: linear-gradient(135deg, var(--gold) 0%, var(--gold-dark) 100%);
            color: #000 !important;
            font-weight: 700;
            border: none;
            padding: 0.8rem;
        }

        .btn-gold:hover {
            background: linear-gradient(135deg, #d4ad61 0%, #a88747 100%);
            color: #000 !important;
        }

        .zona-reinicio {
            background-color: #221416 !important;
            border: 1px solid #5a1f28;
            border-radius: 12px;
        }

        .zona-reorganizacion {
            background-color: #15241b !important;
            border: 1px solid #285437;
            border-radius: 12px;
        }

        .modal-content {
            background-color: var(--card-bg) !important;
            color: var(--text-light) !important;
            border: 2px solid var(--gold) !important;
            border-radius: 12px;
        }

        .opcion-modalidad {
            background-color: #262626;
            border: 1px solid #444444;
            cursor: pointer;
        }
    </style>
</head>
<body>

<div class="container my-5" style="max-width: 750px;">
    <div class="text-center mb-4">
        <h2 style="font-weight: 800;">MOTOR DE FIXTURES L.I.D.A.M.</h2>
        <p class="text-secondary">Generación y reorganización matemática de roles de juego (Round Robin).</p>
    </div>

    <?php if ($mensaje): ?>
        <div class="alert alert-<?= e($tipo_alerta) ?> text-center fw-bold shadow-sm"><?= e($mensaje) ?></div>
    <?php endif; ?>

    <!-- TARJETA PRINCIPAL DE CONFIGURACIÓN -->
    <div class="card custom-card shadow-lg mb-4">
        <div class="card-header text-center">
            <span>Control de Calendario Oficial</span>
        </div>
        <div class="card-body p-4">
            <form action="gestionar_fixture.php" method="GET" id="formSelector" class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label small fw-bold">1. Gestión</label>
                    <select name="gestion" class="form-select" onchange="this.form.submit()">
                        <?php foreach ($gestiones_list as $g): ?>
                            <option value="<?= (int)$g['id'] ?>" <?= $gestion_actual === (int)$g['id'] ? 'selected' : '' ?>>
                                <?= e($g['anio']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-bold">2. Categoría</label>
                    <select name="categoria" class="form-select" onchange="this.form.submit()">
                        <?php foreach ($categorias as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>" <?= $categoria_actual === (int)$cat['id'] ? 'selected' : '' ?>>
                                <?= e($cat['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>

            <form action="gestionar_fixture.php" method="POST" id="formSorteo">
                <?= lidam_csrf_field() ?>
                <input type="hidden" name="accion" value="generar">
                <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">
                <input type="hidden" name="categoria_id" value="<?= $categoria_actual ?>">

                <?php if (!$existe_fixture): ?>
                    <button type="button" id="btnAbrirConfig" class="btn btn-gold w-100 fw-bold">
                        CONSTRUIR ROL DE PARTIDOS INICIAL
                    </button>
                <?php else: ?>
                    <div class="alert alert-dark border border-secondary text-center mb-0">
                        <span class="d-block text-warning fw-bold mb-1">✓ Fixture Activo para esta Categoría</span>
                        <small class="text-secondary">Partidos con resultado oficial cerrado: <strong><?= $total_jugados ?></strong></small>
                    </div>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <!-- ZONA DE REORGANIZACIÓN DINÁMICA POR NUEVO EQUIPO -->
    <?php if ($existe_fixture && !empty($equiposSinFixture)): ?>
        <div class="card custom-card zona-reorganizacion mb-4 p-4">
            <h5 class="text-success fw-bold">⚠️ Nuevo(s) Equipo(s) Detectado(s)</h5>
            <p class="small text-light mb-2">
                Se detectaron equipos registrados recientemente que aún no están en el fixture:
                <strong><?= implode(', ', array_map('e', array_column($equiposSinFixture, 'nombre'))) ?></strong>.
            </p>
            <p class="small text-secondary mb-3">
                Puede reorganizar el rol de partidos restante. <strong>Los <?= $total_jugados ?> partidos ya disputados no sufrirán alteración alguna.</strong>
            </p>
            <form action="gestionar_fixture.php" method="POST" onsubmit="return confirm('¿Reorganizar el calendario restante con los nuevos equipos incluidos?');">
                <?= lidam_csrf_field() ?>
                <input type="hidden" name="accion" value="reorganizar">
                <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">
                <input type="hidden" name="categoria_id" value="<?= $categoria_actual ?>">

                <div class="mb-3">
                    <label class="form-label small fw-bold">Modalidad de Reorganización</label>
                    <select name="modalidad_reorg" class="form-select form-select-sm">
                        <option value="ida">Torneo Corto (Solo Ida)</option>
                        <option value="ida_vuelta">Torneo Largo (Ida y Vuelta)</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-success fw-bold w-100">
                    🔄 REORGANIZAR FIXTURE RESTANTE (CONSERVAR RESULTADOS)
                </button>
            </form>
        </div>
    <?php endif; ?>

    <!-- ZONA DE PELIGRO: REINICIO COMPLETO -->
    <div class="card custom-card zona-reinicio mb-4 p-3 d-flex flex-row justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h6 class="text-danger fw-bold mb-1">Zona de Reinicio Total</h6>
            <p class="small text-secondary mb-0">Elimina todo el fixture y resultados de esta categoría.</p>
        </div>

        <form action="gestionar_fixture.php" method="POST" onsubmit="return confirm('ATENCIÓN: Se borrarán todos los partidos y goles anotados de esta categoría. ¿Continuar?');">
            <?= lidam_csrf_field() ?>
            <input type="hidden" name="accion" value="limpiar">
            <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">
            <input type="hidden" name="categoria_id" value="<?= $categoria_actual ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger fw-bold">Reiniciar Fixture</button>
        </form>
    </div>

    <div class="text-center">
        <a href="index.php?gestion=<?= $gestion_actual ?>&categoria=<?= $categoria_actual ?>" class="btn btn-sm btn-outline-light px-4">
            Volver al Tablero
        </a>
    </div>
</div>

<!-- MODAL CONFIGURACIÓN INICIAL -->
<div class="modal fade" id="modalConfigFixture" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-secondary">
                <h5 class="modal-title fw-bold text-uppercase" style="color: var(--gold);">⚙️ Configuración del Torneo</h5>
            </div>
            <div class="modal-body py-4">
                <p class="small mb-3">Defina la modalidad del campeonato antes de generar el fixture:</p>
                <div class="d-flex flex-column gap-3">
                    <label class="d-flex align-items-center gap-3 p-3 rounded opcion-modalidad">
                        <input type="radio" name="modalidad_torneo" value="ida" checked style="accent-color: var(--gold); transform: scale(1.3);">
                        <div>
                            <strong class="d-block text-light">Torneo Corto (Solo Ida)</strong>
                            <span class="small text-secondary">Cada equipo se enfrentará a sus rivales una sola vez.</span>
                        </div>
                    </label>
                    <label class="d-flex align-items-center gap-3 p-3 rounded opcion-modalidad">
                        <input type="radio" name="modalidad_torneo" value="ida_vuelta" style="accent-color: var(--gold); transform: scale(1.3);">
                        <div>
                            <strong class="d-block text-light">Torneo Largo (Ida y Vuelta)</strong>
                            <span class="small text-secondary">Se duplicará el rol de partidos invirtiendo las localías.</span>
                        </div>
                    </label>
                </div>
            </div>
            <div class="modal-footer border-secondary">
                <button type="button" class="btn btn-sm btn-outline-light px-3" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" id="btnConfirmarSorteo" class="btn btn-gold btn-sm px-4">🚀 Proceder al Sorteo</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener("DOMContentLoaded", function() {
    const btnAbrirConfig = document.getElementById('btnAbrirConfig');
    const btnConfirmarSorteo = document.getElementById('btnConfirmarSorteo');
    const formSorteo = document.getElementById('formSorteo');
    const modalElement = document.getElementById('modalConfigFixture');
    const modalConfig = modalElement ? new bootstrap.Modal(modalElement) : null;

    if (btnAbrirConfig && modalConfig) {
        btnAbrirConfig.addEventListener('click', function(e) {
            e.preventDefault();
            modalConfig.show();
        });
    }

    if (btnConfirmarSorteo && formSorteo) {
        btnConfirmarSorteo.addEventListener('click', function() {
            const modalidad = document.querySelector('input[name="modalidad_torneo"]:checked').value;
            const prev = formSorteo.querySelector('input[name="tipo_campeonato"]');
            if (prev) prev.remove();

            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'tipo_campeonato';
            input.value = modalidad;
            formSorteo.appendChild(input);

            btnConfirmarSorteo.disabled = true;
            btnConfirmarSorteo.textContent = "⏳ Generando Rol...";
            formSorteo.submit();
        });
    }
});
</script>
</body>
</html>
