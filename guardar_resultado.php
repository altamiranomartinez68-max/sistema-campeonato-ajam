<?php
// guardar_resultado.php — Registro seguro de marcadores y Walkovers (Etapa Regular y Fase Final)
require_once 'security.php';
lidam_require_admin();

require_once 'conexion.php';
require_once 'Campeonato.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit();
}

$categoria_id = (int)($_POST['categoria_id'] ?? 0);
$gestion_id   = (int)($_POST['gestion_id'] ?? 0);
$url_retorno  = ($categoria_id > 0 && $gestion_id > 0)
    ? "index.php?categoria={$categoria_id}&gestion={$gestion_id}"
    : 'index.php';

lidam_verify_csrf($url_retorno);

$es_fase_final = isset($_POST['fase_final']) && $_POST['fase_final'] === '1';
$partido_id    = $es_fase_final ? (int)($_POST['partido_final_id'] ?? 0) : (int)($_POST['partido_id'] ?? 0);
$wo_select     = strtolower(trim((string)($_POST['wo_select'] ?? 'normal')));

if ($partido_id <= 0 || $categoria_id <= 0 || $gestion_id <= 0) {
    $_SESSION['mensaje'] = 'Error: Partido o contexto de torneo inválido.';
    $_SESSION['tipo_alerta'] = 'danger';
    header('Location: ' . $url_retorno);
    exit();
}

if ($wo_select === 'ambos' || $wo_select === 'wo_ambos' || $wo_select === 'doble') {
    $goles_local     = 0;
    $goles_visitante = 0;
    $walkover        = 'ambos';
    $estado          = 'finalizado';
} elseif ($wo_select === 'wo_local' || $wo_select === 'local') {
    $goles_local     = 0;
    $goles_visitante = 3;
    $walkover        = 'local';
    $estado          = 'finalizado';
} elseif ($wo_select === 'wo_visitante' || $wo_select === 'visitante') {
    $goles_local     = 3;
    $goles_visitante = 0;
    $walkover        = 'visitante';
    $estado          = 'finalizado';
} else {
    $goles_local     = max(0, min(99, isset($_POST['gl']) && $_POST['gl'] !== '' ? (int)$_POST['gl'] : 0));
    $goles_visitante = max(0, min(99, isset($_POST['gv']) && $_POST['gv'] !== '' ? (int)$_POST['gv'] : 0));
    $walkover        = 'ninguno';
    $estado          = 'finalizado';
}

try {
    $campeonato = new Campeonato($pdo);

    if ($es_fase_final) {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM partidos_fase_final WHERE id = :id AND gestion_id = :gest AND categoria_id = :cat");
        $chk->execute(['id' => $partido_id, 'gest' => $gestion_id, 'cat' => $categoria_id]);
        if ((int)$chk->fetchColumn() !== 1) {
            $_SESSION['mensaje'] = 'Error: El encuentro de Copa de Élite no corresponde a la categoría o gestión activa.';
            $_SESSION['tipo_alerta'] = 'danger';
            header('Location: ' . $url_retorno);
            exit();
        }

        if ($campeonato->faseFinalTieneWalkover()) {
            $sql = "UPDATE partidos_fase_final
                    SET goles_local = :gl, goles_visitante = :gv, estado = :est, walkover = :wo
                    WHERE id = :id AND gestion_id = :gest AND categoria_id = :cat";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                'gl'   => $goles_local,
                'gv'   => $goles_visitante,
                'est'  => $estado,
                'wo'   => $walkover,
                'id'   => $partido_id,
                'gest' => $gestion_id,
                'cat'  => $categoria_id,
            ]);
        } else {
            if ($walkover === 'ambos') {
                $_SESSION['mensaje'] = 'Para registrar Doble W.O. en Copa de Élite ejecute primero el script migrar_bd_existente.sql (columna walkover en partidos_fase_final).';
                $_SESSION['tipo_alerta'] = 'warning';
                header('Location: ' . $url_retorno);
                exit();
            }
            $sql = "UPDATE partidos_fase_final
                    SET goles_local = :gl, goles_visitante = :gv, estado = :est
                    WHERE id = :id AND gestion_id = :gest AND categoria_id = :cat";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                'gl'   => $goles_local,
                'gv'   => $goles_visitante,
                'est'  => $estado,
                'id'   => $partido_id,
                'gest' => $gestion_id,
                'cat'  => $categoria_id,
            ]);
        }
    } else {
        $chk = $pdo->prepare(
            "SELECT COUNT(*) FROM partidos p
             INNER JOIN fechas f ON p.fecha_id = f.id
             WHERE p.id = :id AND f.gestion_id = :gest AND f.categoria_id = :cat"
        );
        $chk->execute(['id' => $partido_id, 'gest' => $gestion_id, 'cat' => $categoria_id]);
        if ((int)$chk->fetchColumn() !== 1) {
            $_SESSION['mensaje'] = 'Error: El partido no corresponde a la categoría o gestión activa.';
            $_SESSION['tipo_alerta'] = 'danger';
            header('Location: ' . $url_retorno);
            exit();
        }

        $sql = "UPDATE partidos p
                INNER JOIN fechas f ON p.fecha_id = f.id
                SET p.goles_local = :gl, p.goles_visitante = :gv, p.estado = :est, p.walkover = :wo
                WHERE p.id = :id AND f.gestion_id = :gest AND f.categoria_id = :cat";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            'gl'   => $goles_local,
            'gv'   => $goles_visitante,
            'est'  => $estado,
            'wo'   => $walkover,
            'id'   => $partido_id,
            'gest' => $gestion_id,
            'cat'  => $categoria_id,
        ]);
    }

    $_SESSION['mensaje'] = 'Resultado guardado correctamente.';
    $_SESSION['tipo_alerta'] = 'success';
} catch (Exception $e) {
    error_log('[L.I.D.A.M. guardar_resultado] ' . $e->getMessage());
    $_SESSION['mensaje'] = 'No se pudo guardar el resultado. Intente nuevamente.';
    $_SESSION['tipo_alerta'] = 'danger';
}

header('Location: ' . $url_retorno);
exit();
