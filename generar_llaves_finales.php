<?php
// generar_llaves_finales.php — Generación protegida de Semifinales, 3er Puesto y Gran Final
require_once 'security.php';
lidam_require_admin();

require_once 'conexion.php';
require_once 'Campeonato.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['accion'])) {
    header('Location: gestionar_octavos.php');
    exit();
}

$gestion_id   = (int)($_POST['gestion_id'] ?? 0);
$categoria_id = (int)($_POST['categoria_id'] ?? 0);
$accion       = (string)$_POST['accion'];
$url_retorno  = "gestionar_octavos.php?gestion={$gestion_id}&categoria={$categoria_id}";

lidam_verify_csrf($url_retorno);

if ($gestion_id <= 0 || $categoria_id <= 0) {
    $_SESSION['mensaje'] = 'Error de contexto: Gestión o Categoría no válidas.';
    $_SESSION['tipo_alerta'] = 'danger';
    header('Location: gestionar_octavos.php');
    exit();
}

try {
    $campeonato = new Campeonato($pdo);

    if ($accion === 'crear_semis') {
        // Evitar duplicación si ya existen semifinales registradas
        $chk = $pdo->prepare("SELECT COUNT(*) FROM partidos_fase_final WHERE gestion_id = ? AND categoria_id = ? AND fase = 'semifinal'");
        $chk->execute([$gestion_id, $categoria_id]);
        if ((int)$chk->fetchColumn() > 0) {
            throw new Exception('Las semifinales de esta categoría ya fueron generadas anteriormente.');
        }

        $elite   = $campeonato->obtenerTablasCopaElite($categoria_id, $gestion_id);
        $tabla_A = $elite['A'];
        $tabla_B = $elite['B'];

        $vA = array_keys($tabla_A);
        $vB = array_keys($tabla_B);

        if (count($vA) < 2 || count($vB) < 2) {
            throw new Exception('No hay suficientes equipos clasificados en las series para armar los cruces.');
        }

        $pdo->beginTransaction();
        $stmt_ins = $pdo->prepare(
            "INSERT INTO partidos_fase_final (gestion_id, categoria_id, fase, numero_fecha, equipo_local_id, equipo_visitante_id, estado)
             VALUES (?, ?, 'semifinal', 5, ?, ?, 'programado')"
        );

        // Cruces oficiales: 1ºA vs 2ºB y 1ºB vs 2ºA
        $stmt_ins->execute([$gestion_id, $categoria_id, $vA[0], $vB[1]]);
        $stmt_ins->execute([$gestion_id, $categoria_id, $vB[0], $vA[1]]);
        $pdo->commit();

        $_SESSION['mensaje'] = '¡Semifinales oficiales de la Copa de Élite generadas correctamente (1ºA vs 2ºB y 1ºB vs 2ºA)!';
        $_SESSION['tipo_alerta'] = 'success';
    } elseif ($accion === 'crear_finales') {
        // Evitar duplicación si ya existen finales registradas
        $chk = $pdo->prepare("SELECT COUNT(*) FROM partidos_fase_final WHERE gestion_id = ? AND categoria_id = ? AND fase IN ('final_terceros', 'final_campeon')");
        $chk->execute([$gestion_id, $categoria_id]);
        if ((int)$chk->fetchColumn() > 0) {
            throw new Exception('Los partidos de 3er Puesto y Gran Final ya fueron generados anteriormente.');
        }

        $col_wo = $campeonato->faseFinalTieneWalkover() ? 'walkover' : "'ninguno' AS walkover";
        $stmt = $pdo->prepare(
            "SELECT id, equipo_local_id, equipo_visitante_id, goles_local, goles_visitante, {$col_wo}
             FROM partidos_fase_final
             WHERE gestion_id = ? AND categoria_id = ? AND fase = 'semifinal' AND estado = 'finalizado'
             ORDER BY id ASC"
        );
        $stmt->execute([$gestion_id, $categoria_id]);
        $semis = $stmt->fetchAll();

        if (count($semis) < 2) {
            throw new Exception('Las dos semifinales deben estar jugadas y finalizadas.');
        }

        $ganadores  = [];
        $perdedores = [];
        foreach (array_slice($semis, 0, 2) as $s) {
            $wo = !empty($s['walkover']) ? strtolower(trim((string)$s['walkover'])) : 'ninguno';
            $gl = (int)$s['goles_local'];
            $gv = (int)$s['goles_visitante'];

            if ($wo === 'ambos' || $wo === 'doble') {
                throw new Exception('Una semifinal terminó en Doble W.O. Defina un ganador oficial antes de armar las finales.');
            } elseif ($wo === 'local') {
                $ganadores[]  = (int)$s['equipo_visitante_id'];
                $perdedores[] = (int)$s['equipo_local_id'];
            } elseif ($wo === 'visitante') {
                $ganadores[]  = (int)$s['equipo_local_id'];
                $perdedores[] = (int)$s['equipo_visitante_id'];
            } elseif ($gl === $gv) {
                throw new Exception('Una semifinal terminó empatada. Registre el marcador definitivo de desempate antes de armar las finales.');
            } elseif ($gl > $gv) {
                $ganadores[]  = (int)$s['equipo_local_id'];
                $perdedores[] = (int)$s['equipo_visitante_id'];
            } else {
                $ganadores[]  = (int)$s['equipo_visitante_id'];
                $perdedores[] = (int)$s['equipo_local_id'];
            }
        }

        $pdo->beginTransaction();
        $ins = $pdo->prepare(
            "INSERT INTO partidos_fase_final (gestion_id, categoria_id, fase, numero_fecha, equipo_local_id, equipo_visitante_id, estado)
             VALUES (?, ?, ?, 6, ?, ?, 'programado')"
        );
        $ins->execute([$gestion_id, $categoria_id, 'final_terceros', $perdedores[0], $perdedores[1]]);
        $ins->execute([$gestion_id, $categoria_id, 'final_campeon', $ganadores[0], $ganadores[1]]);
        $pdo->commit();

        $_SESSION['mensaje'] = '¡Partidos de definición por Medallas y la Gran Final publicados!';
        $_SESSION['tipo_alerta'] = 'success';
    } else {
        throw new Exception('Acción solicitada no válida.');
    }
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['mensaje'] = $e->getMessage();
    $_SESSION['tipo_alerta'] = 'danger';
}

header('Location: ' . $url_retorno);
exit();
