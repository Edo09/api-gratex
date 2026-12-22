<?php

require_once __DIR__ . '/../Cobros/CobroReglas.php';
require_once __DIR__ . '/CuentaReglas.php';
require_once __DIR__ . '/CuentaSincronizador.php';

/**
 * Lo que se revisa antes de cambiar o borrar un documento que puede tener una cuenta (docs/modules/cuentas.md): con
 * abonos puestos a mano no se puede borrar, pasar a contado, bajar de lo abonado, cambiar su retencion o abono ni
 * fecharse antes del arranque. Las notas de credito no cuentan: se recalculan solas. Se llaman DENTRO de la transaccion del documento (bloquean la
 * cuenta). En una base sin las tablas de cuentas no hacen nada.
 *
 * $db es la conexion del documento (PDO); se declara object porque las pruebas de facturas usan un doble con los mismos
 * metodos.
 */
final class CuentaGuardas
{
    private const COLUMNAS = ['factura_id', 'gasto_id'];

    /**
     * @param callable():array{0:array,1:array} $comparar [antes, despues] para CuentaReglas::problemaCambio; solo se llama
     *        si hay abonos, para no leer de mas al editar un documento sin ellos.
     */
    public static function antesDeCambiar(object $db, string $columna, int $docId, callable $comparar): ?string
    {
        $abonado = array_sum(array_column(self::cuentas($db, $columna, $docId), 'abonado_c'));
        if ($abonado <= 0) {
            return null;
        }
        [$antes, $despues] = $comparar();
        $arranque = isset($despues['fecha'])
            ? ($db->query('SELECT fecha_arranque FROM cuentas_config WHERE id = 1')->fetchColumn() ?: null)
            : null;
        return CuentaReglas::problemaCambio($antes, $despues, $abonado, $columna === 'gasto_id',
            $arranque === null ? null : substr((string) $arranque, 0, 10));
    }

    /** null = se puede borrar; entonces la cuenta se borra o, si tuvo abonos a mano, queda anulada. */
    public static function antesDeBorrar(object $db, string $columna, int $docId): ?string
    {
        $esCompra = $columna === 'gasto_id';
        $cuentas = self::cuentas($db, $columna, $docId);
        if (array_sum(array_column($cuentas, 'abonado_c')) > 0) {
            return $esCompra
                ? 'Esta compra tiene abonos en Por pagar: no se puede borrar. Anula esos abonos primero.'
                : 'Esta factura tiene abonos en Por cobrar: no se puede borrar. Anula esos abonos primero.';
        }
        if ($cuentas !== []) {
            $sincronizador = new CuentaSincronizador($db, '');
            foreach ($cuentas as $c) {
                $sincronizador->retirar($c['id'], $esCompra ? 'La compra se borró.' : 'La factura se borró.');
            }
        }
        return null;
    }

    /** @return list<array{id:int,abonado_c:int}> las cuentas del documento, bloqueadas; abonado_c = sus abonos a mano vigentes */
    private static function cuentas(object $db, string $columna, int $docId): array
    {
        if (!in_array($columna, self::COLUMNAS, true)) {
            throw new InvalidArgumentException("columna de cuenta desconocida: {$columna}");
        }
        $sql = "SELECT c.id, (SELECT COALESCE(SUM(a.monto), 0) FROM cuenta_abonos a
                               WHERE a.cuenta_id = c.id AND a.automatico = 0 AND a.anulado_at IS NULL) AS manual
                  FROM cuentas c WHERE c.{$columna} = :id"
            . ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '');
        try {
            $st = $db->prepare($sql);
            $st->execute([':id' => $docId]);
            $filas = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (CuentaSincronizador::faltaTabla($e)) {
                return [];
            }
            throw $e;
        }
        return array_map(static fn(array $f): array => ['id' => (int) $f['id'], 'abonado_c' => CobroReglas::centavosDb($f['manual'])], $filas);
    }
}
