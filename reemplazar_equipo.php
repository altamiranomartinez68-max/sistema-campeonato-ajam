<?php
// reemplazar_equipo.php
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

// Capturar filtros de Gestión y Categoría
$gestiones  = $pdo->query("SELECT * FROM gestiones ORDER BY id DESC")->fetchAll();
$categorias = $pdo->query("SELECT * FROM categorias ORDER BY id ASC")->fetchAll();

$gestion_actual   = isset($_GET['gestion']) ? (int)$_GET['gestion'] : (int)($gestiones[0]['id'] ?? 1);
$categoria_actual = isset($_GET['categoria']) ? (int)$_GET['categoria'] : (int)($categorias[0]['id'] ?? 1);
$redirect_url     = "reemplazar_equipo.php?gestion={$gestion_actual}&categoria={$categoria_actual}";

// PROCESAR INSCRIPCIÓN DE EMERGENCIA O REEMPLAZO REGLAMENTARIO
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion'])) {
    lidam_verify_csrf($redirect_url);

    if ($_POST['accion'] === 'inscribir_emergencia') {
        $nombre_nuevo = trim((string)($_POST['nombre_club_nuevo'] ?? ''));

        if ($nombre_nuevo === '' || mb_strlen($nombre_nuevo) > 100) {
            $mensaje = "Ingrese un nombre de club válido (máximo 100 caracteres).";
            $tipo_alerta = "warning";
        } else {
            try {
                $stmtDup = $pdo->prepare("
                    SELECT COUNT(*) FROM equipos
                    WHERE LOWER(TRIM(nombre)) = LOWER(?) AND categoria_id = ? AND gestion_id = ?
                ");
                $stmtDup->execute([$nombre_nuevo, $categoria_actual, $gestion_actual]);

                if ((int)$stmtDup->fetchColumn() > 0) {
                    $mensaje = "Ya existe un club con ese nombre en la categoría y gestión seleccionadas.";
                    $tipo_alerta = "warning";
                } else {
                    $stmt = $pdo->prepare("INSERT INTO equipos (nombre, categoria_id, gestion_id) VALUES (?, ?, ?)");
                    $stmt->execute([$nombre_nuevo, $categoria_actual, $gestion_actual]);
                    $mensaje = "Club de emergencia '" . $nombre_nuevo . "' inscrito exitosamente.";
                    $tipo_alerta = "success";
                }
            } catch (Throwable $e) {
                error_log('Error al inscribir equipo de emergencia: ' . $e->getMessage());
                $mensaje = "No se pudo inscribir el club de emergencia. Intente nuevamente.";
                $tipo_alerta = "danger";
            }
        }
    }

    if ($_POST['accion'] === 'aplicar_reemplazo') {
        $id_sale  = (int)($_POST['equipo_sale_id'] ?? 0);
        $id_entra = (int)($_POST['equipo_entra_id'] ?? 0);

        if ($id_sale > 0 && $id_entra > 0 && $id_sale !== $id_entra) {
            try {
                // Verificar que ambos equipos pertenezcan a la categoría y gestión activas
                $stmtVal = $pdo->prepare("
                    SELECT COUNT(*) FROM equipos
                    WHERE id IN (?, ?) AND gestion_id = ? AND categoria_id = ?
                ");
                $stmtVal->execute([$id_sale, $id_entra, $gestion_actual, $categoria_actual]);

                if ((int)$stmtVal->fetchColumn() !== 2) {
                    $mensaje = "Los equipos seleccionados deben pertenecer a la gestión y categoría activas.";
                    $tipo_alerta = "danger";
                } else {
                    // Verificar que no generen un auto-enfrentamiento en partidos regulares o fase final programados
                    $stmtSelf = $pdo->prepare("
                        SELECT COUNT(*) FROM partidos p
                        JOIN fechas f ON p.fecha_id = f.id
                        WHERE f.gestion_id = ? AND f.categoria_id = ? AND p.estado = 'programado'
                          AND ((p.equipo_local_id = ? AND p.equipo_visitante_id = ?)
                            OR (p.equipo_local_id = ? AND p.equipo_visitante_id = ?))
                    ");
                    $stmtSelf->execute([$gestion_actual, $categoria_actual, $id_sale, $id_entra, $id_entra, $id_sale]);

                    $stmtSelfFF = $pdo->prepare("
                        SELECT COUNT(*) FROM partidos_fase_final
                        WHERE gestion_id = ? AND categoria_id = ? AND estado = 'programado'
                          AND ((equipo_local_id = ? AND equipo_visitante_id = ?)
                            OR (equipo_local_id = ? AND equipo_visitante_id = ?))
                    ");
                    $stmtSelfFF->execute([$gestion_actual, $categoria_actual, $id_sale, $id_entra, $id_entra, $id_sale]);

                    $stmtOctavosDup = $pdo->prepare("
                        SELECT COUNT(*) FROM octavos_series
                        WHERE gestion_id = ? AND categoria_id = ? AND equipo_id IN (?, ?)
                    ");
                    $stmtOctavosDup->execute([$gestion_actual, $categoria_actual, $id_sale, $id_entra]);

                    if ((int)$stmtSelf->fetchColumn() > 0 || (int)$stmtSelfFF->fetchColumn() > 0) {
                        $mensaje = "No se puede realizar el reemplazo porque ambos clubes ya tienen un partido programado entre sí.";
                        $tipo_alerta = "warning";
                    } elseif ((int)$stmtOctavosDup->fetchColumn() === 2) {
                        $mensaje = "No se puede realizar el reemplazo porque ambos clubes ya están asignados simultáneamente en las series de Copa de Élite.";
                        $tipo_alerta = "warning";
                    } else {
                        $pdo->beginTransaction();

                        // 1. Reemplazar en partidos regulares programados (local) acotado por gestión y categoría
                        $stmt1 = $pdo->prepare("
                            UPDATE partidos p
                            JOIN fechas f ON p.fecha_id = f.id
                            SET p.equipo_local_id = :entra
                            WHERE p.equipo_local_id = :sale
                              AND p.estado = 'programado'
                              AND f.gestion_id = :gest
                              AND f.categoria_id = :cat
                        ");
                        $stmt1->execute([
                            'entra' => $id_entra,
                            'sale'  => $id_sale,
                            'gest'  => $gestion_actual,
                            'cat'   => $categoria_actual,
                        ]);

                        // 2. Reemplazar en partidos regulares programados (visitante)
                        $stmt2 = $pdo->prepare("
                            UPDATE partidos p
                            JOIN fechas f ON p.fecha_id = f.id
                            SET p.equipo_visitante_id = :entra
                            WHERE p.equipo_visitante_id = :sale
                              AND p.estado = 'programado'
                              AND f.gestion_id = :gest
                              AND f.categoria_id = :cat
                        ");
                        $stmt2->execute([
                            'entra' => $id_entra,
                            'sale'  => $id_sale,
                            'gest'  => $gestion_actual,
                            'cat'   => $categoria_actual,
                        ]);

                        // 3. Reemplazar en series de Copa de Élite
                        $stmt3 = $pdo->prepare("
                            UPDATE octavos_series
                            SET equipo_id = :entra
                            WHERE equipo_id = :sale AND gestion_id = :gest AND categoria_id = :cat
                        ");
                        $stmt3->execute([
                            'entra' => $id_entra,
                            'sale'  => $id_sale,
                            'gest'  => $gestion_actual,
                            'cat'   => $categoria_actual,
                        ]);

                        // 4. Reemplazar también en partidos programados de Fase Final (evitando auto-enfrentamiento)
                        $stmt4 = $pdo->prepare("
                            UPDATE partidos_fase_final
                            SET equipo_local_id = :entra
                            WHERE equipo_local_id = :sale
                              AND equipo_visitante_id <> :entra_check
                              AND estado = 'programado'
                              AND gestion_id = :gest
                              AND categoria_id = :cat
                        ");
                        $stmt4->execute([
                            'entra'       => $id_entra,
                            'entra_check' => $id_entra,
                            'sale'        => $id_sale,
                            'gest'        => $gestion_actual,
                            'cat'         => $categoria_actual,
                        ]);

                        $stmt5 = $pdo->prepare("
                            UPDATE partidos_fase_final
                            SET equipo_visitante_id = :entra
                            WHERE equipo_visitante_id = :sale
                              AND equipo_local_id <> :entra_check
                              AND estado = 'programado'
                              AND gestion_id = :gest
                              AND categoria_id = :cat
                        ");
                        $stmt5->execute([
                            'entra'       => $id_entra,
                            'entra_check' => $id_entra,
                            'sale'        => $id_sale,
                            'gest'        => $gestion_actual,
                            'cat'         => $categoria_actual,
                        ]);

                        $pdo->commit();
                        $mensaje = "Transición completada. Se actualizaron todas las llaves de partidos programados del torneo.";
                        $tipo_alerta = "success";
                    }
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Error al reemplazar equipo: ' . $e->getMessage());
                $mensaje = "No se pudo completar el reemplazo reglamentario. Intente nuevamente.";
                $tipo_alerta = "danger";
            }
        } else {
            $mensaje = "Por favor, seleccione dos clubes distintos para realizar la modificación.";
            $tipo_alerta = "warning";
        }
    }
}

// Cargar listado de equipos inscritos bajo los filtros actuales
$stmt_eq = $pdo->prepare("SELECT id, nombre FROM equipos WHERE gestion_id = :gest AND categoria_id = :cat ORDER BY nombre ASC");
$stmt_eq->execute(['gest' => $gestion_actual, 'cat' => $categoria_actual]);
$lista_equipos = $stmt_eq->fetchAll();

$alert_bg = [
    'success' => '#0f5132',
    'warning' => '#664d03',
    'danger'  => '#842029',
    'info'    => '#055160',
];
$bg_actual = $alert_bg[$tipo_alerta] ?? '#055160';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>L.I.D.A.M. - Reemplazo de Equipos en Fixture</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --gold: #c5a059; --dark-bg: #121212; --card-bg: #1e1e1e; }
        body { background-color: var(--dark-bg); color: #fff; font-family: 'Montserrat', sans-serif; }
        .custom-card { background-color: var(--card-bg); border: 1px solid #2d2d2d; border-radius: 12px; }
        .card-header { background: linear-gradient(to right, #262626, #1a1a1a); border-bottom: 2px solid var(--gold); font-weight: 700; text-transform: uppercase; padding: 1rem; }

        .form-control, .form-select {
            background-color: #0f0f0f !important;
            border: 1px solid #3d3d3d !important;
            color: #ffffff !important;
            padding: 0.65rem;
        }
        .form-control:focus, .form-select:focus {
            background-color: #141414 !important;
            color: #ffffff !important;
            border-color: var(--gold) !important;
            box-shadow: 0 0 8px rgba(197, 160, 89, 0.4) !important;
        }

        .form-label {
            color: #ffffff !important;
            font-weight: 700 !important;
            text-transform: uppercase;
            font-size: 0.8rem;
            letter-spacing: 0.5px;
            display: block;
            margin-bottom: 0.4rem;
        }
        .text-muted { color: #cbd5e1 !important; }
        .form-control::placeholder { color: #777777 !important; }

        .btn-gold { background: linear-gradient(135deg, var(--gold) 0%, #9e7f43 100%); color: #000; font-weight: 700; border: none; padding: 0.7rem; text-transform: uppercase; }
        .btn-gold:hover { background: var(--gold); color: #000; opacity: 0.9; }

        .btn-outline-light { color: #ffffff !important; border-color: #444444 !important; }
        .btn-outline-light:hover { background-color: #ffffff !important; color: #000000 !important; }
    </style>
</head>
<body>

<div class="container my-5">
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
        <div>
            <h2 style="font-weight: 800; margin: 0; text-transform: uppercase;">REEMPLAZO DE EQUIPOS EN FIXTURE</h2>
            <p class="text-muted mb-0">Panel unificado para inscribir nuevos clubes y actualizar las llaves de partidos programados simultáneamente.</p>
        </div>
        <a href="index.php?gestion=<?= $gestion_actual ?>&categoria=<?= $categoria_actual ?>" class="btn btn-outline-light px-4">Volver al Inicio</a>
    </div>

    <!-- SECCIÓN DE FILTRADO MÁSTER -->
    <div class="card custom-card p-3 mb-4">
        <form method="GET" action="reemplazar_equipo.php" class="row g-3 align-items-center">
            <div class="col-md-6">
                <label class="form-label">Temporada / Gestión</label>
                <select name="gestion" class="form-select" onchange="this.form.submit()">
                    <?php foreach ($gestiones as $g): ?>
                        <option value="<?= (int)$g['id'] ?>" <?= $gestion_actual === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['anio']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label">Categoría del Torneo</label>
                <select name="categoria" class="form-select" onchange="this.form.submit()">
                    <?php foreach ($categorias as $cat): ?>
                        <option value="<?= (int)$cat['id'] ?>" <?= $categoria_actual === (int)$cat['id'] ? 'selected' : '' ?>><?= e($cat['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
    </div>

    <?php if ($mensaje): ?>
        <div class="alert alert-<?= e($tipo_alerta) ?> text-center fw-bold shadow-sm mb-4" style="color: #fff; background-color: <?= $bg_actual ?>; border-color: transparent;">
            <?= e($mensaje) ?>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- BLOQUE DE INSCRIPCIÓN EXPRÉS -->
        <div class="col-lg-4">
            <div class="card custom-card">
                <div class="card-header text-white"><span style="color: var(--gold);">➕ Inscripción de Emergencia</span></div>
                <div class="card-body p-4">
                    <form action="reemplazar_equipo.php?gestion=<?= $gestion_actual ?>&categoria=<?= $categoria_actual ?>" method="POST">
                        <?= lidam_csrf_field() ?>
                        <input type="hidden" name="accion" value="inscribir_emergencia">

                        <div class="mb-4">
                            <label class="form-label">Nombre del Club Nuevo</label>
                            <input type="text" name="nombre_club_nuevo" class="form-control" maxlength="100" placeholder="Ej: Club Bolívar" required autocomplete="off">
                            <span class="d-block mt-2 text-muted" style="font-size:0.75rem;">* Regístralo primero aquí si el club entrante no figura en el sistema de la liga.</span>
                        </div>

                        <button type="submit" class="btn btn-outline-light w-100 py-2 fw-bold">Inscribir Club</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- BLOQUE DE MODIFICACIÓN DE LLAVES -->
        <div class="col-lg-8">
            <div class="card custom-card">
                <div class="card-header text-white"><span style="color: var(--gold);">🔄 Modificación de Llaves Futuras</span></div>
                <div class="card-body p-4">
                    <form action="reemplazar_equipo.php?gestion=<?= $gestion_actual ?>&categoria=<?= $categoria_actual ?>" method="POST" onsubmit="return confirm('¿Confirma transferir el fixture programado? Esta acción no altera partidos finalizados.');">
                        <?= lidam_csrf_field() ?>
                        <input type="hidden" name="accion" value="aplicar_reemplazo">

                        <div class="mb-3">
                            <label class="form-label">Selecciona el equipo que SALE (o cupo Libre)</label>
                            <select name="equipo_sale_id" class="form-select" required>
                                <option value="">Seleccione el club saliente...</option>
                                <?php foreach ($lista_equipos as $eq): ?>
                                    <option value="<?= (int)$eq['id'] ?>"><?= e($eq['nombre']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="text-center my-2 text-muted fs-4">⬇</div>

                        <div class="mb-4">
                            <label class="form-label">Selecciona el nuevo equipo que ENTRA en su lugar</label>
                            <select name="equipo_entra_id" class="form-select" required>
                                <option value="">Seleccione el club entrante...</option>
                                <?php foreach ($lista_equipos as $eq): ?>
                                    <option value="<?= (int)$eq['id'] ?>"><?= e($eq['nombre']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <button type="submit" class="btn btn-gold w-100 py-2">Aplicar Cambio Reglamentario</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
