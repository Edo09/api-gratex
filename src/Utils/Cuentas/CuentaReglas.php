<?php

require_once __DIR__ . '/../Cobros/CobroReglas.php';
require_once __DIR__ . '/../FacturacionElectronica/EstadosEcf.php';

/**
 * CuentaReglas — las reglas de Cuentas por cobrar y por pagar que no tocan la base de datos
 * (docs/modules/cuentas.md). Todo lo que es una DECISION va aqui y no en el modelo: que documento vale,
 * cuanto se debe, cuando vence, el estado, la antiguedad, la forma de cada cuerpo y que cambios de un
 * documento con abonos se rechazan. tools/test_cuentas.php las prueba por CLI.
 *
 * DINERO: centavos enteros (como CobroReglas). La base guarda DECIMAL(18,2).
 * FECHAS: AAAA-MM-DD. "Hoy" es el de la hora de RD y lo pasa quien llama.
 * ESTADO: Pendiente, Parcial, Vencida, Saldada o Anulada. NO se guarda: se deriva.
 */
final class CuentaReglas
{
    public const PENDIENTE = 'Pendiente';
    public const PARCIAL = 'Parcial';
    public const VENCIDA = 'Vencida';
    public const SALDADA = 'Saldada';
    public const ANULADA = 'Anulada';
    /** @var list<string> */
    public const ESTADOS = [self::PENDIENTE, self::PARCIAL, self::VENCIDA, self::SALDADA, self::ANULADA];

    /** El ENUM de cuenta_abonos.metodo. La retencion salda sin que entre dinero. */
    public const METODOS = ['efectivo', 'transferencia', 'cheque', 'tarjeta', 'retencion', 'nota_credito'];
    /** Los que no son dinero: en la lista de pagos se suman aparte. */
    public const SIN_DINERO = ['retencion', 'nota_credito'];

    /** Estados de un e-CF recibido que no generan deuda (ecf_recibidos.estado). */
    public const RECIBIDO_INVALIDO = ['RECHAZADO', 'ERROR_FIRMA', 'ERROR_XSD'];

    public const DIAS_VENCIMIENTO = 30;
    public const MAX_DOCUMENTO = 40;

    public const MSG_CLIENTE = 'Elige un cliente.';
    public const MSG_PROVEEDOR = 'Elige un proveedor.';
    public const MSG_CLIENTE_NO_EXISTE = 'Este cliente ya no existe. Actualiza la lista.';
    public const MSG_PROVEEDOR_NO_EXISTE = 'Este proveedor ya no existe. Actualiza la lista.';
    public const MSG_FECHA = 'La fecha no es válida. Revisa el día, el mes y el año (por ejemplo 2026-12-15).';
    public const MSG_FECHA_FUTURA = 'La fecha no puede ser posterior a hoy.';
    public const MSG_VENCE_REQUERIDO = 'Elige la fecha de vencimiento.';
    public const MSG_METODO = 'Elige cómo se pagó.';
    public const MSG_DOCUMENTO = 'El documento puede tener como máximo 40 caracteres.';
    public const MSG_ARRANQUE = 'Elige desde qué fecha quieres llevar las cuentas.';
    public const MSG_ARRANQUE_FUTURO = 'La fecha de arranque no puede ser posterior a hoy.';
    public const MSG_ESTADO = 'El estado no es válido. Usa Pendiente, Parcial, Vencida, Saldada o Anulada.';
    public const MSG_RUTA = 'Esta dirección de cuentas no existe.';
    public const MSG_METODO_HTTP = 'Esta acción de cuentas no admite ese método.';
    public const MSG_SIN_PERMISO = 'No tienes permiso para hacer esto. Pídeselo a un administrador.';
    public const MSG_DESDE_HASTA = 'La fecha «Desde» no puede ser posterior a «Hasta».';

    // ------------------------------------------------------------------------
    // Documentos
    // ------------------------------------------------------------------------

