<?php
/**
 * test_gastos_envio_reglas.php — Las decisiones puras del envio diferido de un gasto o una compra a la DGII
 * (src/Utils/Gastos/GastoEnvioReglas.php; spec docs/specs/compras-gastos-pagina.md). Sin red ni base de datos.
 *
 * Origen (2026-12-12): un comprobante propio (E41/E43/E47) puede guardarse "Por emitir" (`emitir: false`) y enviarse
 * despues con un boton. Un envio repetido gasta un e-NCF en la DGII y no se deshace, asi que lo que entra mal se rechaza
 * en vez de interpretarse y lo dudoso nunca se reenvia a ciegas.
 *
 * Lo que fija:
 *   - leerEmitir: ausente o null = enviar; true/false/1/0 y los textos "true"/"false"/"1"/"0" (sin importar espacios ni
 *     mayusculas) se entienden; cualquier otra cosa ("no", "", 2, 1.0, []) devuelve null y el controlador responde 422:
 *     jamas se toma como "enviar de todos modos".
 *   - guardarSinEnviar: solo cuenta en E41/E43/E47; un recibido (E31/E33/E34/B01) no pasa por la DGII con ningun valor.
 *   - evaluarEnvio: el orden de las negativas (404, recibido, estado o numero, ambiente, envio apagado) y sus textos,
 *     en espanol llano, sin nombres de campos, tablas ni variables.
 *   - marcaEnvio: el JSON que dura el reclamo; el cierre del envio lo compara por igualdad.
 *   - clasificarFallo: lo que no llego a la DGII (EcfUsuarioException) vuelve a "Por emitir"; todo lo demas queda en
 *     ERROR con un texto generico que manda a soporte y no filtra lo tecnico.
 *
 * Uso:
 *   php tools/test_gastos_envio_reglas.php      (sale con 1 si algo falla)
 */

require_once __DIR__ . '/write_ahead_test_lib.php';
require_once __DIR__ . '/../src/Utils/FacturacionElectronica/EcfUsuarioException.php';
require_once __DIR__ . '/../src/Utils/Gastos/GastoEnvioReglas.php';

echo "\nConstantes\n";
wa_chk('los tipos que la empresa emite son E41, E43 y E47', GastoEnvioReglas::TIPOS_EMITIBLES === ['E41', 'E43', 'E47'], GastoEnvioReglas::TIPOS_EMITIBLES);
wa_chk('"Por emitir" es PENDIENTE_EMISION y el envio en curso se marca ERROR (valores que ya existen: sin migracion)',
    GastoEnvioReglas::PENDIENTE === 'PENDIENTE_EMISION' && GastoEnvioReglas::EN_ENVIO === 'ERROR');

echo "\nleerEmitir: lo que dice el cuerpo del alta\n";
$siEnviar = [
    'ausente' => [],
    'null' => ['emitir' => null],
    'true' => ['emitir' => true],
    '1' => ['emitir' => 1],
    "'true'" => ['emitir' => 'true'],
    "'1'" => ['emitir' => '1'],
    "' TRUE '" => ['emitir' => ' TRUE '],
    'otras claves, sin emitir' => ['tipo_gasto' => 'E41', 'items' => []],
];
foreach ($siEnviar as $nombre => $body) {
    $r = GastoEnvioReglas::leerEmitir($body);
    wa_chk("emitir {$nombre} → true (se envia)", $r === true, $r);
}
$noEnviar = ['false' => false, '0' => 0, "'false'" => 'false', "'FALSE'" => 'FALSE', "'0'" => '0', "' False\\n'" => " False\n"];
foreach ($noEnviar as $nombre => $valor) {
    $r = GastoEnvioReglas::leerEmitir(['emitir' => $valor]);
    wa_chk("emitir {$nombre} → false (se guarda sin enviar)", $r === false, $r);
}
$noSeEntiende = [
    "''" => '', "' '" => ' ', "'no'" => 'no', "'si'" => 'si', "'off'" => 'off', "'null'" => 'null', "'1.0'" => '1.0',
    '2' => 2, '-1' => -1, '1.0' => 1.0, '0.0' => 0.0, '[]' => [], '[true]' => [true], "['emitir']" => ['emitir' => true],
];
foreach ($noSeEntiende as $nombre => $valor) {
    $r = GastoEnvioReglas::leerEmitir(['emitir' => $valor]);
    wa_chk("emitir {$nombre} → null (no se entiende: 422, jamas «enviar de todos modos»)", $r === null, $r);
}

