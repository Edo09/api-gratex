<?php
/**
 * check_tenant_schema_orden.php — Que db/tenant_schema.sql se pueda aplicar tal
 * cual a una DB vacia, sin tener MySQL a mano.
 *
 * El snapshot NO desactiva FOREIGN_KEY_CHECKS (tools/create_tenant.php lo corre
 * en un solo exec), asi que una FK hacia una tabla que se crea MAS ABAJO hace
 * fallar el alta de un tenant nuevo, y eso solo se descubriria en el server.
 * Este script lo revisa leyendo el texto:
 *
 *   - Cada REFERENCES apunta a una tabla creada ANTES (o a la misma tabla).
 *   - Ninguna tabla se crea dos veces.
 *   - La cabecera dice el rango 012..NNN, con NNN la migracion mas alta de
 *     db/migrations/ (una migracion nueva sin reflejar en el snapshot falla).
 *   - El bloque de cotizaciones trae el estado final de la migracion 026 y el
 *     de conduces el de la 031 (columnas, nulabilidad, indices y FKs con los
 *     mismos nombres, y la fila de conduce_secuencia).
 *   - La 026 y la 031 nombran esos mismos indices y FKs, cada PREPARE tiene su
 *     EXECUTE y su DEALLOCATE PREPARE, y su SQL dinamico, armado con tipos de
 *     ejemplo, es un ALTER/CREATE (o la fila de la secuencia) con parentesis y
 *     comillas balanceados.
 *   - La 031 sigue la regla de phpMyAdmin (db/migrations/README.md, ver 028):
 *     la primera sentencia es SET @db := DATABASE(), la segunda es la guardia
 *     (#1049 sin base de empresa seleccionada), toda consulta a
 *     information_schema filtra por @db, el unico SELECT de nivel superior es
 *     el ultimo, y sus tres tablas armadas son las del snapshot elemento por
 *     elemento. El verificador de migraciones tiene su fila (y las de la 029 de
 *     precios, que deja products.precio .. precio_4 en DECIMAL(18,4), y la
 *     030 del POS, que deja seis tablas y cuatro columnas de facturas). El del
 *     master tiene la de la 012 (POS: dos columnas y dos tablas).
 *
 * No reemplaza aplicar el snapshot, la 026 y la 031 a una DB de verdad; solo
 * atrapa en local lo que mas facil se rompe al mover bloques o al escribir SQL
 * dinamico.
 *
 * Uso:
 *   php tools/check_tenant_schema_orden.php            (sale con 1 si algo falla)
 *   php tools/check_tenant_schema_orden.php --mostrar  (ademas imprime el SQL dinamico de la 026 y la 031)
 */

$raiz = dirname(__DIR__);
$rutaSnapshot = $raiz . '/db/tenant_schema.sql';
$rutaMigracion = $raiz . '/db/migrations/026_cotizaciones_formatos.sql';
$rutaMigracion031 = $raiz . '/db/migrations/031_conduces.sql';
$rutaVerificador = $raiz . '/tools/verificar_migraciones_tenant.sql';
$rutaVerificadorMaster = $raiz . '/tools/verificar_migraciones_master.sql';

$fallos = 0;
$total = 0;
$chk = function (string $desc, bool $ok) use (&$fallos, &$total) {
    $total++;
    if (!$ok) {
        $fallos++;
    }
    printf("  [%s] %s\n", $ok ? 'OK  ' : 'FALLO', $desc);
};

/**
 * Quita los comentarios de linea completa (-- ...), para que un REFERENCES o un
 * nombre citado en un comentario no cuente. El snapshot no tiene "--" despues
 * de codigo en la misma linea ni comentarios de bloque.
 */
function sinComentarios(string $sql): string
{
    $sql = str_replace("\r\n", "\n", $sql);
    return (string) preg_replace('/^[ \t]*--.*$/m', '', $sql);
}

/**
 * Parte el cuerpo de un CREATE TABLE en sus elementos (columnas, KEY,
 * CONSTRAINT...) por las comas de nivel 0: las de DECIMAL(18,2) o las de un
 * COMMENT '...' no cortan. Cada elemento sale con espacios colapsados.
 * @return string[]
 */
function elementos(string $cuerpo): array
{
    $partes = [];
    $actual = '';
    $nivel = 0;
    $enComilla = false;
    $largo = strlen($cuerpo);
    for ($i = 0; $i < $largo; $i++) {
        $c = $cuerpo[$i];
        if ($enComilla) {
            $actual .= $c;
            if ($c === "'") {
                // '' dentro de un literal es una comilla escapada, no el cierre.
                if ($i + 1 < $largo && $cuerpo[$i + 1] === "'") {
                    $actual .= "'";
                    $i++;
                } else {
                    $enComilla = false;
                }
            }
            continue;
        }
        if ($c === "'") {
            $enComilla = true;
        } elseif ($c === '(') {
            $nivel++;
        } elseif ($c === ')') {
            $nivel--;
        } elseif ($c === ',' && $nivel === 0) {
            $partes[] = $actual;
            $actual = '';
            continue;
        }
        $actual .= $c;
    }
    $partes[] = $actual;
    $limpias = [];
    foreach ($partes as $p) {
        $p = trim((string) preg_replace('/\s+/', ' ', str_replace('`', '', $p)));
        if ($p !== '') {
            $limpias[] = $p;
        }
    }
    return $limpias;
}

/**
 * Tablas del snapshot en el orden en que se crean.
 * @return array<int,array{nombre:string, elementos:string[]}>
 */
function tablas(string $sql): array
{
    preg_match_all(
        '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\((.*?)\)\s*ENGINE\s*=/is',
        $sql,
        $m,
        PREG_SET_ORDER
    );
    $out = [];
    foreach ($m as $t) {
        $out[] = ['nombre' => strtolower($t[1]), 'elementos' => elementos($t[2])];
    }
    return $out;
}

/** Definicion de una columna sin su nombre ("VARCHAR(100) NULL ..."), o null si no esta. */
function definicion(array $elementos, string $columna): ?string
{
    foreach ($elementos as $e) {
        $primera = strtolower(strtok($e, ' '));
        if ($primera === strtolower($columna)) {
            return trim(substr($e, strlen($columna)));
        }
    }
    return null;
}

/** El elemento (KEY, CONSTRAINT...) esta, comparando sin mayusculas ni espacios de mas. */
function tieneElemento(array $elementos, string $esperado): bool
{
    $esperado = strtoupper((string) preg_replace('/\s+/', ' ', trim($esperado)));
    foreach ($elementos as $e) {
        if (strtoupper($e) === $esperado) {
            return true;
        }
    }
    return false;
}

/**
 * El SQL dinamico de una migracion, armado con valores de ejemplo: cada
 * SET @sql_x := IF(@guarda = N, <expresion>, 'DO 0'); se expande juntando los
 * literales '...' ('' = comilla escapada) y las @variables de $ejemplo. Sin
 * MySQL no se puede preparar, pero si leer lo que se prepararia.
 * @return array<int,array{variable:string, guarda:string, valor:string, sql:string, desconocida:?string}>
 */
function armarDinamicos(string $mig, array $ejemplo): array
{
    preg_match_all("/SET\s+(@sql_\w+)\s*:=\s*IF\((@\w+)\s*=\s*([01]),(.*?),\s*'DO 0'\);/s", $mig, $dinamicos, PREG_SET_ORDER);
    $out = [];
    foreach ($dinamicos as [, $variable, $guarda, $valor, $expresion]) {
        preg_match_all("/'((?:[^']|'')*)'|(@\w+)/", $expresion, $tokens, PREG_SET_ORDER);
        $sql = '';
        $desconocida = null;
        foreach ($tokens as $tok) {
            if (isset($tok[2]) && $tok[2] !== '') {
                $desconocida = isset($ejemplo[$tok[2]]) ? $desconocida : $tok[2];
                $sql .= $ejemplo[$tok[2]] ?? '';
            } else {
                $sql .= str_replace("''", "'", $tok[1]);
            }
        }
        $out[] = ['variable' => $variable, 'guarda' => $guarda, 'valor' => $valor, 'sql' => $sql, 'desconocida' => $desconocida];
    }
    return $out;
}

/** Comillas pares y parentesis balanceados (los de dentro de un literal no cuentan). */
function balanceado(string $sql): bool
{
    $sinLiterales = (string) preg_replace("/'(?:[^']|'')*'/", "''", $sql);
    return substr_count($sql, "'") % 2 === 0
        && substr_count($sinLiterales, '(') === substr_count($sinLiterales, ')');
}

/**
 * Sentencias de nivel superior de un SQL ya sin comentarios: corta en cada ';'
 * de fin de linea (un ';' dentro de un COMMENT no termina la linea).
 * @return string[]
 */
function sentencias(string $sql): array
{
    return array_values(array_filter(
        array_map('trim', preg_split('/;\s*\n/', $sql)),
        fn($s) => $s !== ''
    ));
}

if (!is_file($rutaSnapshot)) {
    fwrite(STDERR, "No existe {$rutaSnapshot}\n");
    exit(1);
}
$crudo = (string) file_get_contents($rutaSnapshot);
$sql = sinComentarios($crudo);
$lista = tablas($sql);

echo "== Orden de creacion (cada FK apunta a una tabla creada antes) ==\n";
$posicion = [];
foreach ($lista as $i => $t) {
    // Si se repite, se queda la primera: es la que vale al aplicar el snapshot.
    if (!isset($posicion[$t['nombre']])) {
        $posicion[$t['nombre']] = $i;
    }
}
$fksVistas = 0;
foreach ($lista as $i => $t) {
    foreach ($t['elementos'] as $e) {
        if (!preg_match('/^(?:CONSTRAINT\s+(\w+)\s+)?FOREIGN\s+KEY\s*\([^)]*\)\s*REFERENCES\s+(\w+)/i', $e, $fk)) {
            continue;
        }
        $fksVistas++;
        $nombreFk = $fk[1] !== '' ? $fk[1] : '(sin nombre)';
        $destino = strtolower($fk[2]);
        $ok = $destino === $t['nombre'] || (isset($posicion[$destino]) && $posicion[$destino] < $i);
        $chk(
            "FK {$nombreFk}: {$t['nombre']} -> {$destino}"
                . ($ok ? '' : (isset($posicion[$destino]) ? ' (se crea DESPUES)' : ' (no se crea en el snapshot)')),
            $ok
        );
    }
}
// Un REFERENCES fuera de un CREATE TABLE (ej. un ALTER TABLE ... ADD CONSTRAINT)
// no lo revisa este script: avisar en vez de darlo por bueno.
$chk(
    'todo REFERENCES esta dentro de un CREATE TABLE',
    preg_match_all('/\bREFERENCES\s+`?\w+`?\s*\(/i', $sql) === $fksVistas
);

echo "\n== Tablas unicas ==\n";
$conteo = array_count_values(array_column($lista, 'nombre'));
$repetidas = array_keys(array_filter($conteo, fn($n) => $n > 1));
$chk('ninguna tabla se crea dos veces' . ($repetidas ? ' (repetidas: ' . implode(', ', $repetidas) . ')' : ''), $repetidas === []);

echo "\n== Cotizaciones y conduces: estado final de las migraciones 026 y 031 ==\n";
// La cabecera dice hasta que migracion incluye el snapshot: la ultima de
// db/migrations/ (antes estaba fija en 028 y fallaba con cada migracion nueva).
$ultimaMigracion = max(array_map(
    static fn($f) => (int) basename($f),
    glob(__DIR__ . '/../db/migrations/[0-9][0-9][0-9]_*.sql') ?: ['0']
));
$rangoEsperado = sprintf('012..%03d', $ultimaMigracion);
$chk("cabecera: rango de migraciones $rangoEsperado", str_contains($crudo, $rangoEsperado));

