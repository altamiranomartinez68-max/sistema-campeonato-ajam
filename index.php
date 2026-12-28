<?php
// index.php
require_once 'security.php';
lidam_start_session();

$es_admin      = lidam_is_admin();
$es_superadmin = lidam_is_superadmin();

require_once 'conexion.php';
require_once 'Campeonato.php';

$campeonato = new Campeonato($pdo);

// 1. OBTENER GESTIONES DISPONIBLES Y DETERMINAR GESTIÓN ACTIVA
$gestiones      = $pdo->query("SELECT * FROM gestiones ORDER BY id DESC")->fetchAll();
$gestion_actual = isset($_GET['gestion']) ? (int)$_GET['gestion'] : (int)($gestiones[0]['id'] ?? 1);

// 2. OBTENER SOLO CATEGORÍAS CON EQUIPOS INSCRITOS EN LA GESTIÓN ACTIVA
//    (Las categorías sin equipos permanecen ocultas al usuario en el tablero)
$stmtCats = $pdo->prepare("
    SELECT c.id, c.nombre
    FROM categorias c
    INNER JOIN equipos e ON e.categoria_id = c.id
    WHERE e.gestion_id = :gest
    GROUP BY c.id, c.nombre
    ORDER BY c.id ASC
");
$stmtCats->execute(['gest' => $gestion_actual]);
$categorias = $stmtCats->fetchAll();

$ids_categorias_activas = array_map('intval', array_column($categorias, 'id'));
$cat_solicitada         = isset($_GET['categoria']) ? (int)$_GET['categoria'] : 0;

if ($cat_solicitada > 0 && in_array($cat_solicitada, $ids_categorias_activas, true)) {
    $categoria_actual = $cat_solicitada;
} else {
    $categoria_actual = $ids_categorias_activas[0] ?? 0;
    // Redirigir limpiamente si la URL apunta a una categoría oculta o vacía (preservando mensajes flash)
    if ($cat_solicitada > 0) {
        $destino = $categoria_actual > 0
            ? "index.php?categoria={$categoria_actual}&gestion={$gestion_actual}"
            : "index.php?gestion={$gestion_actual}";
        header("Location: {$destino}");
        exit();
    }
}

// Mensajes flash provenientes de guardar_resultado.php u otras acciones
$msg_flash  = '';
$tipo_flash = 'info';
if (isset($_SESSION['mensaje'])) {
    $msg_flash  = (string)$_SESSION['mensaje'];
    $tipo_flash = (string)($_SESSION['tipo_alerta'] ?? 'info');
    unset($_SESSION['mensaje'], $_SESSION['tipo_alerta']);
}

$categoria_link = $categoria_actual > 0 ? $categoria_actual : 1;

// 3. CARGAR TABLA REGULAR, FIXTURE, COPA DE ÉLITE Y PODIO SOLO SI HAY CATEGORÍA ACTIVA
$tabla              = [];
$fixture            = [];
$tabla_A_publica    = [];
$tabla_B_publica    = [];
$miembros_pub       = [];
$fixture_fase_final = [];
$cuadro_honor       = ['campeon' => null, 'subcampeon' => null, 'tercer_lugar' => null];

if ($categoria_actual > 0) {
    $tabla   = $campeonato->obtenerTablaPosiciones($categoria_actual, $gestion_actual);
    $fixture = $campeonato->obtenerFixturePorCategoria($categoria_actual, $gestion_actual);

    $copa_elite      = $campeonato->obtenerTablasCopaElite($categoria_actual, $gestion_actual);
    $tabla_A_publica = $copa_elite['A'];
    $tabla_B_publica = $copa_elite['B'];
    $miembros_pub    = $copa_elite['miembros'];

    $col_wo_ff = $campeonato->faseFinalTieneWalkover() ? 'f.walkover' : "'ninguno' AS walkover";
    $sql_fix_final = "SELECT f.*, {$col_wo_ff},
                             IFNULL(el.nombre, 'Equipo Local') AS local_nom,
                             IFNULL(ev.nombre, 'Equipo Visitante') AS visitante_nom
                      FROM partidos_fase_final f
                      LEFT JOIN equipos el ON f.equipo_local_id = el.id
                      LEFT JOIN equipos ev ON f.equipo_visitante_id = ev.id
                      WHERE f.gestion_id = :gest AND f.categoria_id = :cat
                      ORDER BY f.numero_fecha ASC, f.id ASC";
    $stmt_ff = $pdo->prepare($sql_fix_final);
    $stmt_ff->execute(['gest' => $gestion_actual, 'cat' => $categoria_actual]);
    $fixture_fase_final = $stmt_ff->fetchAll();

    $sql_podio = "SELECT f.*, {$col_wo_ff}, el.nombre AS local_nom, ev.nombre AS visitante_nom
                  FROM partidos_fase_final f
                  JOIN equipos el ON f.equipo_local_id = el.id
                  JOIN equipos ev ON f.equipo_visitante_id = ev.id
                  WHERE f.gestion_id = :gest AND f.categoria_id = :cat
                    AND f.fase IN ('final_campeon', 'final_terceros') AND f.estado = 'finalizado'";
    $stmt_pod = $pdo->prepare($sql_podio);
    $stmt_pod->execute(['gest' => $gestion_actual, 'cat' => $categoria_actual]);
    $partidos_podio = $stmt_pod->fetchAll();

    foreach ($partidos_podio as $p) {
        $wo = !empty($p['walkover']) ? strtolower(trim((string)$p['walkover'])) : 'ninguno';
        $gl = (int)$p['goles_local'];
        $gv = (int)$p['goles_visitante'];

        $ganador  = null;
        $perdedor = null;
        if ($wo === 'local') {
            $ganador  = $p['visitante_nom'];
            $perdedor = $p['local_nom'];
        } elseif ($wo === 'visitante') {
            $ganador  = $p['local_nom'];
            $perdedor = $p['visitante_nom'];
        } elseif ($wo !== 'ambos' && $wo !== 'doble') {
            if ($gl > $gv) {
                $ganador  = $p['local_nom'];
                $perdedor = $p['visitante_nom'];
            } elseif ($gv > $gl) {
                $ganador  = $p['visitante_nom'];
                $perdedor = $p['local_nom'];
            }
        }

        if ($p['fase'] === 'final_campeon' && $ganador !== null) {
            $cuadro_honor['campeon']    = $ganador;
            $cuadro_honor['subcampeon'] = $perdedor;
        }

        if ($p['fase'] === 'final_terceros' && $ganador !== null) {
            $cuadro_honor['tercer_lugar'] = $ganador;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>L.I.D.A.M. - Sistema de Campeonato</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --gold: #c5a059;
            --dark-gold: #9e7f43;
            --dark-bg: #121212;
            --card-bg: #1e1e1e;
        }
        body { background-color: var(--dark-bg); color: #ffffff; font-family: 'Montserrat', sans-serif; }
        .league-header { background: linear-gradient(135deg, #1f1f1f 0%, #0a0a0a 100%); border-bottom: 3px solid var(--gold); padding: 2.5rem 0; margin-bottom: 2rem; box-shadow: 0 4px 20px rgba(0,0,0,0.5); position: relative; }
        .league-logo { max-height: 140px; filter: drop-shadow(0px 4px 10px rgba(197, 160, 89, 0.3)); }
        .title-pre { color: var(--gold); font-weight: 700; letter-spacing: 4px; font-size: 0.9rem; text-transform: uppercase; }
        .title-main { font-weight: 800; font-size: 2.5rem; background: linear-gradient(to right, #ffffff, #a6a6a6); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }

        /* Botones de Categorías */
        .category-nav .btn { border: 1px solid rgba(197, 160, 89, 0.3); color: #ffffff; font-weight: 700; text-transform: uppercase; padding: 0.6rem 1.2rem; }
        .category-nav .btn.active { background: linear-gradient(135deg, var(--gold) 0%, var(--dark-gold) 100%); color: #000000 !important; border-color: var(--gold); box-shadow: 0 0 15px rgba(197, 160, 89, 0.4); }

        .custom-card { background-color: var(--card-bg); border: 1px solid #2d2d2d; border-radius: 12px; }
        .custom-card .card-header { background: linear-gradient(to right, #262626, #1a1a1a); border-bottom: 2px solid var(--gold); font-weight: 700; text-transform: uppercase; padding: 1rem; color: #ffffff; }

        /* TABLA DE POSICIONES */
        .table-sports {
            background-color: #1a1a1a !important;
            color: #ffffff !important;
            margin-bottom: 0;
        }

        .table-sports thead th {
            background-color: #161616 !important;
            color: var(--gold) !important;
            font-weight: 800 !important;
            font-size: 0.85rem;
            border-bottom: 2px solid var(--gold) !important;
            padding: 1rem 0.5rem;
        }

        .table-sports tbody tr {
            background-color: #1e1e1e !important;
        }

        .table-sports td {
            padding: 1rem 0.5rem;
            vertical-align: middle;
            border-bottom: 1px solid #2d2d2d !important;
            color: #ffffff !important;
        }

        .table-sports-responsive, .table {
            --bs-table-bg: #1e1e1e !important;
            --bs-table-striped-bg: #1e1e1e !important;
        }

        .pos-badge {
            display: inline-block;
            width: 28px;
            height: 28px;
            line-height: 28px;
            border-radius: 50%;
            background-color: #444444;
            color: #ffffff;
            font-weight: 700;
            font-size: 0.85rem;
        }
        tr:nth-child(1) .pos-badge {
            background: linear-gradient(135deg, var(--gold) 0%, var(--dark-gold) 100%);
            color: #000000;
            box-shadow: 0 0 8px rgba(197, 160, 89, 0.5);
        }

        /* ESTILOS DE PANTALLA PARA EL FIXTURE */
        .fixture-row-screen {
            background-color: #262626 !important;
            border-left: 5px solid var(--gold) !important;
            box-shadow: 0 4px 6px rgba(0,0,0,0.2);
            color: #ffffff;
            display: flex !important;
            flex-direction: row !important;
            align-items: center !important;
            width: 100% !important;
        }

        .team-text-screen { font-size: 0.95rem; font-weight: 700; color: #ffffff !important; }

        .score-input,
        .score-input:focus,
        .score-input:disabled {
            background-color: #0a0a0a !important;
            border: 2px solid #555555 !important;
            color: #ffffff !important;
            font-weight: 800;
            font-size: 1rem;
            text-align: center;
            width: 42px;
            height: 30px;
            border-radius: 6px;
            padding: 0.1rem !important;
        }
        .score-input:disabled { opacity: 0.45; }
        .score-input:focus { border-color: var(--gold) !important; box-shadow: 0 0 8px rgba(197, 160, 89, 0.6) !important; }

        .btn-outline-warning {
            border-color: var(--gold) !important;
            color: #ffffff !important;
        }
        .btn-outline-warning:hover {
            background-color: var(--gold) !important;
            color: #000000 !important;
        }

        .score-input:-webkit-autofill,
        .score-input:-webkit-autofill:hover,
        .score-input:-webkit-autofill:focus {
            -webkit-text-fill-color: #ffffff !important;
            -webkit-box-shadow: 0 0 0 1000px #0a0a0a inset !important;
            transition: background-color 5000s ease-in-out 0s;
        }

        .score-display-screen {
            font-size: 1.25rem;
            font-weight: 800;
            color: #ffffff;
            background-color: #0a0a0a;
            padding: 4px 12px;
            border-radius: 6px;
            border: 2px solid var(--gold);
            display: inline-block;
            min-width: 42px;
            text-align: center;
        }

        .auth-status { position: absolute; top: 15px; right: 20px; }
        .text-light-silver { color: #dbdbdb !important; }
        .badge-wo { font-weight: 800; font-size: 0.75rem; padding: 5px 10px; border-radius: 4px; box-shadow: 0 2px 4px rgba(0,0,0,0.3); color: #ffffff !important; }

        select.form-select {
            color: #ffffff !important;
            background-color: #161616 !important;
            border: 1px solid #444444 !important;
            font-weight: 700;
        }
        select.form-select option {
            color: #ffffff !important;
            background-color: #161616 !important;
        }
        .badge.bg-warning {
            color: #000000 !important;
            font-weight: 800;
        }

        .print-header-wrapper { display: none; }

        .fixture-row-screen span,
        .fixture-row-screen div,
        .fixture-row-screen .col-4 span,
        .print-match-row div {
            color: #ffffff !important;
        }

        .fixture-row-screen .text-muted,
        .print-match-row .text-muted {
            color: #a1a1a1 !important;
        }

        @media (max-width: 991.98px) {
            .auth-status {
                position: static;
                text-align: center;
                padding: 0 1rem 1rem 1rem;
            }
        }

        @media print {
            @page {
                size: letter;
                margin: 0.8cm 0.4cm;
            }

            body {
                background-color: #ffffff !important;
                color: #000000 !important;
                font-family: 'Montserrat', sans-serif;
                font-size: 8.5pt;
                line-height: 1.1;
            }

            .auth-status, .row.mb-4, .category-nav, form[action="index.php"], .col-lg-7, .btn-sports-save, select[name="wo_select"], .btn-print, .league-header {
                display: none !important;
            }

            .print-header-wrapper { display: table-header-group !important; }

            .col-lg-5 {
                width: 100% !important;
                max-width: 100% !important;
                flex: 0 0 100% !important;
                display: block !important;
                padding: 0 !important;
                margin: 0 !important;
            }

            .custom-card { background-color: #ffffff !important; border: none !important; box-shadow: none !important; }
            .custom-card .card-header { background: none !important; color: #000000 !important; border-bottom: 2px solid #000000 !important; font-size: 13pt !important; text-align: center; padding-bottom: 3px; margin-bottom: 12px; }

            .card-body {
                max-height: none !important;
                overflow-y: visible !important;
                background-color: #ffffff !important;
                padding: 0 !important;
                display: grid !important;
                grid-template-columns: repeat(3, 1fr) !important;
                gap: 14px !important;
            }

            .jornada-bloque { page-break-inside: avoid; break-inside: avoid; margin-bottom: 8px; }
            .print-match-row { display: table !important; width: 100% !important; margin: 3px 0 !important; border: 1px solid #cbd5e1 !important; border-left: 4px solid #c5a059 !important; padding: 5px 4px !important; border-radius: 4px !important; box-sizing: border-box !important; background-color: #ffffff !important; }
            .print-team-local { display: table-cell !important; width: 50% !important; vertical-align: middle !important; text-align: right !important; padding-right: 8px !important; font-size: 8pt !important; font-weight: bold !important; color: #000000 !important; word-wrap: break-word !important; }
            .print-score-center { display: table-cell !important; width: 75px !important; min-width: 75px !important; max-width: 75px !important; vertical-align: middle !important; text-align: center !important; white-space: nowrap !important; }
            .print-team-visit { display: table-cell !important; width: 50% !important; vertical-align: middle !important; text-align: left !important; padding-left: 8px !important; font-size: 8pt !important; font-weight: bold !important; color: #000000 !important; word-wrap: break-word !important; }
            .score-display { background-color: #f8f9fa !important; color: #000000 !important; border: 1px solid #000000 !important; font-size: 8.5pt !important; font-weight: 800 !important; padding: 2px 0 !important; display: inline-block !important; width: 22px !important; text-align: center !important; border-radius: 3px !important; vertical-align: middle !important; }
            .print-score-dash { display: inline-block !important; color: #000000 !important; font-weight: bold !important; font-size: 9pt !important; margin: 0 4px !important; vertical-align: middle !important; }
            h6.border-bottom { color: #000000 !important; border-bottom: 1px solid #000000 !important; font-size: 10pt !important; margin: 4px 0 6px 0 !important; padding-bottom: 2px !important; font-weight: 800 !important; text-transform: uppercase; }
            .d-print-none { display: none !important; }
            .d-print-table { display: table !important; }
        }
    </style>
</head>
<body>

<header class="league-header">
    <div class="auth-status">
        <?php if ($es_admin): ?>
            <a href="gestionar_fixture.php?gestion=<?= $gestion_actual ?>&categoria=<?= $categoria_link ?>" class="btn btn-sm btn-outline-warning px-3 me-1 mb-1 fw-bold" style="color: var(--gold); border-color: var(--gold);">📅 Sorteo/Fixture</a>
            <a href="gestionar_equipos.php?gestion=<?= $gestion_actual ?>" class="btn btn-sm btn-outline-light px-3 me-1 mb-1 fw-bold">⚙ Equipos</a>
            <a href="gestionar_temporadas.php" class="btn btn-sm btn-outline-light px-3 me-1 mb-1 fw-bold">📅 + Nueva Gestión</a>
            <a href="gestionar_sanciones.php?gestion=<?= $gestion_actual ?>" class="btn btn-sm btn-outline-danger px-3 me-1 mb-1 fw-bold">🛑 Sanciones</a>
            <a href="gestionar_octavos.php?gestion=<?= $gestion_actual ?>&categoria=<?= $categoria_link ?>" class="btn btn-sm btn-outline-info px-3 me-1 mb-1 fw-bold">🏆 Copa Elite</a>
            <a href="reemplazar_equipo.php?gestion=<?= $gestion_actual ?>&categoria=<?= $categoria_link ?>" class="btn btn-sm btn-outline-light px-3 me-2 mb-1 fw-bold">🔄 Reemplazar Equipo</a>

            <?php if ($es_superadmin): ?>
                <a href="crear_usuario.php" class="btn btn-sm btn-warning px-3 me-2 mb-1 fw-bold text-dark" style="background-color: var(--gold); border: none;">👤 Personal</a>
            <?php endif; ?>

            <span class="text-light-silver small me-2">Usuario: <strong class="text-white"><?= e($_SESSION['admin_user'] ?? '') ?></strong></span>
            <a href="logout.php" class="btn btn-sm btn-outline-danger px-3 mb-1">Cerrar Sesión</a>
        <?php else: ?>
            <a href="login.php" class="btn btn-sm btn-outline-warning px-3" style="color: var(--gold); border-color: var(--gold);">Acceso Directivo</a>
        <?php endif; ?>
    </div>

    <div class="container text-center text-md-start">
        <div class="row align-items-center">
            <div class="col-md-2 text-center mb-3 mb-md-0">
                <img src="logo.png" alt="L.I.D.A.M. Logo" class="img-fluid league-logo">
            </div>
            <div class="col-md-10">
                <span class="title-pre">Plataforma Oficial de Gestión</span>
                <h1 class="title-main">CONTROL DE CAMPEONATOS L.I.D.A.M.</h1>
                <p class="text-light-silver mb-0">Fundada en 1994 &bull; Pasión, Disciplina y Honor</p>
            </div>
        </div>
    </div>
</header>

<div class="container mb-5">

    <?php if ($msg_flash !== ''): ?>
        <div class="alert alert-<?= e($tipo_flash) ?> text-center fw-bold shadow-sm mb-4 d-print-none">
            <?= e($msg_flash) ?>
        </div>
    <?php endif; ?>

    <div class="row mb-4 justify-content-center">
        <div class="col-md-4 text-center">
            <form action="index.php" method="GET" class="d-flex gap-2 justify-content-center align-items-center">
                <?php if ($categoria_actual > 0): ?>
                    <input type="hidden" name="categoria" value="<?= $categoria_actual ?>">
                <?php endif; ?>
                <label class="small text-light-silver fw-bold text-uppercase text-nowrap">Temporada:</label>
                <select name="gestion" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($gestiones as $g): ?>
                        <option value="<?= (int)$g['id'] ?>" <?= $gestion_actual === (int)$g['id'] ? 'selected' : '' ?>><?= e($g['anio']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <?php if (!empty($categorias)): ?>
    <div class="row mb-4">
        <div class="col-12 text-center">
            <div class="btn-group category-nav flex-wrap gap-2 justify-content-center" role="group">
                <?php foreach ($categorias as $cat): ?>
                    <a href="index.php?categoria=<?= (int)$cat['id'] ?>&gestion=<?= $gestion_actual ?>" class="btn rounded <?= $categoria_actual === (int)$cat['id'] ? 'active' : '' ?>">
                        <?= e($cat['nombre']) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php else: ?>
    <div class="row mb-4 justify-content-center">
        <div class="col-md-8">
            <div class="card custom-card text-center p-5">
                <h5 class="fw-bold text-white mb-2">Temporada sin equipos inscritos</h5>
                <p class="text-light-silver mb-0">No hay categorías con equipos registrados en esta gestión todavía.</p>
                <?php if ($es_admin): ?>
                    <div class="mt-4">
                        <a href="gestionar_equipos.php?gestion=<?= $gestion_actual ?>" class="btn btn-warning fw-bold px-4" style="background-color: var(--gold); color: #000; border: none;">
                            ⚙ Inscribir Equipos en esta Gestión
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($categoria_actual > 0): ?>
    <div class="row g-4">

        <div class="col-lg-7 d-print-none">
            <div class="card custom-card">
                <div class="card-header text-white d-flex justify-content-between align-items-center">
                    <span>Tabla de Clasificación</span>
                    <span class="badge bg-warning text-dark fw-bold">Público</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-dark table-sports text-center align-middle">
                        <thead>
                            <tr>
                                <th style="width: 8%;">Pos</th>
                                <th class="text-start" style="width: 42%;">Equipo</th>
                                <th>PJ</th><th>PG</th><th>PE</th><th>PP</th><th>GF</th><th>GC</th><th>DG</th>
                                <th style="color: #ffffff !important; background-color: #000000 !important; font-weight: 800;">PTS</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($tabla)): ?>
                                <tr><td colspan="10" class="text-light-silver py-4">No hay equipos inscritos en esta categoría para esta gestión.</td></tr>
                            <?php else: ?>
                                <?php $pos = 1; foreach ($tabla as $fila): ?>
                                <tr>
                                    <td><span class="pos-badge"><?= $pos++ ?></span></td>
                                    <td class="text-start">
                                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                            <div>
                                                <strong class="text-white"><?= e($fila['equipo']) ?></strong>
                                                <?php if ($fila['eliminado']): ?>
                                                    <span class="badge bg-danger text-white ms-2" style="font-size: 0.65rem; font-weight: 800;">ELIMINADO por W.O.</span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($fila['walkovers_count'] > 0): ?>
                                                <span class="badge badge-wo" style="background-color: <?= e($fila['wo_color']) ?>; color: <?= e($fila['wo_text_color']) ?> !important;">
                                                    <?= (int)$fila['walkovers_count'] ?> W.O.
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="text-white"><?= (int)$fila['PJ'] ?></td>
                                    <td class="text-success fw-bold"><?= (int)$fila['PG'] ?></td>
                                    <td class="text-warning fw-bold"><?= (int)$fila['PE'] ?></td>
                                    <td class="text-danger fw-bold"><?= (int)$fila['PP'] ?></td>
                                    <td class="text-light-silver"><?= (int)$fila['GF'] ?></td>
                                    <td class="text-light-silver"><?= (int)$fila['GC'] ?></td>
                                    <td class="<?= $fila['DG'] >= 0 ? 'text-success' : 'text-danger' ?> fw-bold">
                                        <?= $fila['DG'] > 0 ? '+' . (int)$fila['DG'] : (int)$fila['DG'] ?>
                                    </td>
                                    <td style="background-color: #0a0a0a !important; color: #ffffff !important; font-size: 1.1rem;">
                                        <strong><?= (int)$fila['PTS'] ?></strong>
                                        <?php if (!empty($fila['puntos_descontados']) && $fila['puntos_descontados'] > 0): ?>
                                            <div class="text-danger fw-bold" style="font-size: 0.7rem; line-height: 1; margin-top: 2px;">
                                                (-<?= (int)$fila['puntos_descontados'] ?>)
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card custom-card">
                <div class="card-header text-white d-flex justify-content-between align-items-center d-print-none">
                    <span>Fixture y Marcadores</span>
                    <?php if ($categoria_actual > 0): ?>
                    <a href="imprimir_rol.php?gestion=<?= $gestion_actual ?>&categoria=<?= $categoria_actual ?>" class="btn btn-warning fw-bold shadow-sm" style="background-color: var(--gold); color: #000;">
                        🖨️ IMPRIMIR ROL
                    </a>
                    <?php endif; ?>
                </div>

                <table style="width: 100%; border-collapse: collapse; background: transparent;">
                    <thead class="print-header-wrapper">
                        <tr>
                            <td>
                                <div style="text-align: center; border-bottom: 3px solid #c5a059; padding-bottom: 15px; margin-bottom: 20px;">
                                    <span style="color: #c5a059; font-weight: 700; letter-spacing: 2px; font-size: 9pt; text-transform: uppercase;">Plataforma Oficial de Gestión</span>
                                    <h2 style="font-weight: 800; font-size: 18pt; margin: 5px 0; color: #000000;">CONTROL DE CAMPEONATOS L.I.D.A.M.</h2>
                                    <p style="color: #555555; font-size: 10pt; margin: 0;">Fundada en 1994 &bull; Pasión, Disciplina y Honor</p>
                                </div>
                            </td>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>
                                <div class="card-body" style="max-height: 600px; overflow-y: auto; background-color: #141414;">
                                    <?php
                                    if (empty($fixture)):
                                        echo "<p class='text-light-silver text-center my-4'>No hay partidos programados para esta gestión.</p>";
                                    else:
                                        $fecha_actual_print = 0;
                                        $primer_bloque = true;

                                        foreach ($fixture as $partido):
                                            if ((int)$partido['numero_fecha'] !== $fecha_actual_print):
                                                if (!$primer_bloque) {
                                                    echo "</div>";
                                                }
                                                $fecha_actual_print = (int)$partido['numero_fecha'];
                                                $primer_bloque = false;

                                                echo "<div class='jornada-bloque'>";
                                                echo "<h6 class='mt-4 mb-3 border-bottom pb-2' style='color: var(--gold); font-weight:700; text-transform:uppercase;'>Jornada {$fecha_actual_print}</h6>";
                                            endif;

                                            $wo_reg = !empty($partido['walkover']) ? strtolower(trim((string)$partido['walkover'])) : 'ninguno';
                                            $wo_loc_reg = ($wo_reg === 'local' || $wo_reg === 'ambos' || $wo_reg === 'doble');
                                            $wo_vis_reg = ($wo_reg === 'visitante' || $wo_reg === 'ambos' || $wo_reg === 'doble');
                                        ?>

                                        <?php if ($es_admin): ?>
                                            <form action="guardar_resultado.php" method="POST" class="row g-2 align-items-center mb-3 fixture-row-screen p-3 rounded d-print-none">
                                                <?= lidam_csrf_field() ?>
                                                <input type="hidden" name="partido_id" value="<?= (int)$partido['partido_id'] ?>">
                                                <input type="hidden" name="categoria_id" value="<?= $categoria_actual ?>">
                                                <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">

                                                <div class="col-3 text-end text-truncate">
                                                    <span class="team-text-screen text-white fw-bold"><?= e($partido['local']) ?></span>
                                                </div>
                                                <div class="col-6 d-flex justify-content-center align-items-center gap-2">
                                                    <select name="wo_select" class="form-select form-select-sm text-center fw-bold js-wo-select" data-target="<?= (int)$partido['partido_id'] ?>" style="font-size:0.7rem; padding: 0.25rem; max-width: 95px;" onchange="toggleInputs(this, '<?= (int)$partido['partido_id'] ?>')">
                                                        <option value="normal" <?= $wo_reg === 'ninguno' ? 'selected' : '' ?>>Normal</option>
                                                        <option value="wo_local" <?= $wo_reg === 'local' ? 'selected' : '' ?>>W.O. Loc</option>
                                                        <option value="wo_visitante" <?= $wo_reg === 'visitante' ? 'selected' : '' ?>>W.O. Vis</option>
                                                        <option value="doble" <?= ($wo_reg === 'ambos' || $wo_reg === 'doble') ? 'selected' : '' ?> style="background-color:#dc3545; color:white;">Doble W.O.</option>
                                                    </select>
                                                    <div class="d-flex align-items-center gap-1 text-nowrap raw-inputs-<?= (int)$partido['partido_id'] ?>">
                                                        <input type="number" name="gl" class="form-control form-control-sm score-input" value="<?= $partido['goles_local'] !== null ? (int)$partido['goles_local'] : '' ?>" min="0" max="99">
                                                        <span class="text-white fw-bold mx-1">-</span>
                                                        <input type="number" name="gv" class="form-control form-control-sm score-input" value="<?= $partido['goles_visitante'] !== null ? (int)$partido['goles_visitante'] : '' ?>" min="0" max="99">
                                                    </div>
                                                </div>
                                                <div class="col-3 text-start text-truncate">
                                                    <span class="team-text-screen text-white fw-bold"><?= e($partido['visitante']) ?></span>
                                                </div>
                                                <div class="col-12 text-center mt-2">
                                                    <button type="submit" class="btn btn-sm btn-outline-warning w-100 py-1 mt-2 fw-bold text-uppercase border-2" style="font-size: 0.75rem; letter-spacing: 0.5px; color: #fff !important; background-color: rgba(197, 160, 89, 0.1);">
                                                        💾 Guardar Resultado
                                                    </button>
                                                </div>
                                            </form>

                                            <div class="print-match-row d-none d-print-table">
                                                <div class="print-team-local"><?= e($partido['local']) ?></div>
                                                <div class="print-score-center">
                                                    <span class="score-display"><?= $wo_loc_reg ? 'WO' : ($partido['goles_local'] ?? '-') ?></span>
                                                    <span class="print-score-dash">-</span>
                                                    <span class="score-display"><?= $wo_vis_reg ? 'WO' : ($partido['goles_visitante'] ?? '-') ?></span>
                                                </div>
                                                <div class="print-team-visit"><?= e($partido['visitante']) ?></div>
                                            </div>

                                        <?php else: ?>
                                            <div class="row g-2 align-items-center mb-3 fixture-row-screen p-3 rounded text-center d-print-none">
                                                <div class="col-4 text-end text-truncate">
                                                    <span class="team-text-screen text-white fw-bold"><?= e($partido['local']) ?></span>
                                                </div>
                                                <div class="col-4 d-flex justify-content-center gap-2">
                                                    <span class="score-display-screen"><?= $wo_loc_reg ? 'W.O.' : ($partido['goles_local'] ?? '-') ?></span>
                                                    <span class="score-display-screen"><?= $wo_vis_reg ? 'W.O.' : ($partido['goles_visitante'] ?? '-') ?></span>
                                                </div>
                                                <div class="col-4 text-start text-truncate">
                                                    <span class="team-text-screen text-white fw-bold"><?= e($partido['visitante']) ?></span>
                                                </div>
                                            </div>

                                            <div class="print-match-row d-none d-print-table">
                                                <div class="print-team-local"><?= e($partido['local']) ?></div>
                                                <div class="print-score-center">
                                                    <span class="score-display"><?= $wo_loc_reg ? 'WO' : ($partido['goles_local'] ?? '-') ?></span>
                                                    <span class="print-score-dash">-</span>
                                                    <span class="score-display"><?= $wo_vis_reg ? 'WO' : ($partido['goles_visitante'] ?? '-') ?></span>
                                                </div>
                                                <div class="print-team-visit"><?= e($partido['visitante']) ?></div>
                                            </div>
                                        <?php endif; ?>

                                        <?php
                                        endforeach;

                                        if (!$primer_bloque) {
                                            echo "</div>";
                                        }
                                    endif;
                                    ?>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
    <?php endif; ?>

    <?php if (!empty($miembros_pub)): ?>
    <div class="row mt-5">
        <div class="col-12">
            <div class="card custom-card border-warning border-opacity-25 shadow-lg">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span style="color: var(--gold); font-size: 1.2rem; font-weight: 800;">🏆 FASE FINAL: COPA DE ÉLITE L.I.D.A.M.</span>
                    <span class="badge bg-danger text-uppercase fw-bold px-3 py-1">En Vivo</span>
                </div>
                <div class="card-body p-4 bg-dark bg-opacity-25">

                    <div class="row g-4 mb-5">
                        <div class="col-md-6">
                            <h6 class="text-success fw-bold text-uppercase small mb-2">📊 Tabla Serie A (Impares)</h6>
                            <div class="table-responsive rounded border border-secondary border-opacity-25">
                                <table class="table table-dark table-striped table-hover align-middle text-center mb-0 small">
                                    <thead>
                                        <tr class="text-muted" style="font-size:0.7rem;"><th>Club</th><th>PJ</th><th>DG</th><th class="text-success">PTS</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php $p = 1; foreach ($tabla_A_publica as $eq_pub): ?>
                                        <tr class="<?= $p <= 2 ? 'table-active border-start border-3 border-success' : '' ?>">
                                            <td class="text-start ps-3 fw-bold"><?= $p ?>° <?= e($eq_pub['nombre']) ?></td>
                                            <td><?= (int)$eq_pub['pj'] ?></td>
                                            <td><?= $eq_pub['dg'] > 0 ? '+' : '' ?><?= (int)$eq_pub['dg'] ?></td>
                                            <td class="text-success fw-bold"><?= (int)$eq_pub['pts'] ?></td>
                                        </tr>
                                        <?php $p++; endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <h6 class="text-primary fw-bold text-uppercase small mb-2">📊 Tabla Serie B (Pares)</h6>
                            <div class="table-responsive rounded border border-secondary border-opacity-25">
                                <table class="table table-dark table-striped table-hover align-middle text-center mb-0 small">
                                    <thead>
                                        <tr class="text-muted" style="font-size:0.7rem;"><th>Club</th><th>PJ</th><th>DG</th><th class="text-primary">PTS</th></tr>
                                    </thead>
                                    <tbody>
                                        <?php $p = 1; foreach ($tabla_B_publica as $eq_pub): ?>
                                        <tr class="<?= $p <= 2 ? 'table-active border-start border-3 border-primary' : '' ?>">
                                            <td class="text-start ps-3 fw-bold"><?= $p ?>° <?= e($eq_pub['nombre']) ?></td>
                                            <td><?= (int)$eq_pub['pj'] ?></td>
                                            <td><?= $eq_pub['dg'] > 0 ? '+' : '' ?><?= (int)$eq_pub['dg'] ?></td>
                                            <td class="text-primary fw-bold"><?= (int)$eq_pub['pts'] ?></td>
                                        </tr>
                                        <?php $p++; endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <h6 class="text-white fw-bold text-uppercase mb-3 small border-bottom border-secondary pb-2">📅 Calendario de Partidos y PlayOffs</h6>

                    <?php if (empty($fixture_fase_final)): ?>
                        <div class="text-center py-4 text-muted small">
                            <p class="mb-0">⏳ No hay encuentros programados ni publicados para esta fase todavía.</p>
                        </div>
                    <?php else: ?>
                        <div class="row g-4">
                            <?php
                            $jornadas_agrupadas = [];
                            foreach ($fixture_fase_final as $part) {
                                $jornadas_agrupadas[(int)$part['numero_fecha']][] = $part;
                            }

                            foreach ($jornadas_agrupadas as $num_jornada => $partidos_jornada):
                                if ($num_jornada <= 4) {
                                    $tit_fecha = "Jornada {$num_jornada} (Grupos)";
                                } elseif ($num_jornada === 5) {
                                    $tit_fecha = "⚡ Semifinales Cruzadas";
                                } else {
                                    $tit_fecha = "👑 Final y 3er Puesto";
                                }
                            ?>
                                <div class="col-md-6 mb-3" style="page-break-inside: avoid; break-inside: avoid;">
                                    <h6 class="fw-bold mb-3 pb-1 border-bottom text-uppercase" style="color: var(--gold); font-size: 0.85rem; letter-spacing: 1px;">
                                        <?= e($tit_fecha) ?>
                                    </h6>
                                    <div class="d-flex flex-column gap-3">
                                        <?php foreach ($partidos_jornada as $part):
                                            $wo_ff = !empty($part['walkover']) ? strtolower(trim((string)$part['walkover'])) : 'ninguno';
                                            $wo_l_ff = ($wo_ff === 'local' || $wo_ff === 'ambos' || $wo_ff === 'doble');
                                            $wo_v_ff = ($wo_ff === 'visitante' || $wo_ff === 'ambos' || $wo_ff === 'doble');
                                        ?>
                                            <?php if ($es_admin): ?>
                                                <form action="guardar_resultado.php" method="POST" class="row g-2 align-items-center m-0 fixture-row-screen p-3 rounded d-print-none" style="background-color: #212529; border-left: 5px solid <?= ((int)$part['numero_fecha'] > 4) ? 'var(--gold)' : '#6c757d' ?>;">
                                                    <?= lidam_csrf_field() ?>
                                                    <input type="hidden" name="partido_final_id" value="<?= (int)$part['id'] ?>">
                                                    <input type="hidden" name="fase_final" value="1">
                                                    <input type="hidden" name="categoria_id" value="<?= $categoria_actual ?>">
                                                    <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">

                                                    <div class="col-4 text-end text-truncate pe-1">
                                                        <span class="text-white fw-bold" style="font-size:0.85rem; color:#ffffff !important;"><?= e($part['local_nom']) ?></span>
                                                    </div>

                                                    <div class="col-4 d-flex justify-content-center align-items-center gap-2">
                                                        <select name="wo_select" class="form-select form-select-sm text-center fw-bold js-wo-select" data-target="final-<?= (int)$part['id'] ?>" style="font-size:0.7rem; padding: 0.25rem; max-width: 85px;" onchange="toggleInputs(this, 'final-<?= (int)$part['id'] ?>')">
                                                            <option value="normal" <?= $wo_ff === 'ninguno' ? 'selected' : '' ?>>Normal</option>
                                                            <option value="wo_local" <?= $wo_ff === 'local' ? 'selected' : '' ?>>W.O. Loc</option>
                                                            <option value="wo_visitante" <?= $wo_ff === 'visitante' ? 'selected' : '' ?>>W.O. Vis</option>
                                                            <option value="doble" <?= ($wo_ff === 'ambos' || $wo_ff === 'doble') ? 'selected' : '' ?>>Doble W.O.</option>
                                                        </select>
                                                        <div class="d-flex align-items-center gap-1 text-nowrap raw-inputs-final-<?= (int)$part['id'] ?>">
                                                            <input type="number" name="gl" class="form-control form-control-sm score-input" value="<?= $part['goles_local'] !== null ? (int)$part['goles_local'] : '' ?>" min="0" max="99">
                                                            <span class="text-white fw-bold mx-1" style="font-size:0.85rem;">-</span>
                                                            <input type="number" name="gv" class="form-control form-control-sm score-input" value="<?= $part['goles_visitante'] !== null ? (int)$part['goles_visitante'] : '' ?>" min="0" max="99">
                                                        </div>
                                                    </div>

                                                    <div class="col-4 text-start text-truncate ps-1">
                                                        <span class="text-white fw-bold" style="font-size:0.85rem; color:#ffffff !important;"><?= e($part['visitante_nom']) ?></span>
                                                    </div>

                                                    <div class="col-12 text-center mt-2">
                                                        <button type="submit" class="btn btn-sm btn-outline-warning w-100 py-1 mt-2 fw-bold text-uppercase border-2" style="font-size: 0.75rem; letter-spacing: 0.5px; color: #fff !important; background-color: rgba(197, 160, 89, 0.1);">
                                                            💾 Guardar Resultado
                                                        </button>
                                                    </div>
                                                </form>
                                            <?php else: ?>
                                                <div class="print-match-row d-none d-print-table">
                                                    <div class="print-team-local"><?= e($part['local_nom']) ?></div>
                                                    <div class="print-score-center">
                                                        <span class="score-display"><?= $wo_l_ff ? 'WO' : ($part['goles_local'] ?? '-') ?></span>
                                                        <span class="print-score-dash">-</span>
                                                        <span class="score-display"><?= $wo_v_ff ? 'WO' : ($part['goles_visitante'] ?? '-') ?></span>
                                                    </div>
                                                    <div class="print-team-visit"><?= e($part['visitante_nom']) ?></div>
                                                </div>

                                                <div class="print-match-row d-flex align-items-center justify-content-between rounded shadow-sm d-print-none" style="background-color: #212529; border: 1px solid #343a40; border-left: 5px solid <?= ((int)$part['numero_fecha'] > 4) ? 'var(--gold)' : '#6c757d' ?>; padding: 10px !important;">
                                                    <div class="text-end text-truncate pe-3 fw-bold text-white" style="flex: 0 0 40%; font-size: 0.85rem; color:#ffffff !important;">
                                                        <?= e($part['local_nom']) ?>
                                                    </div>
                                                    <div class="d-flex align-items-center justify-content-center gap-2 text-center" style="flex: 0 0 20%; width: 85px;">
                                                        <span class="score-display bg-black border-0 text-white font-monospace rounded px-2 py-1 fw-bold" style="font-size: 0.9rem; min-width: 28px; display: inline-block; text-align: center; border: 1px solid #444 !important; color:#ffffff !important;">
                                                            <?= $wo_l_ff ? 'W.O.' : ($part['goles_local'] ?? '-') ?>
                                                        </span>
                                                        <span class="text-muted small fw-bold">-</span>
                                                        <span class="score-display bg-black border-0 text-white font-monospace rounded px-2 py-1 fw-bold" style="font-size: 0.9rem; min-width: 28px; display: inline-block; text-align: center; border: 1px solid #444 !important; color:#ffffff !important;">
                                                            <?= $wo_v_ff ? 'W.O.' : ($part['goles_visitante'] ?? '-') ?>
                                                        </span>
                                                    </div>
                                                    <div class="text-start text-truncate ps-3 fw-bold text-white" style="flex: 0 0 40%; font-size: 0.85rem; color:#ffffff !important;">
                                                        <?= e($part['visitante_nom']) ?>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($cuadro_honor['campeon'] !== null || $cuadro_honor['tercer_lugar'] !== null): ?>
                    <div class="row mt-5 justify-content-center d-print-block">
                        <div class="col-12 mx-auto">
                            <div class="card custom-card border-warning border-opacity-50 shadow-lg text-center bg-gradient" style="background: linear-gradient(185deg, #161616 0%, #0a0a0a 100%);">
                                <div class="card-header border-bottom border-warning py-3">
                                    <h4 class="my-0 fw-bold font-monospace" style="color: var(--gold); letter-spacing: 2px; font-size: 2rem;">👑 CUADRO DE HONOR REGISTRADO</h4>
                                    <span class="text-muted small text-uppercase" style="font-size: 0.85rem; letter-spacing: 0.5px;">Cierre de Temporada Oficial L.I.D.A.M.</span>
                                </div>
                                <div class="card-body p-4 p-md-5">

                                    <div class="row align-items-end g-4 justify-content-center">

                                        <?php if ($cuadro_honor['subcampeon']): ?>
                                        <div class="col-4 col-sm-3 order-2 order-sm-1 text-center">
                                            <div class="mb-2" style="font-size: 2.5rem;">🥈</div>
                                            <div class="p-3 rounded-top border-top border-start border-end" style="background-color: #212529; min-height: 130px; border-color: #94a3b8 !important;">
                                                <h6 class="fw-bold text-white text-truncate mb-2" style="font-size: 1.5rem; text-transform: uppercase; letter-spacing: 0.5px; color:#ffffff !important;"><?= e($cuadro_honor['subcampeon']) ?></h6>
                                                <span class="badge bg-secondary text-uppercase font-monospace" style="font-size: 0.9rem; padding: 6px 14px; border-radius: 6px;">Subcampeón</span>
                                            </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if ($cuadro_honor['campeon']): ?>
                                        <div class="col-5 col-sm-4 order-1 order-sm-2 text-center">
                                            <div class="mb-2 text-warning" style="font-size: 3.5rem;">👑</div>
                                            <div class="p-4 rounded-top border-top border-start border-end shadow-lg" style="background-color: #1a1510; min-height: 170px; border-width: 3px !important; border-color: var(--gold) !important;">
                                                <h5 class="font-monospace mb-2" style="color: var(--gold); font-size: 2.3rem; font-weight: 800; text-transform: uppercase; letter-spacing: 1px; text-shadow: 0 0 12px rgba(197, 160, 89, 0.4);">
                                                    <?= e($cuadro_honor['campeon']) ?>
                                                </h5>
                                                <span class="badge bg-warning text-dark text-uppercase font-monospace fw-bold" style="font-size: 1.1rem; padding: 8px 18px; border-radius: 8px; box-shadow: 0 0 10px rgba(197,160,89,0.3);">🥇 Campeón Élite</span>
                                            </div>
                                        </div>
                                        <?php endif; ?>

                                        <?php if ($cuadro_honor['tercer_lugar']): ?>
                                        <div class="col-4 col-sm-3 order-3 order-sm-3 text-center">
                                            <div class="mb-2" style="font-size: 2.5rem;">🥉</div>
                                            <div class="p-3 rounded-top border-top border-start border-end" style="background-color: #212529; min-height: 115px; border-color: #b45309 !important;">
                                                <h6 class="fw-bold text-white text-truncate mb-2" style="font-size: 1.5rem; text-transform: uppercase; letter-spacing: 0.5px; color:#ffffff !important;"><?= e($cuadro_honor['tercer_lugar']) ?></h6>
                                                <span class="badge text-uppercase font-monospace text-white" style="font-size: 0.9rem; background-color: #b45309; padding: 6px 14px; border-radius: 6px;">3° Puesto</span>
                                            </div>
                                        </div>
                                        <?php endif; ?>

                                    </div>

                                    <div class="w-100 mb-4" style="height: 4px; background: linear-gradient(to right, #94a3b8, var(--gold), #b45309); margin-top: 20px;"></div>
                                    <p class="text-muted small mb-0 mt-3 font-monospace" style="font-size: 0.85rem; letter-spacing: 0.5px;">Fase eliminatoria validada matemáticamente por el sistema de control oficial.</p>

                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

</div>

<script>
function toggleInputs(select, id) {
    const container = document.querySelector('.raw-inputs-' + id);
    if (container) {
        const inputs = container.querySelectorAll('input');
        const disabled = (select.value !== 'normal');
        inputs.forEach(function (i) {
            i.disabled = disabled;
        });
    }
}

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.js-wo-select').forEach(function (sel) {
        toggleInputs(sel, sel.getAttribute('data-target'));
    });
});
</script>
</body>
</html>
