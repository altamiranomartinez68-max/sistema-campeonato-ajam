<?php
// imprimir_rol.php
require_once 'security.php';
lidam_start_session();
require_once 'conexion.php';
require_once 'Campeonato.php';

$campeonato = new Campeonato($pdo);

$gestion_id   = isset($_GET['gestion']) ? (int)$_GET['gestion'] : 1;
$categoria_id = isset($_GET['categoria']) ? (int)$_GET['categoria'] : 1;

// Ocultar categorías sin equipos inscritos al público general
if (!lidam_is_admin()) {
    $stmtHasEq = $pdo->prepare("SELECT COUNT(*) FROM equipos WHERE gestion_id = :gest AND categoria_id = :cat");
    $stmtHasEq->execute(['gest' => $gestion_id, 'cat' => $categoria_id]);
    if ((int)$stmtHasEq->fetchColumn() === 0) {
        header("Location: index.php?gestion={$gestion_id}");
        exit();
    }
}

// 1. Obtener nombres de Contexto (Gestión y Categoría)
$stmtG = $pdo->prepare("SELECT anio FROM gestiones WHERE id = :id");
$stmtG->execute(['id' => $gestion_id]);
$gestion_nombre = $stmtG->fetchColumn();
if ($gestion_nombre === false) {
    $gestion_nombre = 'N/A';
}

$stmtC = $pdo->prepare("SELECT nombre FROM categorias WHERE id = :id");
$stmtC->execute(['id' => $categoria_id]);
$categoria_nombre = $stmtC->fetchColumn();
if ($categoria_nombre === false) {
    $categoria_nombre = 'N/A';
}

// 2. Extraer partidos de la ETAPA REGULAR (Incluyendo goles y walkover)
$sql_regular = "SELECT f.numero_fecha, el.nombre AS local, ev.nombre AS visitante,
                       p.estado, p.walkover, p.goles_local, p.goles_visitante
                FROM partidos p
                JOIN fechas f ON p.fecha_id = f.id
                JOIN equipos el ON p.equipo_local_id = el.id
                JOIN equipos ev ON p.equipo_visitante_id = ev.id
                WHERE f.categoria_id = :cat AND f.gestion_id = :gest
                ORDER BY f.numero_fecha ASC, p.id ASC";
$stmt_r = $pdo->prepare($sql_regular);
$stmt_r->execute(['cat' => $categoria_id, 'gest' => $gestion_id]);
$partidos_regular = $stmt_r->fetchAll(PDO::FETCH_GROUP);

// 3. Extraer TODOS los partidos de la COPA DE ÉLITE (Grupos, Interserie, Semifinales y Finales)
$col_wo_elite = $campeonato->faseFinalTieneWalkover() ? 'pff.walkover' : "'ninguno' AS walkover";
$sql_elite = "SELECT pff.numero_fecha, pff.fase, el.nombre AS local, ev.nombre AS visitante,
                     pff.estado, pff.goles_local, pff.goles_visitante, {$col_wo_elite}
              FROM partidos_fase_final pff
              JOIN equipos el ON pff.equipo_local_id = el.id
              JOIN equipos ev ON pff.equipo_visitante_id = ev.id
              WHERE pff.categoria_id = :cat AND pff.gestion_id = :gest
              ORDER BY pff.numero_fecha ASC, pff.id ASC";