$porNombre = [];
foreach ($lista as $t) {
    $porNombre[$t['nombre']] ??= $t['elementos'];
}
// Tipo + nulabilidad que debe quedar en cada columna (despues de colapsar espacios).
$columnas = [
    'cotizaciones' => [
        'client_name' => '/^VARCHAR\(100\) NULL\b/i',
        'user_id'     => '/^INT\(11\) NULL\b/i',
        'updated_at'  => '/^DATETIME NULL\b/i',
        'formato'     => '/^VARCHAR\(40\) NULL\b/i',
        'numero'      => '/^INT UNSIGNED NULL\b/i',
        'subtotal'    => '/^DECIMAL\(18,2\) NULL\b/i',
        'itbis'       => '/^DECIMAL\(18,2\) NULL\b/i',
    ],
    'cotizacion_items' => [
        'product_id'              => '/^INT\(11\) NULL\b/i',
        'unidad_medida'           => '/^VARCHAR\(10\) NULL\b/i',
        'indicador_facturacion'   => '/^TINYINT NULL\b/i',
        'indicador_bien_servicio' => '/^TINYINT NULL\b/i',
        'itbis_amount'            => '/^DECIMAL\(18,2\) NULL\b/i',
    ],
    'cotizacion_ajustes' => [
        'id'            => '/^INT\(11\) NOT NULL AUTO_INCREMENT\b/i',
        'cotizacion_id' => '/^INT\(11\) NOT NULL\b/i',
        'concepto'      => '/^VARCHAR\(30\) NOT NULL\b/i',
        'monto'         => '/^DECIMAL\(18,2\) NOT NULL DEFAULT 0\.00\b/i',
    ],
    // 045: cargos y abonos de la factura simple (misma forma que cotizacion_ajustes).
    'factura_ajustes' => [
        'id'         => '/^INT\(11\) NOT NULL AUTO_INCREMENT\b/i',
        'factura_id' => '/^INT\(11\) NOT NULL\b/i',
        'concepto'   => '/^VARCHAR\(30\) NOT NULL\b/i',
        'monto'      => '/^DECIMAL\(18,2\) NOT NULL DEFAULT 0\.00\b/i',
    ],
    // 031: conduces de mercancia. Nada se borra (activo = 0); cotizacion_id y
    // product_id llevan el tipo de una DB del repo (la 031 lo copia del id).
    'conduces' => [
        'numero'        => '/^INT UNSIGNED NOT NULL\b/i',
        'code'          => '/^VARCHAR\(20\) NOT NULL\b/i',
        'date'          => '/^DATETIME NOT NULL\b/i',
        'cotizacion_id' => '/^INT\(11\) NULL\b/i',
        'client_id'     => '/^INT\(11\) NULL\b/i',
        'user_id'       => '/^INT\(11\) NULL\b/i',
        'client_name'   => '/^VARCHAR\(100\) NULL\b/i',
        'activo'        => '/^TINYINT\(1\) NOT NULL DEFAULT 1\b/i',
    ],
    'conduce_items' => [
        'conduce_id'    => '/^INT\(11\) NOT NULL\b/i',
        'product_id'    => '/^INT\(11\) NULL\b/i',
        'description'   => '/^TEXT NOT NULL\b/i',
        'quantity'      => '/^DECIMAL\(12,3\) NOT NULL DEFAULT 1\.000\b/i',
        'unidad_medida' => "/^VARCHAR\(10\) NOT NULL DEFAULT '43'/i",
        'amount'        => '/^DECIMAL\(18,4\) NOT NULL DEFAULT 0\.0000\b/i',
        'activo'        => '/^TINYINT\(1\) NOT NULL DEFAULT 1\b/i',
    ],
    'conduce_secuencia' => [
        'id'     => '/^TINYINT NOT NULL\b/i',
        'ultimo' => '/^INT UNSIGNED NOT NULL DEFAULT 0\b/i',
    ],
    // 046: cuentas por cobrar y por pagar (una cuenta por documento) y la condicion de pago.
    'cuentas_config' => [
        'id'             => '/^TINYINT UNSIGNED NOT NULL\b/i',
        'fecha_arranque' => '/^DATE NOT NULL\b/i',
        'user_id'        => '/^INT\(11\) NULL\b/i',
        'updated_at'     => '/^DATETIME NOT NULL\b/i',
    ],
    'cuentas' => [
        'id'                => '/^INT\(11\) NOT NULL AUTO_INCREMENT\b/i',
        'tipo'              => "/^ENUM\('cobrar','pagar'\) NOT NULL\b/i",
        'origen'            => "/^ENUM\('factura','gasto','recibido','saldo'\) NOT NULL\b/i",
        'factura_id'        => '/^INT\(11\) NULL\b/i',
        'gasto_id'          => '/^INT\(11\) NULL\b/i',
        'recibido_id'       => '/^INT\(11\) NULL\b/i',
        'clave_compra'      => '/^VARCHAR\(40\) NULL\b/i',
        'client_id'         => '/^INT\(11\) NULL\b/i',
        'tercero_nombre'    => '/^VARCHAR\(255\) NOT NULL\b/i',
        'tercero_rnc'       => '/^VARCHAR\(20\) NULL\b/i',
        'documento'         => '/^VARCHAR\(40\) NOT NULL\b/i',
        'tipo_documento'    => '/^VARCHAR\(10\) NOT NULL\b/i',
        'fecha'             => '/^DATE NOT NULL\b/i',
        'fecha_vencimiento' => '/^DATE NOT NULL\b/i',
        'monto'             => '/^DECIMAL\(18,2\) NOT NULL\b/i',
        'abonado'           => '/^DECIMAL\(18,2\) NOT NULL DEFAULT 0\.00\b/i',
        'aviso'             => '/^VARCHAR\(255\) NULL\b/i',
        'anulada_at'        => '/^DATETIME NULL\b/i',
        'anulada_motivo'    => '/^VARCHAR\(255\) NULL\b/i',
        'idempotency_key'   => '/^CHAR\(36\) NULL\b/i',
        'user_id'           => '/^INT\(11\) NULL\b/i',
        'created_at'        => '/^DATETIME NOT NULL\b/i',
        'updated_at'        => '/^DATETIME NOT NULL\b/i',
    ],
    'cuenta_abonos' => [
        'id'               => '/^INT\(11\) NOT NULL AUTO_INCREMENT\b/i',
        'cuenta_id'        => '/^INT\(11\) NOT NULL\b/i',
        'monto'            => '/^DECIMAL\(18,2\) NOT NULL\b/i',
        'fecha'            => '/^DATE NOT NULL\b/i',
        'metodo'           => "/^ENUM\('efectivo','transferencia','cheque','tarjeta','retencion','nota_credito'\) NOT NULL\b/i",
        'observaciones'    => '/^VARCHAR\(255\) NULL\b/i',
        'automatico'       => '/^TINYINT\(1\) NOT NULL DEFAULT 0\b/i',
        'nota_ref'         => '/^VARCHAR\(40\) NULL\b/i',
        'nota_ncf'         => '/^VARCHAR\(19\) NULL\b/i',
        'idempotency_key'  => '/^CHAR\(36\) NULL\b/i',
        'anulado_at'       => '/^DATETIME NULL\b/i',
        'motivo_anulacion' => '/^VARCHAR\(255\) NULL\b/i',
        'anulado_por'      => '/^INT\(11\) NULL\b/i',
        'user_id'          => '/^INT\(11\) NULL\b/i',
        'created_at'       => '/^DATETIME NOT NULL\b/i',
    ],
    'gastos' => [
        'tipo_pago'         => '/^TINYINT NOT NULL DEFAULT 1\b/i',
        'fecha_limite_pago' => '/^DATE NULL\b/i',
    ],
    'ecf_recibidos' => [
        'tipo_pago'         => '/^TINYINT NULL\b/i',
        'fecha_limite_pago' => '/^DATE NULL\b/i',
        'ncf_modificado'    => '/^VARCHAR\(19\) NULL\b/i',
        'monto_neto'        => '/^DECIMAL\(18,2\) NULL\b/i',
    ],
];
foreach ($columnas as $tabla => $cols) {
    $chk("tabla {$tabla} existe", isset($porNombre[$tabla]));
    foreach ($cols as $col => $patron) {
        $def = definicion($porNombre[$tabla] ?? [], $col);
        $chk("{$tabla}.{$col}" . ($def === null ? ' (falta)' : " = {$def}"), $def !== null && preg_match($patron, $def) === 1);
    }
}
$indices = [
    'cotizaciones' => [
        'UNIQUE KEY uk_cotizaciones_numero (numero)',
    ],
    'cotizacion_items' => [
        'KEY idx_cotizacion_items_product (product_id)',
        'CONSTRAINT cotizacion_items_ibfk_1 FOREIGN KEY (cotizacion_id) REFERENCES cotizaciones (id) ON DELETE CASCADE',
        'CONSTRAINT cotizacion_items_product_fk FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL',
    ],
    'cotizacion_ajustes' => [
        'UNIQUE KEY uk_cotizacion_ajuste (cotizacion_id, concepto)',
        'CONSTRAINT cotizacion_ajustes_cot_fk FOREIGN KEY (cotizacion_id) REFERENCES cotizaciones (id) ON DELETE CASCADE',
    ],
    'factura_ajustes' => [
        'UNIQUE KEY uk_factura_ajuste (factura_id, concepto)',
        'CONSTRAINT factura_ajustes_factura_fk FOREIGN KEY (factura_id) REFERENCES facturas (id) ON DELETE CASCADE',
    ],
    'conduces' => [
        'UNIQUE KEY uk_conduces_numero (numero)',
        'KEY idx_conduces_cotizacion (cotizacion_id)',
        'KEY idx_conduces_date (date)',
        'KEY idx_conduces_activo (activo)',
        'CONSTRAINT conduces_cotizacion_fk FOREIGN KEY (cotizacion_id) REFERENCES cotizaciones (id) ON DELETE SET NULL',
    ],
    'conduce_items' => [
        'KEY idx_conduce_items_conduce (conduce_id, activo)',
        'KEY idx_conduce_items_product (product_id)',
        'CONSTRAINT conduce_items_conduce_fk FOREIGN KEY (conduce_id) REFERENCES conduces (id) ON DELETE RESTRICT',
        'CONSTRAINT conduce_items_product_fk FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE SET NULL',
    ],
    // Una sola fila (id = 1): el INSERT IGNORE de la siembra depende de esta PK.
    'conduce_secuencia' => [
        'PRIMARY KEY (id)',
    ],
    'cuentas_config' => [
        'PRIMARY KEY (id)',
    ],
    'cuentas' => [
        'UNIQUE KEY uk_cuentas_factura (factura_id)',
        'UNIQUE KEY uk_cuentas_gasto (gasto_id)',
        'UNIQUE KEY uk_cuentas_recibido (recibido_id)',
        'UNIQUE KEY uk_cuentas_clave (clave_compra)',
        'UNIQUE KEY uk_cuentas_idem (idempotency_key)',
        'KEY idx_cuentas_lista (tipo, anulada_at, fecha_vencimiento)',
        'KEY idx_cuentas_client (client_id)',
        'CONSTRAINT cuentas_factura_fk FOREIGN KEY (factura_id) REFERENCES facturas (id) ON DELETE SET NULL',
        'CONSTRAINT cuentas_gasto_fk FOREIGN KEY (gasto_id) REFERENCES gastos (id) ON DELETE SET NULL',
        'CONSTRAINT cuentas_recibido_fk FOREIGN KEY (recibido_id) REFERENCES ecf_recibidos (id) ON DELETE SET NULL',
        'CONSTRAINT cuentas_client_fk FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE SET NULL',
    ],
    'cuenta_abonos' => [
        'UNIQUE KEY uk_abono_idem (idempotency_key)',
        'UNIQUE KEY uk_abono_nota (nota_ref)',
        'KEY idx_abono_cuenta (cuenta_id, anulado_at)',
        'CONSTRAINT abono_cuenta_fk FOREIGN KEY (cuenta_id) REFERENCES cuentas (id)',
    ],
];
foreach ($indices as $tabla => $lst) {
    foreach ($lst as $esperado) {
        $chk("{$tabla}: {$esperado}", tieneElemento($porNombre[$tabla] ?? [], $esperado));
    }
}
// La fila de la secuencia, como la siembra la 031 (conduceModel tambien la
// asegura con INSERT IGNORE, pero un tenant nuevo debe nacer igual a uno migrado).
$chk('conduce_secuencia: el snapshot siembra la fila (1, 0) con INSERT IGNORE',
    preg_match('/^INSERT IGNORE INTO conduce_secuencia \(id, ultimo\) VALUES \(1, 0\);$/m', $sql) === 1);

