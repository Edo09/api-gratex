<?php

require_once __DIR__ . '/CobroReglas.php';

/**
 * CobroPolitica — las reglas del aviso de vencimiento y del bloqueo de emision de los tenants APP que no tocan la
 * base de datos (docs/modules/cobros.md, "Aviso de vencimiento y bloqueo").
 *
 * Todo lo que es una DECISION va aqui: de que estado de pago esta una empresa hoy, que dice el aviso, que ajustes
 * valen para ella y la forma de cada cuerpo que soporte escribe. Asi tools/test_cobros_politica.php las prueba por CLI,
 * sin base ni servidor, y el modelo (cobroPoliticaModel) solo lee y escribe SQL.
 *
 * ESTADO DE PAGO: al_dia, por_vencer, vencido o bloqueada. NO se guarda: se deriva del vencimiento del cobro abierto
 * mas antiguo de la unidad, de "hoy" y de los ajustes, porque un estado guardado caducaria solo (una empresa
 * "por vencer" amanece "vencida" sin que nadie lo toque) y se quedaria pegado si alguien registra un pago.
 *
 * BLOQUEO: solo cuenta en el ambiente ecf (el de produccion): en testecf y certecf la empresa esta probando, no
 * emitiendo de verdad. El plazo siempre cuenta desde el vencimiento; para dar respiro a una empresa se usa la prorroga.
 *
 * FECHAS: AAAA-MM-DD. "Hoy" es el de la hora de RD (src/ZonaHoraria.php): quien llama lo pasa, nada aqui lee el reloj.
 */
final class CobroPolitica
{
    public const NIVEL_AL_DIA = 'al_dia';
    public const NIVEL_POR_VENCER = 'por_vencer';
    public const NIVEL_VENCIDO = 'vencido';
    public const NIVEL_BLOQUEADA = 'bloqueada';

    /** El unico ambiente en el que se bloquea la emision. */
    public const AMBIENTE_BLOQUEO = 'ecf';

    public const DIAS_ANTES_MIN = 1;
    public const DIAS_ANTES_MAX = 30;
    public const GRACIA_MIN = 0;
    public const GRACIA_MAX = 60;
    /** Caracteres de un texto propio (el aviso o el bloqueo) y del motivo de una excepcion. */
    public const MAX_TEXTO = 500;
    public const MAX_MOTIVO = 150;

    /**
     * Los textos por defecto. Marcadores: {cuando} ("vence mañana", "venció el 15 de diciembre (hace 3 días)"), {vence},
     * {bloqueo_desde}, {gracia} y {bloqueo} (la frase que avisa desde cuando no podra emitir, solo si el bloqueo esta
     * habilitado para la empresa). Un marcador desconocido se deja tal cual.
     */
    public const TEXTO_AVISO = 'Tu mensualidad {cuando}. {bloqueo}';
    public const TEXTO_BLOQUEO = 'La emisión de comprobantes electrónicos está suspendida porque tu mensualidad venció el {vence}. Se reactiva cuando se registre el pago; contacta a soporte.';

    /** Lo general mientras soporte no lo cambie: aviso 3 dias antes, bloqueo APAGADO y 5 dias de gracia. */
    public const GENERAL_POR_DEFECTO = [
        'aviso_activo' => true,
        'aviso_dias_antes' => 3,
        'aviso_texto' => null,
        'bloqueo_activo' => false,
        'bloqueo_dias_gracia' => 5,
        'bloqueo_texto' => null,
    ];

    // Textos que ve la persona (soporte, en la pantalla de Cobros de tenants): claros y sin nombres de campo.
    public const MSG_AVISO_ACTIVO = 'El campo «mostrar el banner» tiene que ser sí o no.';
    public const MSG_AVISO_DIAS = 'Los días antes del vencimiento tienen que ser un número entero entre 1 y 30.';
    public const MSG_TEXTO = 'El texto puede tener como máximo 500 caracteres.';
    public const MSG_AVISAR = 'El campo «avisar» tiene que ser sí, no o lo general.';
    public const MSG_MOTIVO = 'El motivo puede tener como máximo 150 caracteres.';
    public const MSG_SIN_AJUSTES = 'No hay nada que guardar. Cambia algún ajuste e inténtalo de nuevo.';
    public const MSG_BLOQUEO_ACTIVO = 'El campo «bloquear la emisión» tiene que ser sí o no.';
    public const MSG_BLOQUEO_GRACIA = 'Los días de gracia tienen que ser un número entero entre 0 y 60.';
    public const MSG_BLOQUEAR = 'El campo «bloquear» tiene que ser sí, no o lo general.';
    public const MSG_DIAS_GRACIA = 'Los días de gracia de la empresa tienen que ser un número entero entre 0 y 60, o dejarse en lo general.';
    public const MSG_PRORROGA = 'La prórroga tiene que ser una fecha válida (año-mes-día) de hoy en adelante.';
    public const MSG_EXCEPCION_INCOMPLETA = 'Faltan datos de la excepción. Recarga la pantalla e inténtalo de nuevo.';

