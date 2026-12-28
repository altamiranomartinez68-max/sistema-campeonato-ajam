-- ============================================================================
-- L.I.D.A.M. — Script de Migración Segura para Base de Datos Existente
-- Compatible con MySQL 8.0 / 8.4 (Aiven Cloud y XAMPP)
-- Ejecutar seleccionando primero la base de datos activa (ej. defaultdb)
-- ============================================================================

SET NAMES utf8mb4;

-- 1. Agregar columna `walkover` a `partidos_fase_final` solo si aún no existe
SET @col_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'partidos_fase_final'
      AND COLUMN_NAME = 'walkover'
);

SET @sql_add_wo := IF(
    @col_exists = 0,
    "ALTER TABLE `partidos_fase_final` ADD COLUMN `walkover` VARCHAR(20) NOT NULL DEFAULT 'ninguno' AFTER `estado`",
    "SELECT 'Columna walkover ya existe en partidos_fase_final' AS estado"
);
PREPARE stmt_wo FROM @sql_add_wo;
EXECUTE stmt_wo;
DEALLOCATE PREPARE stmt_wo;

-- 2. Eliminar registros duplicados antiguos de Copa de Élite (Honores 2025: gestión 1, categoría 3)
--    Solo elimina el lote antiguo (IDs 9..16) si ya existe el lote actualizado (IDs 49..56)
DELETE FROM `octavos_series`
WHERE `id` BETWEEN 9 AND 16
  AND `gestion_id` = 1
  AND `categoria_id` = 3
  AND EXISTS (
      SELECT 1 FROM (
          SELECT `id` FROM `octavos_series`
          WHERE `id` BETWEEN 49 AND 56 AND `gestion_id` = 1 AND `categoria_id` = 3
      ) AS vigente
  );

-- 3. Eliminar partidos duplicados antiguos de Copa de Élite (Honores 2025: gestión 1, categoría 3)
--    Solo elimina el lote antiguo (IDs 2..25) si ya existe el lote actualizado (IDs 74..93)
DELETE FROM `partidos_fase_final`
WHERE `id` BETWEEN 2 AND 25
  AND `gestion_id` = 1
  AND `categoria_id` = 3
  AND EXISTS (
      SELECT 1 FROM (
          SELECT `id` FROM `partidos_fase_final`
          WHERE `id` BETWEEN 74 AND 93 AND `gestion_id` = 1 AND `categoria_id` = 3
      ) AS vigente
  );

-- 4. Verificación final de conteos tras la migración
SELECT 'categorias' AS tabla, COUNT(*) AS total FROM `categorias`
UNION ALL SELECT 'gestiones', COUNT(*) FROM `gestiones`
UNION ALL SELECT 'equipos', COUNT(*) FROM `equipos`
UNION ALL SELECT 'fechas', COUNT(*) FROM `fechas`
UNION ALL SELECT 'partidos', COUNT(*) FROM `partidos`
UNION ALL SELECT 'octavos_series', COUNT(*) FROM `octavos_series`
UNION ALL SELECT 'partidos_fase_final', COUNT(*) FROM `partidos_fase_final`
UNION ALL SELECT 'sanciones', COUNT(*) FROM `sanciones`
UNION ALL SELECT 'usuarios', COUNT(*) FROM `usuarios`;
