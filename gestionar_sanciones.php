<?php
// gestionar_sanciones.php — Tablero de pérdida de puntos con identificación de categoría
require_once 'security.php';
lidam_require_admin();

require_once 'conexion.php';

$mensaje     = '';
$tipo_alerta = '';

if (isset($_SESSION['mensaje'])) {
    $mensaje     = (string)$_SESSION['mensaje'];
    $tipo_alerta = (string)($_SESSION['tipo_alerta'] ?? 'info');
    unset($_SESSION['mensaje'], $_SESSION['tipo_alerta']);
}

$gestiones      = $pdo->query("SELECT * FROM gestiones ORDER BY id DESC")->fetchAll();
$gestion_actual = isset($_GET['gestion']) ? (int)$_GET['gestion'] : (int)($gestiones[0]['id'] ?? 1);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion'])) {
    lidam_verify_csrf("gestionar_sanciones.php?gestion={$gestion_actual}");

    if ($_POST['accion'] === 'guardar') {
        $fecha_sancion   = trim((string)($_POST['fecha_sancion'] ?? ''));
        $equipo_id       = (int)($_POST['equipo_id'] ?? 0);
        $puntos_restados = (int)($_POST['puntos_restados'] ?? 0);
        $motivo          = trim((string)($_POST['motivo'] ?? ''));

        $fecha_valida = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_sancion) === 1;

        if (!$fecha_valida || $equipo_id <= 0 || $puntos_restados < 1 || $puntos_restados > 30 || $motivo === '') {
            $mensaje     = 'Verifique los datos ingresados (fecha, club, puntos entre 1 y 30, y motivo).';
            $tipo_alerta = 'warning';
        } else {
            // Confirmar que el equipo pertenece a la gestión seleccionada
            $chk = $pdo->prepare("SELECT COUNT(*) FROM equipos WHERE id = :id AND gestion_id = :gest");
            $chk->execute(['id' => $equipo_id, 'gest' => $gestion_actual]);

            if ((int)$chk->fetchColumn() !== 1) {
                $mensaje     = 'El club seleccionado no corresponde a la gestión activa.';
                $tipo_alerta = 'danger';
            } else {
                try {
                    $stmt = $pdo->prepare(
                        "INSERT INTO sanciones (equipo_id, gestion_id, fecha_sancion, jornada_torneo, motivo, puntos_restados)
                         VALUES (:eq, :gest, :fec, 0, :mot, :pts)"
                    );
                    $stmt->execute([
                        'eq'   => $equipo_id,
                        'gest' => $gestion_actual,
                        'fec'  => $fecha_sancion,
                        'mot'  => $motivo,
                        'pts'  => $puntos_restados,
                    ]);
                    $mensaje     = 'Sanción aplicada correctamente en el sistema.';
                    $tipo_alerta = 'success';
                } catch (Exception $e) {
                    error_log('[L.I.D.A.M. gestionar_sanciones] ' . $e->getMessage());
                    $mensaje     = 'Error interno al registrar la sanción.';
                    $tipo_alerta = 'danger';
                }
            }
        }
    }

    if ($_POST['accion'] === 'eliminar') {
        $id_sancion = (int)($_POST['id_sancion'] ?? 0);
        if ($id_sancion > 0) {
            $stmt = $pdo->prepare("DELETE FROM sanciones WHERE id = :id AND gestion_id = :gest");
            $stmt->execute(['id' => $id_sancion, 'gest' => $gestion_actual]);
            $mensaje     = 'Sanción anulada. Los puntos han sido devueltos al club.';
            $tipo_alerta = 'info';
        }
    }
}

// Cargar equipos mostrando su categoría para evitar confusiones con nombres repetidos
$stmt_eq = $pdo->prepare(
    "SELECT e.id, e.nombre, c.nombre AS categoria_nombre
     FROM equipos e
     JOIN categorias c ON e.categoria_id = c.id
     WHERE e.gestion_id = :gest
     ORDER BY c.id ASC, e.nombre ASC"
);
$stmt_eq->execute(['gest' => $gestion_actual]);
$lista_equipos = $stmt_eq->fetchAll();

// Cargar historial de sanciones con nombre y categoría del club
$sql_historial = "SELECT s.id, s.fecha_sancion, s.motivo, s.puntos_restados,
                         e.nombre AS equipo_nombre, c.nombre AS categoria_nombre
                  FROM sanciones s
                  JOIN equipos e ON s.equipo_id = e.id
                  JOIN categorias c ON e.categoria_id = c.id
                  WHERE s.gestion_id = :gest
                  ORDER BY s.fecha_sancion DESC, s.id DESC";