echo "\n== Migracion 026 ==\n";
$hayMigracion = is_file($rutaMigracion);
$chk('existe db/migrations/026_cotizaciones_formatos.sql', $hayMigracion);
$mig = $hayMigracion ? sinComentarios((string) file_get_contents($rutaMigracion)) : '';
// Mismos nombres que el snapshot: si difieren, un tenant nuevo y uno migrado
// quedan con indices distintos y la proxima migracion no sabe cual buscar.
foreach (['uk_cotizaciones_numero', 'idx_cotizacion_items_product', 'cotizacion_items_product_fk',
          'uk_cotizacion_ajuste', 'cotizacion_ajustes_cot_fk', 'cotizacion_ajustes'] as $nombre) {
    $chk("026 nombra {$nombre}", $mig !== '' && preg_match('/\b' . $nombre . '\b/', $mig) === 1);
}
preg_match_all('/^\s*PREPARE\s+(\w+)\s+FROM\s+(@\w+)\s*;/mi', $mig, $prep);
preg_match_all('/^\s*EXECUTE\s+(\w+)\s*;/mi', $mig, $exec);
preg_match_all('/^\s*DEALLOCATE\s+PREPARE\s+(\w+)\s*;/mi', $mig, $deal);
$chk('026: cada PREPARE tiene su EXECUTE y su DEALLOCATE (' . count($prep[1]) . ' sentencias)',
    $prep[1] !== [] && $prep[1] === $exec[1] && $prep[1] === $deal[1]);
$chk('026: ningun nombre de sentencia preparada se repite', count($prep[1]) === count(array_unique($prep[1])));

// Sin MySQL no se puede preparar el SQL dinamico, pero si armarlo: cada
// SET @sql_x := IF(cond, <sql>, 'DO 0') se expande con tipos de ejemplo (los
// que daria una DB creada desde el repo) y se revisa que sea un ALTER/CREATE
// de las tablas de cotizaciones con parentesis y comillas balanceados. Para
// leerlo entero: php tools/check_tenant_schema_orden.php --mostrar
$mostrar = in_array('--mostrar', $argv, true);
$ejemplo = [
    '@tipo_product_id' => 'int(11)',
    '@tipo_cot_id'     => 'int(11)',
    '@cn_definicion'   => 'varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
];
$dinamicos = armarDinamicos($mig, $ejemplo);
$chk('026: cada @sql_* se prepara una vez (' . count($dinamicos) . ' sentencias dinamicas)',
    $dinamicos !== [] && array_column($dinamicos, 'variable') === $prep[2]);
foreach ($dinamicos as $d) {
    $ok = $d['desconocida'] === null
        && preg_match('/^(ALTER TABLE (cotizaciones|cotizacion_items) |CREATE TABLE IF NOT EXISTS cotizacion_ajustes \()/', $d['sql']) === 1
        && balanceado($d['sql']);
    $chk("026: {$d['variable']} arma un DDL valido" . ($d['desconocida'] !== null ? " (variable sin ejemplo: {$d['desconocida']})" : ''), $ok);
    if ($mostrar) {
        echo "         {$d['sql']}\n";
    }
}

echo "\n== Migracion 031 ==\n";
$hay031 = is_file($rutaMigracion031);
$chk('existe db/migrations/031_conduces.sql', $hay031);
$mig031 = $hay031 ? sinComentarios((string) file_get_contents($rutaMigracion031)) : '';
// La misma migracion en una sola linea, para buscar sentencias sin depender del sangrado.
$plano031 = (string) preg_replace('/\s+/', ' ', $mig031);
foreach (['uk_conduces_numero', 'idx_conduces_cotizacion', 'idx_conduces_date', 'idx_conduces_activo',
          'conduces_cotizacion_fk', 'idx_conduce_items_conduce', 'idx_conduce_items_product',
          'conduce_items_conduce_fk', 'conduce_items_product_fk', 'conduce_secuencia'] as $nombre) {
    $chk("031 nombra {$nombre}", $mig031 !== '' && preg_match('/\b' . $nombre . '\b/', $mig031) === 1);
}

// Regla de phpMyAdmin (db/migrations/README.md; la 028 la revisa en
// check_estado_dgii_ancho.php): despues de un SELECT sobre information_schema,
// phpMyAdmin cambia la base actual, asi que la base se fija en @db en la
// PRIMERA sentencia, todo se nombra con ella y el unico SELECT de nivel
// superior es el resultado final. REFERENTIAL_CONSTRAINTS no tiene
// TABLE_SCHEMA: ahi el filtro es CONSTRAINT_SCHEMA = @db.
$sent031 = sentencias($mig031);
$chk('031: la primera sentencia fija la base en @db', ($sent031[0] ?? '') === 'SET @db := DATABASE()');
// Desde la 029/030 (y la master 012) la segunda sentencia es la guardia: falla
// con #1049 si no hay base de empresa seleccionada (NULL o una de sistema) y con
// #1146 si la base no tiene cotizaciones, ANTES de crear nada. Aqui se fija con
// su PREPARE/EXECUTE/DEALLOCATE, que son las sentencias 3, 4 y 5.
$guardia031 = "SET @guardia := IF(@db IS NULL OR @db IN ('information_schema', 'mysql', 'performance_schema', 'sys'), "
    . "'DO (SELECT 1 FROM `ALTO_elige_la_base_de_la_empresa_en_el_panel`.`x` LIMIT 1)', "
    . "CONCAT('DO (SELECT 1 FROM `', @db, '`.cotizaciones LIMIT 1)'))";
$chk('031: la segunda sentencia es la guardia (#1049 sin base de empresa, #1146 sin cotizaciones) y su PREPARE/EXECUTE/DEALLOCATE van enseguida',
    preg_replace('/\s+/', ' ', $sent031[1] ?? '') === $guardia031
    && array_slice($sent031, 2, 3) === ['PREPARE s_guardia FROM @guardia', 'EXECUTE s_guardia', 'DEALLOCATE PREPARE s_guardia']);
$chk('031: DATABASE() aparece una sola vez', substr_count($mig031, 'DATABASE()') === 1);
$usosIs = preg_match_all('/\binformation_schema\./i', $mig031);
$filtrosDb = preg_match_all('/\b(?:TABLE|CONSTRAINT)_SCHEMA = @db\b/', $mig031);
$chk("031: cada consulta a information_schema filtra por @db ({$usosIs} consultas, {$filtrosDb} filtros)",
    $usosIs > 0 && $usosIs === $filtrosDb);
$selects031 = array_keys(array_filter($sent031, fn($s) => stripos($s, 'SELECT') === 0));
$chk('031: el unico SELECT de nivel superior es la ultima sentencia',
    $sent031 !== [] && $selects031 === [count($sent031) - 1]);
$final031 = $sent031 !== [] ? $sent031[count($sent031) - 1] : '';
$chk('031: el resultado muestra la base, la regla ON DELETE de cada FK y todo_ok',
    str_contains($final031, '@db AS base')
    && substr_count($final031, 'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS') === 3
    && str_contains($final031, 'AS todo_ok'));

// Lo que la 031 averigua antes de crear: el tipo de los dos id (se copia a las
// FK) y que cotizaciones y products sean InnoDB. O se crean las tres tablas o
// ninguna: cada guarda pide que falte la tabla, los dos motores y los dos tipos.
$chk('031: copia el tipo de cotizaciones.id y de products.id',
    str_contains($plano031, "SET @tipo_cot_id := ( SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'cotizaciones' AND COLUMN_NAME = 'id' );")
    && str_contains($plano031, "SET @tipo_product_id := ( SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'products' AND COLUMN_NAME = 'id' );"));
$chk('031: cuenta cotizaciones y products con ENGINE = InnoDB',
    str_contains($plano031, "SET @motores_innodb := ( SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = @db AND TABLE_NAME IN ('cotizaciones', 'products') AND ENGINE = 'InnoDB' );"));
foreach (['conduces', 'conduce_items', 'conduce_secuencia'] as $tabla) {
    $chk("031: @crear_{$tabla} exige que falte la tabla, los dos motores InnoDB y los dos tipos de id",
        str_contains($plano031, "SET @has_{$tabla} := ( SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = @db AND TABLE_NAME = '{$tabla}' );")
        && str_contains($plano031, "SET @crear_{$tabla} := (@has_{$tabla} = 0 AND @motores_innodb = 2 AND @tipo_cot_id IS NOT NULL AND @tipo_product_id IS NOT NULL);"));
}

preg_match_all('/^\s*PREPARE\s+(\w+)\s+FROM\s+(@\w+)\s*;/mi', $mig031, $prep031);
preg_match_all('/^\s*EXECUTE\s+(\w+)\s*;/mi', $mig031, $exec031);
preg_match_all('/^\s*DEALLOCATE\s+PREPARE\s+(\w+)\s*;/mi', $mig031, $deal031);
$chk('031: cada PREPARE tiene su EXECUTE y su DEALLOCATE (' . count($prep031[1]) . ' sentencias)',
    $prep031[1] !== [] && $prep031[1] === $exec031[1] && $prep031[1] === $deal031[1]);
$chk('031: ningun nombre de sentencia preparada se repite', count($prep031[1]) === count(array_unique($prep031[1])));

// El SQL armado de la 031 (con la base 'tenant', tipos de una DB del repo y
// cada guarda booleana en 1) solo puede crear las tres tablas, sembrar la fila
// de la secuencia o leerla para el resultado; toda REFERENCES nombra la base.
$ejemplo031 = [
    '@db'                      => 'tenant',
    '@tipo_cot_id'             => 'int(11)',
    '@tipo_product_id'         => 'int(11)',
    '@crear_conduces'          => '1',
    '@crear_conduce_items'     => '1',
    '@crear_conduce_secuencia' => '1',
    '@hay_secuencia'           => '1',
];
$permitidos031 = [
    '/^CREATE TABLE IF NOT EXISTS `tenant`\.(conduces|conduce_items|conduce_secuencia) \(/',
    '/^' . preg_quote('INSERT IGNORE INTO `tenant`.conduce_secuencia (id, ultimo) VALUES (1, 0)', '/') . '$/',
    '/^' . preg_quote("SELECT CONCAT('(', id, ', ', ultimo, ')') INTO @fila_secuencia FROM `tenant`.conduce_secuencia WHERE id = 1", '/') . '$/',
];
$dinamicos031 = armarDinamicos($mig031, $ejemplo031);
// La guardia (@guardia) tambien se prepara, pero no es un @sql_*: va aparte.
$chk('031: cada @sql_* se prepara una vez (' . count($dinamicos031) . ' sentencias dinamicas, mas la guardia)',
    $dinamicos031 !== [] && array_column($dinamicos031, 'variable') === array_values(array_diff($prep031[2], ['@guardia'])));
$tablas031 = [];
foreach ($dinamicos031 as $d) {
    $permitido = false;
    foreach ($permitidos031 as $patron) {
        $permitido = $permitido || preg_match($patron, $d['sql']) === 1;
    }
    $ok = $d['desconocida'] === null
        && ($ejemplo031[$d['guarda']] ?? null) === $d['valor']
        && $permitido
        && preg_match('/REFERENCES (?!`tenant`\.)/', $d['sql']) === 0
        && balanceado($d['sql']);
    $chk("031: {$d['variable']} arma un SQL valido (guarda {$d['guarda']} = {$d['valor']})"
        . ($d['desconocida'] !== null ? " (variable sin ejemplo: {$d['desconocida']})" : ''), $ok);
    if ($mostrar) {
        echo "         {$d['sql']}\n";
    }
    // tablas() lee CREATE TABLE sin base: se quita `tenant`. para compararla con el snapshot.
    foreach (tablas(str_replace('`tenant`.', '', $d['sql'])) as $t) {
        $tablas031[$t['nombre']] = $t['elementos'];
    }
}
// Lo que crea la 031 y lo que crea el snapshot deben ser la misma tabla: mismas
// columnas en el mismo orden, tipos, defaults, COMMENT, indices y FKs. Si no, un
// tenant nuevo y uno migrado quedan distintos.
foreach (['conduces', 'conduce_items', 'conduce_secuencia'] as $tabla) {
    $de031 = array_map('strtoupper', $tablas031[$tabla] ?? []);
    $deSnapshot = array_map('strtoupper', $porNombre[$tabla] ?? []);
    $distinto = '';
    foreach (array_keys($de031 + $deSnapshot) as $i) {
        if (($de031[$i] ?? '') !== ($deSnapshot[$i] ?? '')) {
            $distinto = ' (031: ' . ($de031[$i] ?? 'nada') . ' | snapshot: ' . ($deSnapshot[$i] ?? 'nada') . ')';
            break;
        }
    }
    $chk("031: {$tabla} queda igual que en el snapshot{$distinto}", $de031 !== [] && $distinto === '');
}

