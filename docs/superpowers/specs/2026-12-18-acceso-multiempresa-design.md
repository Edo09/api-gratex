# Usuario con varias empresas — diseño

Fecha: 2026-12-18. Estado: **aprobado por Edwin el 2026-12-18** (en la conversación, sobre el
diseño que se resume abajo; rol: **el mismo** en las dos empresas).

## Intención

Un usuario de un cliente maneja **dos empresas** (dos tenants `app`) y hoy tendría que cerrar
sesión y entrar con otra cuenta cada vez. Se quiere que entre a las dos con **su mismo login** y
pase de una a otra con el selector de empresa de la barra superior, como el usuario de soporte
`edo`, pero **solo a esas dos** y sin los poderes de soporte.

Tamaño: **cambio mediano y acotado** (tabla nueva en el master, reglas de sesión del API, protección
de la cuenta y un ajuste del selector de la web). Diseño corto, plan con pruebas.

## Cómo es hoy (leído en origin/master)

- Cada usuario pertenece a **una** empresa (`master.users.tenant_id`) y su sesión queda atada a la
  empresa de su token (`master.api_tokens.tenant_id`). `AuthMiddleware` resuelve la empresa del token
  y `PermissionGate` busca el **rol del usuario por nombre** (`users.role`) en esa empresa
  (`roles.tenant_id` + `roles.name`). Si el rol no existe ahí, `RoleModel::getPermissionsForRole`
  devuelve `[]`: sin permisos.
- El acceso de `edo` es `users.acceso_global = 1` (master 019, `docs/modules/acceso-global.md`):
  `GET /api/auth/empresas` y `POST /api/auth/empresa` (token **nuevo** por cada cambio), sesión
  fuera de su empresa con vencimiento a las 12 h sin uso, cuenta de soporte protegida y bitácora
  oculta en las empresas cliente. Es **todo o nada**: todas las empresas `app` activas que no sean
  solo Express, sin lista.
- Esa misma marca abre **Cobros de tenants** (`cobroController`), esconde los movimientos del usuario
  en la bitácora de las empresas cliente (decisión de Edwin del 2026-11-19, `AuditLogModel`) y la web
  rotula la sesión «Soporte». Por eso **no se puede reutilizar** para un usuario de cliente.
- La web (fiscalo) muestra el selector solo si el login o `/me` traen `acceso_global: true`
  (`tieneAccesoGlobal`, `Navbar.tsx`); el selector es `CambiarEmpresaModal` y su subtítulo dice
  «Entras con tu usuario como soporte».
- La lista de Usuarios de una empresa sale de `users.tenant_id`; el POS reconoce como empleado a quien
  tiene `users.tenant_id` = esa empresa (`posMasterModel::usuarioDeEmpresa`).

## Objetivos

1. Un usuario con una **lista corta de empresas extra** entra a ellas con su login y las cambia con
   el selector que ya existe (token nuevo por cambio: dos pestañas nunca se mezclan de empresa).
2. En cada empresa actúa con **el mismo rol** (el nombre de `users.role` buscado en esa empresa, como
   `edo`).
3. Nada cambia para quien no tenga filas en la tabla nueva: su login, su `/me` y sus sesiones
   salen exactamente como hoy.

## No-objetivos

- Una pantalla para dar o quitar el acceso: se da por SQL en el master, como el de `edo`.
- Un rol distinto por empresa (decisión de Edwin: el mismo rol).
- Que aparezca en la lista de Usuarios de la empresa extra, ni como empleado de su POS.
- Tocar el acceso global de soporte ni sus protecciones.
- Empresas de integración (sin base ni web) y empresas solo Express.

## Anti-objetivos

- Que este acceso abra **Cobros de tenants** o cualquier cosa de soporte.
- Que se oculten sus movimientos en la bitácora de las empresas: cada administrador ve lo que hace.
- Que el administrador de una empresa entre a la otra cambiándole la clave, el correo o el rol.
- Que una master sin la tabla nueva, o un fallo al leerla, rompa el login de alguien o le dé acceso.

## Restricciones

- Migración de **master 028** (la última en origin/master es la 027; ningún worktree tiene otra),
  idempotente, con la guardia de la 019, reflejada en `db/master_schema.sql`,
  `tools/verificar_migraciones_master.sql`, `db/migrations/README.md` y `docs/database/schema.md`.
  Corre **antes** de subir el código (CLAUDE.md). No hay nada que correr en las bases de las empresas.
