<?php
// Campeonato.php — Motor oficial de tablas de posiciones, Walkovers y Copa de Élite

class Campeonato {
    private PDO $db;
    private ?bool $tieneWalkoverFaseFinal = null;

    public function __construct(PDO $pdo) {
        $this->db = $pdo;
    }

    // Verifica de forma segura si partidos_fase_final ya incluye la columna walkover
    public function faseFinalTieneWalkover(): bool {
        if ($this->tieneWalkoverFaseFinal === null) {
            $stmt = $this->db->query("SHOW COLUMNS FROM partidos_fase_final LIKE 'walkover'");
            $this->tieneWalkoverFaseFinal = (bool)$stmt->fetch();
        }
        return $this->tieneWalkoverFaseFinal;
    }

    // OBTENER FIXTURE POR CATEGORÍA Y GESTIÓN
    public function obtenerFixturePorCategoria(int $categoria_id, int $gestion_id): array {
        $sql = "SELECT f.numero_fecha, p.id AS partido_id,
                       el.nombre AS local, ev.nombre AS visitante,
                       p.goles_local, p.goles_visitante, p.estado, p.walkover,
                       p.equipo_local_id, p.equipo_visitante_id
                FROM partidos p
                JOIN fechas f ON p.fecha_id = f.id
                JOIN equipos el ON p.equipo_local_id = el.id
                JOIN equipos ev ON p.equipo_visitante_id = ev.id
                WHERE f.categoria_id = :cat_id AND f.gestion_id = :gest_id
                ORDER BY f.numero_fecha ASC, p.id ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute(['cat_id' => $categoria_id, 'gest_id' => $gestion_id]);
        return $stmt->fetchAll();
    }