// El verificador de migraciones (tools/verificar_migraciones_tenant.sql) dice
// APLICADA a la 031 solo con las tres tablas.
$verificador = is_file($rutaVerificador) ? str_replace("\r\n", "\n", (string) file_get_contents($rutaVerificador)) : '';
$chk('verificador: la fila 031 pide las tres tablas',
    preg_match("/SELECT '031', '031_conduces\.sql',\s*'tablas conduces, conduce_items y conduce_secuencia',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.TABLES\s+WHERE TABLE_SCHEMA = DATABASE\(\)\s+"
        . "AND TABLE_NAME IN \('conduces', 'conduce_items', 'conduce_secuencia'\)\) = 3/", $verificador) === 1);
// La 029 de master (029_precios_4_decimales.sql) deja products.precio .. precio_4
// en DECIMAL(18,4): su fila del verificador cuenta las cuatro columnas.
$chk('verificador: la fila 029 (precios) pide las cuatro columnas de products en decimal(18,4)',
    preg_match("/SELECT '029', '029_precios_4_decimales\.sql',\s*'[^']*',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.COLUMNS\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'products'\s+"
        . "AND COLUMN_NAME IN \('precio', 'precio_2', 'precio_3', 'precio_4'\)\s+"
        . "AND COLUMN_TYPE LIKE 'decimal\(18,4\)%'\) = 4/", $verificador) === 1);
// La 030 de master (030_pos.sql) deja seis tablas y cuatro columnas de facturas:
// su fila del verificador cuenta las dos cosas.
$chk('verificador: la fila 030 (POS) pide las seis tablas del POS y las cuatro columnas de facturas',
    preg_match("/SELECT '030', '030_pos\.sql',\s*'[^']*',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.TABLES\s+WHERE TABLE_SCHEMA = DATABASE\(\)\s+"
        . "AND TABLE_NAME IN \('pos_cajas', 'pos_empleados', 'pos_sesiones', 'pos_turnos',\s*'pos_caja_movimientos', 'product_barcodes'\)\) = 6\s+"
        . "AND \(SELECT COUNT\(\*\) FROM information_schema\.COLUMNS\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'facturas'\s+"
        . "AND COLUMN_NAME IN \('turno_id', 'pos_empleado_id', 'pos_idempotency_key', 'envio_pendiente'\)\) = 4/", $verificador) === 1);
// La 012 del master (012_pos.sql, base master) deja tenants.pos_enabled,
// pos_equipos.bloqueos_seguidos y las tablas pos_handoff_codes y pos_equipos: es lo
// mismo que cuenta la consulta final de la propia 012, y su fila del verificador del
// master (tools/verificar_migraciones_master.sql) lo pide entero.
$verificadorMaster = is_file($rutaVerificadorMaster) ? str_replace("\r\n", "\n", (string) file_get_contents($rutaVerificadorMaster)) : '';
$chk('verificador del master: la fila 012 (POS) pide tenants.pos_enabled, pos_equipos.bloqueos_seguidos y las tablas pos_handoff_codes y pos_equipos',
    preg_match("/SELECT '012', '012_pos\.sql',\s*'[^']*',\s*"
        . "EXISTS \(SELECT 1 FROM information_schema\.COLUMNS\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'tenants'\s+"
        . "AND COLUMN_NAME = 'pos_enabled'\)\s+"
        . "AND EXISTS \(SELECT 1 FROM information_schema\.COLUMNS\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'pos_equipos'\s+"
        . "AND COLUMN_NAME = 'bloqueos_seguidos'\)\s+"
        . "AND \(SELECT COUNT\(\*\) FROM information_schema\.TABLES\s+WHERE TABLE_SCHEMA = DATABASE\(\)\s+"
        . "AND TABLE_NAME IN \('pos_handoff_codes', 'pos_equipos'\)\) = 2/", $verificadorMaster) === 1);

echo "\n== Migracion 038 (Cobros) ==\n";
$ruta038 = $raiz . '/db/migrations/038_cobros.sql';
$hay038 = is_file($ruta038);
$chk('existe db/migrations/038_cobros.sql', $hay038);
$mig038 = $hay038 ? sinComentarios((string) file_get_contents($ruta038)) : '';
$plano038 = (string) preg_replace('/\s+/', ' ', $mig038);
foreach (['uk_cobros_cliente_periodo', 'idx_cobros_vencimiento', 'idx_cobros_origen', 'uk_cobro_pagos_idem',
          'idx_cobro_pagos_cobro', 'idx_cobro_pagos_fecha', 'idx_cobro_recordatorios_cobro',
          'cobro_config_client_fk', 'cobros_client_fk', 'cobros_origen_fk', 'cobro_pagos_cobro_fk',
          'cobro_recordatorios_cobro_fk', 'cobro_config_monto_ck', 'cobro_config_dia_ck', 'cobros_monto_ck',
          'cobros_pagado_ck', 'cobro_pagos_monto_ck'] as $nombre) {
    $chk("038 nombra {$nombre}", $mig038 !== '' && preg_match('/\b' . $nombre . '\b/', $mig038) === 1);
}

// La misma regla de phpMyAdmin que la 031: la base se fija en @db en la PRIMERA sentencia, la
// segunda es la guardia y el unico SELECT de nivel superior es el resultado final.
$sent038 = sentencias($mig038);
$chk('038: la primera sentencia fija la base en @db', ($sent038[0] ?? '') === 'SET @db := DATABASE()');
$guardia038 = "SET @guardia := IF(@db IS NULL OR @db IN ('information_schema', 'mysql', 'performance_schema', 'sys'), "
    . "'DO (SELECT 1 FROM `ALTO_elige_la_base_de_la_empresa_en_el_panel`.`x` LIMIT 1)', "
    . "CONCAT('DO (SELECT 1 FROM `', @db, '`.clients LIMIT 1)'))";
$chk('038: la segunda sentencia es la guardia (#1049 sin base de empresa, #1146 sin clients) y su PREPARE/EXECUTE/DEALLOCATE van enseguida',
    preg_replace('/\s+/', ' ', $sent038[1] ?? '') === $guardia038
    && array_slice($sent038, 2, 3) === ['PREPARE s_guardia FROM @guardia', 'EXECUTE s_guardia', 'DEALLOCATE PREPARE s_guardia']);
$chk('038: DATABASE() aparece una sola vez', substr_count($mig038, 'DATABASE()') === 1);
$usosIs038 = preg_match_all('/\binformation_schema\./i', $mig038);
$filtrosDb038 = preg_match_all('/\b(?:TABLE|CONSTRAINT)_SCHEMA = @db\b/', $mig038);
$chk("038: cada consulta a information_schema filtra por @db ({$usosIs038} consultas, {$filtrosDb038} filtros)",
    $usosIs038 > 0 && $usosIs038 === $filtrosDb038);
$selects038 = array_keys(array_filter($sent038, fn($s) => stripos($s, 'SELECT') === 0));
$chk('038: el unico SELECT de nivel superior es la ultima sentencia', $sent038 !== [] && $selects038 === [count($sent038) - 1]);
$final038 = $sent038 !== [] ? $sent038[count($sent038) - 1] : '';
$chk('038: el resultado muestra la base, los motores, indices, FK, CHECK y todo_ok',
    str_contains($final038, '@db AS base') && str_contains($final038, 'AS indices') && str_contains($final038, 'AS fks')
    && str_contains($final038, 'AS checks') && str_contains($final038, 'AS todo_ok'));
$chk('038: copia el tipo de clients.id y exige que clients sea InnoDB',
    str_contains($plano038, "SET @tipo_client_id := ( SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clients' AND COLUMN_NAME = 'id' );")
    && str_contains($plano038, "SET @motor_innodb := ( SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clients' AND ENGINE = 'InnoDB' );")
    && str_contains($plano038, 'SET @listo := (@motor_innodb = 1 AND @tipo_client_id IS NOT NULL);'));
foreach (['cobro_config', 'cobros', 'cobro_pagos', 'cobro_recordatorios'] as $tabla) {
    $chk("038: @crear_{$tabla} exige que falte la tabla y que clients este listo",
        str_contains($plano038, "SET @has_{$tabla} := ( SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = @db AND TABLE_NAME = '{$tabla}' );")
        && str_contains($plano038, "SET @crear_{$tabla} := (@listo = 1 AND "));
}
$chk('038: pagos y recordatorios solo se crean si cobros existe (su FK lo necesita)',
    str_contains($plano038, 'SET @crear_cobro_pagos := (@listo = 1 AND @hay_cobros = 1 AND @has_cobro_pagos = 0);')
    && str_contains($plano038, 'SET @crear_cobro_recordatorios := (@listo = 1 AND @hay_cobros = 1 AND @has_cobro_recordatorios = 0);'));
preg_match_all('/^\s*PREPARE\s+(\w+)\s+FROM\s+(@\w+)\s*;/mi', $mig038, $prep038);
preg_match_all('/^\s*EXECUTE\s+(\w+)\s*;/mi', $mig038, $exec038);
preg_match_all('/^\s*DEALLOCATE\s+PREPARE\s+(\w+)\s*;/mi', $mig038, $deal038);
$chk('038: cada PREPARE tiene su EXECUTE y su DEALLOCATE (' . count($prep038[1]) . ' sentencias)',
    $prep038[1] !== [] && $prep038[1] === $exec038[1] && $prep038[1] === $deal038[1]);
$chk('038: ningun nombre de sentencia preparada se repite', count($prep038[1]) === count(array_unique($prep038[1])));

// El SQL armado (base 'tenant', clients.id como en una DB del repo, cada guarda en 1) solo puede
// crear las cuatro tablas, y toda REFERENCES nombra la base.
$ejemplo038 = [
    '@db'                        => 'tenant',
    '@tipo_client_id'            => 'int(11)',
    '@crear_cobro_config'        => '1',
    '@crear_cobros'              => '1',
    '@crear_cobro_pagos'         => '1',
    '@crear_cobro_recordatorios' => '1',
];
$dinamicos038 = armarDinamicos($mig038, $ejemplo038);
$chk('038: cada @sql_* se prepara una vez (' . count($dinamicos038) . ' sentencias dinamicas, mas la guardia)',
    $dinamicos038 !== [] && array_column($dinamicos038, 'variable') === array_values(array_diff($prep038[2], ['@guardia'])));
$tablas038 = [];
foreach ($dinamicos038 as $d) {
    $ok = $d['desconocida'] === null
        && ($ejemplo038[$d['guarda']] ?? null) === $d['valor']
        && preg_match('/^CREATE TABLE IF NOT EXISTS `tenant`\.(cobro_config|cobros|cobro_pagos|cobro_recordatorios) \(/', $d['sql']) === 1
        && preg_match('/REFERENCES (?!`tenant`\.)/', $d['sql']) === 0
        && balanceado($d['sql']);
    $chk("038: {$d['variable']} arma un CREATE TABLE valido (guarda {$d['guarda']} = {$d['valor']})"
        . ($d['desconocida'] !== null ? " (variable sin ejemplo: {$d['desconocida']})" : ''), $ok);
    if ($mostrar) {
        echo "         {$d['sql']}\n";
    }
    foreach (tablas(str_replace('`tenant`.', '', $d['sql'])) as $t) {
        $tablas038[$t['nombre']] = $t['elementos'];
    }
}
// Lo que crea la 038 y lo que crea el snapshot deben ser la misma tabla (columnas en el mismo
// orden, tipos, defaults, COMMENT, indices, FK y CHECK): un tenant nuevo y uno migrado quedan igual.
foreach (['cobro_config', 'cobros', 'cobro_pagos', 'cobro_recordatorios'] as $tabla) {
    $de038 = array_map('strtoupper', $tablas038[$tabla] ?? []);
    $deSnapshot = array_map('strtoupper', $porNombre[$tabla] ?? []);
    $distinto = '';
    foreach (array_keys($de038 + $deSnapshot) as $i) {
        if (($de038[$i] ?? '') !== ($deSnapshot[$i] ?? '')) {
            $distinto = ' (038: ' . ($de038[$i] ?? 'nada') . ' | snapshot: ' . ($deSnapshot[$i] ?? 'nada') . ')';
            break;
        }
    }
    $chk("038: {$tabla} queda igual que en el snapshot{$distinto}", $de038 !== [] && $distinto === '');
}
$chk('snapshot: cobros cuelga de clients con ON DELETE RESTRICT y la UNIQUE (client_id, periodo)',
    tieneElemento($porNombre['cobros'] ?? [], 'CONSTRAINT cobros_client_fk FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE RESTRICT')
    && tieneElemento($porNombre['cobros'] ?? [], 'UNIQUE KEY uk_cobros_cliente_periodo (client_id, periodo)'));