$stmt_h = $pdo->prepare($sql_historial);
$stmt_h->execute(['gest' => $gestion_actual]);
$historial_sanciones = $stmt_h->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>L.I.D.A.M. - Tablero de Pérdida de Puntos</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --gold: #c5a059; --dark-bg: #121212; --card-bg: #1e1e1e; }
        body { background-color: var(--dark-bg); color: #fff; font-family: 'Montserrat', sans-serif; }
        .custom-card { background-color: var(--card-bg); border: 1px solid #2d2d2d; border-radius: 12px; }
        .card-header { background: linear-gradient(to right, #262626, #1a1a1a); border-bottom: 2px solid var(--gold); font-weight: 700; text-transform: uppercase; padding: 1rem; }
        .form-control, .form-select { background-color: #0f0f0f !important; border: 1px solid #3d3d3d !important; color: #ffffff !important; padding: 0.6rem; }
        .form-control:focus, .form-select:focus { background-color: #141414 !important; color: #ffffff !important; border-color: var(--gold) !important; box-shadow: 0 0 8px rgba(197, 160, 89, 0.4) !important; }
        .form-label { color: #ffffff !important; font-weight: 700 !important; text-transform: uppercase; font-size: 0.8rem; letter-spacing: 0.5px; display: block; margin-bottom: 0.4rem; }
        .text-muted { color: #cbd5e1 !important; }
        .form-control::placeholder { color: #64748b !important; }
        .btn-gold { background: linear-gradient(135deg, var(--gold) 0%, #9e7f43 100%); color: #000; font-weight: 700; border: none; padding: 0.7rem; }
        .btn-gold:hover { background: var(--gold); color: #000; opacity: 0.9; }
        .table-custom { background-color: #1a1a1a !important; color: #ffffff !important; }
        .table-custom th { color: var(--gold) !important; background-color: #161616 !important; border-bottom: 2px solid var(--gold) !important; padding: 1rem; }
        .table-custom td { border-bottom: 1px solid #282828 !important; vertical-align: middle; color: #ffffff !important; background-color: #1e1e1e !important; padding: 1rem; }
    </style>
</head>
<body>

<div class="container my-5">
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
        <div>
            <h2 style="font-weight: 800; margin: 0;">TABLERO DE PÉRDIDA DE PUNTOS</h2>
            <form action="gestionar_sanciones.php" method="GET" class="d-flex align-items-center gap-2 mt-2">
                <label class="small text-white text-uppercase fw-bold" style="font-size:0.75rem;">Gestión:</label>
                <select name="gestion" class="form-select form-select-sm" style="max-width: 180px;" onchange="this.form.submit()">
                    <?php foreach ($gestiones as $g): ?>
                        <option value="<?= (int)$g['id'] ?>" <?= $gestion_actual === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['anio']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
        <a href="index.php?gestion=<?= $gestion_actual ?>" class="btn btn-outline-light px-4">Volver al Inicio</a>
    </div>

    <?php if ($mensaje !== ''): ?>
        <div class="alert alert-<?= e($tipo_alerta) ?> text-center fw-bold"><?= e($mensaje) ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card custom-card">
                <div class="card-header text-white"><span style="color: var(--gold);">+ Aplicar Penalización</span></div>
                <div class="card-body p-4">
                    <form action="gestionar_sanciones.php?gestion=<?= $gestion_actual ?>" method="POST">
                        <?= lidam_csrf_field() ?>
                        <input type="hidden" name="accion" value="guardar">

                        <div class="mb-3">
                            <label class="form-label">Fecha del Castigo</label>
                            <input type="date" name="fecha_sancion" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Equipo Sancionado (con Categoría)</label>
                            <select name="equipo_id" class="form-select" required>
                                <option value="">Seleccione el club...</option>
                                <?php foreach ($lista_equipos as $eq): ?>
                                    <option value="<?= (int)$eq['id'] ?>"><?= e($eq['nombre']) ?> — [<?= e($eq['categoria_nombre']) ?>]</option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Puntos a Restar</label>
                            <input type="number" name="puntos_restados" class="form-control" placeholder="Ej: 3" min="1" max="30" required>
                        </div>

                        <div class="mb-4">
                            <label class="form-label">Motivo / Descripción del Castigo</label>
                            <textarea name="motivo" class="form-control" rows="4" placeholder="Ej: Impugnación procedente por mala habilitación de jugador." required></textarea>
                        </div>

                        <button type="submit" class="btn btn-gold w-100">Restar Puntos del Sistema</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card custom-card">
                <div class="card-header text-white"><span>Historial de Puntos Perdidos Administrativamente</span></div>
                <div class="table-responsive">
                    <table class="table table-custom mb-0 text-center">
                        <thead>
                            <tr>
                                <th>Fecha</th>
                                <th class="text-start">Equipo / Categoría</th>
                                <th class="text-start">Motivo de la Sanción</th>
                                <th class="text-danger">Puntos Perdidos</th>
                                <th>Acción</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($historial_sanciones)): ?>
                                <tr><td colspan="5" class="text-muted py-4">No hay sanciones administrativas registradas en esta gestión.</td></tr>
                            <?php else: ?>
                                <?php foreach ($historial_sanciones as $s): ?>
                                <tr>
                                    <td><?= e(date('d/m/Y', strtotime($s['fecha_sancion']))) ?></td>
                                    <td class="text-start">
                                        <span class="fw-bold d-block" style="color: var(--gold) !important;"><?= e($s['equipo_nombre']) ?></span>
                                        <small class="text-muted"><?= e($s['categoria_nombre']) ?></small>
                                    </td>
                                    <td class="text-start text-muted"><?= e($s['motivo']) ?></td>
                                    <td class="text-danger fw-bold fs-5">-<?= (int)$s['puntos_restados'] ?> PTS</td>
                                    <td>
                                        <form action="gestionar_sanciones.php?gestion=<?= $gestion_actual ?>" method="POST" onsubmit="return confirm('¿Anular este castigo y restituir los puntos al club?');">
                                            <?= lidam_csrf_field() ?>
                                            <input type="hidden" name="accion" value="eliminar">
                                            <input type="hidden" name="id_sancion" value="<?= (int)$s['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Anular</button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>