echo "\nguardarSinEnviar: solo los comprobantes que la empresa emite\n";
foreach (['E41', 'E43', 'E47', ' e41 ', "e43\n"] as $tipo) {
    wa_chk('guardarSinEnviar(' . json_encode($tipo) . ', false) → true', GastoEnvioReglas::guardarSinEnviar($tipo, false) === true);
}
foreach (['E31', 'E33', 'E34', 'B01', '', 'E 41', 'E411'] as $tipo) {
    wa_chk('guardarSinEnviar(' . json_encode($tipo) . ', false) → false (un recibido no se guarda «Por emitir»)', GastoEnvioReglas::guardarSinEnviar($tipo, false) === false);
}
foreach (['E41', 'E43', 'E47'] as $tipo) {
    wa_chk("guardarSinEnviar('{$tipo}', true) → false (con el interruptor encendido se envia)", GastoEnvioReglas::guardarSinEnviar($tipo, true) === false);
}

echo "\nevaluarEnvio: quien puede enviarse y por que no\n";
$gasto = static fn (array $cambios = []): array => array_merge(
    ['id' => 7, 'tipo_gasto' => 'E41', 'estado_dgii' => 'PENDIENTE_EMISION', 'ncf' => null, 'ambiente' => 'ecf'],
    $cambios
);
$evaluar = static fn (?array $g, ?string $activo = 'ecf', bool $habilitado = true): array => GastoEnvioReglas::evaluarEnvio($g, $activo, $habilitado);
/** Una negativa con ese codigo http, un texto no vacio y, si se pide, que el texto contenga una palabra. */
$niega = static function (array $r, int $http, ?string $contiene = null): bool {
    return ($r['ok'] ?? null) === false
        && ($r['http'] ?? null) === $http
        && is_string($r['mensaje'] ?? null) && $r['mensaje'] !== ''
        && ($contiene === null || stripos($r['mensaje'], $contiene) !== false);
};
$negativas = [];   // todas las respuestas negativas, para revisar el lenguaje al final

$r = $evaluar($gasto());
wa_chk('un E41 «Por emitir», sin numero, del ambiente activo y con el envio habilitado → ok', $r === ['ok' => true], $r);
foreach (['E43', 'E47', ' e41 '] as $tipo) {
    $r = $evaluar($gasto(['tipo_gasto' => $tipo]));
    wa_chk('tipo ' . json_encode($tipo) . ' «Por emitir» → ok', ($r['ok'] ?? null) === true, $r);
}
$r = $evaluar($gasto(['ncf' => '']));
wa_chk('el numero vacio cuenta como sin numero → ok', ($r['ok'] ?? null) === true, $r);

$r = $evaluar(null);
$negativas[] = $r;
wa_chk('el gasto no existe (null) → 404', $niega($r, 404), $r);
$r = $evaluar([]);
wa_chk('una fila vacia tampoco existe → 404', $niega($r, 404), $r);

foreach (['E31', 'E33', 'E34', 'B01'] as $tipo) {
    $r = $evaluar($gasto(['tipo_gasto' => $tipo, 'estado_dgii' => 'REGISTRADO']));
    $negativas[] = $r;
    wa_chk("recibido {$tipo} → 409 y dice que lo emitio el proveedor", $niega($r, 409, 'proveedor'), $r);
}

