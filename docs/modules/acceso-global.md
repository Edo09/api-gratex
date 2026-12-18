# Acceso global (usuario de soporte)

Un usuario que puede entrar a **todas las empresas** tipo app con su propio login, para darles
soporte sin tener una cuenta en cada una. En la web (app.fiscalpoint.com.do) ve un selector de
empresa en la barra superior.

> Antes, cada usuario pertenecía a una sola empresa (`master.users.tenant_id`) y su sesión quedaba
> atada a ella (`master.api_tokens.tenant_id`). Sigue siendo así para todos: el acceso global es
> una columna aparte que solo se enciende a mano.

Un usuario de un cliente que maneja **dos o tres empresas puntuales** no necesita este acceso (ni debe
tenerlo: abre Cobros de tenants y esconde sus movimientos de la bitácora). Para él está
[«Usuario con varias empresas»](#usuario-con-varias-empresas-user_tenants): el mismo selector, solo con
sus empresas y sin los poderes de soporte.

## Cómo funciona

- **`master.users.acceso_global`** (`TINYINT(1)`, default `0`, [master 019](../../db/master_migrations/019_users_acceso_global.sql),
  aplicada en producción el 2026-11-15). Con `1`, el usuario puede abrir sesión en otra empresa.
- La empresa de cada petición sale del **token**, no del usuario: `AuthMiddleware` resuelve la
  empresa del token y `PermissionGate` busca el rol del usuario **en esa empresa**. Por eso un
  usuario de soporte con rol `admin` es el administrador de la empresa en la que está.
- **Empresas disponibles:** tipo `app`, activas y que no sean solo Express (`edicion` distinta de
  `express`). Una empresa `ambas` sí: la web corre para ella como una completa. Las de integración
  no tienen base ni web.
- **El token se valida en cada petición** (`authModel::validateToken`). Un token en la empresa del
  usuario vale como siempre, sin consultas extra. Uno en **otra** empresa vale solo si el usuario
  tiene acceso global, la empresa sigue disponible y la sesión no lleva más de **12 horas sin uso**
  (`AccesoGlobal::HORAS_INACTIVIDAD`, desde su último uso o desde que se abrió).
- Si se niega por algo definitivo (le quitaron el acceso, la empresa dejó de estar disponible o la
  sesión venció), el token además **se revoca**: devolverle el acceso o reactivar la empresa no lo
  revive, hay que entrar de nuevo. Un fallo al leer la columna o la empresa solo niega esa petición.
- Las reglas puras viven en [`src/AccesoGlobal.php`](../../src/AccesoGlobal.php).

## Endpoints

Usan el sobre `{success, data | error, codigo}` del resto de `/api/auth/*`. La ruta `auth` es
`public` en `config/permissions.php`: cada endpoint valida la sesión por su cuenta.

| Método | Ruta | Qué hace |
|---|---|---|
| `GET` | `/api/auth/empresas` | `{actual, empresas: [{id, nombre, rnc, ambiente, propia}]}`, ordenadas por nombre. `actual` = empresa de la sesión; `propia` = es la empresa del usuario. 403 `SIN_ACCESO_GLOBAL` para cualquier otro usuario. |
| `POST` | `/api/auth/empresa` | Cuerpo `{tenant_id}`. Abre una sesión **nueva** en esa empresa: responde `{token, user}`, igual que el login. 400 `EMPRESA_REQUERIDA`, 403 `SIN_ACCESO_GLOBAL`, 404 `EMPRESA_NO_DISPONIBLE`, 409 `MISMA_EMPRESA` (la sesión ya está en esa empresa: no abre otra). |
| `POST` | `/api/auth/signout` | Con `{todas: true}` (lo manda «Cerrar sesión» de la web) y un usuario de soporte, cierra **todas** sus sesiones, en todas las empresas, pestañas y equipos. Para cualquier otro usuario, y sin el campo (el signout del POS), cierra solo la sesión actual, como siempre. |

El login y `GET /api/auth/me` de un usuario con acceso global traen además
`acceso_global: true` y `empresa: {id, nombre, rnc, ambiente, propia}` (la empresa de la sesión;
`propia: false` = está en la de un cliente). Para cualquier otro usuario la respuesta no cambia: esas
claves no aparecen.

**Token nuevo, no el mismo movido.** El token se comparte entre las pestañas del navegador. Si el
cambio moviera el token, otra pestaña que sigue mostrando la empresa anterior (una factura a medio
hacer, con sus clientes y productos) mandaría sus peticiones a la nueva y podría emitir un e-CF en
la empresa equivocada. Con uno nuevo, cada pestaña sigue en la empresa de su token. La sesión de la
que sale no se cierra; la cierran el vencimiento de 12 horas y «Cerrar sesión».

`/me` y el canje del botón POS (`POST /api/auth/pos-handoff/canje`) usan la empresa de la sesión:
un usuario de soporte que abre el POS desde la empresa de un cliente lo abre en esa empresa. Si al
canjear ya no puede estar en ella, el canje responde 403 `SIN_ACCESO_GLOBAL`.

## La cuenta de soporte no se toca desde la app

Quien pudiera cambiarle la contraseña, el correo o el rol a la cuenta de soporte desde la pantalla
Usuarios de su empresa se quedaría con el acceso a todas. Por eso, para un usuario con acceso
global:

- `PUT /api/users/{id}` lo puede hacer **solo el mismo usuario** (su nombre, correo o contraseña).
  Cualquier otro, aunque sea admin, recibe 403.
- Su **rol** no cambia desde la app, ni por `PUT /api/users/{id}` ni por `PUT /api/roles/assign`
  (403): usa el mismo nombre de rol en todas las empresas, así que cambiarlo en una lo cambiaría en
  todas.
- `DELETE /api/users/{id}` responde 403.

Todo eso se hace por SQL en la master.

## Bitácora

Cada cambio de empresa deja una fila con `tenant_id` = la empresa a la que entra: acción
`CAMBIO_EMPRESA` (en la web, "Entrada de soporte"), con el usuario y la sesión nueva. La empresa de
origen solo se nombra si es la del propio usuario de soporte (la del operador); si venía de otro
cliente, la fila no dice de cuál. Lo que haga después queda a su nombre, igual que el de cualquier usuario.

**Pero el administrador de una empresa cliente no ve nada de eso** (decisión del dueño, 2026-11-19: «mi
usuario no debería aparecer en la bitácora de los tenants»). `GET /api/audit-logs` y sus subrutas
`/resumen` y `/facetas` (`AuditLogModel::search/count/summary/facets`) dejan fuera toda fila cuyo
`user_id` sea de un usuario con `acceso_global = 1` **en una empresa que no es la suya**
(`users.tenant_id <> audit_logs.tenant_id`): la entrada, lo que hizo y su `LOGOUT`. Los totales, el
resumen, los filtros de usuario y acción y el contador de la paginación salen ya sin esas filas.

- **No se borra ni se deja de escribir nada.** El filtro es de lectura: las filas siguen en la master y
  la [vista de operaciones](auditoria.md#vista-web-de-operaciones) (`public/audit_logs.html`, todas las
  empresas) las muestra. El SQL de más abajo («Qué hizo en empresas cliente») sigue valiendo.
- **En su propia empresa se ve como un empleado más** (su login, su logout, la vuelta a su empresa):
  el filtro solo aplica en empresas ajenas.
- **Lee la marca de hoy.** Si a un usuario le quitan `acceso_global`, sus filas viejas en las empresas
  cliente vuelven a aparecer; al devolvérselo, se ocultan otra vez.
- Sin multi-tenant, o en una master sin la 019 (la consulta de `users.acceso_global` falla), el filtro
  se apaga solo y la bitácora sale entera: nunca se cae por esto.
- La acción `CAMBIO_EMPRESA` ya no aparece en el filtro «Acción» de ninguna empresa cliente.

## Dar y quitar el acceso

La master 019 ya está aplicada. Por SQL en la master:

```sql
-- Dar el acceso
UPDATE users SET acceso_global = 1 WHERE username = '<usuario>';

-- Quitarlo: sus sesiones en otras empresas dejan de valer y se revocan en su siguiente petición
UPDATE users SET acceso_global = 0 WHERE username = '<usuario>';

-- Cerrarle ya todas las sesiones (si la cuenta pudo quedar comprometida)
UPDATE api_tokens t JOIN users u ON u.id = t.user_id SET t.is_active = 0
 WHERE u.username = '<usuario>' AND t.is_active = 1;

-- Revocar los equipos de caja (POS) que habilitó en empresas cliente: sobreviven a quitarle el acceso
UPDATE pos_equipos e JOIN users u ON u.id = e.habilitado_por SET e.revocado_at = NOW()
 WHERE u.username = '<usuario>' AND e.tenant_id <> u.tenant_id AND e.revocado_at IS NULL;

-- Qué hizo en empresas cliente (empleados del POS, usuarios, roles...)
SELECT a.created_at, a.tenant_id, a.module, a.action, a.description
  FROM audit_logs a JOIN users u ON u.id = a.user_id
 WHERE u.username = '<usuario>' AND a.tenant_id <> u.tenant_id
 ORDER BY a.created_at DESC;

-- Quiénes lo tienen
SELECT id, tenant_id, username, role FROM users WHERE acceso_global = 1;
```

El usuario debería tener rol `admin` (cada empresa tiene un rol de sistema `admin`), contraseña
fuerte y pertenecer a la empresa del operador (Gratex), en edición completa. Con ese acceso entra a
los datos fiscales de todos los clientes.

## Orden de despliegue

1. **Master 019** en la base master (hecho el 2026-11-15). Solo toca la master: no hay nada que
   correr en las bases de las empresas.
2. **API.** Subirla antes de la migración no rompía el login de nadie: la columna se lee aparte y,
   si no existe, nadie tiene acceso global (lo prueba `tools/test_acceso_global.php`).
3. **Web** (fiscalo-react): el selector aparece solo si el login trae `acceso_global: true`, así que
   también se puede publicar antes.

## Límites

- Una empresa solo Express no aparece en la lista: no usa la web, y la guarda de rutas de Express no
  dejaría salir de ella con `POST /api/auth/empresa`.
- Si un usuario con acceso global pertenece a una empresa solo Express, esa guarda le niega
  `/api/auth/empresas`. Debe pertenecer a una empresa completa.
- En el reporte de ventas por usuario de una empresa cliente, lo que venda el usuario de soporte
  sale como "Usuario #id": ese reporte solo nombra a los usuarios de la empresa.
- Los equipos de caja que el usuario de soporte habilite en una empresa cliente no dependen de su
  acceso: al quitárselo, revocarlos con el SQL de arriba.
- El acceso global también es lo que abre **Cobros de tenants** (`/api/cobros-tenants`: lo que la plataforma le cobra a sus
  empresas, ver [cobros.md](cobros.md)). Se exige en el servidor y no depende de la empresa en la que esté la sesión. Quitar el
  acceso lo cierra de inmediato; lo ya cobrado queda en la master.

## Usuario con varias empresas (`user_tenants`)

Un usuario de un cliente que maneja **dos (o tres) empresas** entra a todas con su mismo login y pasa de
una a otra con el selector de empresa de la barra superior, el que ya usa soporte. **Este usuario no es
soporte**: solo entra a las empresas que se le den, y no abre nada de lo exclusivo de soporte. Las empresas
extra viven en la tabla master `user_tenants` ([master 028](../../db/master_migrations/028_user_tenants.sql)) y
se dan por SQL, como el acceso global (no hay pantalla). Diseño y decisiones:
[2026-12-18-acceso-multiempresa-design.md](../superpowers/specs/2026-12-18-acceso-multiempresa-design.md).

- **`master.user_tenants`** (`user_id`, `tenant_id`, `created_at`; PK `(user_id, tenant_id)`; las dos FK con
  `ON DELETE CASCADE`). Guarda solo las empresas **extra**: la de siempre sigue siendo `users.tenant_id`, y
  una fila de su propia empresa se ignora en todo.
- **El mismo rol en todas.** `users.role` se busca **por nombre** en la empresa de la sesión, igual que con
  soporte: si el rol no existe en la otra empresa, el usuario queda sin permisos allá, y si existe con
  otros permisos, tiene esos.
- **Sin la migración no pasa nada.** La tabla se lee aparte, nunca dentro de la consulta del login ni del
  token: en un master sin la 028 nadie es miembro (una línea de log por proceso) y nadie gana acceso por un
  error de lectura.

### En qué se diferencia de soporte

| | Soporte (`acceso_global`) | Usuario con varias empresas (`user_tenants`) |
|---|---|---|
| Empresas a las que entra | Todas las `app` activas que no sean solo Express | La suya y las que se le den (con la misma regla de empresa disponible) |
| Lista de empresas (selector) | Todas las disponibles | La suya y sus extra disponibles |
| Cobros de tenants | Sí: lo abre `acceso_global` | No |
| Bitácora de las empresas | Oculta: el administrador de un cliente no ve nada de lo que hace soporte (bitácora oculta) | **No se oculta**: cada administrador ve la entrada y lo que haga |
| Rótulo en la web | Muestra la etiqueta «Soporte» | Solo el selector de empresa |
| Vencimiento fuera de su empresa | 12 horas sin uso | Igual: 12 horas sin uso |
| Cuenta protegida | Sí (textos de soporte) | Sí (textos de «más de una empresa») |

Si a un usuario se le dan las dos cosas, gana soporte en todo: el login trae solo `acceso_global`, la lista es
la de soporte y se aplican sus textos.

### Qué cambia en la API

- **El token** en la empresa del usuario vale como siempre, sin consultas extra. Uno en **otra** empresa vale si
  es de soporte **o** la empresa está en `user_tenants`, la empresa sigue disponible (tipo `app`, activa, no solo
  Express) y la sesión no lleva más de **12 horas** sin uso. Si se niega por algo definitivo (le quitaron la fila,
  la empresa dejó de estar disponible, la sesión venció), el token se **revoca**; si no se pudo leer la lista, solo
  se niega esa petición y no se revoca nada.
- **Los endpoints son los de soporte** (ver arriba), con otra regla de quién entra:
  - `GET /api/auth/empresas` responde `{actual, empresas}` con la empresa de siempre del usuario y sus extra
    disponibles, ordenadas por nombre y con `propia`. 403 `SIN_ACCESO_GLOBAL` para quien no es soporte ni tiene
    empresas extra.
  - `POST /api/auth/empresa` `{tenant_id}` abre una sesión **nueva** (token nuevo en cada cambio: dos pestañas no se
    mezclan de empresa). Una empresa que no es la suya ni una extra da 403 `SIN_ACCESO_GLOBAL` (exista o no: no
    revela cuáles hay); una suya que no está disponible, 404 `EMPRESA_NO_DISPONIBLE`; si ya está en ella,
    409 `MISMA_EMPRESA`.
  - `POST /api/auth/signout` con `{todas: true}` cierra **todas** sus sesiones, en todas sus empresas: cada
    cambio dejó viva la anterior.
  - El canje del botón POS acepta la empresa de la sesión de un usuario con varias empresas.
- **Login y `GET /api/auth/me`** de este usuario traen `multiempresa: true` y `empresa: {id, nombre, rnc, ambiente,
  propia}` (la empresa de la sesión; `propia: false` = está en una extra). **No** traen `acceso_global`. Para quien
  no tiene filas en `user_tenants`, la respuesta no cambia: esas claves no aparecen.
- **La web** (fiscalo) muestra el selector si el login trae `multiempresa: true` (o `acceso_global: true`). Lo
  exclusivo de soporte (la etiqueta «Soporte», Cobros de tenants) sigue colgando de `acceso_global`.

### Cuenta protegida

Quien pudiera cambiarle la clave, el correo o el rol a este usuario desde la pantalla Usuarios de su empresa de
siempre se quedaría con el acceso a las otras. Igual que con soporte:

- `PUT /api/users/{id}` lo puede hacer **solo el mismo usuario**. Cualquier otro, aunque sea admin, recibe 403
  «Este usuario entra a más de una empresa: no se puede cambiar ni borrar desde aquí. Pídele el cambio a soporte.»
- Su **rol** no cambia desde la app, ni por `PUT /api/users/{id}` ni por `PUT /api/roles/assign` (403): «El rol de
  un usuario que entra a más de una empresa no se cambia desde aquí. Pídele el cambio a soporte.» (Si el formulario
  manda el mismo rol que ya tiene, se guarda lo demás.)
- `DELETE /api/users/{id}` responde 403 con el primer texto.

Todo eso, por SQL en la master. Un usuario cuyo rol no incluye el módulo `users` ni siquiera puede cambiarse la clave
desde la app (`/api/users` lo pide): si quiere otra o la olvida, la restablece soporte por SQL.

### Bitácora

Cada cambio de empresa deja una fila `CAMBIO_EMPRESA` con `tenant_id` = la empresa a la que entra, el usuario y la
sesión nueva, y el texto «Entró a esta empresa desde otra de sus empresas.»: no nombra ni numera la empresa de
origen (pueden tener dueños distintos) y no lleva `old_values`. A diferencia de soporte, el administrador de la
empresa **sí la ve**, y también todo lo que haga después: `AuditLogModel` solo oculta a quien tiene
`acceso_global = 1`. «Cerrar sesión» con `{todas: true}` deja «Cierre de sesion: token revocado y N sesion(es) mas
cerradas en sus empresas.».

### Dar el acceso

Por SQL en la master, con la migración 028 ya corrida. Antes, **dos consultas de solo lectura** y **una pregunta**:

```sql
-- 1. Su empresa de siempre tiene que ser completa o ambas (una solo Express no deja usar la web).
--    Debe salir UNA fila: users.username es único.
SELECT u.id, u.username, u.role, t.id AS empresa, t.nombre, t.edicion
  FROM users u JOIN tenants t ON t.id = u.tenant_id
 WHERE u.username = '<usuario>';

-- 2. Su rol tiene que existir en la empresa extra, y con qué permisos lo tiene ahí frente a la de siempre.
--    Deben salir DOS filas (una por empresa); si sale una sola, en la extra el usuario quedaría sin permisos.
SELECT r.tenant_id, r.name AS rol, GROUP_CONCAT(rp.permission ORDER BY rp.permission SEPARATOR ', ') AS permisos
  FROM users u
  JOIN roles r ON r.name = u.role AND r.tenant_id IN (u.tenant_id, <empresa_extra_id>)
  LEFT JOIN role_permissions rp ON rp.role_id = r.id
 WHERE u.username = '<usuario>'
 GROUP BY r.id, r.tenant_id, r.name;
```

**¿Quién conoce su clave?** Quien conoce la clave de este usuario entra con ella a todas sus empresas: la cuenta
protegida solo impide *cambiarla* desde Usuarios, no que la sepa quien la puso, y así se crean las cuentas (la clave la
elige un administrador de la empresa de siempre). Antes de dar el acceso, que la cambie la propia persona (su rol tiene
que incluir el módulo `users` para poder hacerlo desde la app) o restablécela tú por SQL y se la entregas. Si no puedes
asegurar que solo ella la conoce, el acceso se da sabiendo que quien la conozca también podrá entrar a la otra empresa.

Con eso a la vista, **una fila por empresa extra** (nunca la propia) y **cerrarle las sesiones** que ya tenía:

```sql
-- No inserta nada (0 filas) si la empresa no está disponible (tipo app, activa, no solo Express),
-- si es la propia del usuario o si el usuario no existe. Si ya la tenía, MySQL da clave duplicada.
INSERT INTO user_tenants (user_id, tenant_id)
SELECT u.id, t.id
  FROM users u
  JOIN tenants t ON t.id = <empresa_extra_id> AND t.tipo = 'app' AND t.activo = 1 AND t.edicion <> 'express'
 WHERE u.username = '<usuario>' AND u.tenant_id <> t.id;

-- Qué empresas extra tiene
SELECT ut.user_id, u.username, ut.tenant_id, t.nombre
  FROM user_tenants ut JOIN users u ON u.id = ut.user_id JOIN tenants t ON t.id = ut.tenant_id
 ORDER BY u.username, t.nombre;

-- Cerrarle las sesiones que ya tenía abiertas: una de su empresa de siempre, abierta antes del acceso, podría abrir
-- sesión en la extra (las sesiones en su propia empresa no vencen por inactividad). Entra de nuevo y ahí le llega el selector.
UPDATE api_tokens t JOIN users u ON u.id = t.user_id SET t.is_active = 0
 WHERE u.username = '<usuario>' AND t.is_active = 1;
```

Hasta el INSERT, nada cambia para nadie. Tras cerrarle las sesiones, el usuario entra de nuevo y el selector le aparece
(el login trae `multiempresa`).

### Quitar el acceso

```sql
-- Quitar UNA empresa extra: desde su siguiente petición, sus sesiones ahí dejan de valer y se revocan solas
DELETE FROM user_tenants WHERE tenant_id = <empresa_extra_id>
   AND user_id = (SELECT id FROM users WHERE username = '<usuario>');

-- Cerrarle ya las sesiones que tenga abiertas en esa empresa (por si no se quiere esperar a su siguiente petición)
UPDATE api_tokens t JOIN users u ON u.id = t.user_id SET t.is_active = 0
 WHERE u.username = '<usuario>' AND t.tenant_id = <empresa_extra_id> AND t.is_active = 1;

-- Si usó el POS en esa empresa: revocar los equipos de caja que habilitó (sobreviven a quitarle el acceso)
UPDATE pos_equipos e JOIN users u ON u.id = e.habilitado_por SET e.revocado_at = NOW()
 WHERE u.username = '<usuario>' AND e.tenant_id = <empresa_extra_id> AND e.revocado_at IS NULL;
```

Si la cuenta pudo quedar comprometida, ciérrale **todas** las sesiones con el SQL de «Dar y quitar el acceso» de soporte
(arriba). Borrar a quien tenga filas en `user_tenants` (por SQL) las borra con él (`ON DELETE CASCADE`).

### Orden de despliegue

1. **Master 028** en la base master (solo toca la master: no hay nada que correr en las bases de las empresas).
   Va **antes** de subir el código.
2. **API.** Subirla antes de la migración no rompe el login de nadie: la tabla se lee aparte y, si no existe, nadie
   es miembro (lo prueba `tools/test_acceso_multiempresa.php`).
3. **Web** (fiscalo): el selector aparece solo si el login trae `multiempresa` (o `acceso_global`), así que el orden
   entre API y web no rompe nada.
4. **Dar el acceso** al usuario, por SQL. Hasta aquí nada cambió para nadie.

### Límites

- **No aparece en la pantalla Usuarios de la empresa extra** (esa lista sale de `users.tenant_id`) y no es empleado
  de ella. En su POS puede usar el botón POS solo si su rol incluye el módulo `pos`, y ahí solo habilita la caja:
  el POS le responde que su usuario es de otra empresa y no entra a vender.
- En el reporte de ventas por usuario de la empresa extra, lo que venda sale como «Usuario #id» (igual que con
  soporte): ese reporte solo nombra a los usuarios de la empresa.