$chk('verificador: la fila 038 pide las cuatro tablas y la UNIQUE uk_cobros_cliente_periodo',
    preg_match("/SELECT '038', '038_cobros\.sql',\s*'[^']*',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.TABLES\s+WHERE TABLE_SCHEMA = DATABASE\(\)\s+"
        . "AND TABLE_NAME IN \('cobro_config', 'cobros', 'cobro_pagos', 'cobro_recordatorios'\)\) = 4\s+"
        . "AND \(SELECT COUNT\(\*\) FROM information_schema\.STATISTICS\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'cobros'\s+"
        . "AND INDEX_NAME = 'uk_cobros_cliente_periodo'\) > 0/", $verificador) === 1);

echo "\n== Master 020 (permiso cobros) ==\n";
$rutaM020 = $raiz . '/db/master_migrations/020_cobros_permiso.sql';
$chk('existe db/master_migrations/020_cobros_permiso.sql', is_file($rutaM020));
$m020 = is_file($rutaM020) ? sinComentarios((string) file_get_contents($rutaM020)) : '';
$sentM020 = sentencias($m020);
$chk('master 020: la primera sentencia fija la base en @db y la segunda es la guardia (#1049 / #1146 sin tenants), sin USE',
    ($sentM020[0] ?? '') === 'SET @db := DATABASE()'
    && str_contains(preg_replace('/\s+/', ' ', $sentM020[1] ?? ''), "CONCAT('DO (SELECT 1 FROM `', @db, '`.tenants LIMIT 1)')")
    && stripos($m020, 'USE ') === false);
$chk("master 020: da 'cobros' solo al rol 'user' de las empresas app, sin duplicar",
    str_contains($m020, "''cobros''") && str_contains($m020, "t.tipo = ''app'' AND r.name = ''user''") && str_contains($m020, 'NOT EXISTS'));
$permisos = (static fn(): array => require __DIR__ . '/../config/permissions.php')();
$chk("config/permissions.php: 'cobros' en el catalogo, en el rol user y en las rutas",
    in_array('cobros', $permisos['catalog'], true) && in_array('cobros', $permisos['defaults']['user'], true)
    && ($permisos['routes']['cobros'] ?? null) === 'cobros');

echo "\n== Master 021 (Cobros de la plataforma a sus tenants) ==\n";
$rutaM021 = $raiz . '/db/master_migrations/021_cobros_tenants.sql';
$rutaSnapshotMaster = $raiz . '/db/master_schema.sql';
$chk('existen db/master_migrations/021_cobros_tenants.sql y db/master_schema.sql', is_file($rutaM021) && is_file($rutaSnapshotMaster));
$m021 = is_file($rutaM021) ? sinComentarios((string) file_get_contents($rutaM021)) : '';
$plano021 = (string) preg_replace('/\s+/', ' ', $m021);
$sentM021 = sentencias($m021);
$chk('master 021: la primera sentencia fija la base en @db y la segunda es la guardia (#1049 / #1146 sin tenants), sin USE',
    ($sentM021[0] ?? '') === 'SET @db := DATABASE()'
    && str_contains(preg_replace('/\s+/', ' ', $sentM021[1] ?? ''), "CONCAT('DO (SELECT 1 FROM `', @db, '`.tenants LIMIT 1)')")
    && array_slice($sentM021, 2, 3) === ['PREPARE s_guardia FROM @guardia', 'EXECUTE s_guardia', 'DEALLOCATE PREPARE s_guardia']
    && stripos($m021, 'USE ') === false);
$chk('master 021: DATABASE() aparece una sola vez y cada consulta a information_schema filtra por @db',
    substr_count($m021, 'DATABASE()') === 1
    && preg_match_all('/\binformation_schema\./i', $m021) === preg_match_all('/\b(?:TABLE|CONSTRAINT)_SCHEMA = @db\b/', $m021));
$selectsM021 = array_keys(array_filter($sentM021, fn($s) => stripos($s, 'SELECT') === 0));
$chk('master 021: el unico SELECT de nivel superior es la ultima sentencia, con base, indices, fks, checks y todo_ok',
    $sentM021 !== [] && $selectsM021 === [count($sentM021) - 1]
    && str_contains($sentM021[count($sentM021) - 1], '@db AS base') && str_contains($sentM021[count($sentM021) - 1], 'AS todo_ok'));
$chk('master 021: copia el tipo de tenants.id, exige que tenants sea InnoDB y solo crea si esta listo',
    str_contains($plano021, "SET @tipo_tenant_id := ( SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tenants' AND COLUMN_NAME = 'id' );")
    && str_contains($plano021, "SET @motor_innodb := ( SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tenants' AND ENGINE = 'InnoDB' );")
    && str_contains($plano021, 'SET @listo := (@motor_innodb = 1 AND @tipo_tenant_id IS NOT NULL);')
    && str_contains($plano021, 'SET @crear_cobro_pagos := (@listo = 1 AND @hay_cobros = 1 AND @has_cobro_pagos = 0);')
    && str_contains($plano021, 'SET @crear_cobro_recordatorios := (@listo = 1 AND @hay_cobros = 1 AND @has_cobro_recordatorios = 0);'));
preg_match_all('/^\s*PREPARE\s+(\w+)\s+FROM\s+(@\w+)\s*;/mi', $m021, $prep021);
preg_match_all('/^\s*EXECUTE\s+(\w+)\s*;/mi', $m021, $exec021);
preg_match_all('/^\s*DEALLOCATE\s+PREPARE\s+(\w+)\s*;/mi', $m021, $deal021);
$chk('master 021: cada PREPARE tiene su EXECUTE y su DEALLOCATE, sin repetir nombres (' . count($prep021[1]) . ' sentencias)',
    $prep021[1] !== [] && $prep021[1] === $exec021[1] && $prep021[1] === $deal021[1] && count($prep021[1]) === count(array_unique($prep021[1])));
$ejemplo021 = ['@db' => 'master', '@tipo_tenant_id' => 'int(11)', '@crear_cobro_config' => '1', '@crear_cobros' => '1',
    '@crear_cobro_pagos' => '1', '@crear_cobro_recordatorios' => '1'];
$dinamicos021 = armarDinamicos($m021, $ejemplo021);
$tablas021 = [];
foreach ($dinamicos021 as $d) {
    $ok = $d['desconocida'] === null
        && ($ejemplo021[$d['guarda']] ?? null) === $d['valor']
        && preg_match('/^CREATE TABLE IF NOT EXISTS `master`\.(cobro_config|cobros|cobro_pagos|cobro_recordatorios) \(/', $d['sql']) === 1
        && preg_match('/REFERENCES (?!`master`\.)/', $d['sql']) === 0
        && balanceado($d['sql']);
    $chk("master 021: {$d['variable']} arma un CREATE TABLE valido (guarda {$d['guarda']} = {$d['valor']})", $ok);
    foreach (tablas(str_replace('`master`.', '', $d['sql'])) as $t) {
        $tablas021[$t['nombre']] = $t['elementos'];
    }
}
$chk('master 021: arma exactamente las cuatro tablas', count($dinamicos021) === 4 && array_keys($tablas021) === ['cobro_config', 'cobros', 'cobro_pagos', 'cobro_recordatorios']);
$porNombreMaster = [];
foreach (tablas(sinComentarios((string) file_get_contents($rutaSnapshotMaster))) as $t) {
    $porNombreMaster[$t['nombre']] = $t['elementos'];
}
foreach (['cobro_config', 'cobros', 'cobro_pagos', 'cobro_recordatorios'] as $tabla) {
    $deM021 = array_map('strtoupper', $tablas021[$tabla] ?? []);
    $deSnapMaster = array_map('strtoupper', $porNombreMaster[$tabla] ?? []);
    $distinto = '';
    foreach (array_keys($deM021 + $deSnapMaster) as $i) {
        if (($deM021[$i] ?? '') !== ($deSnapMaster[$i] ?? '')) {
            $distinto = ' (021: ' . ($deM021[$i] ?? 'nada') . ' | snapshot: ' . ($deSnapMaster[$i] ?? 'nada') . ')';
            break;
        }
    }
    $chk("master 021: {$tabla} queda igual que en db/master_schema.sql{$distinto}", $deM021 !== [] && $distinto === '');
}
$chk('master snapshot: cobros cuelga de tenants con ON DELETE RESTRICT y la UNIQUE (client_id, periodo), y cobro_config con CASCADE',
    tieneElemento($porNombreMaster['cobros'] ?? [], 'CONSTRAINT cobros_client_fk FOREIGN KEY (client_id) REFERENCES tenants (id) ON DELETE RESTRICT')
    && tieneElemento($porNombreMaster['cobros'] ?? [], 'UNIQUE KEY uk_cobros_cliente_periodo (client_id, periodo)')
    && tieneElemento($porNombreMaster['cobro_config'] ?? [], 'CONSTRAINT cobro_config_client_fk FOREIGN KEY (client_id) REFERENCES tenants (id) ON DELETE CASCADE'));
$chk('verificador de la master: la fila 021 pide las cuatro tablas y la UNIQUE uk_cobros_cliente_periodo',
    preg_match("/SELECT '021', '021_cobros_tenants\.sql',\s*'[^']*',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.TABLES\s+WHERE TABLE_SCHEMA = DATABASE\(\)\s+"
        . "AND TABLE_NAME IN \('cobro_config', 'cobros', 'cobro_pagos', 'cobro_recordatorios'\)\) = 4\s+"
        . "AND \(SELECT COUNT\(\*\) FROM information_schema\.STATISTICS\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'cobros'\s+"
        . "AND INDEX_NAME = 'uk_cobros_cliente_periodo'\) > 0/", (string) file_get_contents($rutaVerificadorMaster)) === 1);
$chk("config/permissions.php: la ruta 'cobros-tenants' es 'authenticated' (token de usuario; el controlador exige el acceso global) y no es un modulo del catalogo",
    ($permisos['routes']['cobros-tenants'] ?? null) === 'authenticated' && !in_array('cobros-tenants', $permisos['catalog'], true));

echo "\n== Master 022 (tenants que no son clientes de Cobros de tenants) ==\n";
$rutaM022 = $raiz . '/db/master_migrations/022_cobro_excluidos.sql';
$chk('existe db/master_migrations/022_cobro_excluidos.sql', is_file($rutaM022));
$m022 = is_file($rutaM022) ? sinComentarios((string) file_get_contents($rutaM022)) : '';
$plano022 = (string) preg_replace('/\s+/', ' ', $m022);
$sentM022 = sentencias($m022);
$chk('master 022: la primera sentencia fija la base en @db y la segunda es la guardia (#1049 / #1146 sin tenants), sin USE',
    ($sentM022[0] ?? '') === 'SET @db := DATABASE()'
    && str_contains(preg_replace('/\s+/', ' ', $sentM022[1] ?? ''), "CONCAT('DO (SELECT 1 FROM `', @db, '`.tenants LIMIT 1)')")
    && array_slice($sentM022, 2, 3) === ['PREPARE s_guardia FROM @guardia', 'EXECUTE s_guardia', 'DEALLOCATE PREPARE s_guardia']
    && stripos($m022, 'USE ') === false);
$chk('master 022: DATABASE() aparece una sola vez y cada consulta a information_schema filtra por @db',
    substr_count($m022, 'DATABASE()') === 1
    && preg_match_all('/\binformation_schema\./i', $m022) === preg_match_all('/\b(?:TABLE|CONSTRAINT)_SCHEMA = @db\b/', $m022));
$selectsM022 = array_keys(array_filter($sentM022, fn($s) => stripos($s, 'SELECT') === 0));
$chk('master 022: el unico SELECT de nivel superior es la ultima sentencia, con base, fks y todo_ok',
    $sentM022 !== [] && $selectsM022 === [count($sentM022) - 1]
    && str_contains($sentM022[count($sentM022) - 1], '@db AS base') && str_contains($sentM022[count($sentM022) - 1], 'AS todo_ok'));