    /**
     * Lo que la app lee de un e-CF (emitido o recibido). null si el XML no se puede leer o no trae un MontoTotal.
     *
     * @return ?array{total_c:int,itbis_retenido_c:int,isr_retenido_c:int,neto_c:int,tipo_pago:int,fecha_limite:?string,ncf_modificado:?string}
     */
    public static function leerXmlEcf(string $xml): ?array
    {
        if (trim($xml) === '') {
            return null;
        }
        $previo = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument();
            if (!$doc->loadXML($xml, LIBXML_NONET)) {
                return null;
            }
            $xp = new DOMXPath($doc);
            $texto = static function (string ...$ruta) use ($xp): string {
                $q = '/*';
                foreach ($ruta as $tag) {
                    $q .= "/*[local-name()='{$tag}']";
                }
                $n = $xp->query($q);
                return $n !== false && $n->length > 0 ? trim((string) $n->item(0)->textContent) : '';
            };
            $total = self::plataXml($texto('Encabezado', 'Totales', 'MontoTotal'));
            if ($total === null) {
                return null;
            }
            $itbis = self::plataXml($texto('Encabezado', 'Totales', 'TotalITBISRetenido')) ?? 0;
            $isr = self::plataXml($texto('Encabezado', 'Totales', 'TotalISRRetencion')) ?? 0;
            $limite = null;
            if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/D', $texto('Encabezado', 'IdDoc', 'FechaLimitePago'), $m) === 1) {
                $f = "{$m[3]}-{$m[2]}-{$m[1]}";
                $limite = CobroReglas::fechaValida($f) ? $f : null;
            }
            // Viene de un tercero: solo un digito cabe en la columna TINYINT.
            $tipoPago = $texto('Encabezado', 'IdDoc', 'TipoPago');
            $ncfMod = $texto('InformacionReferencia', 'NCFModificado');
            return [
                'total_c' => $total,
                'itbis_retenido_c' => $itbis,
                'isr_retenido_c' => $isr,
                'neto_c' => $total - $itbis - $isr,
                'tipo_pago' => preg_match('/^[0-9]$/', $tipoPago) === 1 ? (int) $tipoPago : 0,
                'fecha_limite' => $limite,
                'ncf_modificado' => $ncfMod === '' ? null : substr($ncfMod, 0, 19),
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previo);
        }
    }

    /** Centavos de un monto del XML; null si no hay, no es un numero o no cabe en las columnas. */
    private static function plataXml(string $v): ?int
    {
        if ($v === '') {
            return null;
        }
        return CobroReglas::centavos($v) ?? (is_numeric($v) && abs((float) $v) < 1.0e12 ? (int) round(((float) $v) * 100) : null);
    }

    /** Lo que falta por pagar de una factura simple: su total menos la retencion y el abono del documento (los cargos ya van en el total). */
    public static function montoSimple(int $totalC, array $ajustes): int
    {
        return $totalC - CobroReglas::centavosDb($ajustes['retencion_isr'] ?? 0) - CobroReglas::centavosDb($ajustes['abono'] ?? 0);
    }

    /** La fecha limite si es una fecha; si no, la fecha del documento + sus dias de credito (30 si no tiene). */
    public static function vence(string $fecha, ?string $limite, ?int $dias = null): string
    {
        if ($limite !== null && CobroReglas::fechaValida($limite)) {
            return $limite;
        }
        return CobroReglas::sumarDias($fecha, $dias !== null && $dias > 0 ? $dias : self::DIAS_VENCIMIENTO);
    }

    /** ¿Una venta e-CF en este estado se cobra? En vuelo solo las del punto de venta (ya entregaron la mercancia). */
    public static function ventaValida(string $estado, bool $esPos): bool
    {
        $estado = strtoupper(trim($estado));
        if (str_ends_with($estado, '_ARCHIVADO') || in_array($estado, EstadosEcf::SIN_STOCK, true)) {
            return false;
        }
        return $esPos || !in_array($estado, EstadosEcf::EN_VUELO, true);
    }

    /** 'vale', 'invalido' (no llego bien: cuenta la registrada a mano, si la hay) o 'rechazado_por_la_empresa' (no se debe). */
    public static function estadoRecibido(string $estado, ?string $aprobacion): string
    {
        if (strtoupper(trim((string) $aprobacion)) === 'RECHAZADO') {
            return 'rechazado_por_la_empresa';
        }
        return in_array(strtoupper(trim($estado)), self::RECIBIDO_INVALIDO, true) ? 'invalido' : 'vale';
    }

    /** Un comprobante que emitio la empresa (compra E41/E47 o gasto menor E43) y la DGII no acepto. */
    public static function noAceptada(string $tipoGasto, ?string $estadoDgii): bool
    {
        return in_array(strtoupper($tipoGasto), ['E41', 'E43', 'E47'], true)
            && in_array(strtoupper(trim((string) $estadoDgii)), ['RECHAZADO', 'NO_ENCONTRADO'], true);
    }

    /** 'RNC|NCF' (solo los digitos del RNC, el NCF en mayusculas); null si falta alguno. */
    public static function claveCompra(?string $rnc, ?string $ncf): ?string
    {
        $rnc = (string) preg_replace('/\D/', '', (string) $rnc);
        $ncf = strtoupper(trim((string) $ncf));
        return $rnc === '' || $ncf === '' ? null : "{$rnc}|{$ncf}";
    }

    // ------------------------------------------------------------------------
    // Estado y antiguedad
    // ------------------------------------------------------------------------

    public static function estado(bool $anulada, int $montoC, int $abonadoC, string $vencimiento, string $hoy): string
    {
        if ($anulada) {
            return self::ANULADA;
        }
        if ($montoC - $abonadoC <= 0) {
            return self::SALDADA;
        }
        if ($vencimiento < $hoy) {
            return self::VENCIDA;
        }
        return $abonadoC > 0 ? self::PARCIAL : self::PENDIENTE;
    }

    /** vigente (vence hoy o despues), d1_30, d31_60, d61_90 o d90_mas dias de vencida. */
    public static function tramo(string $vencimiento, string $hoy): string
    {
        $dias = CobroReglas::diasEntre($vencimiento, $hoy);
        return match (true) {
            $dias <= 0 => 'vigente',
            $dias <= 30 => 'd1_30',
            $dias <= 60 => 'd31_60',
            $dias <= 90 => 'd61_90',
            default => 'd90_mas',
        };
    }

    // ------------------------------------------------------------------------
    // Cuerpos. Todas devuelven ['success', datos] | ['error', texto, http].
    // ------------------------------------------------------------------------

    public static function validarAbono(object $b, string $hoy): array
    {
        $monto = self::monto($b->monto ?? null);
        if ($monto[0] === 'error') {
            return $monto;
        }
        $fecha = self::fechaNoFutura($b->fecha ?? null, $hoy);
        if ($fecha[0] === 'error') {
            return $fecha;
        }
        $metodo = is_string($b->metodo ?? null) ? strtolower(trim($b->metodo)) : '';
        if (!in_array($metodo, self::METODOS, true)) {
            return ['error', self::MSG_METODO, 422];
        }
        $obs = CobroReglas::texto255($b->observaciones ?? null, CobroReglas::MAX_TEXTO);
        if ($obs[0] !== 'ok') {
            return ['error', CobroReglas::MSG_OBSERVACIONES, 422];
        }
        $clave = CobroReglas::clave($b->idempotency_key ?? null);
        if ($clave === false) {
            return ['error', CobroReglas::MSG_CLAVE, 422];
        }
        return ['success', ['monto_c' => $monto[1], 'fecha' => $fecha[1], 'metodo' => $metodo, 'observaciones' => $obs[1], 'clave' => $clave]];
    }

    /** Un saldo inicial: client_id por cobrar o proveedor_id por pagar. */
    public static function validarSaldo(string $tipo, object $b, string $hoy): array
    {
        $tercero = CobroReglas::idDe($tipo === 'cobrar' ? ($b->client_id ?? null) : ($b->proveedor_id ?? null));
        if ($tercero === null) {
            return ['error', $tipo === 'cobrar' ? self::MSG_CLIENTE : self::MSG_PROVEEDOR, 422];
        }
        $monto = self::monto($b->monto ?? null);
        if ($monto[0] === 'error') {
            return $monto;
        }
        $fecha = self::fechaNoFutura($b->fecha ?? null, $hoy);
        if ($fecha[0] === 'error') {
            return $fecha;
        }
        $vence = $b->fecha_vencimiento ?? null;
        if ($vence === null || $vence === '') {
            return ['error', self::MSG_VENCE_REQUERIDO, 422];
        }
        if (!CobroReglas::fechaValida($vence)) {
            return ['error', self::MSG_FECHA, 422];
        }
        $documento = CobroReglas::texto255($b->documento ?? null, self::MAX_DOCUMENTO);
        if ($documento[0] !== 'ok') {
            return ['error', self::MSG_DOCUMENTO, 422];
        }
        $clave = CobroReglas::clave($b->idempotency_key ?? null);
        if ($clave === false) {
            return ['error', CobroReglas::MSG_CLAVE, 422];
        }
        return ['success', ['tercero_id' => $tercero, 'monto_c' => $monto[1], 'fecha' => $fecha[1], 'fecha_vencimiento' => $vence,
            'documento' => $documento[1] ?? 'Saldo inicial', 'clave' => $clave]];
    }

    public static function validarArranque(object $b, string $hoy): array
    {
        $f = $b->fecha_arranque ?? null;
        if ($f === null || $f === '') {
            return ['error', self::MSG_ARRANQUE, 422];
        }
        if (!CobroReglas::fechaValida($f)) {
            return ['error', self::MSG_FECHA, 422];
        }
        if ($f > $hoy) {
            return ['error', self::MSG_ARRANQUE_FUTURO, 422];
        }
        return ['success', ['fecha_arranque' => $f]];
    }

    /** ?query, ?estado (abiertas por defecto, un estado o todas), ?page y ?pageSize. */
    public static function validarFiltros(array $q): array
    {
        $estado = 'abiertas';
        if (isset($q['estado']) && $q['estado'] !== '') {
            $pedido = is_string($q['estado']) ? trim($q['estado']) : '';
            $estado = null;
            foreach (array_merge(['abiertas', 'todas'], self::ESTADOS) as $e) {
                if (strcasecmp($e, $pedido) === 0) {
                    $estado = $e;
                }
            }
            if ($estado === null) {
                return ['error', self::MSG_ESTADO, 422];
            }
        }
        $query = isset($q['query']) && is_string($q['query']) && trim($q['query']) !== '' ? substr(trim($q['query']), 0, 100) : null;
        return ['success', ['query' => $query, 'estado' => $estado] + CobroReglas::paginacion($q)];
    }

    /**
     * Filtros de la lista de pagos a proveedores: ?proveedor_rnc (con o sin guiones) o ?proveedor (nombre), ?documento
     * (numero de factura), ?desde y ?hasta (inclusive), ?page y ?pageSize.
     */
    public static function validarFiltrosPagos(array $q): array
    {
        $texto = static fn(string $clave): ?string => isset($q[$clave]) && is_string($q[$clave]) && trim($q[$clave]) !== ''
            ? mb_substr(trim($q[$clave]), 0, 100) : null;
        $desde = $texto('desde');
        $hasta = $texto('hasta');
        foreach ([$desde, $hasta] as $f) {
            if ($f !== null && !CobroReglas::fechaValida($f)) {
                return ['error', self::MSG_FECHA, 422];
            }
        }
        if ($desde !== null && $hasta !== null && $desde > $hasta) {
            return ['error', self::MSG_DESDE_HASTA, 422];
        }
        $rnc = $texto('proveedor_rnc');
        return ['success', [
            'proveedor_rnc' => $rnc === null ? null : (string) preg_replace('/\D/', '', $rnc),
            'proveedor' => $texto('proveedor'),
            'documento' => $texto('documento'),
            'desde' => $desde,
            'hasta' => $hasta,
        ] + CobroReglas::paginacion($q)];
    }

    /**
     * ¿Se puede cambiar un documento que tiene abonos (manuales) por $abonadoC? null = si. $antes y $despues:
     * tipo_pago, monto_c (lo que se debe), retencion_c y abono_doc_c (los del documento). $despues['fecha'], si el documento
     * puede cambiarla, no queda antes de $arranque: la cuenta dejaria de seguirse.
     */
    public static function problemaCambio(array $antes, array $despues, int $abonadoC, bool $esCompra = false, ?string $arranque = null): ?string
    {
        if ($abonadoC <= 0) {
            return null;
        }
        $este = $esCompra ? 'Esta compra' : 'Esta factura';
        $pantalla = $esCompra ? 'Por pagar' : 'Por cobrar';
        if ((int) $despues['tipo_pago'] !== 2) {
            return "{$este} tiene abonos en {$pantalla}: no puede pasar a contado. Anula esos abonos primero.";
        }
        if ($arranque !== null && isset($despues['fecha']) && substr((string) $despues['fecha'], 0, 10) < $arranque) {
            return "{$este} tiene abonos en {$pantalla}: su fecha no puede ser anterior al "
                . implode('/', array_reverse(explode('-', $arranque))) . ', cuando empiezan las cuentas. Anula esos abonos primero.';
        }
        if ((int) $despues['monto_c'] < $abonadoC) {
            return "{$este} ya tiene " . CobroReglas::texto($abonadoC) . " abonados en {$pantalla}: el monto no puede ser menor que lo abonado.";
        }
        if ((int) $despues['retencion_c'] !== (int) $antes['retencion_c'] || (int) $despues['abono_doc_c'] !== (int) $antes['abono_doc_c']) {
            return "{$este} tiene abonos en {$pantalla}: no se puede cambiar su retención ni su abono. Registra los pagos nuevos en la cuenta.";
        }
        return null;
    }

    private static function monto(mixed $v): array
    {
        if ($v === null || $v === '') {
            return ['error', CobroReglas::MSG_MONTO_REQUERIDO, 422];
        }
        $c = CobroReglas::centavos($v);
        if ($c === null || $c <= 0) {
            return ['error', CobroReglas::MSG_MONTO, 422];
        }
        if ($c > CobroReglas::MAX_CENTAVOS) {
            return ['error', CobroReglas::MSG_MONTO_GRANDE, 422];
        }
        return ['success', $c];
    }

    private static function fechaNoFutura(mixed $v, string $hoy): array
    {
        if ($v === null || $v === '') {
            return ['success', $hoy];
        }
        if (!CobroReglas::fechaValida($v)) {
            return ['error', self::MSG_FECHA, 422];
        }
        return $v > $hoy ? ['error', self::MSG_FECHA_FUTURA, 422] : ['success', $v];
    }

    /**
     * Que accion pide una peticion a /api/cuentas-cobrar o /api/cuentas-pagar. Lee la ruta a partir del PRIMER '/api/'
     * (como el Router) y solo mira los segmentos de despues de $segmento.
     *
     * Acciones: lista, resumen, estado_cuenta, detalle, abonar, anular_abono, crear_saldo, anular_saldo, arranque,
     * guardar_arranque y pagos (solo por pagar). 'metodo' = la ruta existe pero no con ese metodo (405);
     * 'desconocida' = no existe (404). El id es el de la cuenta (el del abono en anular_abono).
     *
     * @return array{accion:string, id:?int}
     */
    public static function ruta(string $metodo, string $path, string $segmento): array
    {
        $r = ['accion' => 'desconocida', 'id' => null];
        $pos = strpos($path, '/api/');
        $resto = $pos !== false ? substr($path, $pos + 5) : ltrim($path, '/');
        $seg = array_values(array_filter(explode('/', $resto), static fn(string $s): bool => $s !== ''));
        if (($seg[0] ?? '') !== $segmento) {
            return $r;
        }
        array_shift($seg);
        $n = count($seg);
        $permitidos = null;
        if ($n === 0) {
            $permitidos = ['GET' => 'lista'];
        } elseif ($n === 1 && in_array($seg[0], ['resumen', 'estado-cuenta', 'saldos', 'arranque'], true)) {
            $permitidos = match ($seg[0]) {
                'resumen' => ['GET' => 'resumen'],
                'estado-cuenta' => ['GET' => 'estado_cuenta'],
                'saldos' => ['POST' => 'crear_saldo'],
                'arranque' => ['GET' => 'arranque', 'PUT' => 'guardar_arranque'],
            };
        } elseif ($n === 1 && $seg[0] === 'pagos' && $segmento === 'cuentas-pagar') {
            $permitidos = ['GET' => 'pagos'];
        } elseif ($n === 1 && CobroReglas::idDe($seg[0]) !== null) {
            $r['id'] = CobroReglas::idDe($seg[0]);
            $permitidos = ['GET' => 'detalle'];
        } elseif ($n === 2 && CobroReglas::idDe($seg[0]) !== null && in_array($seg[1], ['abonos', 'anular'], true)) {
            $r['id'] = CobroReglas::idDe($seg[0]);
            $permitidos = ['POST' => $seg[1] === 'abonos' ? 'abonar' : 'anular_saldo'];
        } elseif ($n === 3 && $seg[0] === 'abonos' && CobroReglas::idDe($seg[1]) !== null && $seg[2] === 'anular') {
            $r['id'] = CobroReglas::idDe($seg[1]);
            $permitidos = ['POST' => 'anular_abono'];
        }
        if ($permitidos !== null) {
            $r['accion'] = $permitidos[strtoupper($metodo)] ?? 'metodo';
        }
        return $r;
    }
}
