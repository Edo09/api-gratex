<?php

require_once __DIR__ . '/CuentaReglas.php';

/**
 * CuentaSincronizador — deja las cuentas de una empresa como dicen sus documentos (docs/modules/cuentas.md).
 *
 * Corre al abrir Por cobrar o Por pagar, no al emitir: retira las cuentas que dejaron de valer, pone al dia las de los
 * documentos que cambiaron y crea las que faltan. Se puede repetir sin efectos dobles. Cada cuenta se escribe en su
 * propia transaccion, y una que otra sesion creo primero se ignora (los indices unicos de cuentas).
 */
final class CuentaSincronizador
{
    /** Tipos de e-CF de venta que se cobran (la nota de debito, 33, es su propia cuenta). */
    public const TIPOS_VENTA = ['31', '32', '33', '44', '45', '46'];

    /** Motivo de los abonos automaticos que se anulan junto con su cuenta. */
    public const MOTIVO_CUENTA_ANULADA = 'La cuenta se anuló.';

    public const AVISO_NO_ACEPTADA = 'La DGII no aceptó este comprobante. Si registraste la compra otra vez, pasa esta a contado para no contarla dos veces.';
    public const AVISO_RECIBIDO_CONTADO = 'El e-CF recibido dice que fue de contado y esta cuenta ya tiene abonos.';

    private const VIVE = 'vive';
    private const INVALIDO = 'invalido';
    private const FUERA = 'fuera';

    /** @var callable(): string la hora de RD como 'Y-m-d H:i:s' */
    private $reloj;

    public function __construct(private PDO $db, private string $ambiente, ?callable $reloj = null)
    {
        $this->reloj = $reloj ?? static fn(): string => date('Y-m-d H:i:s');
    }

    /** Pone al dia todas las cuentas. Sin fecha de arranque no hay nada que llevar. */
    public function sincronizar(): void
    {
        $arranque = $this->arranque();
        if ($arranque === null) {
            return;
        }
        $this->cobrar($arranque);
        $this->pagar($arranque);
        $this->aplicarNotas();
    }

    /** Vuelve a derivar una cuenta desde su documento (antes de abonarle). Un saldo inicial no tiene documento. */
    public function revisarCuenta(int $cuentaId): void
    {
        $arranque = $this->arranque();
        $cuenta = $this->filas('SELECT * FROM cuentas WHERE id = :id', [':id' => $cuentaId])[0] ?? null;
        if ($arranque === null || $cuenta === null) {
            return;
        }
        if ($cuenta['origen'] === 'factura') {
            $id = $cuenta['factura_id'] === null ? null : (int) $cuenta['factura_id'];
            $f = $id === null ? null : ($this->facturas('f.id = :id', [':id' => $id])[$id] ?? null);
            $ajustes = $id === null ? [] : ($this->ajustes('f.id = :id', [':id' => $id])[$id] ?? []);
            $this->aplicarFactura($cuenta, $f, $ajustes, $arranque);
        } elseif ($cuenta['origen'] !== 'saldo') {
            $this->pagar($arranque, $cuenta);
        }
        $this->aplicarNotas($cuentaId);
    }

    /**
     * Las notas de credito de una cuenta, con lo que se aplico y lo que sobra (no se maneja saldo a favor).
     *
     * @return list<array{ncf:string,fecha:string,monto_c:int,aplicado_c:int,excedente_c:int}>
     */
    public function notasDeCuenta(int $cuentaId): array
    {
        $cuenta = $this->filas('SELECT * FROM cuentas WHERE id = :id', [':id' => $cuentaId])[0] ?? null;
        $clave = $cuenta === null || $cuenta['anulada_at'] !== null ? null : self::claveNota($cuenta);
        if ($clave === null) {
            return [];
        }
        $aplicado = [];
        foreach ($this->automaticos($cuentaId) as $a) {
            $aplicado[$a['nota_ref']] = CobroReglas::centavosDb($a['monto']);
        }
        $notas = [];
        foreach ($this->notas()[$clave] ?? [] as $n) {
            $monto = $this->montoNota($n);
            $ap = $aplicado[$n['ref']] ?? 0;
            $notas[] = ['ncf' => $n['ncf'], 'fecha' => $n['fecha'], 'monto_c' => $monto, 'aplicado_c' => $ap, 'excedente_c' => $monto - $ap];
        }
        return $notas;
    }

    /** El documento de la cuenta se borra: con abonos puestos a mano (aunque anulados) se anula; si no, se borra. */
    public function retirar(int $cuentaId, string $motivo): void
    {
        $c = $this->filas('SELECT * FROM cuentas WHERE id = :id', [':id' => $cuentaId])[0] ?? null;
        if ($c !== null) {
            $this->aplicar($c, self::FUERA, $motivo, null, []);
        }
    }