$chk('master 022: copia el tipo de tenants.id, exige que tenants sea InnoDB y solo crea si esta listo y falta la tabla',
    str_contains($plano022, "SET @tipo_tenant_id := ( SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tenants' AND COLUMN_NAME = 'id' );")
    && str_contains($plano022, "SET @motor_innodb := ( SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tenants' AND ENGINE = 'InnoDB' );")
    && str_contains($plano022, 'SET @listo := (@motor_innodb = 1 AND @tipo_tenant_id IS NOT NULL);')
    && str_contains($plano022, 'SET @crear_cobro_excluidos := (@listo = 1 AND @has_cobro_excluidos = 0);'));
preg_match_all('/^\s*PREPARE\s+(\w+)\s+FROM\s+(@\w+)\s*;/mi', $m022, $prep022);
preg_match_all('/^\s*EXECUTE\s+(\w+)\s*;/mi', $m022, $exec022);
preg_match_all('/^\s*DEALLOCATE\s+PREPARE\s+(\w+)\s*;/mi', $m022, $deal022);
$chk('master 022: cada PREPARE tiene su EXECUTE y su DEALLOCATE, sin repetir nombres (' . count($prep022[1]) . ' sentencias)',
    $prep022[1] !== [] && $prep022[1] === $exec022[1] && $prep022[1] === $deal022[1] && count($prep022[1]) === count(array_unique($prep022[1])));
$ejemplo022 = ['@db' => 'master', '@tipo_tenant_id' => 'int(11)', '@crear_cobro_excluidos' => '1'];
$dinamicos022 = armarDinamicos($m022, $ejemplo022);
$tablas022 = [];
foreach ($dinamicos022 as $d) {
    $ok = $d['desconocida'] === null
        && ($ejemplo022[$d['guarda']] ?? null) === $d['valor']
        && preg_match('/^CREATE TABLE IF NOT EXISTS `master`\.cobro_excluidos \(/', $d['sql']) === 1
        && preg_match('/REFERENCES (?!`master`\.)/', $d['sql']) === 0
        && balanceado($d['sql']);
    $chk("master 022: {$d['variable']} arma un CREATE TABLE valido (guarda {$d['guarda']} = {$d['valor']})", $ok);
    foreach (tablas(str_replace('`master`.', '', $d['sql'])) as $t) {
        $tablas022[$t['nombre']] = $t['elementos'];
    }
}
$chk('master 022: arma exactamente la tabla cobro_excluidos', count($dinamicos022) === 1 && array_keys($tablas022) === ['cobro_excluidos']);
$deM022 = array_map('strtoupper', $tablas022['cobro_excluidos'] ?? []);
$deSnapExcluidos = array_map('strtoupper', $porNombreMaster['cobro_excluidos'] ?? []);
$distintoEx = '';
foreach (array_keys($deM022 + $deSnapExcluidos) as $i) {
    if (($deM022[$i] ?? '') !== ($deSnapExcluidos[$i] ?? '')) {
        $distintoEx = ' (022: ' . ($deM022[$i] ?? 'nada') . ' | snapshot: ' . ($deSnapExcluidos[$i] ?? 'nada') . ')';
        break;
    }
}
$chk("master 022: cobro_excluidos queda igual que en db/master_schema.sql{$distintoEx}", $deM022 !== [] && $distintoEx === '');
$chk('master snapshot: cobro_excluidos tiene por PK client_id y cuelga de tenants con ON DELETE CASCADE (la marca no es historial)',
    tieneElemento($porNombreMaster['cobro_excluidos'] ?? [], 'PRIMARY KEY (client_id)')
    && tieneElemento($porNombreMaster['cobro_excluidos'] ?? [], 'CONSTRAINT cobro_excluidos_client_fk FOREIGN KEY (client_id) REFERENCES tenants (id) ON DELETE CASCADE'));
$chk('verificador de la master: la fila 022 pide la tabla cobro_excluidos',
    preg_match("/SELECT '022', '022_cobro_excluidos\.sql',\s*'[^']*',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.TABLES\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'cobro_excluidos'\) = 1/", (string) file_get_contents($rutaVerificadorMaster)) === 1);

echo "\n== Master 023 (empresas de un grupo que no pagan la mensualidad) ==\n";
$rutaM023 = $raiz . '/db/master_migrations/023_cobro_sin_pago.sql';
$chk('existe db/master_migrations/023_cobro_sin_pago.sql', is_file($rutaM023));
$m023 = is_file($rutaM023) ? sinComentarios((string) file_get_contents($rutaM023)) : '';
$plano023 = (string) preg_replace('/\s+/', ' ', $m023);
$sentM023 = sentencias($m023);
$chk('master 023: la primera sentencia fija la base en @db y la segunda es la guardia (#1049 / #1146 sin tenants), sin USE',
    ($sentM023[0] ?? '') === 'SET @db := DATABASE()'
    && str_contains(preg_replace('/\s+/', ' ', $sentM023[1] ?? ''), "CONCAT('DO (SELECT 1 FROM `', @db, '`.tenants LIMIT 1)')")
    && array_slice($sentM023, 2, 3) === ['PREPARE s_guardia FROM @guardia', 'EXECUTE s_guardia', 'DEALLOCATE PREPARE s_guardia']
    && stripos($m023, 'USE ') === false);
$chk('master 023: DATABASE() aparece una sola vez y cada consulta a information_schema filtra por @db',
    substr_count($m023, 'DATABASE()') === 1
    && preg_match_all('/\binformation_schema\./i', $m023) === preg_match_all('/\b(?:TABLE|CONSTRAINT)_SCHEMA = @db\b/', $m023));
$selectsM023 = array_keys(array_filter($sentM023, fn($s) => stripos($s, 'SELECT') === 0));
$chk('master 023: el unico SELECT de nivel superior es la ultima sentencia, con base, fks y todo_ok',
    $sentM023 !== [] && $selectsM023 === [count($sentM023) - 1]
    && str_contains($sentM023[count($sentM023) - 1], '@db AS base') && str_contains($sentM023[count($sentM023) - 1], 'AS todo_ok'));
$chk('master 023: copia el tipo de tenants.id, exige que tenants sea InnoDB y solo crea si esta listo y falta la tabla',
    str_contains($plano023, "SET @tipo_tenant_id := ( SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tenants' AND COLUMN_NAME = 'id' );")
    && str_contains($plano023, "SET @motor_innodb := ( SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tenants' AND ENGINE = 'InnoDB' );")
    && str_contains($plano023, 'SET @listo := (@motor_innodb = 1 AND @tipo_tenant_id IS NOT NULL);')
    && str_contains($plano023, 'SET @crear_cobro_sin_pago := (@listo = 1 AND @has_cobro_sin_pago = 0);'));
preg_match_all('/^\s*PREPARE\s+(\w+)\s+FROM\s+(@\w+)\s*;/mi', $m023, $prep023);
preg_match_all('/^\s*EXECUTE\s+(\w+)\s*;/mi', $m023, $exec023);
preg_match_all('/^\s*DEALLOCATE\s+PREPARE\s+(\w+)\s*;/mi', $m023, $deal023);
$chk('master 023: cada PREPARE tiene su EXECUTE y su DEALLOCATE, sin repetir nombres (' . count($prep023[1]) . ' sentencias)',
    $prep023[1] !== [] && $prep023[1] === $exec023[1] && $prep023[1] === $deal023[1] && count($prep023[1]) === count(array_unique($prep023[1])));
$ejemplo023 = ['@db' => 'master', '@tipo_tenant_id' => 'int(11)', '@crear_cobro_sin_pago' => '1'];
$dinamicos023 = armarDinamicos($m023, $ejemplo023);
$tablas023 = [];
foreach ($dinamicos023 as $d) {
    $ok = $d['desconocida'] === null
        && ($ejemplo023[$d['guarda']] ?? null) === $d['valor']
        && preg_match('/^CREATE TABLE IF NOT EXISTS `master`\.cobro_sin_pago \(/', $d['sql']) === 1
        && preg_match('/REFERENCES (?!`master`\.)/', $d['sql']) === 0
        && balanceado($d['sql']);
    $chk("master 023: {$d['variable']} arma un CREATE TABLE valido (guarda {$d['guarda']} = {$d['valor']})", $ok);
    foreach (tablas(str_replace('`master`.', '', $d['sql'])) as $t) {
        $tablas023[$t['nombre']] = $t['elementos'];
    }
}
$chk('master 023: arma exactamente la tabla cobro_sin_pago', count($dinamicos023) === 1 && array_keys($tablas023) === ['cobro_sin_pago']);
$deM023 = array_map('strtoupper', $tablas023['cobro_sin_pago'] ?? []);
$deSnapExcluidos = array_map('strtoupper', $porNombreMaster['cobro_sin_pago'] ?? []);
$distintoEx = '';
foreach (array_keys($deM023 + $deSnapExcluidos) as $i) {
    if (($deM023[$i] ?? '') !== ($deSnapExcluidos[$i] ?? '')) {
        $distintoEx = ' (023: ' . ($deM023[$i] ?? 'nada') . ' | snapshot: ' . ($deSnapExcluidos[$i] ?? 'nada') . ')';
        break;
    }
}
$chk("master 023: cobro_sin_pago queda igual que en db/master_schema.sql{$distintoEx}", $deM023 !== [] && $distintoEx === '');
$chk('master snapshot: cobro_sin_pago tiene por PK client_id y cuelga de tenants con ON DELETE CASCADE (la marca no es historial)',
    tieneElemento($porNombreMaster['cobro_sin_pago'] ?? [], 'PRIMARY KEY (client_id)')
    && tieneElemento($porNombreMaster['cobro_sin_pago'] ?? [], 'CONSTRAINT cobro_sin_pago_client_fk FOREIGN KEY (client_id) REFERENCES tenants (id) ON DELETE CASCADE'));
$chk('verificador de la master: la fila 023 pide la tabla cobro_sin_pago',
    preg_match("/SELECT '023', '023_cobro_sin_pago\.sql',\s*'[^']*',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.TABLES\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'cobro_sin_pago'\) = 1/", (string) file_get_contents($rutaVerificadorMaster)) === 1);

echo "\n== Migracion 041 (Caja 1 por defecto en el POS) ==\n";
// Solo datos: agrega la caja "Caja 1" donde pos_cajas esta vacia. No tiene fila en el verificador porque este
// solo lee information_schema (funciona aunque falte una tabla) y contar filas de pos_cajas lo romperia en una
// base sin la 030. Mismo caso que la master 020. Diseno: fiscalo/docs/superpowers/specs/2026-11-24-caja-1-por-defecto-design.md
$ruta041 = $raiz . '/db/migrations/041_pos_caja_por_defecto.sql';
$hay041 = is_file($ruta041);
$chk('existe db/migrations/041_pos_caja_por_defecto.sql', $hay041);
$sent041 = $hay041 ? sentencias(sinComentarios((string) file_get_contents($ruta041))) : [];
$plano = static fn(string $s): string => trim((string) preg_replace('/\s+/', ' ', $s));
$insertCaja1 = "INSERT INTO pos_cajas (nombre) SELECT 'Caja 1' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM pos_cajas)";
$chk('041: son 7 sentencias; la primera es SET @db := DATABASE() y la segunda la guardia (nombra pos_cajas y ALTO_elige_la_base_de_la_empresa_en_el_panel)',
    count($sent041) === 7
    && $plano($sent041[0]) === 'SET @db := DATABASE()'
    && str_starts_with($plano($sent041[1]), 'SET @guardia := IF(')
    && str_contains($sent041[1], 'pos_cajas') && str_contains($sent041[1], 'ALTO_elige_la_base_de_la_empresa_en_el_panel'));
$chk('041: tras la guardia van PREPARE, EXECUTE, DEALLOCATE PREPARE, el INSERT y el SELECT final, en ese orden',
    count($sent041) === 7
    && str_starts_with($sent041[2], 'PREPARE ') && str_starts_with($sent041[3], 'EXECUTE ')
    && str_starts_with($sent041[4], 'DEALLOCATE PREPARE ') && str_starts_with($sent041[5], 'INSERT INTO pos_cajas')
    && str_starts_with($sent041[6], 'SELECT '));