- Sin Composer, PHP 8.3, sin sintaxis de PHP 8.4. Las pruebas son por CLI y no levantan servidor.
- La tabla se lee **aparte y sin dejar escapar ningún error**, nunca dentro de la consulta del login
  ni del token (como `acceso_global`): en un master sin la 028 nadie es miembro.
- fiscalo: `main` local tiene 6 commits de Cobros (Entrega 2, para enero): se trabaja desde
  `origin/main` y nunca se empuja `main` tal cual. API: el árbol principal tiene cambios sin guardar
  del usuario y `master` diverge de origin: se trabaja desde un worktree desechable en `origin/master`.

## Enfoques considerados

| | A: segunda cuenta | B: acotar `acceso_global` | C: tabla `user_tenants` (elegido) |
|---|---|---|---|
| Qué es | Otro usuario en la otra empresa | La marca global + una lista de empresas permitidas | Lista de empresas extra por usuario; reglas de sesión generalizadas |
| Código | Ninguno | Poco | Medio |
| Selector en la web | No (dos logins) | Sí | Sí |
| Cobros de tenants | No | **Sí** (cuelga de la misma marca) | No |
| Bitácora | Normal | **Oculta** sus movimientos | Normal |
| Correo y usuario | Dos (son únicos) | Uno | Uno |

Se elige C. A queda como salida sin código mientras tanto. B es el diff más chico, pero le daría a
un usuario de cliente los poderes de soporte (cobros y bitácora oculta).

## Diseño

### Datos

Tabla master `user_tenants (user_id, tenant_id, created_at)`, `PRIMARY KEY (user_id, tenant_id)`,
FK a `users` (`ON DELETE CASCADE`) y a `tenants`. Guarda solo las empresas **extra**: la de siempre
sigue siendo `users.tenant_id`. Una fila de la propia empresa es inofensiva y se ignora. Sin columna
de rol: el rol es `users.role`.

### Reglas de sesión (`src/AccesoGlobal.php`, `src/Models/authModel.php`)

- `AccesoGlobal::sesionPermitida(...)` suma un parámetro opcional `bool $miembro = false`:
  fuera de su empresa vale con `($accesoGlobal || $miembro)` y la empresa disponible (tipo `app`,
  activa, no solo Express). Dos lecturas nuevas, con el contrato de `leerAcceso` (`true`/`false`, o
  `null` si no se pudo leer, con UNA línea de log por proceso): `esMiembro($master, $userId,
  $tenantId)` y `tieneEmpresasExtra($master, $userId)`.
- `validateToken` (`sesionEnEmpresaPermitida`): un token en la empresa del usuario vale sin
  consultas extra. En otra, vale con acceso global (como hoy) o con fila en `user_tenants`, empresa
  disponible y menos de 12 h sin uso. Si se niega por algo definitivo, el token se **revoca**.
- `iniciarSesionPorId` (el canje del botón POS) acepta la empresa de un miembro.
- `GET /api/auth/empresas`: soporte, todas (igual que hoy); miembro, su empresa de siempre + sus extra
  disponibles, con `propia`; cualquier otro, 403 `SIN_ACCESO_GLOBAL` como hoy.
- `POST /api/auth/empresa`: soporte, como hoy; miembro, solo a su empresa de siempre o a una de sus
  extra (404 `EMPRESA_NO_DISPONIBLE` si no está disponible, 403 `SIN_ACCESO_GLOBAL` si no es suya,
  409 `MISMA_EMPRESA` si ya está ahí); cualquier otro, 403 como hoy.
- El login y `/me` de un miembro traen `multiempresa: true` y `empresa {id, nombre, rnc, ambiente,
  propia}`. No traen `acceso_global`. Para los demás la respuesta no cambia.
- `POST /api/auth/signout {todas: true}` cierra todas las sesiones también de un miembro: cada cambio
  dejó viva la anterior.

### Cuenta protegida (`userModel`, `RoleModel`)

Quien pudiera cambiarle la clave, el correo o el rol desde la pantalla Usuarios de una empresa se
quedaría con el acceso a la otra. Para un usuario con empresas extra, igual que para el de soporte:
`PUT /api/users/{id}` solo lo hace el mismo usuario; su rol no cambia desde la app (ni en
`PUT /api/users/{id}` ni en `PUT /api/roles/assign`); `DELETE /api/users/{id}` da 403. Los mensajes
dicen que entra a más de una empresa y que lo cambia soporte. El resto, por SQL.