    // MOTOR DE LA TABLA DE POSICIONES — ETAPA REGULAR CON REGLA OFICIAL DE W.O. Y DOBLE W.O.
    public function obtenerTablaPosiciones(int $categoria_id, int $gestion_id): array {
        // 1. Obtener equipos inscritos en la categoría y gestión
        $stmt = $this->db->prepare("SELECT id, nombre FROM equipos WHERE categoria_id = :cat_id AND gestion_id = :gest_id ORDER BY nombre ASC");
        $stmt->execute(['cat_id' => $categoria_id, 'gest_id' => $gestion_id]);
        $equipos = $stmt->fetchAll();

        // 2. Obtener partidos finalizados ordenados por fecha
        $sql_partidos = "SELECT p.*, f.numero_fecha
                         FROM partidos p
                         JOIN fechas f ON p.fecha_id = f.id
                         WHERE f.categoria_id = :cat_id AND f.gestion_id = :gest_id AND p.estado = 'finalizado'
                         ORDER BY f.numero_fecha ASC, p.id ASC";
        $stmt_p = $this->db->prepare($sql_partidos);
        $stmt_p->execute(['cat_id' => $categoria_id, 'gest_id' => $gestion_id]);
        $partidos = $stmt_p->fetchAll();

        // 3. Sanciones administrativas acumuladas por equipo en la gestión
        $stmt_s = $this->db->prepare("SELECT equipo_id, SUM(puntos_restados) AS total_restar FROM sanciones WHERE gestion_id = :gest GROUP BY equipo_id");
        $stmt_s->execute(['gest' => $gestion_id]);
        $sanciones_db = $stmt_s->fetchAll(PDO::FETCH_KEY_PAIR);

        $tabla = [];
        foreach ($equipos as $eq) {
            $id = (int)$eq['id'];
            $tabla[$id] = [
                'id'                 => $id,
                'equipo'             => $eq['nombre'],
                'PJ'                 => 0,
                'PG'                 => 0,
                'PE'                 => 0,
                'PP'                 => 0,
                'GF'                 => 0,
                'GC'                 => 0,
                'DG'                 => 0,
                'PTS'                => 0,
                'walkovers_count'    => 0,
                'eliminado'          => false,
                'wo_color'           => 'transparent',
                'wo_text_color'      => '#ffffff',
                'puntos_descontados' => isset($sanciones_db[$id]) ? (int)$sanciones_db[$id] : 0,
            ];
        }

        // 4. Evaluar conteo de Walkovers administrativos por equipo
        foreach ($tabla as $id_eq => &$datos) {
            $historial_wo = [];
            foreach ($partidos as $p) {
                $wo_tipo = !empty($p['walkover']) ? strtolower(trim((string)$p['walkover'])) : 'ninguno';

                if (($wo_tipo === 'local' || $wo_tipo === 'ambos' || $wo_tipo === 'doble') && (int)$p['equipo_local_id'] === $id_eq) {
                    $historial_wo[] = (int)$p['numero_fecha'];
                }
                if (($wo_tipo === 'visitante' || $wo_tipo === 'ambos' || $wo_tipo === 'doble') && (int)$p['equipo_visitante_id'] === $id_eq) {
                    $historial_wo[] = (int)$p['numero_fecha'];
                }
            }

            sort($historial_wo);
            $total_wo = count($historial_wo);
            $datos['walkovers_count'] = $total_wo;

            $tiene_consecutivos = false;
            for ($k = 1; $k < $total_wo; $k++) {
                if (($historial_wo[$k] - $historial_wo[$k - 1]) === 1) {
                    $tiene_consecutivos = true;
                    break;
                }
            }

            if ($total_wo >= 3 || ($total_wo === 2 && $tiene_consecutivos)) {
                $datos['wo_color']      = '#dc3545';
                $datos['wo_text_color'] = '#ffffff';
                $datos['eliminado']     = true;
            } elseif ($total_wo === 2) {
                $datos['wo_color']      = '#ffc107';
                $datos['wo_text_color'] = '#000000';
            } elseif ($total_wo === 1) {
                $datos['wo_color']      = '#198754';
                $datos['wo_text_color'] = '#ffffff';
            }
        }
        unset($datos);

        // 5. Motor estadístico — cómputo reglamentario
        foreach ($partidos as $p) {
            $loc = (int)$p['equipo_local_id'];
            $vis = (int)$p['equipo_visitante_id'];
            if (!isset($tabla[$loc], $tabla[$vis])) {
                continue;
            }

            $wo_tipo = !empty($p['walkover']) ? strtolower(trim((string)$p['walkover'])) : 'ninguno';

            // Regla de Doble Walkover o enfrentamiento entre dos equipos ya eliminados
            if (
                $wo_tipo === 'ambos' ||
                $wo_tipo === 'doble' ||
                ($tabla[$loc]['eliminado'] && $tabla[$vis]['eliminado'])
            ) {
                $tabla[$loc]['PJ']++;
                $tabla[$loc]['PP']++;
                $tabla[$loc]['GC'] += 3;

                $tabla[$vis]['PJ']++;
                $tabla[$vis]['PP']++;
                $tabla[$vis]['GC'] += 3;
                continue;
            }

            // Walkover simple o asignación reglamentaria frente a equipo eliminado
            if ($wo_tipo === 'local') {
                $gl = 0;
                $gv = 3;
            } elseif ($wo_tipo === 'visitante') {
                $gl = 3;
                $gv = 0;
            } elseif ($tabla[$loc]['eliminado'] && !$tabla[$vis]['eliminado']) {
                $gl = 0;
                $gv = 3;
            } elseif (!$tabla[$loc]['eliminado'] && $tabla[$vis]['eliminado']) {
                $gl = 3;
                $gv = 0;
            } else {
                $gl = (int)$p['goles_local'];
                $gv = (int)$p['goles_visitante'];
            }

            $tabla[$loc]['PJ']++;
            $tabla[$loc]['GF'] += $gl;
            $tabla[$loc]['GC'] += $gv;
            if ($gl > $gv) {
                $tabla[$loc]['PG']++;
                $tabla[$loc]['PTS'] += 3;
            } elseif ($gl === $gv) {
                $tabla[$loc]['PE']++;
                $tabla[$loc]['PTS'] += 1;
            } else {
                $tabla[$loc]['PP']++;
            }

            $tabla[$vis]['PJ']++;
            $tabla[$vis]['GF'] += $gv;
            $tabla[$vis]['GC'] += $gl;
            if ($gv > $gl) {
                $tabla[$vis]['PG']++;
                $tabla[$vis]['PTS'] += 3;
            } elseif ($gl === $gv) {
                $tabla[$vis]['PE']++;
                $tabla[$vis]['PTS'] += 1;
            } else {
                $tabla[$vis]['PP']++;
            }
        }

        // 6. Diferencia de goles y descuento por sanciones administrativas
        foreach ($tabla as &$eq) {
            $eq['DG']  = $eq['GF'] - $eq['GC'];
            $eq['PTS'] = $eq['PTS'] - $eq['puntos_descontados'];
        }
        unset($eq);

        // 7. Ordenamiento oficial L.I.D.A.M. (eliminados al fondo; PTS -> DG -> GF -> Nombre)
        uasort($tabla, function (array $a, array $b): int {
            if ($a['eliminado'] !== $b['eliminado']) {
                return $a['eliminado'] ? 1 : -1;
            }
            if ($a['PTS'] !== $b['PTS']) {
                return $b['PTS'] <=> $a['PTS'];
            }
            if ($a['DG'] !== $b['DG']) {
                return $b['DG'] <=> $a['DG'];
            }
            if ($a['GF'] !== $b['GF']) {
                return $b['GF'] <=> $a['GF'];
            }
            return strcmp($a['equipo'], $b['equipo']);
        });

        return $tabla;
    }