$chk('041: no consulta information_schema (solo datos: nada cambia la base de phpMyAdmin)',
    $hay041 && preg_match('/information_schema\./i', implode(";\n", $sent041)) === 0);
$inserts041 = array_values(array_filter($sent041, static fn(string $s): bool => stripos(ltrim($s), 'INSERT') === 0));
$chk('041: el unico INSERT es el de Caja 1 con WHERE NOT EXISTS (SELECT 1 FROM pos_cajas)',
    count($inserts041) === 1 && $plano($inserts041[0]) === $insertCaja1);
$chk('041: no hace UPDATE, DELETE, ALTER, DROP ni TRUNCATE (solo agrega la fila)',
    $hay041 && preg_match('/\b(UPDATE|DELETE|ALTER|DROP|TRUNCATE)\b/i', implode(";\n", $sent041)) === 0);
$selects041 = array_keys(array_filter($sent041, static fn(string $s): bool => stripos(ltrim($s), 'SELECT') === 0));
$ultima041 = $sent041 === [] ? '' : $sent041[count($sent041) - 1];
$chk('041: el unico SELECT de nivel superior es el ultimo y devuelve base, cajas y caja_1',
    $sent041 !== [] && $selects041 === [count($sent041) - 1]
    && str_contains($ultima041, '@db AS base') && str_contains($ultima041, 'AS cajas') && str_contains($ultima041, 'AS caja_1'));
// El INSERT y el SELECT final de la 041 nombran pos_cajas sin base: actuan sobre la base SELECCIONADA. Solo la guardia usa
// @db, asi que un encabezado que mande a cambiar la primera linea por SET @db := '<base>' (como la 030) enviaria el INSERT a
// otra base que la que la guardia reviso.
$chk("041: el encabezado no manda a cambiar la primera linea por SET @db := '<base>' (el INSERT y el SELECT usan la base seleccionada)",
    $hay041 && preg_match("/SET @db := '/", (string) file_get_contents($ruta041)) === 0);
$snapPlano = (string) preg_replace('/\s+/', ' ', $sql);
$posCajas = strpos($snapPlano, 'CREATE TABLE IF NOT EXISTS pos_cajas (');
$posSiembra = strpos($snapPlano, $insertCaja1 . ';');
$posEmpleados = strpos($snapPlano, 'CREATE TABLE IF NOT EXISTS pos_empleados (');
$chk('snapshot: la misma sentencia va una sola vez, despues del CREATE TABLE pos_cajas y antes del CREATE TABLE pos_empleados',
    $posCajas !== false && $posSiembra !== false && $posEmpleados !== false
    && $posCajas < $posSiembra && $posSiembra < $posEmpleados
    && substr_count($snapPlano, $insertCaja1) === 1);
$chk('verificador: la 041 no tiene fila (es solo datos y el verificador solo lee information_schema)',
    $verificador !== '' && !str_contains($verificador, "'041'"));

echo "\n== Migracion 045 (factura_ajustes: cargos y abonos de la factura simple) ==\n";
// Una tabla nueva, como cotizacion_ajustes (026) pero con la base nombrada (@db), guardia y un resultado de una fila, como
// la 031. No es puerta de despliegue (solo la usan las empresas con la hoja de Ferreteria) pero si tiene fila en el verificador.
$ruta045 = $raiz . '/db/migrations/045_factura_ajustes.sql';
$hay045 = is_file($ruta045);
$chk('existe db/migrations/045_factura_ajustes.sql', $hay045);
$mig045 = $hay045 ? sinComentarios((string) file_get_contents($ruta045)) : '';
foreach (['uk_factura_ajuste', 'factura_ajustes_factura_fk', 'factura_ajustes'] as $nombre) {
    $chk("045 nombra {$nombre}", $mig045 !== '' && preg_match('/\b' . $nombre . '\b/', $mig045) === 1);
}
preg_match_all('/^\s*PREPARE\s+(\w+)\s+FROM\s+(@\w+)\s*;/mi', $mig045, $prep045);
preg_match_all('/^\s*EXECUTE\s+(\w+)\s*;/mi', $mig045, $exec045);
preg_match_all('/^\s*DEALLOCATE\s+PREPARE\s+(\w+)\s*;/mi', $mig045, $deal045);
$chk('045: cada PREPARE tiene su EXECUTE y su DEALLOCATE (' . count($prep045[1]) . ' sentencias)',
    $prep045[1] !== [] && $prep045[1] === $exec045[1] && $prep045[1] === $deal045[1]);
$chk('045: ningun nombre de sentencia preparada se repite', count($prep045[1]) === count(array_unique($prep045[1])));
$sent045 = sentencias($mig045);
$plano045 = static fn(string $s): string => trim((string) preg_replace('/\s+/', ' ', $s));
$chk('045: la primera sentencia es SET @db := DATABASE() y la segunda la guardia (nombra facturas y ALTO_elige_la_base_de_la_empresa_en_el_panel)',
    count($sent045) > 2
    && $plano045($sent045[0]) === 'SET @db := DATABASE()'
    && str_starts_with($plano045($sent045[1]), 'SET @guardia := IF(')
    && str_contains($sent045[1], '.facturas LIMIT 1') && str_contains($sent045[1], 'ALTO_elige_la_base_de_la_empresa_en_el_panel'));
$selects045 = array_keys(array_filter($sent045, static fn(string $s): bool => stripos(ltrim($s), 'SELECT') === 0));
$ultima045 = $sent045 === [] ? '' : $sent045[count($sent045) - 1];
$chk('045: el unico SELECT de nivel superior es el ultimo y devuelve base, columnas, fk_al_borrar y todo_ok',
    $sent045 !== [] && $selects045 === [count($sent045) - 1]
    && str_contains($ultima045, '@db AS base') && str_contains($ultima045, 'AS columnas')
    && str_contains($ultima045, 'AS fk_al_borrar') && str_contains($ultima045, 'AS todo_ok'));
// Por sentencia de nivel superior: el ON DELETE CASCADE del CREATE TABLE (dentro del SQL armado) no cuenta.
$chk('045: ninguna sentencia de nivel superior es UPDATE, DELETE, ALTER, DROP, TRUNCATE ni INSERT (solo crea la tabla)',
    $hay045 && array_filter($sent045, static fn(string $s): bool => preg_match('/^(UPDATE|DELETE|ALTER|DROP|TRUNCATE|INSERT)\b/i', ltrim($s)) === 1) === []);
// El SQL armado de la 045 (con la base 'tenant', el tipo de una DB del repo y la guarda en 1) solo puede crear factura_ajustes,
// y toda REFERENCES nombra la base.
$ejemplo045 = [
    '@db'                      => 'tenant',
    '@tipo_factura_id'         => 'int(11)',
    '@crear_factura_ajustes'   => '1',
];
$dinamicos045 = armarDinamicos($mig045, $ejemplo045);
$chk('045: cada @sql_* se prepara una vez (' . count($dinamicos045) . ' sentencia dinamica, mas la guardia)',
    $dinamicos045 !== [] && array_column($dinamicos045, 'variable') === array_values(array_diff($prep045[2], ['@guardia'])));
$tablas045 = [];
foreach ($dinamicos045 as $d) {
    $ok = $d['desconocida'] === null
        && ($ejemplo045[$d['guarda']] ?? null) === $d['valor']
        && preg_match('/^CREATE TABLE IF NOT EXISTS `tenant`\.factura_ajustes \(/', $d['sql']) === 1
        && preg_match('/REFERENCES (?!`tenant`\.)/', $d['sql']) === 0
        && balanceado($d['sql']);
    $chk("045: {$d['variable']} arma un CREATE TABLE valido (guarda {$d['guarda']} = {$d['valor']})"
        . ($d['desconocida'] !== null ? " (variable sin ejemplo: {$d['desconocida']})" : ''), $ok);
    if ($mostrar) {
        echo "         {$d['sql']}\n";
    }
    foreach (tablas(str_replace('`tenant`.', '', $d['sql'])) as $t) {
        $tablas045[$t['nombre']] = $t['elementos'];
    }
}
// Lo que crea la 045 y lo que crea el snapshot deben ser la misma tabla: mismas columnas en el mismo orden, tipos, defaults,
// COMMENT, indices y FK. Si no, un tenant nuevo y uno migrado quedan distintos.
$de045 = array_map('strtoupper', $tablas045['factura_ajustes'] ?? []);
$deSnapshot045 = array_map('strtoupper', $porNombre['factura_ajustes'] ?? []);
$distinto045 = '';
foreach (array_keys($de045 + $deSnapshot045) as $i) {
    if (($de045[$i] ?? '') !== ($deSnapshot045[$i] ?? '')) {
        $distinto045 = ' (045: ' . ($de045[$i] ?? 'nada') . ' | snapshot: ' . ($deSnapshot045[$i] ?? 'nada') . ')';
        break;
    }
}
$chk("045: factura_ajustes queda igual que en el snapshot{$distinto045}", $de045 !== [] && $distinto045 === '');
$chk('verificador: la fila 045 pide las cuatro columnas de factura_ajustes y su indice uk_factura_ajuste',
    preg_match("/SELECT '045', '045_factura_ajustes\.sql',\s*'[^']*',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.COLUMNS\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'factura_ajustes'\s+"
        . "AND COLUMN_NAME IN \('id', 'factura_id', 'concepto', 'monto'\)\) = 4\s+"
        . "AND \(SELECT COUNT\(\*\) FROM information_schema\.STATISTICS\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'factura_ajustes' "
        . "AND INDEX_NAME = 'uk_factura_ajuste'\) > 0/", $verificador) === 1);

echo "\n== Migracion 046 (cuentas por cobrar y por pagar) ==\n";
// Tres tablas nuevas y la condicion de pago en gastos y ecf_recibidos. Puerta de despliegue: el registro de compras
// nombra gastos.tipo_pago, asi que va en TODAS las bases antes de subir la API.
$ruta046 = $raiz . '/db/migrations/046_cuentas.sql';
$hay046 = is_file($ruta046);
$chk('existe db/migrations/046_cuentas.sql', $hay046);
$mig046 = $hay046 ? sinComentarios((string) file_get_contents($ruta046)) : '';
foreach (['uk_cuentas_factura', 'uk_cuentas_gasto', 'uk_cuentas_recibido', 'uk_cuentas_clave', 'uk_cuentas_idem', 'idx_cuentas_lista',
    'idx_cuentas_client', 'cuentas_factura_fk', 'cuentas_gasto_fk', 'cuentas_recibido_fk', 'cuentas_client_fk', 'uk_abono_idem',
    'uk_abono_nota', 'idx_abono_cuenta', 'abono_cuenta_fk'] as $nombre) {
    $chk("046 nombra {$nombre}", $mig046 !== '' && preg_match('/\b' . $nombre . '\b/', $mig046) === 1);
}
preg_match_all('/^\s*PREPARE\s+(\w+)\s+FROM\s+(@\w+)\s*;/mi', $mig046, $prep046);
preg_match_all('/^\s*EXECUTE\s+(\w+)\s*;/mi', $mig046, $exec046);
preg_match_all('/^\s*DEALLOCATE\s+PREPARE\s+(\w+)\s*;/mi', $mig046, $deal046);
$chk('046: cada PREPARE tiene su EXECUTE y su DEALLOCATE (' . count($prep046[1]) . ' sentencias)',
    $prep046[1] !== [] && $prep046[1] === $exec046[1] && $prep046[1] === $deal046[1]);
$chk('046: ningun nombre de sentencia preparada se repite', count($prep046[1]) === count(array_unique($prep046[1])));
$sent046 = sentencias($mig046);
$chk('046: la primera sentencia es SET @db := DATABASE() y la segunda la guardia (nombra facturas y ALTO_elige_la_base_de_la_empresa_en_el_panel)',
    count($sent046) > 2
    && $plano045($sent046[0]) === 'SET @db := DATABASE()'
    && str_starts_with($plano045($sent046[1]), 'SET @guardia := IF(')
    && str_contains($sent046[1], '.facturas LIMIT 1') && str_contains($sent046[1], 'ALTO_elige_la_base_de_la_empresa_en_el_panel'));