    private const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    // ------------------------------------------------------------------------
    // Ajustes de una empresa y estado de pago
    // ------------------------------------------------------------------------

    /**
     * Los ajustes que valen para una empresa: lo general con la excepcion de la empresa encima (un campo de la excepcion
     * en null es "lo general"). Acepta los valores como llegan de la base ('1', '0', enteros en texto, null).
     * `bloquea` es lo CONFIGURADO: no mira el ambiente (eso lo hace estado()).
     *
     * @return array{aplica_aviso: bool, dias_antes: int, bloquea: bool, gracia: int, prorroga_hasta: ?string}
     */
    public static function efectivo(array $general, ?array $excepcion): array
    {
        $g = $general + self::GENERAL_POR_DEFECTO;
        $e = $excepcion ?? [];
        $prorroga = $e['prorroga_hasta'] ?? null;
        return [
            'aplica_aviso' => self::activoONulo($e['avisar'] ?? null) ?? self::activo($g['aviso_activo']),
            'dias_antes' => (int) $g['aviso_dias_antes'],
            'bloquea' => self::activoONulo($e['bloquear'] ?? null) ?? self::activo($g['bloqueo_activo']),
            'gracia' => isset($e['dias_gracia']) ? (int) $e['dias_gracia'] : (int) $g['bloqueo_dias_gracia'],
            'prorroga_hasta' => is_string($prorroga) && $prorroga !== '' ? $prorroga : null,
        ];
    }

    /**
     * El estado de pago de una empresa hoy, a partir del vencimiento de su cobro abierto mas antiguo (null = sin cobro
     * abierto: al dia, todo nulo).
     *   - dias_para_vencer: los que faltan (0 = vence hoy), o null si ya vencio.
     *   - dias_atraso: los que lleva vencido (0 si no ha vencido).
     *   - bloquearia_desde: el primer dia sin emision si el bloqueo estuviera encendido: vencimiento + gracia + 1, o el
     *     dia siguiente a la prorroga si es mas tarde. Existe siempre que haya cobro.
     *   - bloqueo_desde: lo mismo, pero solo si el bloqueo esta HABILITADO (encendido para la empresa y ambiente ecf);
     *     tambien durante una prorroga, para que el bloqueo no llegue por sorpresa.
     *   - bloqueada: habilitado, con mas dias de atraso que de gracia y sin una prorroga vigente (hoy <= prorroga_hasta).
     *
     * @param array{aplica_aviso: bool, dias_antes: int, bloquea: bool, gracia: int, prorroga_hasta: ?string} $efectivo
     * @return array{nivel: string, vence: ?string, dias_para_vencer: ?int, dias_atraso: int, bloqueo_desde: ?string, bloquearia_desde: ?string, bloqueada: bool}
     */
    public static function estado(?string $vencimiento, string $hoy, string $ambiente, array $efectivo): array
    {
        if ($vencimiento === null) {
            return ['nivel' => self::NIVEL_AL_DIA, 'vence' => null, 'dias_para_vencer' => null, 'dias_atraso' => 0,
                'bloqueo_desde' => null, 'bloquearia_desde' => null, 'bloqueada' => false];
        }
        $dias = CobroReglas::diasEntre($hoy, $vencimiento);
        $atraso = max(0, -$dias);
        $paraVencer = $dias >= 0 ? $dias : null;
        $gracia = (int) $efectivo['gracia'];
        $prorroga = $efectivo['prorroga_hasta'] ?? null;

        $bloquearia = CobroReglas::sumarDias($vencimiento, $gracia + 1);
        if ($prorroga !== null) {
            $bloquearia = max($bloquearia, CobroReglas::sumarDias($prorroga, 1));
        }
        $habilitado = !empty($efectivo['bloquea']) && $ambiente === self::AMBIENTE_BLOQUEO;
        $prorrogaVigente = $prorroga !== null && $hoy <= $prorroga;
        $bloqueada = $habilitado && $atraso > $gracia && !$prorrogaVigente;

        if ($bloqueada) {
            $nivel = self::NIVEL_BLOQUEADA;
        } elseif ($atraso > 0) {
            $nivel = self::NIVEL_VENCIDO;
        } elseif ($paraVencer !== null && $paraVencer <= (int) $efectivo['dias_antes']) {
            $nivel = self::NIVEL_POR_VENCER;
        } else {
            $nivel = self::NIVEL_AL_DIA;
        }
        return ['nivel' => $nivel, 'vence' => $vencimiento, 'dias_para_vencer' => $paraVencer, 'dias_atraso' => $atraso,
            'bloqueo_desde' => $habilitado ? $bloquearia : null, 'bloquearia_desde' => $bloquearia, 'bloqueada' => $bloqueada];
    }