foreach (['ACEPTADO', 'ACEPTADO_CONDICIONAL', 'ENVIADO', 'RECHAZADO', 'EN_PROCESO', 'NO_ENCONTRADO', 'REGISTRADO'] as $estado) {
    $r = $evaluar($gasto(['estado_dgii' => $estado, 'ncf' => 'E410000000001']));
    $negativas[] = $r;
    wa_chk("estado {$estado} con numero → 409 (ya no esta «Por emitir»)", $niega($r, 409, 'Por emitir'), $r);
}
$r = $evaluar($gasto(['estado_dgii' => 'ACEPTADO']));
wa_chk('ACEPTADO aunque el numero no este puesto → 409', $niega($r, 409), $r);
$r = $evaluar($gasto(['ncf' => 'E410000000001']));
$negativas[] = $r;
wa_chk('«Por emitir» pero con numero ya puesto → 409 (nunca se pide otro e-NCF)', $niega($r, 409, 'número'), $r);
$r = $evaluar($gasto(['estado_dgii' => 'ERROR']));
$negativas[] = $r;
wa_chk('estado ERROR (un envio interrumpido o dudoso) → 409 y manda a soporte', $niega($r, 409, 'soporte'), $r);
$r = $evaluar($gasto(['estado_dgii' => 'ERROR', 'ncf' => 'E410000000002']));
wa_chk('ERROR con numero → 409 y manda a soporte', $niega($r, 409, 'soporte'), $r);

$r = $evaluar($gasto(['ambiente' => 'certecf']), 'ecf');
$negativas[] = $r;
wa_chk('guardado en certecf con el ambiente activo ecf → 409', $niega($r, 409, 'ambiente'), $r);
$r = $evaluar($gasto(['ambiente' => null]), 'ecf');
wa_chk('gasto sin ambiente guardado → ok (no se puede comparar)', ($r['ok'] ?? null) === true, $r);
$r = $evaluar($gasto(['ambiente' => '']), 'ecf');
wa_chk('gasto con ambiente vacio → ok', ($r['ok'] ?? null) === true, $r);
$r = $evaluar($gasto(), null);
wa_chk('ambiente activo desconocido (null) → ok', ($r['ok'] ?? null) === true, $r);
$r = $evaluar($gasto(['ambiente' => 'ECF ']), 'ecf');
wa_chk('el mismo ambiente escrito con otras mayusculas o espacios → ok', ($r['ok'] ?? null) === true, $r);

$r = $evaluar($gasto(), 'ecf', false);
$negativas[] = $r;
wa_chk('envio apagado en el servidor → 409 y lo dice', $niega($r, 409, 'apagado'), $r);

echo "\nevaluarEnvio: precedencia (la primera negativa gana)\n";
$r = $evaluar($gasto(['tipo_gasto' => 'E31', 'estado_dgii' => 'REGISTRADO', 'ambiente' => 'certecf']), 'ecf', false);
wa_chk('recibido + otro ambiente + envio apagado → gana el mensaje del proveedor', $niega($r, 409, 'proveedor'), $r);
$r = $evaluar($gasto(['estado_dgii' => 'ACEPTADO', 'ncf' => 'E410000000001', 'ambiente' => 'certecf']), 'ecf', false);
wa_chk('ya enviado + otro ambiente + envio apagado → gana el estado (no habla de ambiente ni de apagado)',
    $niega($r, 409, 'Por emitir') && stripos($r['mensaje'], 'ambiente') === false && stripos($r['mensaje'], 'apagado') === false, $r);
$r = $evaluar($gasto(['ambiente' => 'certecf']), 'ecf', false);
wa_chk('otro ambiente + envio apagado → gana el ambiente', $niega($r, 409, 'ambiente') && stripos($r['mensaje'], 'apagado') === false, $r);
$r = $evaluar(null, 'ecf', false);
wa_chk('inexistente + envio apagado → 404', $niega($r, 404), $r);

echo "\nevaluarEnvio: el lenguaje de las negativas\n";
$prohibido = '/estado_dgii|respuesta_dgii|PENDIENTE_EMISION|DGII_ECF|EMISSION_ENABLED|\bncf\b|track_id|gasto_items|\btabla\b/i';
$todas = array_filter($negativas, static fn ($n) => isset($n['mensaje']));
wa_chk('hay mensajes que revisar (' . count($todas) . ')', count($todas) >= 10);
$sucios = array_values(array_filter($todas, static fn ($n) => preg_match($prohibido, $n['mensaje']) === 1));
wa_chk('ningun mensaje nombra campos, tablas ni variables de configuracion', $sucios === [], $sucios);
$vacios = array_values(array_filter($todas, static fn ($n) => trim($n['mensaje']) === ''));
wa_chk('ningun mensaje esta vacio', $vacios === [], $vacios);