    /**
     * Como se llega al monto de una cuenta: el total del documento y lo que se le resta. Centavos. Compra, saldo
     * inicial o documento que ya no se puede leer: el monto de la cuenta, sin restas.
     *
     * @return array{total_c:int,retencion_itbis_c:int,retencion_isr_c:int,abono_documento_c:int}
     */
    public function desglose(array $cuenta): array
    {
        $d = ['total_c' => CobroReglas::centavosDb($cuenta['monto']), 'retencion_itbis_c' => 0, 'retencion_isr_c' => 0, 'abono_documento_c' => 0];
        $xml = null;
        if ($cuenta['origen'] === 'recibido' && $cuenta['recibido_id'] !== null) {
            $xml = $this->xmlDe('ecf_recibidos', (int) $cuenta['recibido_id']);
        } elseif ($cuenta['origen'] === 'factura' && $cuenta['factura_id'] !== null) {
            $id = (int) $cuenta['factura_id'];
            $f = $this->filas('SELECT tipo_ecf, total, xml_firmado FROM facturas WHERE id = :id', [':id' => $id])[0] ?? null;
            if ($f !== null && $f['tipo_ecf'] === null) {
                $ajustes = $this->ajustes('f.id = :id', [':id' => $id])[$id] ?? [];
                $d['total_c'] = CobroReglas::centavosDb($f['total']);
                $d['retencion_isr_c'] = CobroReglas::centavosDb($ajustes['retencion_isr'] ?? 0);
                $d['abono_documento_c'] = CobroReglas::centavosDb($ajustes['abono'] ?? 0);
            }
            $xml = $f === null || $f['tipo_ecf'] === null ? null : (string) $f['xml_firmado'];
        }
        $x = $xml === null ? null : CuentaReglas::leerXmlEcf($xml);
        if ($x !== null) {
            $d = ['total_c' => $x['total_c'], 'retencion_itbis_c' => $x['itbis_retenido_c'], 'retencion_isr_c' => $x['isr_retenido_c'], 'abono_documento_c' => 0];
        }
        return $d;
    }

    // ------------------------------------------------------------------------
    // Por cobrar
    // ------------------------------------------------------------------------

    private function cobrar(string $arranque): void
    {
        $donde = 'f.tipo_pago = 2 AND f.date >= :arranque';
        $facturas = $this->facturas($donde . " AND (f.tipo_ecf IS NULL OR f.tipo_ecf IN ('" . implode("','", self::TIPOS_VENTA) . "'))", [':arranque' => $arranque]);
        $ajustes = $this->ajustes($donde, [':arranque' => $arranque]);

        // Primero se retira y se pone al dia lo que ya hay; despues se crea lo que falta.
        $conCuenta = [];
        foreach ($this->filas("SELECT * FROM cuentas WHERE origen = 'factura' ORDER BY id") as $cuenta) {
            $id = $cuenta['factura_id'] === null ? null : (int) $cuenta['factura_id'];
            $f = null;
            if ($id !== null) {
                $conCuenta[$id] = true;
                // La que ya no esta entre las candidatas se lee sola, para decir por que salio.
                $f = $facturas[$id] ?? $this->facturas('f.id = :id', [':id' => $id])[$id] ?? null;
            }
            $this->aplicarFactura($cuenta, $f, $ajustes[$id] ?? [], $arranque);
        }
        foreach ($facturas as $id => $f) {
            if (!isset($conCuenta[$id])) {
                $this->aplicarFactura(null, $f, $ajustes[$id] ?? [], $arranque);
            }
        }
    }

    private function aplicarFactura(?array $cuenta, ?array $f, array $ajustes, string $arranque): void
    {
        [$juicio, $motivo] = $this->juzgarFactura($f, $arranque);
        $datos = null;
        if ($juicio === self::VIVE) {
            // Un e-CF no cambia: su XML solo se lee al crear la cuenta o al revivirla.
            $completo = $f['tipo_ecf'] === null || $cuenta === null || $cuenta['anulada_at'] !== null;
            $datos = $this->datosFactura($f, $ajustes, $completo);
            if ($datos === null) {
                [$juicio, $motivo] = [self::FUERA, 'La factura ya no deja nada por cobrar.'];
            }
        }
        $base = ['tipo' => 'cobrar', 'origen' => 'factura', 'factura_id' => $f === null ? null : (int) $f['id']];
        $this->aplicar($cuenta, $juicio, $motivo, $datos, $base);
    }

    /** @return array{0:string,1:string} si la factura se cobra y, si no, el motivo para anular su cuenta */
    private function juzgarFactura(?array $f, string $arranque): array
    {
        if ($f === null) {
            return [self::FUERA, 'La factura se borró.'];
        }
        if ((int) $f['tipo_pago'] !== 2) {
            return [self::FUERA, 'La factura pasó a contado.'];
        }
        if (substr((string) $f['date'], 0, 10) < $arranque) {
            return [self::FUERA, 'La factura es anterior a la fecha de arranque.'];
        }
        if ($f['tipo_ecf'] === null) {
            return [self::VIVE, ''];
        }
        if (!in_array((string) $f['tipo_ecf'], self::TIPOS_VENTA, true)) {
            return [self::FUERA, 'Este comprobante no se cobra.'];
        }
        if ((string) $f['ambiente_dgii'] !== $this->ambiente) {
            return [self::FUERA, 'El comprobante es de otro ambiente.'];
        }
        $estado = strtoupper(trim((string) $f['estado_dgii']));
        if (CuentaReglas::ventaValida($estado, $f['pos_idempotency_key'] !== null)) {
            return [self::VIVE, ''];
        }
        if (str_ends_with($estado, '_ARCHIVADO')) {
            return [self::INVALIDO, 'El comprobante se reemplazó al volver a enviarlo.'];
        }
        if (in_array($estado, EstadosEcf::EN_VUELO, true)) {
            return [self::INVALIDO, 'El comprobante todavía no llega a la DGII.'];
        }
        return [self::INVALIDO, "La DGII no aceptó el comprobante ({$estado})."];
    }

