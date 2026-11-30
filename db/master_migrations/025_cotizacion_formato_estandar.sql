-- =============================================================================
-- Master Migration 025: el formato de cotizacion `estandar` pasa a ser el de
-- todo tenant que no es Gratex ni Ferreteria.
--
-- Ejecutar contra la base MASTER, UNA vez. Se puede correr dos veces sin error
-- (el ALTER repite el mismo default y el UPDATE ya no encuentra filas).
-- Reflejado en db/master_schema.sql (instalaciones nuevas).
--
-- NOTA: el nombre de la master DB cambia por entorno (gratex_master en local,
-- smhynzte_master_gratex en el server). Selecciona la base ANTES de correr esto
-- (en phpMyAdmin basta con entrar a la base; por CLI usa `USE <tu_master>;`).
--
-- PARA QUE: todo tenant sin formato propio cotizaba con `gratex`: el papel y las
-- reglas de Gratex, con su cuenta de banco impresa. `estandar`
-- (src/Utils/Cotizacion/EstandarFormato.php) es un formato neutro: precios sin
-- ITBIS con el ITBIS encima, notas por cotizacion, numero COT-000001 y ningun
-- dato de Gratex. Spec: docs/specs/cotizacion-formato-estandar.md.
--
-- QUE HACE:
--   1) tenants.cotizacion_formato pasa a DEFAULT 'estandar': los tenants nuevos.
--   2) Los tenants `app` que hoy estan en 'gratex', salvo Gratex (id 1), pasan a
--      'estandar'. Hoy son exactamente los ids 5, 9, 17 y 20: el primer SELECT
--      los lista ANTES de cambiarlos y el ultimo muestra como quedo todo.
--      Gratex (id 1), Ferreteria (ferreteria) y los tenants de integracion (sin
--      base ni cotizaciones) no cambian.
--   Es EL INTERRUPTOR: hasta que corre, nada cambia para nadie. Una cotizacion
--   ya guardada conserva su formato (cotizaciones.formato, NULL = gratex).
--
-- ORDEN DE DESPLIEGUE: va al FINAL. Antes: la tenant 042 en las bases de los
-- tenants que cambian (smhynzte_003, _004, _005 y _006), y subir api-gratex y
-- despues fiscalo. Las pestanas abiertas de esos tenants reciben una vez el
-- 409 "Recarga la pagina".
--
-- VOLVER ATRAS (las cotizaciones nuevas vuelven al papel de Gratex; las que ya
-- se crearon como estandar conservan su formato):
--   UPDATE tenants SET cotizacion_formato = 'gratex' WHERE id IN (5, 9, 17, 20);
-- =============================================================================

-- 1) Los tenants nuevos nacen con 'estandar'.
ALTER TABLE tenants ALTER COLUMN cotizacion_formato SET DEFAULT 'estandar';

-- 2) Antes: que tenants van a cambiar (hoy: 5, 9, 17 y 20).
SELECT id, nombre, tipo, db_name, cotizacion_formato
FROM tenants
WHERE tipo = 'app' AND cotizacion_formato = 'gratex' AND id <> 1
ORDER BY id;

-- 3) El interruptor.
UPDATE tenants
   SET cotizacion_formato = 'estandar'
 WHERE tipo = 'app' AND cotizacion_formato = 'gratex' AND id <> 1;

-- 4) Despues: el formato de cada tenant `app` (Gratex = gratex, Ferreteria = ferreteria, el resto = estandar).
SELECT id, nombre, tipo, db_name, cotizacion_formato
FROM tenants
WHERE tipo = 'app'
ORDER BY id;
