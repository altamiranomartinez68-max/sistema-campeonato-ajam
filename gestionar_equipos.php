<?php
// gestionar_equipos.php — Inscripción y retiro seguro de clubes por temporada
require_once 'security.php';
lidam_require_admin();

require_once 'conexion.php';

$mensaje     = '';
$tipo_alerta = '';

if (isset($_SESSION['mensaje'])) {
    $mensaje     = e((string)$_SESSION['mensaje']);
    $tipo_alerta = (string)($_SESSION['tipo_alerta'] ?? 'info');
    unset($_SESSION['mensaje'], $_SESSION['tipo_alerta']);
}

$gestiones      = $pdo->query("SELECT * FROM gestiones ORDER BY id DESC")->fetchAll();
$gestion_actual = isset($_GET['gestion']) ? (int)$_GET['gestion'] : (int)($gestiones[0]['id'] ?? 1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    lidam_verify_csrf("gestionar_equipos.php?gestion={$gestion_actual}");

    if (isset($_POST['accion']) && $_POST['accion'] === 'agregar') {
        $nombre_equipo = trim((string)($_POST['nombre_equipo'] ?? ''));
        $categoria_id  = (int)($_POST['categoria_id'] ?? 0);
        $gest_id       = (int)($_POST['gestion_id'] ?? 0);

        if ($nombre_equipo !== '' && $categoria_id > 0 && $gest_id > 0) {
            // Evitar duplicados exactos en la misma categoría y gestión
            $chk = $pdo->prepare("SELECT COUNT(*) FROM equipos WHERE LOWER(nombre) = LOWER(:nombre) AND categoria_id = :cat_id AND gestion_id = :gest_id");
            $chk->execute(['nombre' => $nombre_equipo, 'cat_id' => $categoria_id, 'gest_id' => $gest_id]);

            if ((int)$chk->fetchColumn() > 0) {
                $mensaje     = 'El equipo <strong>' . e($nombre_equipo) . '</strong> ya se encuentra inscrito en esa categoría para esta gestión.';
                $tipo_alerta = 'warning';
            } else {
                $stmt = $pdo->prepare("INSERT INTO equipos (nombre, categoria_id, gestion_id) VALUES (:nombre, :cat_id, :gest_id)");
                $stmt->execute([
                    'nombre'  => $nombre_equipo,
                    'cat_id'  => $categoria_id,
                    'gest_id' => $gest_id,
                ]);
                $mensaje     = 'Equipo <strong>' . e($nombre_equipo) . '</strong> inscrito para esta gestión.';
                $tipo_alerta = 'success';
            }
        }
    }

    if (isset($_POST['accion']) && $_POST['accion'] === 'eliminar') {
        $equipo_id = (int)($_POST['equipo_id'] ?? 0);

        if ($equipo_id > 0) {
            $stmtName = $pdo->prepare("SELECT nombre FROM equipos WHERE id = :id");
            $stmtName->execute(['id' => $equipo_id]);
            $eq = $stmtName->fetch();

            if ($eq) {
                $stmtSan = $pdo->prepare("SELECT COUNT(*) FROM sanciones WHERE equipo_id = :id");
                $stmtSan->execute(['id' => $equipo_id]);

                if ((int)$stmtSan->fetchColumn() > 0) {
                    $mensaje     = 'No se puede eliminar a <strong>' . e($eq['nombre']) . '</strong> porque tiene sanciones administrativas registradas.';
                    $tipo_alerta = 'warning';
                } else {
                    try {
                        $pdo->beginTransaction();

                        $stmtOctavos = $pdo->prepare("DELETE FROM octavos_series WHERE equipo_id = :id");
                        $stmtOctavos->execute(['id' => $equipo_id]);

                        $stmt = $pdo->prepare("DELETE FROM equipos WHERE id = :id");
                        $stmt->execute(['id' => $equipo_id]);

                        $pdo->commit();
                        $mensaje     = 'Equipo <strong>' . e($eq['nombre']) . '</strong> removido con éxito.';
                        $tipo_alerta = 'danger';
                    } catch (\PDOException $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $mensaje     = 'No se puede eliminar a <strong>' . e($eq['nombre']) . '</strong> porque ya cuenta con un historial de partidos oficiales programados o resultados.';
                        $tipo_alerta = 'warning';
                    }
                }
            }
        }
    }
}

$categorias = $pdo->query("SELECT * FROM categorias ORDER BY id ASC")->fetchAll();

$sql_equipos = "SELECT e.id, e.nombre, c.nombre AS categoria
                FROM equipos e
                JOIN categorias c ON e.categoria_id = c.id
                WHERE e.gestion_id = :gest_id
                ORDER BY c.id ASC, e.nombre ASC";
