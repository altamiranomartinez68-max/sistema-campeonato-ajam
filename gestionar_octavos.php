<?php
// gestionar_octavos.php
require_once 'security.php';
lidam_require_admin();
require_once 'conexion.php';
require_once 'Campeonato.php';

$campeonato = new Campeonato($pdo);

$msg_pantalla = '';
$alerta_pantalla = 'success';

if (isset($_SESSION['mensaje'])) {
    $msg_pantalla = (string)$_SESSION['mensaje'];
    $alerta_pantalla = (string)($_SESSION['tipo_alerta'] ?? 'success');
    unset($_SESSION['mensaje'], $_SESSION['tipo_alerta']);
}

$gestiones_list = $pdo->query("SELECT * FROM gestiones ORDER BY id DESC")->fetchAll();
$categorias     = $pdo->query("SELECT * FROM categorias ORDER BY id ASC")->fetchAll();

$gestion_actual   = isset($_GET['gestion']) ? (int)$_GET['gestion'] : (int)($gestiones_list[0]['id'] ?? 1);
$categoria_actual = isset($_GET['categoria']) ? (int)$_GET['categoria'] : (int)($categorias[0]['id'] ?? 1);

$stmt_total = $pdo->prepare("
    SELECT COUNT(*)
    FROM equipos
    WHERE categoria_id = :cat
      AND gestion_id = :gest
");
$stmt_total->execute([
    'cat'  => $categoria_actual,
    'gest' => $gestion_actual,
]);
$total_equipos = (int)$stmt_total->fetchColumn();

$tabla_dinamica = $campeonato->obtenerTablaPosiciones($categoria_actual, $gestion_actual);

// Cargar tablas y miembros actuales de Copa de Élite usando el motor unificado
$copa_elite = $campeonato->obtenerTablasCopaElite($categoria_actual, $gestion_actual);
$tabla_A    = $copa_elite['A'];
$tabla_B    = $copa_elite['B'];
$miembros   = $copa_elite['miembros'];

// Equipos ya asignados a cada serie (para preseleccionar los selects)
$seleccionados_A = array_values(array_keys($tabla_A));
$seleccionados_B = array_values(array_keys($tabla_B));

// Construir lista de candidatos: Top 8 del ranking + cualquier equipo ya asignado en octavos_series
$equipos = [];
$ids_en_lista = [];
if (!empty($tabla_dinamica)) {
    $top_8 = array_slice($tabla_dinamica, 0, 8, true);
    foreach ($top_8 as $id_eq => $datos) {
        $equipos[] = [
            'id'     => (int)$id_eq,
            'nombre' => $datos['equipo'],
        ];
        $ids_en_lista[(int)$id_eq] = true;
    }
}
foreach ($miembros as $m) {
    $m_id = (int)$m['equipo_id'];
    if (!isset($ids_en_lista[$m_id])) {
        $equipos[] = [
            'id'     => $m_id,
            'nombre' => $m['nombre'],
        ];
        $ids_en_lista[$m_id] = true;
    }
}

$aviso_limite = '';
$aviso_insuficientes = '';

if ($total_equipos > 8) {
    $aviso_limite = "Se detectaron {$total_equipos} equipos inscritos, pero para la Fase Copa de Élite se priorizan los 8 equipos con mayor puntaje acumulado calculados dinámicamente.";
}

if (count($equipos) < 8) {
    $aviso_insuficientes = "Actualmente solo existen " . count($equipos) . " equipos habilitados en el ranking de la categoría. Para la Fase Copa de Élite se requieren obligatoriamente 8 equipos.";
}

// Mapa de estilos de alerta según severidad real
$alert_styles = [
    'success' => 'background-color: #0f5132 !important; color: #ffffff !important; border-color: #13653f !important;',
    'danger'  => 'background-color: #842029 !important; color: #ffffff !important; border-color: #a52834 !important;',
    'warning' => 'background-color: #664d03 !important; color: #ffffff !important; border-color: #997404 !important;',
    'info'    => 'background-color: #055160 !important; color: #ffffff !important; border-color: #087990 !important;',
];
$estilo_alerta_actual = $alert_styles[$alerta_pantalla] ?? $alert_styles['info'];

// Verificar si la etapa de grupos está completa (4 equipos en A, 4 en B, todos con >= 4 PJ)
$etapa_grupos_concluida = false;
if (count($tabla_A) === 4 && count($tabla_B) === 4) {
    $etapa_grupos_concluida = true;
    foreach ($tabla_A as $eq) {
        if ($eq['pj'] < 4) {
            $etapa_grupos_concluida = false;
            break;
        }
    }
    if ($etapa_grupos_concluida) {
        foreach ($tabla_B as $eq) {
            if ($eq['pj'] < 4) {
                $etapa_grupos_concluida = false;
                break;
            }
        }
    }
}

$sql_llaves = "SELECT f.*, el.nombre AS local_nom, ev.nombre AS visitante_nom
               FROM partidos_fase_final f
               JOIN equipos el ON f.equipo_local_id = el.id
               JOIN equipos ev ON f.equipo_visitante_id = ev.id
               WHERE f.gestion_id = :gest
                 AND f.categoria_id = :cat
                 AND f.fase IN ('semifinal', 'final_terceros', 'final_campeon')
               ORDER BY f.id ASC";
$stmt_ll = $pdo->prepare($sql_llaves);
$stmt_ll->execute(['gest' => $gestion_actual, 'cat' => $categoria_actual]);
$partidos_llaves = $stmt_ll->fetchAll();

$semifinales_registradas = [];
$finales_registradas = [];

foreach ($partidos_llaves as $ll) {
    if ($ll['fase'] === 'semifinal') {
        $semifinales_registradas[] = $ll;
    } else {
        $finales_registradas[] = $ll;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>L.I.D.A.M. - Administración de Octavos</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --gold: #c5a059;
            --gold-dark: #9e7f43;
            --dark-bg: #121212;
            --card-bg: #1e1e1e;
            --line-dark: #2d2d2d;
            --text-light: #f5f5f5;
            --text-soft: #d0d0d0;
            --text-muted-dark: #b8b8b8;
            --input-bg: #0f0f0f;
            --input-border: #3d3d3d;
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
            background: linear-gradient(to right, #262626, #1a1a1a);
            border-bottom: 2px solid var(--gold);
            font-weight: 700;
            text-transform: uppercase;
            padding: 1.2rem;
            color: var(--text-light) !important;
        }

        .form-select,
        .form-control {
            background-color: var(--input-bg);
            border: 1px solid var(--input-border);
            color: var(--text-light) !important;
            padding: 0.6rem;
        }

        .form-select:focus,
        .form-control:focus {
            background-color: #151515;
            color: var(--text-light) !important;
            border-color: var(--gold);
            box-shadow: 0 0 8px rgba(197, 160, 89, 0.4);
        }

        .form-select option {
            background-color: var(--input-bg);
            color: var(--text-light);
        }

        .btn-gold {
            background: linear-gradient(135deg, var(--gold) 0%, var(--gold-dark) 100%);
            color: #000 !important;
            font-weight: 700;
            border: none;
        }

        .btn-gold:hover {
            background: var(--gold);
            color: #000 !important;
            opacity: 0.95;
        }

        .nav-tabs {
            border-bottom: 2px solid #2d2d2d;
        }

        .nav-tabs .nav-link {
            color: #c7c7c7;
            font-weight: 700;
            border: none;
            text-transform: uppercase;
        }

        .nav-tabs .nav-link.active {
            background-color: transparent;
            color: var(--gold);
            border-bottom: 3px solid var(--gold);
        }

        .text-muted {
            color: var(--text-muted-dark) !important;
        }

        .btn-outline-light {
            color: var(--text-light) !important;
            border-color: #d0d0d0 !important;
        }

        .btn-outline-light:hover {
            background-color: #f5f5f5 !important;
            color: #000 !important;
            border-color: #f5f5f5 !important;
        }

        .table-dark {
            --bs-table-bg: #1a1a1a;
            --bs-table-striped-bg: #202020;
            --bs-table-hover-bg: #252525;
            --bs-table-color: #f5f5f5;
            --bs-table-striped-color: #f5f5f5;
            --bs-table-hover-color: #ffffff;
            border-color: #2c2c2c;
        }

        .bg-dark.bg-opacity-50, .bg-dark.bg-opacity-75 {
            background-color: #161616 !important;
            border: 1px solid #383838 !important;
        }

        .bg-dark.bg-opacity-50 span,
        .bg-dark.bg-opacity-75 span,
        .bg-dark.bg-opacity-50 div,
        .bg-dark.bg-opacity-75 div,
        .d-flex.justify-content-between.align-items-center span {
            color: #ffffff !important;
        }

        .bg-dark span.text-warning {
            color: var(--gold) !important;
        }

        .panel-radio {
            border: 1px solid #4b4b4b;
            border-radius: 8px;
            background-color: #242424;
            color: #ffffff !important;
        }

        select:disabled {
            background-color: #222222 !important;
            color: #666666 !important;
        }
    </style>
</head>
<body>

<div class="container my-5" style="max-width: 900px;">

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <h2 style="font-weight: 800; margin: 0;">FASE COPA DE ÉLITE</h2>
            <p class="text-muted mb-0">Configuración manual de Octavos de Final, Series e Interseries.</p>
        </div>
        <a href="index.php?gestion=<?= $gestion_actual ?>&categoria=<?= $categoria_actual ?>" class="btn btn-sm btn-outline-light px-3">
            Volver al Tablero
        </a>
    </div>

    <?php if ($msg_pantalla): ?>
        <div class="alert alert-<?= e($alerta_pantalla) ?> text-center fw-bold shadow-sm mb-4" style="<?= $estilo_alerta_actual ?>">
            <?= e($msg_pantalla) ?>
        </div>
    <?php endif; ?>

    <?php if ($aviso_limite): ?>
        <div class="alert alert-warning text-center fw-bold shadow-sm mb-4" style="background-color: #664d03 !important; color: #ffffff !important; border-color: #806004 !important;">
            <?= e($aviso_limite) ?>
        </div>
    <?php endif; ?>

    <?php if ($aviso_insuficientes): ?>
        <div class="alert alert-info text-center fw-bold shadow-sm mb-4" style="background-color: #055160 !important; color: #ffffff !important; border-color: #087990 !important;">
            <?= e($aviso_insuficientes) ?>
        </div>
    <?php endif; ?>

    <div class="card custom-card p-3 mb-4">
        <form method="GET" action="gestionar_octavos.php" class="row g-3 align-items-center">
            <div class="col-md-5">
                <label class="small text-muted fw-bold text-uppercase mb-1">Temporada</label>
                <select name="gestion" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($gestiones_list as $g): ?>
                        <option value="<?= (int)$g['id'] ?>" <?= $gestion_actual === (int)$g['id'] ? 'selected' : '' ?>>
                            <?= e($g['anio']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-5">
                <label class="small text-muted fw-bold text-uppercase mb-1">Categoría</label>
                <select name="categoria" class="form-select form-select-sm" onchange="this.form.submit()">
                    <?php foreach ($categorias as $cat): ?>
                        <option value="<?= (int)$cat['id'] ?>" <?= $categoria_actual === (int)$cat['id'] ? 'selected' : '' ?>>
                            <?= e($cat['nombre']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-md-2 text-center pt-3">
                <span class="badge bg-warning text-dark px-3 py-2 fw-bold text-uppercase">Fase Final</span>
            </div>
        </form>
    </div>

    <ul class="nav nav-tabs mb-4 justify-content-center" id="octavosTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="grupos-tab" data-bs-toggle="tab" data-bs-target="#panel-grupos" type="button" role="tab">
                1. Definir Series (A / B)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="partidos-tab" data-bs-toggle="tab" data-bs-target="#panel-partidos" type="button" role="tab">
                2. Registrar Partidos
            </button>
        </li>
    </ul>

    <div class="tab-content" id="octavosTabsContent">

        <div class="tab-pane fade show active" id="panel-grupos" role="tabpanel">
            <form action="guardar_grupos_octavos.php" method="POST" onsubmit="return <?= !empty($miembros) ? "confirm('Ya existen series guardadas para esta categoría. Guardar nuevamente reiniciará las series y partidos de Copa de Élite. ¿Desea continuar?')" : 'true' ?>;">
                <?= lidam_csrf_field() ?>
                <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">
                <input type="hidden" name="categoria_id" value="<?= $categoria_actual ?>">

                <div class="row g-4">
                    <div class="col-md-6">
                        <div class="card custom-card">
                            <div class="card-header text-center" style="border-bottom-color: #198754;">
                                <span class="text-success fw-bold">SERIE A (Impares: 1º, 3º, 5º, 7º)</span>
                            </div>
                            <div class="card-body p-4 d-flex flex-column gap-3">
                                <?php for ($i = 0; $i < 4; $i++): ?>
                                    <?php $sel_id = $seleccionados_A[$i] ?? 0; ?>
                                    <div>
                                        <label class="small text-muted mb-1">Cupo #<?= $i + 1 ?> del Grupo</label>
                                        <select name="grupo_a[]" class="form-select" required <?= count($equipos) < 8 ? 'disabled' : '' ?>>
                                            <option value="">-- Seleccionar Equipo --</option>
                                            <?php foreach ($equipos as $eq): ?>
                                                <option value="<?= (int)$eq['id'] ?>" <?= $sel_id === (int)$eq['id'] ? 'selected' : '' ?>>
                                                    <?= e($eq['nombre']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                <?php endfor; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <div class="card custom-card">
                            <div class="card-header text-center" style="border-bottom-color: #0d6efd;">
                                <span class="text-primary fw-bold">SERIE B (Pares: 2º, 4º, 6º, 8º)</span>
                            </div>
                            <div class="card-body p-4 d-flex flex-column gap-3">
                                <?php for ($i = 0; $i < 4; $i++): ?>
                                    <?php $sel_id = $seleccionados_B[$i] ?? 0; ?>
                                    <div>
                                        <label class="small text-muted mb-1">Cupo #<?= $i + 1 ?> del Grupo</label>
                                        <select name="grupo_b[]" class="form-select" required <?= count($equipos) < 8 ? 'disabled' : '' ?>>
                                            <option value="">-- Seleccionar Equipo --</option>
                                            <?php foreach ($equipos as $eq): ?>
                                                <option value="<?= (int)$eq['id'] ?>" <?= $sel_id === (int)$eq['id'] ? 'selected' : '' ?>>
                                                    <?= e($eq['nombre']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                <?php endfor; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="text-center mt-4">
                    <button type="submit" class="btn btn-gold px-5 py-2" <?= count($equipos) < 8 ? 'disabled' : '' ?>>
                        GUARDAR CONFIGURACIÓN DE GRUPOS
                    </button>
                </div>
            </form>
        </div>

        <div class="tab-pane fade" id="panel-partidos" role="tabpanel">
            <div class="card custom-card">
                <div class="card-header text-center">
                    <span>Programador Manual de Encuentros</span>
                </div>
                <div class="card-body p-4">
                    <form action="guardar_partido_octavos.php" method="POST">
                        <?= lidam_csrf_field() ?>
                        <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">
                        <input type="hidden" name="categoria_id" value="<?= $categoria_actual ?>">

                        <div class="row g-3 mb-4">
                            <div class="col-md-4">
                                <label class="form-label small text-muted fw-bold">Número de Jornada</label>
                                <select name="numero_fecha" class="form-select" required <?= count($equipos) < 8 ? 'disabled' : '' ?>>
                                    <option value="3">Jornada 3 (Especial: Cruces Interserie Manuales)</option>
                                    <option value="1">Jornada 1 (Ajuste / Reprogramación)</option>
                                    <option value="2">Jornada 2 (Ajuste / Reprogramación)</option>
                                    <option value="4">Jornada 4 (Ajuste / Reprogramación)</option>
                                </select>
                            </div>

                            <div class="col-md-8">
                                <label class="form-label small text-muted fw-bold">Tipo de Encuentro</label>
                                <div class="d-flex gap-3 pt-1">
                                    <label class="btn btn-outline-secondary flex-fill text-white py-2 panel-radio" style="cursor: pointer;">
                                        <input type="radio" name="fase" value="octavos_interno" checked style="accent-color: var(--gold);" <?= count($equipos) < 8 ? 'disabled' : '' ?>>
                                        Interno de Grupo
                                    </label>
                                    <label class="btn btn-outline-warning flex-fill text-white py-2 panel-radio" style="cursor: pointer;">
                                        <input type="radio" name="fase" value="octavos_interserie" style="accent-color: var(--gold);" <?= count($equipos) < 8 ? 'disabled' : '' ?>>
                                        Cruzado (Interserie)
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="row g-3 align-items-center justify-content-center bg-dark bg-opacity-50 p-4 rounded border border-secondary mb-4">
                            <div class="col-md-5">
                                <label class="form-label small text-success fw-bold">Escuadra Local</label>
                                <select name="equipo_local_id" class="form-select" required <?= count($equipos) < 8 ? 'disabled' : '' ?>>
                                    <option value="">-- Elegir Club --</option>
                                    <?php foreach ($equipos as $eq): ?>
                                        <option value="<?= (int)$eq['id'] ?>"><?= e($eq['nombre']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-2 text-center pt-4">
                                <span class="fw-bold text-white fs-4">VS</span>
                            </div>

                            <div class="col-md-5">
                                <label class="form-label small text-danger fw-bold">Escuadra Visitante</label>
                                <select name="equipo_visitante_id" class="form-select" required <?= count($equipos) < 8 ? 'disabled' : '' ?>>
                                    <option value="">-- Elegir Club --</option>
                                    <?php foreach ($equipos as $eq): ?>
                                        <option value="<?= (int)$eq['id'] ?>"><?= e($eq['nombre']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-gold w-100 py-2 fw-bold" <?= count($equipos) < 8 ? 'disabled' : '' ?>>
                            REGISTRAR Y PUBLICAR PARTIDO
                        </button>
                    </form>
                </div>
            </div>
        </div>

    </div>

    <div class="row g-4 mt-2">
        <div class="col-md-6">
            <div class="card custom-card">
                <div class="card-header bg-dark border-bottom border-success text-center">
                    <h5 class="text-success my-0 fw-bold">POSICIONES - SERIE A</h5>
                </div>

                <div class="table-responsive">
                    <table class="table table-dark table-striped table-hover align-middle text-center mb-0 small">
                        <thead>
                            <tr class="text-muted text-uppercase" style="font-size: 0.75rem;">
                                <th class="text-start ps-3">Pos / Club</th>
                                <th>PJ</th>
                                <th>PG</th>
                                <th>PE</th>
                                <th>PP</th>
                                <th>GF</th>
                                <th>GC</th>
                                <th>DG</th>
                                <th class="text-success fw-bold">PTS</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $pos = 1; foreach ($tabla_A as $eq): ?>
                                <tr class="<?= ($pos <= 2) ? 'table-active border-start border-4 border-success' : '' ?>">
                                    <td class="text-start ps-3 fw-bold">
                                        <span class="me-1 text-muted"><?= $pos ?>°</span>
                                        <?= e($eq['nombre']) ?>
                                        <?= ($pos <= 2) ? ' <span class="badge bg-success" style="font-size:0.6rem;">C</span>' : '' ?>
                                    </td>
                                    <td><?= $eq['pj'] ?></td>
                                    <td><?= $eq['pg'] ?></td>
                                    <td><?= $eq['pe'] ?></td>
                                    <td><?= $eq['pp'] ?></td>
                                    <td><?= $eq['gf'] ?></td>
                                    <td><?= $eq['gc'] ?></td>
                                    <td class="<?= $eq['dg'] >= 0 ? 'text-info' : 'text-danger' ?>">
                                        <?= ($eq['dg'] > 0 ? '+' : '') . $eq['dg'] ?>
                                    </td>
                                    <td class="text-success fw-bold fs-6"><?= $eq['pts'] ?></td>
                                </tr>
                            <?php $pos++; endforeach; if (empty($tabla_A)): ?>
                                <tr>
                                    <td colspan="9" class="text-muted p-4">Serie sin equipos configurados.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card custom-card">
                <div class="card-header bg-dark border-bottom border-primary text-center">
                    <h5 class="text-primary my-0 fw-bold">POSICIONES - SERIE B</h5>
                </div>

                <div class="table-responsive">
                    <table class="table table-dark table-striped table-hover align-middle text-center mb-0 small">
                        <thead>
                            <tr class="text-muted text-uppercase" style="font-size: 0.75rem;">
                                <th class="text-start ps-3">Pos / Club</th>
                                <th>PJ</th>
                                <th>PG</th>
                                <th>PE</th>
                                <th>PP</th>
                                <th>GF</th>
                                <th>GC</th>
                                <th>DG</th>
                                <th class="text-primary fw-bold">PTS</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $pos = 1; foreach ($tabla_B as $eq): ?>
                                <tr class="<?= ($pos <= 2) ? 'table-active border-start border-4 border-primary' : '' ?>">
                                    <td class="text-start ps-3 fw-bold">
                                        <span class="me-1 text-muted"><?= $pos ?>°</span>
                                        <?= e($eq['nombre']) ?>
                                        <?= ($pos <= 2) ? ' <span class="badge bg-primary" style="font-size:0.6rem;">C</span>' : '' ?>
                                    </td>
                                    <td><?= $eq['pj'] ?></td>
                                    <td><?= $eq['pg'] ?></td>
                                    <td><?= $eq['pe'] ?></td>
                                    <td><?= $eq['pp'] ?></td>
                                    <td><?= $eq['gf'] ?></td>
                                    <td><?= $eq['gc'] ?></td>
                                    <td class="<?= $eq['dg'] >= 0 ? 'text-info' : 'text-danger' ?>">
                                        <?= ($eq['dg'] > 0 ? '+' : '') . $eq['dg'] ?>
                                    </td>
                                    <td class="text-primary fw-bold fs-6"><?= $eq['pts'] ?></td>
                                </tr>
                            <?php $pos++; endforeach; if (empty($tabla_B)): ?>
                                <tr>
                                    <td colspan="9" class="text-muted p-4">Serie sin equipos configurados.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="card custom-card mt-5 border-warning border-opacity-25">
        <div class="card-header text-center">
            <span style="color: var(--gold);">🏆 FASE DE ELIMINACIÓN DIRECTA (PLAYOFFS)</span>
        </div>
        <div class="card-body p-4">

            <?php if (!$etapa_grupos_concluida && empty($partidos_llaves)): ?>
                <div class="text-center p-4">
                    <span class="fs-1 text-muted d-block mb-2">🔒</span>
                    <h6 class="text-muted fw-bold">Llaves de Postemporada Bloqueadas</h6>
                    <p class="text-muted small mb-0">
                        Todos los equipos de las Series A y B deben completar sus 4 compromisos para habilitar las Semifinales.
                    </p>
                </div>
            <?php else: ?>
                <div class="row g-4 text-center">
                    <div class="col-md-6 border-end border-secondary border-opacity-25">
                        <h6 class="text-white fw-bold mb-3 text-uppercase small">⚡ Semifinales Cruzadas</h6>

                        <?php if (empty($semifinales_registradas)): ?>
                            <form action="generar_llaves_finales.php" method="POST" class="p-3">
                                <?= lidam_csrf_field() ?>
                                <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">
                                <input type="hidden" name="categoria_id" value="<?= $categoria_actual ?>">
                                <input type="hidden" name="accion" value="crear_semis">

                                <p class="small text-muted mb-3">
                                    El sistema cruzará de forma oficial:<br>
                                    <strong>1ºA vs 2ºB</strong> y <strong>1ºB vs 2ºA</strong>
                                </p>
                                <button type="submit" class="btn btn-gold btn-sm px-4 fw-bold">
                                    ACTIVAR SEMIFINALES
                                </button>
                            </form>
                        <?php else: ?>
                            <div class="d-flex flex-column gap-2">
                                <?php foreach ($semifinales_registradas as $semi): ?>
                                    <div class="p-2 rounded bg-dark small d-flex justify-content-between align-items-center" style="border: 1px solid #333;">
                                        <span class="text-truncate text-start fw-bold" style="width:40%; color: #fff !important;">
                                            <?= e($semi['local_nom']) ?>
                                        </span>
                                        <span class="badge bg-secondary px-2 py-1 fs-6">
                                            <?= $semi['goles_local'] !== null ? (int)$semi['goles_local'] : '-' ?> : <?= $semi['goles_visitante'] !== null ? (int)$semi['goles_visitante'] : '-' ?>
                                        </span>
                                        <span class="text-truncate text-end fw-bold" style="width:40%; color: #fff !important;">
                                            <?= e($semi['visitante_nom']) ?>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="col-md-6">
                        <h6 class="text-white fw-bold mb-3 text-uppercase small">👑 Partidos de Medallas</h6>

                        <?php if (empty($finales_registradas)): ?>
                            <?php
                            $semis_listas = count($semifinales_registradas) === 2;
                            foreach ($semifinales_registradas as $s) {
                                if ($s['estado'] !== 'finalizado') {
                                    $semis_listas = false;
                                }
                            }
                            ?>
                            <form action="generar_llaves_finales.php" method="POST" class="p-3">
                                <?= lidam_csrf_field() ?>
                                <input type="hidden" name="gestion_id" value="<?= $gestion_actual ?>">
                                <input type="hidden" name="categoria_id" value="<?= $categoria_actual ?>">
                                <input type="hidden" name="accion" value="crear_finales">

                                <p class="small text-muted mb-3">
                                    Habilitará la pelea por el <strong>3º Puesto</strong> (perdedores) y la <strong>Gran Final</strong> (ganadores de semis).
                                </p>
                                <button type="submit" class="btn btn-gold btn-sm px-4 fw-bold" <?= !$semis_listas ? 'disabled' : '' ?>>
                                    ARMAR COMBATES FINALES
                                </button>
                            </form>
                        <?php else: ?>
                            <div class="d-flex flex-column gap-2">
                                <?php foreach ($finales_registradas as $fin): ?>
                                    <div class="p-2 rounded bg-dark border border-warning small">
                                        <span class="d-block text-warning font-monospace text-uppercase mb-1" style="font-size:0.65rem; color: var(--gold) !important;">
                                            <?= ($fin['fase'] === 'final_campeon') ? '🥇 Por el Campeonato' : '🥉 Por el 3er Puesto' ?>
                                        </span>
                                        <div class="d-flex justify-content-between align-items-center">
                                            <span class="text-truncate text-start fw-bold" style="width:40%; color: #fff !important;">
                                                <?= e($fin['local_nom']) ?>
                                            </span>
                                            <span class="badge bg-warning text-dark px-2 py-1">
                                                <?= $fin['goles_local'] !== null ? (int)$fin['goles_local'] : '-' ?> : <?= $fin['goles_visitante'] !== null ? (int)$fin['goles_visitante'] : '-' ?>
                                            </span>
                                            <span class="text-truncate text-end fw-bold" style="width:40%; color: #fff !important;">
                                                <?= e($fin['visitante_nom']) ?>
                                            </span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