    // ------------------------------------------------------------------------
    // El aviso y sus textos
    // ------------------------------------------------------------------------

    /**
     * Exactamente la respuesta de GET /api/aviso-pago. Sin nada que mostrar: {mostrar:false, nivel:'al_dia', hoy}. Se
     * muestra si la empresa esta bloqueada (siempre) o si esta por vencer o vencida y el aviso le aplica. Nunca lleva
     * montos ni bloquearia_desde: el banner no dice cuanto debe ni insinua un bloqueo que no esta habilitado.
     */
    public static function aviso(array $estado, array $efectivo, array $general, string $hoy): array
    {
        $bloqueada = ($estado['bloqueada'] ?? false) === true;
        $nivel = (string) ($estado['nivel'] ?? self::NIVEL_AL_DIA);
        $avisable = in_array($nivel, [self::NIVEL_POR_VENCER, self::NIVEL_VENCIDO], true) && !empty($efectivo['aplica_aviso']);
        if (!$bloqueada && !$avisable) {
            return self::sinAviso($hoy);
        }
        return [
            'mostrar' => true,
            'nivel' => $nivel,
            'vence' => $estado['vence'] ?? null,
            'dias_para_vencer' => $estado['dias_para_vencer'] ?? null,
            'dias_atraso' => (int) ($estado['dias_atraso'] ?? 0),
            'bloqueo_desde' => $estado['bloqueo_desde'] ?? null,
            'bloqueada' => $bloqueada,
            'mensaje' => $bloqueada ? self::textoBloqueo($estado, $efectivo, $general) : self::textoAviso($estado, $efectivo, $general),
            'hoy' => $hoy,
        ];
    }

    /**
     * La respuesta de "nada que mostrar" de GET /api/aviso-pago, definida una sola vez: la da aviso() cuando no hay nada que avisar y
     * quien llama cuando no hay datos (la migracion 027 sin aplicar, la master sin responder): ahi el banner no se muestra, y nadie ve un error.
     */
    public static function sinAviso(string $hoy): array
    {
        return ['mostrar' => false, 'nivel' => self::NIVEL_AL_DIA, 'hoy' => $hoy];
    }

    /** El texto del banner (aviso): el propio de $general o el por defecto, con los marcadores sustituidos. */
    public static function textoAviso(array $estado, array $efectivo, array $general): string
    {
        return self::textoDe(self::textoPropio($general['aviso_texto'] ?? null), self::TEXTO_AVISO, $estado, $efectivo);
    }

    /** El texto cuando la emision esta bloqueada: el propio de $general o el por defecto, con los marcadores sustituidos. */
    public static function textoBloqueo(array $estado, array $efectivo, array $general): string
    {
        return self::textoDe(self::textoPropio($general['bloqueo_texto'] ?? null), self::TEXTO_BLOQUEO, $estado, $efectivo);
    }

    /**
     * El texto propio ya con sus marcadores sustituidos; si no hay, o si queda en blanco (un texto que es solo {bloqueo} con el
     * bloqueo apagado), el por defecto: un banner que se muestra nunca sale vacio.
     */
    private static function textoDe(?string $propio, string $porDefecto, array $estado, array $efectivo): string
    {
        $texto = $propio !== null ? self::rellenar($propio, $estado, $efectivo) : '';
        return $texto !== '' ? $texto : self::rellenar($porDefecto, $estado, $efectivo);
    }