    /** Lo que dice la factura sobre su cuenta; null si no queda nada por cobrar. Sin $completo, solo el tercero. */
    private function datosFactura(array $f, array $ajustes, bool $completo): ?array
    {
        $datos = [
            'client_id' => $f['cl_id'] === null ? null : (int) $f['cl_id'],
            'tercero_nombre' => self::primero($f['cl_razon'], $f['cl_empresa'], $f['cl_contacto'], $f['client_name']),
            'tercero_rnc' => self::digitos($f['cl_rnc']),
        ];
        if (!$completo) {
            return $datos;
        }
        $esEcf = $f['tipo_ecf'] !== null;
        $limite = null;
        if ($esEcf) {
            $xml = CuentaReglas::leerXmlEcf($this->xmlDe('facturas', (int) $f['id']));
            $monto = $xml['neto_c'] ?? CobroReglas::centavosDb($f['total']);
            $limite = $xml['fecha_limite'] ?? null;
        } else {
            $monto = CuentaReglas::montoSimple(CobroReglas::centavosDb($f['total']), $ajustes);
        }
        if ($monto <= 0) {
            return null;
        }
        $fecha = substr((string) $f['date'], 0, 10);
        return $datos + [
            'documento' => mb_substr($esEcf ? (string) $f['e_ncf'] : self::primero($f['NCF'], $f['no_factura']), 0, CuentaReglas::MAX_DOCUMENTO),
            'tipo_documento' => $esEcf ? 'E' . $f['tipo_ecf'] : 'Factura',
            'fecha' => $fecha,
            'fecha_vencimiento' => CuentaReglas::vence($fecha, $limite, $f['dias_credito'] === null ? null : (int) $f['dias_credito']),
            'monto' => CobroReglas::aDecimal($monto),
        ];
    }

    /** @return array<int,array> las facturas que cumplan $donde, con la ficha del cliente, por id */
    private function facturas(string $donde, array $params): array
    {
        $sql = 'SELECT f.id, f.no_factura, f.date, f.client_name, f.total, f.tipo_pago, f.dias_credito, f.NCF, f.tipo_ecf, f.e_ncf,
                       f.estado_dgii, f.ambiente_dgii, f.pos_idempotency_key,
                       c.id AS cl_id, c.razon_social AS cl_razon, c.company_name AS cl_empresa, c.client_name AS cl_contacto, c.rnc AS cl_rnc
                  FROM facturas f LEFT JOIN clients c ON c.id = f.client_id
                 WHERE ' . $donde . ' ORDER BY f.id';
        $porId = [];
        foreach ($this->filas($sql, $params) as $f) {
            $porId[(int) $f['id']] = $f;
        }
        return $porId;
    }