$stmt_e = $pdo->prepare($sql_elite);
$stmt_e->execute(['cat' => $categoria_id, 'gest' => $gestion_id]);
$partidos_elite = $stmt_e->fetchAll(PDO::FETCH_GROUP);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ROL Y RESULTADOS DE PARTIDOS - L.I.D.A.M.</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Montserrat', sans-serif; background-color: #fff; color: #000; padding: 20px; }
        .print-header { text-align: center; border-bottom: 3px double #000; padding-bottom: 10px; margin-bottom: 30px; }
        .print-header h1 { font-weight: 700; font-size: 24px; margin: 0; text-transform: uppercase; }
        .print-header p { margin: 5px 0 0 0; font-size: 14px; font-weight: bold; color: #555; }
        .jornada-title { background-color: #f2f2f2; font-weight: 700; font-size: 14px; padding: 6px 10px; text-transform: uppercase; border: 1px solid #000; margin-top: 20px; }
        .table-rol { border-collapse: collapse; width: 100%; margin-bottom: 20px; }
        .table-rol th { background-color: #e6e6e6; border: 1px solid #000; font-size: 11px; text-transform: uppercase; padding: 6px; text-align: center; }
        .table-rol td { border: 1px solid #000; padding: 6px 8px; font-size: 13px; vertical-align: middle; }

        .score-cell { font-weight: bold; text-align: center; width: 6%; background-color: #fafafa; font-size: 14px; }
        .vs-cell { text-align: center; width: 4%; font-size: 11px; color: #777; font-weight: bold; background-color: #fcfcfc; }

        .no-print-zone { background-color: #f8d7da; border: 1px solid #f5c6cb; padding: 15px; border-radius: 8px; margin-bottom: 25px; }
        .page-break { page-break-before: always; }
        .wo-text { font-size: 10px; color: #dc3545; font-weight: bold; display: block; text-align: center; line-height: 1.1; }
        .fase-tag { font-size: 10px; color: #555; font-weight: 700; text-transform: uppercase; display: block; }

        @media print {
            .no-print { display: none !important; }
            body { padding: 0; }
            .jornada-block { page-break-inside: avoid; }
        }
    </style>
</head>
<body>

    <div class="container no-print no-print-zone text-center">
        <h5 class="text-danger fw-bold mb-2">📄 VISTA PREVIA DE IMPRESIÓN CON MARCADORES</h5>
        <p class="text-dark small mb-3">Los partidos finalizados muestran sus goles oficiales. En caso de Doble W.O. se asignará la marca a ambos rivales.</p>
        <button type="button" onclick="window.print();" class="btn btn-dark fw-bold px-4 shadow-sm me-2">🖨️ Mandar a Imprimir Rol</button>
        <a href="index.php?gestion=<?= $gestion_id ?>&categoria=<?= $categoria_id ?>" class="btn btn-outline-secondary fw-bold px-3">Volver al Sistema</a>
    </div>

    <div class="print-header">
        <h1>Liga Deportiva Alto Miraflores (L.I.D.A.M.)</h1>
        <p>ROL DE ENFRENTAMIENTOS Y MARCADORES OFICIALES — GESTIÓN: <?= e($gestion_nombre) ?>
        — CATEGORÍA: <?= e($categoria_nombre) ?></p>
    </div>

    <?php if (!empty($partidos_regular)): ?>
        <h3 class="text-uppercase fw-bold fs-5 mb-2 mt-4 text-decoration-underline" style="letter-spacing: 1px;">I. Etapa Regular (Fase de Clasificación)</h3>

        <?php foreach ($partidos_regular as $num_fecha => $encuentros): ?>
            <div class="jornada-block">
                <div class="jornada-title">Jornada Regular Nº <?= (int)$num_fecha ?></div>
                <table class="table-rol">
                    <thead>
                        <tr>
                            <th style="width: 42%;">Equipo Local</th>
                            <th colspan="3">Resultado</th>
                            <th style="width: 42%;">Equipo Visitante</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($encuentros as $partido):
                            $es_finalizado = ($partido['estado'] === 'finalizado');
                            $g_local = ($es_finalizado && $partido['goles_local'] !== null) ? (int)$partido['goles_local'] : '';
                            $g_vis   = ($es_finalizado && $partido['goles_visitante'] !== null) ? (int)$partido['goles_visitante'] : '';

                            $wo = !empty($partido['walkover']) ? strtolower(trim((string)$partido['walkover'])) : 'ninguno';
                            $wo_local     = ($wo === 'local' || $wo === 'ambos' || $wo === 'doble');
                            $wo_visitante = ($wo === 'visitante' || $wo === 'ambos' || $wo === 'doble');
                        ?>
                            <tr>
                                <td class="text-end pe-3"><?= e($partido['local']) ?></td>
                                <td class="score-cell">
                                    <?= $wo_local ? '<span class="wo-text">W.O.</span>' : $g_local ?>
                                </td>
                                <td class="vs-cell">-</td>
                                <td class="score-cell">
                                    <?= $wo_visitante ? '<span class="wo-text">W.O.</span>' : $g_vis ?>
                                </td>
                                <td class="text-start ps-3"><?= e($partido['visitante']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if (!empty($partidos_elite)): ?>
        <div class="page-break"></div>
        <h3 class="text-uppercase fw-bold fs-5 mb-2 mt-5 text-decoration-underline" style="letter-spacing: 1px; color: #000;">II. Fase Final — Copa de Élite (Series y Playoffs)</h3>

        <?php foreach ($partidos_elite as $num_fecha => $encuentros):
            $num_f = (int)$num_fecha;
            if ($num_f <= 4) {
                $titulo_elite = "Copa Élite — Jornada de Series Nº {$num_f}";
            } elseif ($num_f === 5) {
                $titulo_elite = "Copa Élite — Semifinales Cruzadas";
            } else {
                $titulo_elite = "Copa Élite — Final y 3er Puesto";
            }
        ?>
            <div class="jornada-block">
                <div class="jornada-title" style="background-color: #d1d1d1; border-left: 5px solid #000;"><?= e($titulo_elite) ?></div>
                <table class="table-rol">
                    <thead>
                        <tr>
                            <th style="width: 42%;">Equipo Local</th>
                            <th colspan="3">Resultado</th>
                            <th style="width: 42%;">Equipo Visitante</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($encuentros as $partido):
                            $es_finalizado = ($partido['estado'] === 'finalizado');
                            $g_local = ($es_finalizado && $partido['goles_local'] !== null) ? (int)$partido['goles_local'] : '';
                            $g_vis   = ($es_finalizado && $partido['goles_visitante'] !== null) ? (int)$partido['goles_visitante'] : '';

                            $wo_f   = !empty($partido['walkover']) ? strtolower(trim((string)$partido['walkover'])) : 'ninguno';
                            $wo_l_f = ($wo_f === 'local' || $wo_f === 'ambos' || $wo_f === 'doble');
                            $wo_v_f = ($wo_f === 'visitante' || $wo_f === 'ambos' || $wo_f === 'doble');

                            $sub_fase = '';
                            if ($partido['fase'] === 'octavos_interserie') {
                                $sub_fase = 'Interserie';
                            } elseif ($partido['fase'] === 'final_campeon') {
                                $sub_fase = 'Gran Final';
                            } elseif ($partido['fase'] === 'final_terceros') {
                                $sub_fase = '3er Puesto';
                            }
                        ?>
                            <tr>
                                <td class="text-end pe-3 fw-bold">
                                    <?= e($partido['local']) ?>
                                    <?php if ($sub_fase !== ''): ?>
                                        <span class="fase-tag"><?= e($sub_fase) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="score-cell" style="background-color: #f4f4f4;">
                                    <?= $wo_l_f ? '<span class="wo-text">W.O.</span>' : $g_local ?>
                                </td>
                                <td class="vs-cell">-</td>
                                <td class="score-cell" style="background-color: #f4f4f4;">
                                    <?= $wo_v_f ? '<span class="wo-text">W.O.</span>' : $g_vis ?>
                                </td>
                                <td class="text-start ps-3 fw-bold"><?= e($partido['visitante']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if (empty($partidos_regular) && empty($partidos_elite)): ?>
        <div class="alert alert-warning text-center fw-bold mt-5">No se encontraron encuentros programados para esta categoría y gestión.</div>
    <?php endif; ?>

</body>
</html>