    /** '2026-12-15' -> '15 de diciembre' (el dia sin cero, sin el ano). Lo que no es una fecha se devuelve tal cual. */
    public static function fechaLarga(string $fecha): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $fecha, $m) !== 1 || !isset(self::MESES[(int) $m[2] - 1])) {
            return $fecha;
        }
        return (int) $m[3] . ' de ' . self::MESES[(int) $m[2] - 1];
    }

    /** Sustituye los marcadores de una sola pasada (lo que entra no se vuelve a leer) y deja el texto sin espacios de mas. */
    private static function rellenar(string $plantilla, array $estado, array $efectivo): string
    {
        $vence = $estado['vence'] ?? null;
        $desde = $estado['bloqueo_desde'] ?? null;
        $desdeLargo = $desde !== null ? self::fechaLarga((string) $desde) : '';
        $texto = strtr($plantilla, [
            '{cuando}' => self::cuando($estado),
            '{vence}' => $vence !== null ? self::fechaLarga((string) $vence) : '',
            '{bloqueo_desde}' => $desdeLargo,
            '{gracia}' => (string) (int) ($efectivo['gracia'] ?? 0),
            '{bloqueo}' => $desde !== null ? 'Desde el ' . $desdeLargo . ' no podrás emitir comprobantes electrónicos si sigue pendiente.' : '',
        ]);
        $limpio = preg_replace('/\s+/u', ' ', $texto) ?? preg_replace('/\s+/', ' ', $texto) ?? $texto;
        return trim($limpio);
    }

    /** "vence hoy", "vence mañana", "vence el 15 de diciembre (en 3 días)", "venció el 15 de diciembre (hace 1 día)". */
    private static function cuando(array $estado): string
    {
        $vence = $estado['vence'] ?? null;
        if ($vence === null) {
            return '';
        }
        $atraso = (int) ($estado['dias_atraso'] ?? 0);
        if ($atraso > 0) {
            return 'venció el ' . self::fechaLarga((string) $vence) . ' (hace ' . $atraso . ($atraso === 1 ? ' día' : ' días') . ')';
        }
        $faltan = (int) ($estado['dias_para_vencer'] ?? 0);
        if ($faltan === 0) {
            return 'vence hoy';
        }
        return $faltan === 1 ? 'vence mañana' : 'vence el ' . self::fechaLarga((string) $vence) . ' (en ' . $faltan . ' días)';
    }

    // ------------------------------------------------------------------------
    // Validacion de cuerpos. Todas devuelven ['success', datos] | ['error', texto, 422].
    // ------------------------------------------------------------------------

    /**
     * El cuerpo de PUT /api/cobros-tenants/politica (solo la plataforma): lo general. Devuelve SOLO las claves que llegaron
     * (el resto no se toca) y 422 si no llego ninguna conocida. Aqui: aviso_activo (bool), aviso_dias_antes (1 a 30) y
     * aviso_texto (hasta 500 caracteres; '' = el texto por defecto); y del bloqueo: bloqueo_activo (bool), bloqueo_dias_gracia
     * (0 a 60) y bloqueo_texto (hasta 500 caracteres; '' = el texto por defecto).
     *
     * @return array ['success', array] | ['error', texto, 422]
     */
    public static function validarGeneral(object $b): array
    {
        $datos = [];
        if (property_exists($b, 'aviso_activo')) {
            $activo = CobroReglas::booleano($b->aviso_activo);
            if ($activo === null) {
                return ['error', self::MSG_AVISO_ACTIVO, 422];
            }
            $datos['aviso_activo'] = $activo;
        }
        if (property_exists($b, 'aviso_dias_antes')) {
            $dias = self::enteroEnRango($b->aviso_dias_antes, self::DIAS_ANTES_MIN, self::DIAS_ANTES_MAX);
            if ($dias === null) {
                return ['error', self::MSG_AVISO_DIAS, 422];
            }
            $datos['aviso_dias_antes'] = $dias;
        }
        if (property_exists($b, 'aviso_texto')) {
            $texto = CobroReglas::texto255($b->aviso_texto, self::MAX_TEXTO);
            if ($texto[0] !== 'ok') {
                return ['error', self::MSG_TEXTO, 422];
            }
            $datos['aviso_texto'] = $texto[1];
        }
        if (property_exists($b, 'bloqueo_activo')) {
            $activo = CobroReglas::booleano($b->bloqueo_activo);
            if ($activo === null) {
                return ['error', self::MSG_BLOQUEO_ACTIVO, 422];
            }
            $datos['bloqueo_activo'] = $activo;
        }
        if (property_exists($b, 'bloqueo_dias_gracia')) {
            $gracia = self::enteroEnRango($b->bloqueo_dias_gracia, self::GRACIA_MIN, self::GRACIA_MAX);
            if ($gracia === null) {
                return ['error', self::MSG_BLOQUEO_GRACIA, 422];
            }
            $datos['bloqueo_dias_gracia'] = $gracia;
        }
        if (property_exists($b, 'bloqueo_texto')) {
            $texto = CobroReglas::texto255($b->bloqueo_texto, self::MAX_TEXTO);
            if ($texto[0] !== 'ok') {
                return ['error', self::MSG_TEXTO, 422];
            }
            $datos['bloqueo_texto'] = $texto[1];
        }
        return $datos === [] ? ['error', self::MSG_SIN_AJUSTES, 422] : ['success', $datos];
    }

    /**
     * El cuerpo de PUT /api/cobros-tenants/clientes/{id}/politica (solo la plataforma): la excepcion de UNA empresa. REEMPLAZA
     * la excepcion entera, y por eso las CINCO claves tienen que venir (null es un valor: «lo general»; la ausencia no): una
     * pantalla que no conoce una clave no la manda, y tomarla por «lo general» borraria en silencio un bloqueo o una prorroga
     * puestos desde otra. Las cinco en null borran la fila. Aqui: avisar y bloquear (true, false o null), dias_gracia (null o 0 a 60),
     * prorroga_hasta (null, o una fecha AAAA-MM-DD real que no sea anterior a $hoy, que es la fecha de RD) y motivo (hasta
     * 150 caracteres). Devuelve las cinco, en el orden de la base.
     *
     * @return array ['success', array] | ['error', texto, 422]
     */
    public static function validarExcepcion(object $b, string $hoy): array
    {
        foreach (['avisar', 'bloquear', 'dias_gracia', 'prorroga_hasta', 'motivo'] as $clave) {
            if (!property_exists($b, $clave)) {
                return ['error', self::MSG_EXCEPCION_INCOMPLETA, 422];
            }
        }
        $avisar = self::sino($b->avisar);
        if ($avisar[0] !== 'ok') {
            return ['error', self::MSG_AVISAR, 422];
        }
        $bloquear = self::sino($b->bloquear);
        if ($bloquear[0] !== 'ok') {
            return ['error', self::MSG_BLOQUEAR, 422];
        }
        $gracia = null;
        if ($b->dias_gracia !== null) {
            $gracia = self::enteroEnRango($b->dias_gracia, self::GRACIA_MIN, self::GRACIA_MAX);
            if ($gracia === null) {
                return ['error', self::MSG_DIAS_GRACIA, 422];
            }
        }
        $prorroga = self::prorroga($b->prorroga_hasta, $hoy);
        if ($prorroga[0] !== 'ok') {
            return ['error', self::MSG_PRORROGA, 422];
        }
        $motivo = CobroReglas::texto255($b->motivo, self::MAX_MOTIVO);
        if ($motivo[0] !== 'ok') {
            return ['error', self::MSG_MOTIVO, 422];
        }
        return ['success', ['avisar' => $avisar[1], 'bloquear' => $bloquear[1], 'dias_gracia' => $gracia, 'prorroga_hasta' => $prorroga[1], 'motivo' => $motivo[1]]];
    }

    /**
     * La consulta de GET /api/cobros-tenants/politica?bloqueo_activo=1&dias_gracia=5 (solo la plataforma): lo que soporte esta por
     * guardar y quiere ver antes, para saber a quien bloquearia. Una clave ausente es null («no simular eso»: vale lo guardado); una
     * presente tiene que valer, vacia tambien (la pantalla manda las dos o ninguna). El resto de la consulta se ignora.
     *
     * @return array ['success', ['bloqueo_activo' => ?bool, 'bloqueo_dias_gracia' => ?int]] | ['error', texto, 422]
     */
    public static function validarSimulacion(array $consulta): array
    {
        $activo = null;
        if (($consulta['bloqueo_activo'] ?? null) !== null) {
            $activo = CobroReglas::booleano($consulta['bloqueo_activo']);
            if ($activo === null) {
                return ['error', self::MSG_BLOQUEO_ACTIVO, 422];
            }
        }
        $gracia = null;
        if (($consulta['dias_gracia'] ?? null) !== null) {
            $gracia = self::enteroEnRango($consulta['dias_gracia'], self::GRACIA_MIN, self::GRACIA_MAX);
            if ($gracia === null) {
                return ['error', self::MSG_BLOQUEO_GRACIA, 422];
            }
        }
        return ['success', ['bloqueo_activo' => $activo, 'bloqueo_dias_gracia' => $gracia]];
    }

    // ------------------------------------------------------------------------
    // Lo que se manda a la API
    // ------------------------------------------------------------------------

    /**
     * Lo general tal como lo ve la pantalla de soporte (tipos reales, no los de la base) con los dos textos que se usaran de
     * verdad (el del aviso y el del bloqueo): el propio o el por defecto, con sus marcadores sin sustituir.
     */
    public static function generalParaApi(array $general): array
    {
        $g = $general + self::GENERAL_POR_DEFECTO;
        $texto = self::textoPropio($g['aviso_texto']);
        $textoBloqueo = self::textoPropio($g['bloqueo_texto']);
        return [
            'aviso_activo' => self::activo($g['aviso_activo']),
            'aviso_dias_antes' => (int) $g['aviso_dias_antes'],
            'aviso_texto' => $texto,
            'texto_aviso_efectivo' => $texto ?? self::TEXTO_AVISO,
            'bloqueo_activo' => self::activo($g['bloqueo_activo']),
            'bloqueo_dias_gracia' => (int) $g['bloqueo_dias_gracia'],
            'bloqueo_texto' => $textoBloqueo,
            'texto_bloqueo_efectivo' => $textoBloqueo ?? self::TEXTO_BLOQUEO,
        ];
    }

    /**
     * La excepcion de una empresa tal como la ve la pantalla de soporte (las cinco claves, con tipos reales; la fecha sin hora);
     * null si no tiene (lo general).
     */
    public static function excepcionParaApi(?array $e): ?array
    {
        if ($e === null) {
            return null;
        }
        $prorroga = $e['prorroga_hasta'] ?? null;
        return [
            'avisar' => self::activoONulo($e['avisar'] ?? null),
            'bloquear' => self::activoONulo($e['bloquear'] ?? null),
            'dias_gracia' => ($e['dias_gracia'] ?? null) === null ? null : (int) $e['dias_gracia'],
            'prorroga_hasta' => is_string($prorroga) && $prorroga !== '' ? substr($prorroga, 0, 10) : null,
            'motivo' => self::textoPropio($e['motivo'] ?? null),
        ];
    }

    // ------------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------------

    /** Un booleano como lo entrega la base (1, '1', true) o como lo guarda PHP. */
    private static function activo(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1';
    }

    /** Igual, pero null sigue siendo null (lo general). */
    private static function activoONulo(mixed $v): ?bool
    {
        return $v === null ? null : self::activo($v);
    }

    /** Un texto propio recortado, o null si no hay (null, vacio o solo espacios: se usa el texto por defecto). */
    private static function textoPropio(mixed $t): ?string
    {
        return is_string($t) && trim($t) !== '' ? trim($t) : null;
    }

    /** Sí, no o «lo general»: ['ok', true|false|null] (null se queda null), o ['mal'] si no se entiende. */
    private static function sino(mixed $v): array
    {
        if ($v === null) {
            return ['ok', null];
        }
        $b = CobroReglas::booleano($v);
        return $b === null ? ['mal'] : ['ok', $b];
    }

    /**
     * La prorroga de una excepcion: ['ok', null] sin prorroga (null, '' o solo espacios), ['ok', 'AAAA-MM-DD'] si es una fecha real
     * (ni con espacios ni con hora) que no es anterior a $hoy, o ['mal']. Las comparaciones son de texto: las dos son AAAA-MM-DD.
     */
    private static function prorroga(mixed $v, string $hoy): array
    {
        if ($v === null || (is_string($v) && trim($v) === '')) {
            return ['ok', null];
        }
        return CobroReglas::fechaValida($v) && $v >= $hoy ? ['ok', $v] : ['mal'];
    }

    /** Un entero de $min a $max (numero o texto de digitos); null si es otra cosa (3.5, '', 'abc', true, un arreglo). */
    private static function enteroEnRango(mixed $v, int $min, int $max): ?int
    {
        if (is_int($v)) {
            $n = $v;
        } elseif (is_string($v) && preg_match('/^\d{1,3}$/D', trim($v)) === 1) {
            $n = (int) trim($v);
        } else {
            return null;
        }
        return $n >= $min && $n <= $max ? $n : null;
    }
}