- Los equipos de caja que habilite en la empresa extra no dependen de su acceso: al quitárselo, revocarlos con el
  SQL de arriba.
- Un rol que se llame distinto en la otra empresa (o que no exista allá) deja al usuario sin permisos en ella:
  por eso se revisa antes de dar el acceso.
- El acceso lo da solo el operador, por SQL; no hay pantalla.

## Pruebas

- `tools/test_acceso_global.php` (en la línea base de suites, `tools/express_baseline.php`):
  - Parte 1, sin base: las reglas de `AccesoGlobal` (empresa disponible, sesión permitida,
    vencimiento, lo que se muestra de una empresa, el cuerpo del cambio).
  - Parte 2, el `authModel`, `userModel` y `RoleModel` reales contra un master SQLite: validación
    del token, revocación y vencimiento, login, `/me`, canje del POS, lista de empresas, cambio de
    empresa (con el 409), protección de la cuenta, cierre de todas las sesiones, y un master sin la
    columna.
  - Parte 3, leyendo el fuente: que los controllers pasen la empresa de la sesión, el actor y los
    códigos (los modelos solos no lo garantizan).
- `tools/test_acceso_multiempresa.php` (también en la línea base de suites): el usuario con varias empresas.
  - Parte 0, sin base: que la migración 028 y su registro (esquema, verificador, README) existan.
  - Partes 1 y 2: las reglas de `AccesoGlobal` con la membresía (`sesionPermitida`, `leerMiembro`,
    `tieneEmpresasExtra`, `empresasDeMiembro`) y los dos modos de fallar (tabla ausente y error de lectura).
  - Parte 3: el `authModel` real contra un master SQLite (login y `/me` sin cambio para quien no es miembro, token
    en la empresa extra, empresa no permitida, quitar la fila revoca, Express e inactiva, vencimiento, lista,
    cambio, volver a la propia, 409, cierre de todas las sesiones y un master sin la tabla).
  - Parte 4: la bitácora (a un miembro no se le oculta, a soporte sí), `userModel` y `RoleModel` (cuenta
    protegida), lo que se lee en el fuente de `authController` y este mismo texto.
- En la web, `scripts/test-acceso-global.ts` (fiscalo-react) prueba la búsqueda y los rótulos del
  selector.