echo "\nmarcaEnvio: lo que se guarda mientras dura el reclamo\n";
$marca = GastoEnvioReglas::marcaEnvio('2026-12-12 10:00:00');
$json = json_decode($marca, true);
wa_chk('es JSON valido', json_last_error() === JSON_ERROR_NONE && is_array($json), $marca);
wa_chk('guarda envio_en_curso con el texto recibido', ($json['envio_en_curso'] ?? null) === '2026-12-12 10:00:00', $json);
wa_chk('trae una nota en espanol que manda a soporte si el estado no cambia', is_string($json['nota'] ?? null) && stripos($json['nota'], 'soporte') !== false, $json);
wa_chk('es determinista: la misma hora da la misma marca y otra hora, otra (el cierre compara por igualdad)',
    $marca === GastoEnvioReglas::marcaEnvio('2026-12-12 10:00:00') && $marca !== GastoEnvioReglas::marcaEnvio('2026-12-12 10:00:01'));

echo "\nclasificarFallo: que pasa con un envio que fallo\n";
$r = GastoEnvioReglas::clasificarFallo(new EcfUsuarioException('x', 'Se acabaron los números.'));
wa_chk('EcfUsuarioException → 422, vuelve a «Por emitir» y trae su texto llano',
    $r === ['http' => 422, 'restaurar' => true, 'mensaje' => 'Se acabaron los números.'], $r);
$r = GastoEnvioReglas::clasificarFallo(new EcfUsuarioException('tecnico', ''));
wa_chk('EcfUsuarioException sin texto para la persona → 422 con un texto de respaldo no vacio', $r['http'] === 422 && $r['restaurar'] === true && trim($r['mensaje']) !== '' && $r['mensaje'] !== 'tecnico', $r);
$r = GastoEnvioReglas::clasificarFallo(new RuntimeException('cURL error 28: timeout https://dgii.gov.do/ecf'));
wa_chk('una falla de red → 502 y no se restaura (pudo llegar a la DGII)', $r['http'] === 502 && $r['restaurar'] === false, $r);
wa_chk('el texto del 502 manda a soporte, pide no enviar de nuevo y no filtra lo tecnico',
    stripos($r['mensaje'], 'soporte') !== false && stripos($r['mensaje'], 'no lo envíes de nuevo') !== false
    && stripos($r['mensaje'], 'cURL') === false && stripos($r['mensaje'], 'timeout') === false && stripos($r['mensaje'], 'https') === false, $r);
foreach ([new TypeError('x'), new Error('y'), new PDOException('SQLSTATE[HY000]'), new LogicException('z')] as $e) {
    $r = GastoEnvioReglas::clasificarFallo($e);
    wa_chk(get_class($e) . ' → 502, sin restaurar', $r['http'] === 502 && $r['restaurar'] === false && stripos($r['mensaje'], 'soporte') !== false, $r);
}

// El 200 de /emitir no dice que la DGII lo acepto: tambien sale cuando contesto «rechazado» o no dio un veredicto (ERROR).
// La bitacora no puede anotar eso como un envio que salio bien (revision final 2026-12-12, hallazgo I1).
echo "\nenvioConforme: con que estados se cierra un envio sin rechazo\n";
foreach (['ACEPTADO', 'ACEPTADO_CONDICIONAL', 'EN_PROCESO', 'ENVIADO'] as $e) {
    wa_chk($e . ' → conforme (la DGII lo recibio y no lo rechazo)', GastoEnvioReglas::envioConforme($e) === true);
}
foreach (['RECHAZADO', 'ERROR', 'NO_ENCONTRADO', 'PENDIENTE_EMISION', 'REGISTRADO', 'aceptado', ' ACEPTADO', '', 'OTRA_COSA'] as $e) {
    wa_chk(var_export($e, true) . ' → no conforme (la bitacora no lo da por bueno)', GastoEnvioReglas::envioConforme($e) === false);
}
wa_chk('null → no conforme', GastoEnvioReglas::envioConforme(null) === false);

wa_fin();