    /** Cargos y abonos de las facturas simples que cumplan $donde: [factura_id => [concepto => monto]]. Sin la 045, nada. */
    private function ajustes(string $donde, array $params): array
    {
        try {
            $filas = $this->filas('SELECT a.factura_id, a.concepto, a.monto FROM factura_ajustes a
                                     JOIN facturas f ON f.id = a.factura_id WHERE f.tipo_ecf IS NULL AND ' . $donde, $params);
        } catch (PDOException $e) {
            if (!self::faltaTabla($e)) {
                throw $e;
            }
            return [];
        }
        $porFactura = [];
        foreach ($filas as $a) {
            $porFactura[(int) $a['factura_id']][$a['concepto']] = $a['monto'];
        }
        return $porFactura;
    }

    // ------------------------------------------------------------------------
    // Por pagar
    // ------------------------------------------------------------------------

    /**
     * Las compras a credito y los e-CF recibidos. La misma compra por las dos puertas (mismo RNC y NCF) es una sola
     * cuenta y manda el e-CF recibido. Con $solo, se revisa nada mas la cuenta de esa compra.
     */
    private function pagar(string $arranque, ?array $solo = null): void
    {
        $this->leerRecibidos($arranque);
        [$recibidos, $compras, $cuentas] = $this->documentosPorPagar($arranque, $solo);

        // Cada compra es un grupo: su e-CF recibido ('r') y la compra registrada ('g'), o uno de los dos.
        $grupos = [];
        foreach ($recibidos as $r) {
            $grupos[CuentaReglas::claveCompra($r['rnc_emisor'], $r['e_ncf']) ?? "r{$r['id']}"]['r'] ??= $r;
        }
        foreach ($compras as $g) {
            if (str_ends_with(strtoupper((string) $g['estado_dgii']), '_ARCHIVADO')) {
                continue;
            }
            $k = CuentaReglas::claveCompra($g['rnc_proveedor'], $g['ncf']) ?? "g{$g['id']}";
            // La misma compra escrita dos veces (RNC con y sin guiones) cuenta una: la que sea a credito, o la primera.
            $otra = $grupos[$k]['g'] ?? null;
            if ($otra === null || ((int) $otra['tipo_pago'] !== 2 && (int) $g['tipo_pago'] === 2)) {
                $grupos[$k]['g'] = $g;
            }
        }

        [$asignadas, $sobrantes, $refs] = self::asignar($grupos, $cuentas);
        $retirar = [];
        $escribir = [];
        foreach ($sobrantes as $c) {
            $motivo = $c['gasto_id'] === null && $c['recibido_id'] === null ? 'La compra se borró.'
                : 'La compra ya no se cuenta: se reemplazó, tiene otra cuenta o quedó fuera del periodo.';
            $retirar[] = [$this->soltar($c, $refs), self::FUERA, $motivo];
        }
        foreach ($grupos as $k => $grupo) {
            $cuenta = $asignadas[$k] ?? null;
            [$juicio, $motivo, $datos] = $this->juzgarCompra($grupo, str_contains((string) $k, '|') ? (string) $k : null, $cuenta);
            if ($juicio === self::VIVE) {
                $escribir[] = [$cuenta, $datos];
            } elseif ($cuenta !== null) {
                $retirar[] = [$cuenta, $juicio, $motivo];
            }
        }

        // Primero se retira (libera las claves de compra); despues se pone al dia y se crea.
        $toca = static fn(?array $c): bool => $solo === null || ($c !== null && (int) $c['id'] === (int) $solo['id']);
        foreach ($retirar as [$cuenta, $juicio, $motivo]) {
            if ($toca($cuenta)) {
                $this->aplicar($cuenta, $juicio, $motivo, null, []);
            }
        }
        foreach ($escribir as [$cuenta, $datos]) {
            if ($toca($cuenta)) {
                $this->aplicar($cuenta, self::VIVE, '', $datos, ['tipo' => 'pagar']);
            }
        }
    }

    /** Lee una sola vez del XML de cada e-CF recibido su condicion, fecha limite, lo que se debe y la nota que corrige. */
    private function leerRecibidos(string $arranque): void
    {
        $pendientes = $this->filas('SELECT id FROM ecf_recibidos WHERE tipo_pago IS NULL AND ambiente = :amb AND fecha_emision >= :arranque',
            [':amb' => $this->ambiente, ':arranque' => $arranque]);
        if ($pendientes === []) {
            return;
        }
        $st = $this->db->prepare('UPDATE ecf_recibidos SET tipo_pago = :p, fecha_limite_pago = :l, ncf_modificado = :n, monto_neto = :m
                                   WHERE id = :id AND tipo_pago IS NULL');
        foreach ($pendientes as $fila) {
            // XML ilegible o sin TipoPago: 0, y no se vuelve a leer.
            $x = CuentaReglas::leerXmlEcf($this->xmlDe('ecf_recibidos', (int) $fila['id']));
            $st->execute([':p' => $x['tipo_pago'] ?? 0, ':l' => $x['fecha_limite'] ?? null, ':n' => $x['ncf_modificado'] ?? null,
                ':m' => $x === null ? null : CobroReglas::aDecimal($x['neto_c']), ':id' => (int) $fila['id']]);
        }
    }

    /** @return array{0:list<array>,1:list<array>,2:array<int,array>} e-CF recibidos, compras y cuentas por pagar (por id) */
    private function documentosPorPagar(string $arranque, ?array $solo): array
    {
        $amb = [':amb' => $this->ambiente, ':arranque' => $arranque];
        $deR = $deG = $deC = '';
        $pr = $pg = $pc = [];
        if ($solo !== null) {
            $clave = $solo['clave_compra'];
            $ncf = $clave === null ? $solo['documento'] : substr($clave, strpos($clave, '|') + 1);
            $deR = ' AND (id = :rid OR e_ncf = :ncf)';
            $pr = [':rid' => $solo['recibido_id'], ':ncf' => $ncf];
            $deG = ' AND (id = :gid OR ncf = :ncf)';
            $pg = [':gid' => $solo['gasto_id'], ':ncf' => $ncf];
            $deC = ' AND (id = :id OR gasto_id = :gid OR recibido_id = :rid OR clave_compra = :clave)';
            $pc = [':id' => $solo['id'], ':gid' => $solo['gasto_id'], ':rid' => $solo['recibido_id'], ':clave' => $clave];
        }
        $recibidos = $this->filas("SELECT id, tipo_ecf, e_ncf, rnc_emisor, razon_social_emisor, fecha_emision, estado, aprobacion_comercial,
                                          tipo_pago, fecha_limite_pago, monto_neto
                                     FROM ecf_recibidos WHERE ambiente = :amb AND fecha_emision >= :arranque
                                      AND (tipo_ecf IS NULL OR tipo_ecf <> '34'){$deR} ORDER BY id", $amb + $pr);
        $compras = $this->filas("SELECT id, tipo_gasto, ncf, rnc_proveedor, nombre_proveedor, fecha, total, estado_dgii, tipo_pago, fecha_limite_pago
                                   FROM gastos WHERE categoria = 'facturas_proveedores' AND tipo_gasto <> 'E34'
                                    AND ambiente = :amb AND fecha >= :arranque{$deG} ORDER BY id", $amb + $pg);
        $cuentas = [];
        foreach ($this->filas("SELECT * FROM cuentas WHERE tipo = 'pagar' AND origen <> 'saldo'{$deC} ORDER BY id", $pc) as $c) {
            $cuentas[(int) $c['id']] = $c;
        }
        return [$recibidos, $compras, $cuentas];
    }

    /**
     * Que cuenta es la de cada compra: primero por su recibido, despues por su compra registrada y al final por la clave.
     *
     * @return array{0:array<string,array>,1:array<int,array>,2:array} [grupo => cuenta], las que sobran y el grupo de cada documento
     */
    private static function asignar(array $grupos, array $cuentas): array
    {
        $refs = ['recibido_id' => [], 'gasto_id' => [], 'clave_compra' => []];
        foreach ($grupos as $k => $g) {
            if (isset($g['r'])) {
                $refs['recibido_id'][(int) $g['r']['id']] = $k;
            }
            if (isset($g['g'])) {
                $refs['gasto_id'][(int) $g['g']['id']] = $k;
            }
            $refs['clave_compra'][$k] = $k;
        }
        $asignadas = [];
        foreach (['recibido_id', 'gasto_id', 'clave_compra'] as $ref) {
            foreach ($cuentas as $id => $c) {
                $k = $c[$ref] === null ? null : ($refs[$ref][$c[$ref]] ?? null);
                if ($k !== null && !isset($asignadas[$k])) {
                    $asignadas[$k] = $c;
                    unset($cuentas[$id]);
                }
            }
        }
        return [$asignadas, $cuentas, $refs];
    }

    /** Una cuenta que sobra suelta los documentos que ahora lleva otra (los indices unicos no dejan repetirlos). */
    private function soltar(array $cuenta, array $refs): array
    {
        $sueltas = [];
        foreach (['gasto_id', 'recibido_id'] as $ref) {
            if ($cuenta[$ref] !== null && isset($refs[$ref][$cuenta[$ref]])) {
                $sueltas[$ref] = null;
            }
        }
        if ($sueltas !== []) {
            $this->enTransaccion(fn() => $this->actualizar((int) $cuenta['id'], $sueltas));
        }
        return $sueltas + $cuenta;
    }

    /** @return array{0:string,1:string,2:?array} si la compra se debe, por que no, y los datos de su cuenta */
    private function juzgarCompra(array $grupo, ?string $clave, ?array $cuenta): array
    {
        $r = $grupo['r'] ?? null;
        $g = $grupo['g'] ?? null;
        $recibido = $r === null ? null : CuentaReglas::estadoRecibido((string) $r['estado'], $r['aprobacion_comercial']);
        if ($recibido === 'rechazado_por_la_empresa') {
            return [self::FUERA, 'La empresa rechazó el e-CF recibido.', null];
        }
        if ($recibido === 'vale' && (int) $r['tipo_pago'] !== 0) {
            return $this->juzgarRecibido($r, $g, $clave, $cuenta);
        }
        if ($g === null) {
            return [self::FUERA, 'El e-CF recibido no llegó bien.', null];
        }
        if ((int) $g['tipo_pago'] !== 2) {
            return [self::FUERA, 'La compra pasó a contado.', null];
        }
        $monto = CobroReglas::centavosDb($g['total']);
        if ($monto <= 0) {
            return [self::FUERA, 'La compra ya no deja nada por pagar.', null];
        }
        $noAceptada = in_array($g['tipo_gasto'], ['E41', 'E47'], true)
            && in_array(strtoupper((string) $g['estado_dgii']), ['RECHAZADO', 'NO_ENCONTRADO'], true);
        $fecha = substr((string) $g['fecha'], 0, 10);
        return [self::VIVE, '', [
            'origen' => 'gasto', 'gasto_id' => (int) $g['id'], 'recibido_id' => null, 'clave_compra' => $clave, 'client_id' => null,
            'tercero_nombre' => (string) $g['nombre_proveedor'], 'tercero_rnc' => self::digitos($g['rnc_proveedor']),
            'documento' => mb_substr(self::primero($g['ncf']) ?: 'Por emitir', 0, CuentaReglas::MAX_DOCUMENTO), 'tipo_documento' => $g['tipo_gasto'],
            'fecha' => $fecha, 'fecha_vencimiento' => CuentaReglas::vence($fecha, $g['fecha_limite_pago']),
            'monto' => CobroReglas::aDecimal($monto), 'aviso' => $noAceptada ? self::AVISO_NO_ACEPTADA : null,
        ]];
    }

    /** El e-CF recibido manda: su condicion y lo que dice que se debe. */
    private function juzgarRecibido(array $r, ?array $g, ?string $clave, ?array $cuenta): array
    {
        $refs = ['origen' => 'recibido', 'recibido_id' => (int) $r['id'], 'gasto_id' => $g === null ? null : (int) $g['id']];
        $abonos = $cuenta === null ? 0 : $this->abonosManuales((int) $cuenta['id']);
        if ((int) $r['tipo_pago'] !== 2) {
            // De contado no se debe. Una cuenta que ya tiene abonos se queda, para no perderlos, y se avisa.
            return $abonos > 0 && $cuenta['anulada_at'] === null
                ? [self::VIVE, '', $refs + ['aviso' => self::AVISO_RECIBIDO_CONTADO]]
                : [self::FUERA, 'El e-CF recibido dice que fue de contado.', null];
        }
        $monto = $r['monto_neto'] === null ? 0 : CobroReglas::centavosDb($r['monto_neto']);
        if ($monto <= 0) {
            return [self::FUERA, 'La compra ya no deja nada por pagar.', null];
        }
        $aviso = $abonos > $monto
            ? 'El e-CF recibido dice que se deben ' . CobroReglas::texto($monto) . ' y ya hay ' . CobroReglas::texto($abonos) . ' abonados.'
            : null;
        $fecha = substr((string) $r['fecha_emision'], 0, 10);
        return [self::VIVE, '', $refs + [
            'clave_compra' => $clave, 'client_id' => null,
            'tercero_nombre' => self::primero($r['razon_social_emisor'], $g['nombre_proveedor'] ?? null, $r['rnc_emisor']),
            'tercero_rnc' => self::digitos($r['rnc_emisor']),
            'documento' => mb_substr(self::primero($r['e_ncf']) ?: 'Sin NCF', 0, CuentaReglas::MAX_DOCUMENTO), 'tipo_documento' => 'E' . $r['tipo_ecf'],
            'fecha' => $fecha, 'fecha_vencimiento' => CuentaReglas::vence($fecha, $r['fecha_limite_pago']),
            'monto' => CobroReglas::aDecimal($monto), 'aviso' => $aviso,
        ]];
    }

    /** Centavos de los abonos puestos a mano que siguen vigentes. */
    private function abonosManuales(int $cuentaId): int
    {
        return CobroReglas::centavosDb($this->filas('SELECT COALESCE(SUM(monto), 0) AS total FROM cuenta_abonos
            WHERE cuenta_id = :c AND automatico = 0 AND anulado_at IS NULL', [':c' => $cuentaId])[0]['total']);
    }

    // ------------------------------------------------------------------------
    // Notas de credito
    // ------------------------------------------------------------------------

    /** Aplica las notas de credito a las cuentas abiertas de documentos (o a $soloCuenta). */
    private function aplicarNotas(?int $soloCuenta = null): void
    {
        $notas = $this->notas();
        $conAutomaticos = array_flip(array_map('intval', array_column(
            $this->filas('SELECT DISTINCT cuenta_id FROM cuenta_abonos WHERE automatico = 1 AND anulado_at IS NULL'), 'cuenta_id')));
        $usadas = [];
        foreach ($this->filas("SELECT * FROM cuentas WHERE origen <> 'saldo' AND anulada_at IS NULL ORDER BY id") as $c) {
            // Cada nota va a una sola cuenta: la mas vieja de ese documento.
            $clave = self::claveNota($c);
            $suyas = [];
            if ($clave !== null && !isset($usadas[$clave])) {
                $suyas = $notas[$clave] ?? [];
                $usadas[$clave] = true;
            }
            $id = (int) $c['id'];
            if (($suyas !== [] || isset($conAutomaticos[$id])) && ($soloCuenta === null || $soloCuenta === $id)) {
                $this->aplicarNotasA($id, $suyas);
            }
        }
    }

    /**
     * Reparte las notas, por fecha, en lo que los abonos puestos a mano dejan libre. Un abono nunca se edita: si el
     * monto cambia o la nota deja de valer, se anula (soltando nota_ref) y se crea otro si toca.
     */
    private function aplicarNotasA(int $cuentaId, array $notas): void
    {
        $this->enTransaccion(function () use ($cuentaId, $notas): void {
            $cuenta = $this->filas('SELECT * FROM cuentas WHERE id = :id' . $this->paraActualizar(), [':id' => $cuentaId])[0] ?? null;
            if ($cuenta === null || $cuenta['anulada_at'] !== null) {
                return;
            }
            $libre = CobroReglas::centavosDb($cuenta['monto']) - $this->abonosManuales($cuentaId);
            $deseados = [];
            foreach ($notas as $n) {
                $aplica = min($this->montoNota($n), $libre);
                if ($aplica > 0) {
                    $deseados[$n['ref']] = ['monto_c' => $aplica, 'fecha' => $n['fecha'], 'ncf' => $n['ncf']];
                    $libre -= $aplica;
                }
            }
            $validas = array_column($notas, 'ref');
            $cambio = false;
            foreach ($this->automaticos($cuentaId) as $a) {
                $d = $deseados[$a['nota_ref']] ?? null;
                if ($d !== null && CobroReglas::centavosDb($a['monto']) === $d['monto_c']) {
                    unset($deseados[$a['nota_ref']]);
                    continue;
                }
                $motivo = !in_array($a['nota_ref'], $validas, true) ? 'La nota de crédito dejó de valer.'
                    : 'La nota de crédito se volvió a repartir: cambió lo que queda por pagar.';
                $this->db->prepare('UPDATE cuenta_abonos SET anulado_at = :a, motivo_anulacion = :m, nota_ref = NULL WHERE id = :id')
                    ->execute([':a' => ($this->reloj)(), ':m' => $motivo, ':id' => $a['id']]);
                $cambio = true;
            }
            foreach ($deseados as $ref => $d) {
                try {
                    $this->db->prepare("INSERT INTO cuenta_abonos (cuenta_id, monto, fecha, metodo, automatico, nota_ref, nota_ncf, created_at)
                                         VALUES (:c, :m, :f, 'nota_credito', 1, :r, :n, :t)")
                        ->execute([':c' => $cuentaId, ':m' => CobroReglas::aDecimal($d['monto_c']), ':f' => $d['fecha'], ':r' => $ref,
                            ':n' => mb_substr($d['ncf'], 0, 19), ':t' => ($this->reloj)()]);
                    $cambio = true;
                } catch (PDOException $e) {
                    // La nota esta aplicada en otra cuenta que todavia no la solto: se aplica en la proxima vuelta.
                    if (!self::esDuplicado($e)) {
                        throw $e;
                    }
                }
            }
            if ($cambio) {
                $this->recalcularAbonado($cuentaId);
            }
        });
    }

    /** @return array<string,list<array>> las notas de credito que valen, por la clave de la cuenta que corrigen */
    private function notas(): array
    {
        $por = [];
        foreach ($this->filas("SELECT id, date, e_ncf, ncf_modificado, total, estado_dgii, pos_idempotency_key FROM facturas
                                WHERE tipo_ecf = '34' AND ambiente_dgii = :amb AND ncf_modificado IS NOT NULL ORDER BY date, id",
                             [':amb' => $this->ambiente]) as $f) {
            if (CuentaReglas::ventaValida((string) $f['estado_dgii'], $f['pos_idempotency_key'] !== null)) {
                $por['c|' . strtoupper(trim($f['ncf_modificado']))][] = ['ref' => "factura:{$f['id']}", 'ncf' => (string) $f['e_ncf'],
                    'fecha' => substr((string) $f['date'], 0, 10), 'factura_id' => (int) $f['id'], 'total' => $f['total']];
            }
        }
        foreach ($this->filas("SELECT id, e_ncf, rnc_emisor, ncf_modificado, fecha_emision, monto_neto, estado, aprobacion_comercial
                                 FROM ecf_recibidos WHERE tipo_ecf = '34' AND ambiente = :amb AND ncf_modificado IS NOT NULL
                                ORDER BY fecha_emision, id", [':amb' => $this->ambiente]) as $r) {
            if (CuentaReglas::estadoRecibido((string) $r['estado'], $r['aprobacion_comercial']) === 'vale') {
                $por['p|' . self::digitos($r['rnc_emisor']) . '|' . strtoupper(trim($r['ncf_modificado']))][] = ['ref' => "recibido:{$r['id']}",
                    'ncf' => (string) $r['e_ncf'], 'fecha' => substr((string) $r['fecha_emision'], 0, 10), 'monto' => $r['monto_neto']];
            }
        }
        return $por;
    }

    /** Lo que descuenta una nota: la de venta, el neto de su XML (o su total); la recibida, lo leido de su XML. */
    private function montoNota(array $n): int
    {
        if (isset($n['factura_id'])) {
            $x = CuentaReglas::leerXmlEcf($this->xmlDe('facturas', $n['factura_id']));
            return $x['neto_c'] ?? CobroReglas::centavosDb($n['total']);
        }
        return $n['monto'] === null ? 0 : CobroReglas::centavosDb($n['monto']);
    }

    /** Con que clave busca sus notas una cuenta: el e-NCF de la venta, o RNC y NCF del proveedor. Los saldos, ninguna. */
    private static function claveNota(array $cuenta): ?string
    {
        if ($cuenta['origen'] === 'saldo') {
            return null;
        }
        $documento = strtoupper(trim((string) $cuenta['documento']));
        if ($cuenta['tipo'] === 'cobrar') {
            return "c|{$documento}";
        }
        return $cuenta['tercero_rnc'] === null ? null : "p|{$cuenta['tercero_rnc']}|{$documento}";
    }

    private function automaticos(int $cuentaId): array
    {
        return $this->filas('SELECT * FROM cuenta_abonos WHERE cuenta_id = :c AND automatico = 1 AND anulado_at IS NULL ORDER BY id', [':c' => $cuentaId]);
    }

    private function paraActualizar(): string
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }

    // ------------------------------------------------------------------------
    // Escritura de una cuenta
    // ------------------------------------------------------------------------

    /**
     * Crea, pone al dia, anula o borra una cuenta segun lo que diga su documento. $base son las columnas fijas de una
     * cuenta nueva (tipo, origen y la referencia).
     */
    private function aplicar(?array $cuenta, string $juicio, string $motivo, ?array $datos, array $base): void
    {
        if ($cuenta === null) {
            if ($juicio === self::VIVE) {
                $this->crear($base + $datos);
            }
            return;
        }
        if ($juicio === self::VIVE) {
            $this->ponerAlDia($cuenta, $datos);
        } elseif ($juicio === self::FUERA && !$this->tieneAbonosManuales((int) $cuenta['id'])) {
            $this->borrar((int) $cuenta['id']);
        } elseif ($cuenta['anulada_at'] === null) {
            $this->anular((int) $cuenta['id'], $motivo);
        }
    }

    private function crear(array $fila): void
    {
        $ahora = ($this->reloj)();
        $fila += ['created_at' => $ahora, 'updated_at' => $ahora];
        $columnas = implode(', ', array_keys($fila));
        $marcas = ':' . implode(', :', array_keys($fila));
        try {
            $this->enTransaccion(fn() => $this->db->prepare("INSERT INTO cuentas ({$columnas}) VALUES ({$marcas})")
                ->execute(array_combine(array_map(static fn(string $c): string => ":{$c}", array_keys($fila)), array_values($fila))));
        } catch (PDOException $e) {
            // Otra sesion la creo primero.
            if (!self::esDuplicado($e)) {
                throw $e;
            }
        }
    }

    /** Escribe solo lo que cambio; una cuenta anulada cuyo documento vuelve a valer revive. */
    private function ponerAlDia(array $cuenta, array $datos): void
    {
        $cambios = [];
        foreach ($datos as $col => $v) {
            if (!self::igual($col, $cuenta[$col], $v)) {
                $cambios[$col] = $v;
            }
        }
        if ($cuenta['anulada_at'] !== null) {
            $cambios += ['anulada_at' => null, 'anulada_motivo' => null];
        }
        if ($cambios === []) {
            return;
        }
        $cambios['updated_at'] = ($this->reloj)();
        $this->enTransaccion(fn() => $this->actualizar((int) $cuenta['id'], $cambios));
    }

    /** Fuera de los totales: suelta su clave de compra y anula sus abonos automaticos (los manuales se quedan). */
    private function anular(int $cuentaId, string $motivo): void
    {
        $ahora = ($this->reloj)();
        $this->enTransaccion(function () use ($cuentaId, $motivo, $ahora): void {
            $this->db->prepare('UPDATE cuenta_abonos SET anulado_at = :a, motivo_anulacion = :m, nota_ref = NULL
                                 WHERE cuenta_id = :c AND automatico = 1 AND anulado_at IS NULL')
                ->execute([':a' => $ahora, ':m' => self::MOTIVO_CUENTA_ANULADA, ':c' => $cuentaId]);
            $this->recalcularAbonado($cuentaId);
            $this->actualizar($cuentaId, ['anulada_at' => $ahora, 'anulada_motivo' => $motivo, 'clave_compra' => null, 'updated_at' => $ahora]);
        });
    }

    /** Borra una cuenta que nunca tuvo abonos manuales, con sus automaticos. */
    private function borrar(int $cuentaId): void
    {
        $this->enTransaccion(function () use ($cuentaId): void {
            $this->db->prepare('DELETE FROM cuenta_abonos WHERE cuenta_id = :c AND automatico = 1')->execute([':c' => $cuentaId]);
            $this->db->prepare('DELETE FROM cuentas WHERE id = :c')->execute([':c' => $cuentaId]);
        });
    }

    private function actualizar(int $cuentaId, array $cambios): void
    {
        $sets = implode(', ', array_map(static fn(string $c): string => "{$c} = :{$c}", array_keys($cambios)));
        $params = [':id' => $cuentaId];
        foreach ($cambios as $c => $v) {
            $params[":{$c}"] = $v;
        }
        $this->db->prepare("UPDATE cuentas SET {$sets} WHERE id = :id")->execute($params);
    }

    private function recalcularAbonado(int $cuentaId): void
    {
        $this->db->prepare('UPDATE cuentas SET abonado = (SELECT COALESCE(SUM(monto), 0) FROM cuenta_abonos
                             WHERE cuenta_id = :a AND anulado_at IS NULL) WHERE id = :b')->execute([':a' => $cuentaId, ':b' => $cuentaId]);
    }

    private function tieneAbonosManuales(int $cuentaId): bool
    {
        return $this->filas('SELECT 1 AS hay FROM cuenta_abonos WHERE cuenta_id = :c AND automatico = 0 LIMIT 1', [':c' => $cuentaId]) !== [];
    }

    // ------------------------------------------------------------------------
    // Ayudas
    // ------------------------------------------------------------------------

    private function arranque(): ?string
    {
        $v = $this->db->query('SELECT fecha_arranque FROM cuentas_config WHERE id = 1')->fetchColumn();
        return $v === false || $v === null ? null : substr((string) $v, 0, 10);
    }

    private function xmlDe(string $tabla, int $id): string
    {
        return (string) ($this->filas("SELECT xml_firmado FROM {$tabla} WHERE id = :id", [':id' => $id])[0]['xml_firmado'] ?? '');
    }

    private function filas(string $sql, array $params = []): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function enTransaccion(callable $hacer): void
    {
        if ($this->db->inTransaction()) {
            $hacer();
            return;
        }
        $this->db->beginTransaction();
        try {
            $hacer();
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Solo los digitos de un RNC o cedula; null si no tiene. */
    private static function digitos(?string $v): ?string
    {
        return preg_replace('/\D/', '', (string) $v) ?: null;
    }

    /** El primer texto con algo dentro. */
    private static function primero(?string ...$textos): string
    {
        foreach ($textos as $t) {
            if ($t !== null && trim($t) !== '') {
                return $t;
            }
        }
        return '';
    }

    private static function igual(string $columna, mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        return $columna === 'monto' ? CobroReglas::centavosDb($a) === CobroReglas::centavosDb($b) : (string) $a === (string) $b;
    }

    private static function esDuplicado(PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062 || str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }

    public static function faltaTabla(PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'SQLSTATE[42S02]') || str_contains($e->getMessage(), 'no such table');
    }
}