### Bitácora

`CAMBIO_EMPRESA` en la empresa destino, con el usuario y la sesión nueva, sin nombrar ni numerar la
empresa de origen («Entró a esta empresa desde otra de sus empresas»). **No** se filtra de la bitácora
de las empresas: `AuditLogModel` solo oculta a quien tiene `acceso_global = 1`.

### Web (fiscalo, `origin/main`)

`SessionUser.multiempresa?: boolean`; `puedeCambiarEmpresa(user)` = acceso global **o**
`multiempresa`; `Navbar` y el menú del usuario usan esa función para el selector. Lo exclusivo de
soporte (etiqueta «Soporte», «Cobros de tenants», `soloAccesoGlobal`) sigue colgando de
`acceso_global`. `CambiarEmpresaModal` cambia su subtítulo para un miembro («Cambias de empresa con tu
mismo usuario. Lo que hagas queda en la bitácora de esa empresa.»).

### Dar y quitar el acceso (SQL en el master, lo corro yo)

```sql
-- Dar: una fila por empresa extra (nunca la propia)
INSERT INTO user_tenants (user_id, tenant_id)
SELECT u.id, <empresa_id> FROM users u WHERE u.username = '<usuario>' AND u.tenant_id <> <empresa_id>;

-- Antes de darlo: el rol del usuario TIENE que existir en la empresa extra (si no, queda sin permisos)
SELECT r.id FROM roles r JOIN users u ON u.role = r.name
 WHERE u.username = '<usuario>' AND r.tenant_id = <empresa_id>;

-- Quitar (y cerrar sus sesiones ahí; la siguiente petición ya no vale)
DELETE FROM user_tenants WHERE tenant_id = <empresa_id> AND user_id = (SELECT id FROM users WHERE username = '<usuario>');
UPDATE api_tokens SET is_active = 0 WHERE tenant_id = <empresa_id> AND user_id = (SELECT id FROM users WHERE username = '<usuario>');
```

## Decisiones mías (Edwin, corrígelas)

1. La tabla es `user_tenants` y solo guarda las empresas extra; la de siempre es `users.tenant_id`.
2. Fuera de su empresa, la sesión vence a las **12 h sin uso**, igual que la de soporte.
3. La bitácora de la empresa destino no nombra la empresa de origen (podrían tener dueños distintos).
4. Cerrar sesión cierra **todas** sus sesiones, en todas las empresas.
5. La cuenta queda protegida como la de soporte: clave, correo, rol y borrado, solo por SQL (o el mismo usuario).
6. La empresa de siempre del usuario debe ser completa o `ambas` (una solo Express no deja usar la web).
7. El acceso lo da solo el operador, por SQL; sin pantalla.

## Límites

- No sale en la lista de Usuarios de la empresa extra, y en el POS de esa empresa entra solo si su rol
  incluye el módulo `pos` (no es empleado de ella).
- En el reporte de ventas por usuario de la empresa extra sale como «Usuario #id» (igual que soporte).
- Los equipos de caja (POS) que habilite en la empresa extra no dependen de su acceso: al quitarlo,
  revocarlos con el SQL de `docs/modules/acceso-global.md` cambiando `u.tenant_id` por la empresa.
- Si olvida su clave, la restablece soporte por SQL: ningún administrador de empresa puede.

## Pruebas

- `tools/test_acceso_multiempresa.php` (nueva, en la línea base de suites): reglas puras, `authModel`
  contra un master SQLite (login y `/me` sin cambio para quien no es miembro, token en la empresa extra,
  empresa no permitida, quitar la fila revoca, empresa Express/inactiva, vencimiento, lista, cambio,
  volver a la propia, 409, cierre de todas las sesiones, master sin la tabla), la protección en
  `userModel`/`RoleModel` y lo que se lee en el fuente de los controllers.
- fiscalo: `scripts/test-acceso-global.ts` prueba `puedeCambiarEmpresa` y el subtítulo.
- Sin verificar aquí: pantalla renderizada y flujo con base viva (no se levantan servidores).

## Despliegue

1. **Master 028** (la corro yo; solo toca el master).
2. **API**: la subes tú a cPanel (la lista exacta de archivos va al final del trabajo).
3. **Web**: fiscalo `main` (Vercel). El selector solo aparece si el login trae `multiempresa`, así que
   el orden API/web no rompe nada.
4. **Dar el acceso** por SQL al usuario. Hasta este paso, nada cambia para nadie.
