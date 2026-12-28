<?php
// gestionar_temporadas.php — Alta de nuevas gestiones/temporadas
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['nueva_gestion'])) {
    lidam_verify_csrf('gestionar_temporadas.php');
    $anio = trim((string)$_POST['nueva_gestion']);

    if ($anio !== '' && mb_strlen($anio, 'UTF-8') <= 50) {
        try {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM gestiones WHERE LOWER(TRIM(anio)) = LOWER(:anio)");
            $chk->execute(['anio' => $anio]);

            if ((int)$chk->fetchColumn() > 0) {
                $mensaje     = 'La gestión <strong>' . e($anio) . '</strong> ya existe en el sistema.';
                $tipo_alerta = 'warning';
            } else {
                $stmt = $pdo->prepare("INSERT INTO gestiones (anio) VALUES (:anio)");
                $stmt->execute(['anio' => $anio]);
                $mensaje     = 'Gestión <strong>' . e($anio) . '</strong> creada con éxito.';
                $tipo_alerta = 'success';
            }
        } catch (Exception $e) {
            error_log('[L.I.D.A.M. gestionar_temporadas] ' . $e->getMessage());
            $mensaje     = 'La gestión ya existe o hubo un error al registrarla.';
            $tipo_alerta = 'danger';
        }
    } else {
        $mensaje     = 'Ingrese un nombre válido para la gestión (máximo 50 caracteres).';
        $tipo_alerta = 'warning';
    }
}

$listado = $pdo->query("SELECT * FROM gestiones ORDER BY id DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>L.I.D.A.M. - Gestiones</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --gold: #c5a059;
            --dark-bg: #121212;
            --card-bg: #1e1e1e;
            --input-bg: #0f0f0f;
            --input-border: #3d3d3d;
            --text-light: #ffffff;
            --text-soft: #e2e8f0;
            --text-muted-dark: #cbd5e1;
        }
        body { background-color: var(--dark-bg); color: var(--text-light); font-family: 'Montserrat', sans-serif; }
        .custom-card { background-color: var(--card-bg); border: 1px solid #2d2d2d; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.3); }
        .form-control { background-color: var(--input-bg) !important; border: 1px solid var(--input-border) !important; color: var(--text-light) !important; padding: 0.75rem; }
        .form-control:focus { background-color: #141414 !important; color: var(--text-light) !important; border-color: var(--gold) !important; box-shadow: 0 0 8px rgba(197, 160, 89, 0.4) !important; }
        .form-control::placeholder { color: #94a3b8 !important; opacity: 1; }
        .form-label { color: var(--text-soft) !important; font-size: 0.85rem; }
        .text-muted { color: var(--text-muted-dark) !important; }
        .btn-gold { background: linear-gradient(135deg, var(--gold) 0%, #9e7f43 100%); color: #000000 !important; font-weight: 700; border: none; transition: opacity 0.2s; }
        .btn-gold:hover { opacity: 0.9; }
    </style>
</head>
<body>
<div class="container my-5" style="max-width: 600px;">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4 class="fw-bold m-0 text-uppercase" style="letter-spacing: 0.5px;">Añadir Gestión de Torneo</h4>
        <a href="index.php" class="btn btn-sm btn-outline-light px-3">Volver al Inicio</a>
    </div>

    <?php if ($mensaje !== ''): ?>
        <div class="alert alert-<?= e($tipo_alerta) ?> text-center fw-bold shadow-sm"><?= $mensaje ?></div>
    <?php endif; ?>

    <div class="card custom-card p-4 mb-4">
        <form action="gestionar_temporadas.php" method="POST">
            <?= lidam_csrf_field() ?>
            <div class="mb-3">
                <label class="form-label fw-bold text-uppercase mb-2">Nombre de la Gestión / Temporada</label>
                <input type="text" name="nueva_gestion" class="form-control" placeholder="Ej: Gestión 2027" maxlength="50" required autocomplete="off">
            </div>
            <button type="submit" class="btn btn-gold w-100 py-2 text-uppercase fw-bold">Registrar Gestión en Sistema</button>
        </form>
    </div>

    <div class="card custom-card p-4">
        <h6 class="border-bottom pb-2 mb-3 fw-bold text-uppercase" style="color: var(--gold); letter-spacing: 0.5px;">Historial de Gestiones en Sistema</h6>
        <ul class="list-group list-group-flush">
            <?php if (empty($listado)): ?>
                <li class="list-group-item bg-transparent text-center text-muted py-3">No hay gestiones registradas todavía.</li>
            <?php else: ?>
                <?php foreach ($listado as $g): ?>
                    <li class="list-group-item bg-transparent border-secondary d-flex justify-content-between align-items-center px-0 py-3">
                        <span class="fw-bold text-white fs-6">📅 <?= e($g['anio']) ?></span>
                        <span class="text-muted small bg-dark px-2 py-1 rounded border border-secondary" style="font-size: 0.75rem;">ID: <?= (int)$g['id'] ?></span>
                    </li>
                <?php endforeach; ?>
            <?php endif; ?>
        </ul>
    </div>
</div>
</body>
</html>