$stmt_eq = $pdo->prepare($sql_equipos);
$stmt_eq->execute(['gest_id' => $gestion_actual]);
$lista_equipos = $stmt_eq->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>L.I.D.A.M. - Gestión de Equipos</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --gold: #c5a059;
            --gold-dark: #9e7f43;
            --dark-bg: #121212;
            --card-bg: #1e1e1e;
            --card-header-bg1: #262626;
            --card-header-bg2: #1a1a1a;
            --text-light: #f5f5f5;
            --text-soft: #d6d6d6;
            --border-dark: #2d2d2d;
            --input-bg: #0f0f0f;
            --input-border: #3d3d3d;
        }
        body { background-color: var(--dark-bg); color: var(--text-light); font-family: 'Montserrat', sans-serif; }
        .custom-card { background-color: var(--card-bg); border: 1px solid var(--border-dark); border-radius: 12px; color: var(--text-light); }
        .card-header { background: linear-gradient(to right, var(--card-header-bg1), var(--card-header-bg2)); border-bottom: 2px solid var(--gold); font-weight: 700; text-transform: uppercase; padding: 1rem; color: var(--text-light); }
        .form-label { color: var(--text-soft) !important; }
        .form-control, .form-select { background-color: var(--input-bg); border: 1px solid var(--input-border); color: var(--text-light) !important; }
        .form-control::placeholder { color: #bdbdbd; opacity: 1; }
        .form-control:focus, .form-select:focus { background-color: var(--input-bg); color: var(--text-light); border-color: var(--gold); box-shadow: 0 0 0 0.2rem rgba(197, 160, 89, 0.25); }
        .form-select option { background-color: var(--input-bg); color: var(--text-light); }
        .btn-gold { background: linear-gradient(135deg, var(--gold) 0%, var(--gold-dark) 100%); color: #000 !important; font-weight: 700; border: none; }
        .btn-gold:hover { background: linear-gradient(135deg, #d3ad63 0%, #a9894a 100%); color: #000 !important; }
        .table-dark-custom { color: var(--text-light); background-color: #1a1a1a; }
        .table-dark-custom th { color: var(--gold); background-color: #161616; border-bottom: 1px solid #303030; }
        .table-dark-custom td { color: var(--text-light); border-bottom: 1px solid #282828; vertical-align: middle; background-color: #1a1a1a; }
        .table-dark-custom tbody tr:hover td { background-color: #232323; }
        .badge-custom { background-color: #2b2b2b; color: var(--text-light); border: 1px solid #444; }
        .text-soft { color: var(--text-soft) !important; }
        .text-gold { color: var(--gold) !important; }
    </style>
</head>
<body>

<div class="container my-5">
    <div class="row mb-4 align-items-center">
        <div class="col-md-6">
            <h2 style="font-weight: 800;" class="text-light">INSCRIPCIÓN DE EQUIPOS</h2>
            <form action="gestionar_equipos.php" method="GET" class="d-flex align-items-center gap-2 mt-2">
                <label class="small fw-bold text-uppercase text-soft">Trabajando en:</label>
                <select name="gestion" class="form-select form-select-sm w-50" onchange="this.form.submit()">
                    <?php foreach ($gestiones as $g): ?>
                        <option value="<?= (int)$g['id'] ?>" <?= $gestion_actual === (int)$g['id'] ? 'selected' : '' ?>>
                            <?= e($g['anio']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
        <div class="col-md-6 text-md-end mt-3 mt-md-0">
            <a href="index.php?gestion=<?= $gestion_actual ?>" class="btn btn-outline-light px-4">Volver al Inicio</a>
        </div>
    </div>

    <?php if ($mensaje !== ''): ?>
        <div class="alert alert-<?= e($tipo_alerta) ?> text-center fw-bold shadow-sm"><?= $mensaje ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card custom-card">
                <div class="card-header"><span class="text-gold">+ Inscribir Nuevo Equipo</span></div>
                <div class="card-body p-4">
                    <form action="gestionar_equipos.php?gestion=<?= $gestion_actual ?>" method="POST">
                        <?= lidam_csrf_field() ?>
                        <input type="hidden" name="accion" value="agregar">
                        <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">

                        <div class="mb-3">
                            <label class="form-label small fw-bold">Nombre del Club</label>
                            <input type="text" name="nombre_equipo" class="form-control" placeholder="Ej: Club Bolívar" maxlength="100" required autocomplete="off">
                        </div>

                        <div class="mb-4">
                            <label class="form-label small fw-bold">Categoría asignada para este año</label>
                            <select name="categoria_id" class="form-select" required>
                                <option value="" disabled selected>Seleccione...</option>
                                <?php foreach ($categorias as $cat): ?>
                                    <option value="<?= (int)$cat['id'] ?>"><?= e($cat['nombre']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <button type="submit" class="btn btn-gold w-100 py-2 text-uppercase">Confirmar Inscripción</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card custom-card">
                <div class="card-header"><span class="text-light">Nómina de Inscritos en esta Temporada</span></div>
                <div class="table-responsive" style="max-height: 500px; overflow-y: auto;">
                    <table class="table table-dark-custom mb-0 text-center">
                        <thead>
                            <tr>
                                <th class="text-start p-3">Nombre del Equipo</th>
                                <th>Categoría</th>
                                <th>Acción</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($lista_equipos)): ?>
                                <tr><td colspan="3" class="text-soft py-4">No hay clubes inscritos para este año todavía.</td></tr>
                            <?php else: ?>
                                <?php foreach ($lista_equipos as $eq): ?>
                                <tr>
                                    <td class="text-start fw-bold p-3"><?= e($eq['nombre']) ?></td>
                                    <td><span class="badge badge-custom px-2 py-1"><?= e($eq['categoria']) ?></span></td>
                                    <td>
                                        <form action="gestionar_equipos.php?gestion=<?= $gestion_actual ?>" method="POST" onsubmit="return confirm('¿Quitar este club de la temporada?');">
                                            <?= lidam_csrf_field() ?>
                                            <input type="hidden" name="accion" value="eliminar">
                                            <input type="hidden" name="equipo_id" value="<?= (int)$eq['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Quitar</button>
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