    // MOTOR UNIFICADO DE POSICIONES PARA COPA DE ÉLITE (SERIES A y B)
    public function obtenerTablasCopaElite(int $categoria_id, int $gestion_id): array {
        $tabla_A = [];
        $tabla_B = [];

        $sql_m = "SELECT os.equipo_id, os.grupo, e.nombre
                  FROM octavos_series os
                  JOIN equipos e ON os.equipo_id = e.id
                  WHERE os.gestion_id = :gest AND os.categoria_id = :cat
                  ORDER BY os.id ASC";
        $stmt_m = $this->db->prepare($sql_m);
        $stmt_m->execute(['gest' => $gestion_id, 'cat' => $categoria_id]);
        $miembros = $stmt_m->fetchAll();

        foreach ($miembros as $m) {
            $id = (int)$m['equipo_id'];
            $item = [
                'id'     => $id,
                'nombre' => $m['nombre'],
                'pj'     => 0,
                'pg'     => 0,
                'pe'     => 0,
                'pp'     => 0,
                'gf'     => 0,
                'gc'     => 0,
                'dg'     => 0,
                'pts'    => 0,
            ];
            if ($m['grupo'] === 'A') {
                $tabla_A[$id] = $item;
            } elseif ($m['grupo'] === 'B') {
                $tabla_B[$id] = $item;
            }
        }

        $col_wo = $this->faseFinalTieneWalkover() ? 'walkover' : "'ninguno' AS walkover";
        $sql_p = "SELECT equipo_local_id, equipo_visitante_id, goles_local, goles_visitante, {$col_wo}
                  FROM partidos_fase_final
                  WHERE gestion_id = :gest
                    AND categoria_id = :cat
                    AND fase IN ('octavos_interno', 'octavos_interserie')
                    AND estado = 'finalizado'";
        $stmt_p = $this->db->prepare($sql_p);
        $stmt_p->execute(['gest' => $gestion_id, 'cat' => $categoria_id]);

        $aplicarResultado = function (array &$tabla, int $id, int $gf, int $gc, bool $doble_wo): void {
            if (!isset($tabla[$id])) {
                return;
            }
            $tabla[$id]['pj']++;
            if ($doble_wo) {
                $tabla[$id]['pp']++;
                $tabla[$id]['gc'] += 3;
                return;
            }
            $tabla[$id]['gf'] += $gf;
            $tabla[$id]['gc'] += $gc;
            if ($gf > $gc) {
                $tabla[$id]['pg']++;
                $tabla[$id]['pts'] += 3;
            } elseif ($gf === $gc) {
                $tabla[$id]['pe']++;
                $tabla[$id]['pts'] += 1;
            } else {
                $tabla[$id]['pp']++;
            }
        };

        foreach ($stmt_p->fetchAll() as $p) {
            $loc_id = (int)$p['equipo_local_id'];
            $vis_id = (int)$p['equipo_visitante_id'];
            $wo     = !empty($p['walkover']) ? strtolower(trim((string)$p['walkover'])) : 'ninguno';

            $es_doble = ($wo === 'ambos' || $wo === 'doble');
            if ($wo === 'local') {
                $g_loc = 0;
                $g_vis = 3;
            } elseif ($wo === 'visitante') {
                $g_loc = 3;
                $g_vis = 0;
            } else {
                $g_loc = (int)$p['goles_local'];
                $g_vis = (int)$p['goles_visitante'];
            }

            $aplicarResultado($tabla_A, $loc_id, $g_loc, $g_vis, $es_doble);
            $aplicarResultado($tabla_B, $loc_id, $g_loc, $g_vis, $es_doble);
            $aplicarResultado($tabla_A, $vis_id, $g_vis, $g_loc, $es_doble);
            $aplicarResultado($tabla_B, $vis_id, $g_vis, $g_loc, $es_doble);
        }

        foreach ($tabla_A as &$dat) {
            $dat['dg'] = $dat['gf'] - $dat['gc'];
        }
        unset($dat);
        foreach ($tabla_B as &$dat) {
            $dat['dg'] = $dat['gf'] - $dat['gc'];
        }
        unset($dat);

        $ordenar = function (array $a, array $b): int {
            if ($a['pts'] !== $b['pts']) {
                return $b['pts'] <=> $a['pts'];
            }
            if ($a['dg'] !== $b['dg']) {
                return $b['dg'] <=> $a['dg'];
            }
            if ($a['gf'] !== $b['gf']) {
                return $b['gf'] <=> $a['gf'];
            }
            return strcmp($a['nombre'], $b['nombre']);
        };

        uasort($tabla_A, $ordenar);
        uasort($tabla_B, $ordenar);

        return [
            'A'        => $tabla_A,
            'B'        => $tabla_B,
            'miembros' => $miembros,
        ];
    }
}