$selects046 = array_keys(array_filter($sent046, static fn(string $s): bool => stripos(ltrim($s), 'SELECT') === 0));
$ultima046 = $sent046 === [] ? '' : $sent046[count($sent046) - 1];
$chk('046: el unico SELECT de nivel superior es el ultimo y devuelve base, tablas, columnas y todo_ok',
    $sent046 !== [] && $selects046 === [count($sent046) - 1]
    && str_contains($ultima046, '@db AS base') && str_contains($ultima046, 'AS tablas')
    && str_contains($ultima046, 'AS columnas') && str_contains($ultima046, 'AS todo_ok'));
$chk('046: ninguna sentencia de nivel superior es UPDATE, DELETE, ALTER, DROP, TRUNCATE ni INSERT (lo que cambia va en SQL armado)',
    $hay046 && array_filter($sent046, static fn(string $s): bool => preg_match('/^(UPDATE|DELETE|ALTER|DROP|TRUNCATE|INSERT)\b/i', ltrim($s)) === 1) === []);
$ejemplo046 = [
    '@db'                 => 'tenant',
    '@tipo_factura_id'    => 'int(11)',
    '@tipo_gasto_id'      => 'int(11)',
    '@tipo_recibido_id'   => 'int(11)',
    '@tipo_client_id'     => 'int(11)',
    '@crear_config'       => '1',
    '@crear_cuentas'      => '1',
    '@crear_abonos'       => '1',
    '@falta_gasto_tipo'   => '1',
    '@falta_gasto_limite' => '1',
    '@falta_rec_tipo'     => '1',
    '@falta_rec_limite'   => '1',
    '@falta_rec_ncf'      => '1',
    '@falta_rec_neto'     => '1',
];
$dinamicos046 = armarDinamicos($mig046, $ejemplo046);
$chk('046: cada @sql_* se prepara una vez (' . count($dinamicos046) . ' sentencias dinamicas, mas la guardia)',
    count($dinamicos046) === 9 && array_column($dinamicos046, 'variable') === array_values(array_diff($prep046[2], ['@guardia'])));
$tablas046 = [];
foreach ($dinamicos046 as $d) {
    $ok = $d['desconocida'] === null
        && ($ejemplo046[$d['guarda']] ?? null) === $d['valor']
        && preg_match('/^(CREATE TABLE IF NOT EXISTS `tenant`\.(cuentas_config|cuentas|cuenta_abonos) \(|ALTER TABLE `tenant`\.(gastos|ecf_recibidos) ADD COLUMN )/', $d['sql']) === 1
        && preg_match('/REFERENCES (?!`tenant`\.)/', $d['sql']) === 0
        && balanceado($d['sql']);
    $chk("046: {$d['variable']} arma un CREATE TABLE o ADD COLUMN valido (guarda {$d['guarda']} = {$d['valor']})"
        . ($d['desconocida'] !== null ? " (variable sin ejemplo: {$d['desconocida']})" : ''), $ok);
    if ($mostrar) {
        echo "         {$d['sql']}\n";
    }
    foreach (tablas(str_replace('`tenant`.', '', $d['sql'])) as $t) {
        $tablas046[$t['nombre']] = $t['elementos'];
    }
}
// Lo que crea la 046 y lo que crea el snapshot deben ser las mismas tablas.
foreach (['cuentas_config', 'cuentas', 'cuenta_abonos'] as $tabla) {
    $de046 = array_map('strtoupper', $tablas046[$tabla] ?? []);
    $deSnapshot046 = array_map('strtoupper', $porNombre[$tabla] ?? []);
    $distinto046 = '';
    foreach (array_keys($de046 + $deSnapshot046) as $i) {
        if (($de046[$i] ?? '') !== ($deSnapshot046[$i] ?? '')) {
            $distinto046 = ' (046: ' . ($de046[$i] ?? 'nada') . ' | snapshot: ' . ($deSnapshot046[$i] ?? 'nada') . ')';
            break;
        }
    }
    $chk("046: {$tabla} queda igual que en el snapshot{$distinto046}", $de046 !== [] && $distinto046 === '');
}
// Las columnas que agrega, con el mismo tipo que en el snapshot.
foreach ([
    'gastos' => ['tipo_pago', 'fecha_limite_pago'],
    'ecf_recibidos' => ['tipo_pago', 'fecha_limite_pago', 'ncf_modificado', 'monto_neto'],
] as $tabla => $nuevas) {
    foreach ($nuevas as $col) {
        $deSnap = definicion($porNombre[$tabla] ?? [], $col);
        $deSnap = $deSnap === null ? null : strtoupper((string) preg_replace("/ COMMENT '.*$/i", '', $deSnap));
        $enMig = null;
        foreach ($dinamicos046 as $d) {
            if (preg_match('/^ALTER TABLE `tenant`\.' . $tabla . ' ADD COLUMN ' . $col . ' (.+)$/', trim($d['sql']), $m)) {
                $enMig = strtoupper((string) preg_replace("/ COMMENT '.*$/i", '', trim($m[1])));
            }
        }
        $chk("046: {$tabla}.{$col} igual que en el snapshot", $deSnap !== null && $enMig === $deSnap);
    }
}
$chk('verificador: la fila 046 pide las tres tablas y las seis columnas',
    preg_match("/SELECT '046', '046_cuentas\.sql',\s*'[^']*',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.TABLES\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME IN \('cuentas_config', 'cuentas', 'cuenta_abonos'\)\) = 3\s+"
        . "AND \(SELECT COUNT\(\*\) FROM information_schema\.COLUMNS\s+WHERE TABLE_SCHEMA = DATABASE\(\)\s+"
        . "AND \(\(TABLE_NAME = 'gastos' AND COLUMN_NAME IN \('tipo_pago', 'fecha_limite_pago'\)\)\s+"
        . "OR \(TABLE_NAME = 'ecf_recibidos' AND COLUMN_NAME IN \('tipo_pago', 'fecha_limite_pago', 'ncf_modificado', 'monto_neto'\)\)\)\) = 6/", $verificador) === 1);

echo "\n== Migracion 047 (como se pago una compra de contado) ==\n";
// Una columna en gastos. El codigo la tolera ausente (se guarda en un UPDATE aparte), pero va antes de subir la API.
$ruta047 = $raiz . '/db/migrations/047_gastos_metodo_pago.sql';
$hay047 = is_file($ruta047);
$chk('existe db/migrations/047_gastos_metodo_pago.sql', $hay047);
$mig047 = $hay047 ? sinComentarios((string) file_get_contents($ruta047)) : '';
preg_match_all('/^\s*PREPARE\s+(\w+)\s+FROM\s+(@\w+)\s*;/mi', $mig047, $prep047);
preg_match_all('/^\s*EXECUTE\s+(\w+)\s*;/mi', $mig047, $exec047);
preg_match_all('/^\s*DEALLOCATE\s+PREPARE\s+(\w+)\s*;/mi', $mig047, $deal047);
$chk('047: cada PREPARE tiene su EXECUTE y su DEALLOCATE', $prep047[1] !== [] && $prep047[1] === $exec047[1] && $prep047[1] === $deal047[1]);
$sent047 = sentencias($mig047);
$chk('047: la primera sentencia es SET @db := DATABASE() y la segunda la guardia (nombra gastos y ALTO_elige_la_base_de_la_empresa_en_el_panel)',
    count($sent047) > 2
    && $plano045($sent047[0]) === 'SET @db := DATABASE()'
    && str_starts_with($plano045($sent047[1]), 'SET @guardia := IF(')
    && str_contains($sent047[1], '.gastos LIMIT 1') && str_contains($sent047[1], 'ALTO_elige_la_base_de_la_empresa_en_el_panel'));
$selects047 = array_keys(array_filter($sent047, static fn(string $s): bool => stripos(ltrim($s), 'SELECT') === 0));
$ultima047 = $sent047 === [] ? '' : $sent047[count($sent047) - 1];
$chk('047: el unico SELECT de nivel superior es el ultimo y devuelve base, columnas y todo_ok',
    $sent047 !== [] && $selects047 === [count($sent047) - 1]
    && str_contains($ultima047, '@db AS base') && str_contains($ultima047, 'AS columnas') && str_contains($ultima047, 'AS todo_ok'));
$chk('047: ninguna sentencia de nivel superior cambia datos ni esquema (lo que cambia va en SQL armado)',
    $hay047 && array_filter($sent047, static fn(string $s): bool => preg_match('/^(UPDATE|DELETE|ALTER|DROP|TRUNCATE|INSERT)\b/i', ltrim($s)) === 1) === []);
$dinamicos047 = armarDinamicos($mig047, ['@db' => 'tenant', '@falta_gasto_metodo' => '1', '@rnc_obligatorio' => '1',
    '@rnc_tipo' => 'varchar(11)', '@rnc_cotejo' => ' CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci']);
$sinComentario047 = static fn(?string $def): ?string => $def === null ? null : strtoupper((string) preg_replace("/ COMMENT '.*$/i", '', trim($def)));
$enMig047 = preg_match('/^ALTER TABLE `tenant`\.gastos ADD COLUMN metodo_pago (.+)$/', trim($dinamicos047[0]['sql'] ?? ''), $m047) === 1 ? $sinComentario047($m047[1]) : null;
$deSnap047 = $sinComentario047(definicion($porNombre['gastos'] ?? [], 'metodo_pago'));
$chk('047: agrega gastos.metodo_pago, igual que en el snapshot (y solo si falta)', count($dinamicos047) === 2 && $deSnap047 !== null && $enMig047 === $deSnap047
    && ($dinamicos047[0]['guarda'] ?? '') === '@falta_gasto_metodo');
// El codigo guarda NULL en un gasto menor sin proveedor. La columna nacio NOT NULL (007): solo en Gratex estaba cambiada.
$chk('047: deja gastos.rnc_proveedor opcional con su mismo tipo y cotejo (solo si era obligatorio), como el snapshot',
    preg_match('/^ALTER TABLE `tenant`\.gastos MODIFY rnc_proveedor varchar\(11\) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL COMMENT \'/', trim($dinamicos047[1]['sql'] ?? '')) === 1
    && ($dinamicos047[1]['guarda'] ?? '') === '@rnc_obligatorio' && balanceado($dinamicos047[1]['sql'] ?? '')
    && $sinComentario047(definicion($porNombre['gastos'] ?? [], 'rnc_proveedor')) === 'VARCHAR(11) NULL');
$chk('verificador: la fila 047 pide gastos.metodo_pago y rnc_proveedor opcional',
    preg_match("/SELECT '047', '047_gastos_metodo_pago\.sql',\s*'[^']*',\s*"
        . "\(SELECT COUNT\(\*\) FROM information_schema\.COLUMNS\s+WHERE TABLE_SCHEMA = DATABASE\(\) AND TABLE_NAME = 'gastos'\s+"
        . "AND \(COLUMN_NAME = 'metodo_pago' OR \(COLUMN_NAME = 'rnc_proveedor' AND IS_NULLABLE = 'YES'\)\)\) = 2/", $verificador) === 1);

echo "\n== Master 029 (permisos de cuentas) ==\n";
$rutaM029 = $raiz . '/db/master_migrations/029_cuentas_permisos.sql';
$hayM029 = is_file($rutaM029);
$chk('existe db/master_migrations/029_cuentas_permisos.sql', $hayM029);
$m029 = $hayM029 ? sinComentarios((string) file_get_contents($rutaM029)) : '';
$sentM029 = sentencias($m029);
$chk('master 029: SET @db primero, guardia sobre tenants despues y el resultado armado (ningun SELECT de nivel superior)',
    count($sentM029) > 2 && $plano045($sentM029[0]) === 'SET @db := DATABASE()' && str_contains($sentM029[1], '.tenants LIMIT 1')
    && array_keys(array_filter($sentM029, static fn(string $s): bool => stripos(ltrim($s), 'SELECT') === 0)) === [] );
$chk('master 029: inserta cuentas-cobrar y cuentas-pagar al rol user de las empresas app, sin duplicar',
    str_contains($m029, "''cuentas-cobrar''") && str_contains($m029, "''cuentas-pagar''") && str_contains($m029, "t.tipo = ''app''")
    && str_contains($m029, "r.name = ''user''") && str_contains($m029, 'NOT EXISTS'));
$chk('verificador del master: la 029 no tiene fila (es solo datos)',
    !str_contains((string) file_get_contents($rutaVerificadorMaster), "'029'"));

printf("\n%d/%d OK\n", $total - $fallos, $total);
exit($fallos === 0 ? 0 : 1);
