# Gratex API — Context for AI Assistants

## Project

PHP REST API for electronic invoicing (e-CF) in the Dominican Republic.
Stack: PHP 8.3 in production (local dev may run newer: no 8.4+ syntax), MySQL, Apache. No Composer. Single entry point `index.php` → `src/Router.php`.

## Status

**DGII e-CF certification complete** (2026-06-01) — Gratex live in `ecf` production.
**Multi-tenant (DB-per-tenant) live in production** since 2026-06-08 — Gratex is tenant #1;
new tenants onboard as `app` (own DB) or `integracion` (JSON→XML, no DB). Gated by
`MULTI_TENANT_ENABLED`.

Shipped modules beyond core emission: gastos, reportes 606/607, products, proveedores,
unidades-medida, branding/plantillas PDF, integración, roles/permisos (RBAC, gated by
`PERMISSIONS_ENFORCE`; see `docs/modules/roles-permisos.md`).

**Docs:** start at `docs/README.md`. Architecture: `docs/architecture.md`. DGII flows:
`docs/integrations/dgii-ecf.md`. Multi-tenant onboarding: `docs/integrations/multi-tenant-onboarding.md`.

## Critical facts

- `DGII_ECF_ENVIRONMENT=ecf` on server → filters certecf test data from all list/stats endpoints
- NCF sequences are per-ambiente (migration `tools/migration_ncf_ambiente.sql` already run on server)
- DB: `smhynzte_new_gratexdb` on server
- Server path: `/home1/smhynzte/public_html/api/`
- PHP error log: `/home1/smhynzte/public_html/api/error_log`
- cPanel account migrated `mtldtmte` → `smhynzte` (2026-08). Anything still naming
  `mtldtmte_*` is pre-migration. After such a move `tenants.db_*` keeps pointing at the old
  server (login works via master, business endpoints fail) — fix with `tools/update_tenant_db.php`
- **Tenant migrations go first.** Every `db/migrations` file a change depends on must run in
  **every** tenant DB before the code that needs it is deployed. Check each DB with
  `tools/verificar_migraciones_tenant.sql` (its `base` column must show that tenant's DB; the DB list
  comes from `tools/verificar_migraciones_master.sql`). 027 (`uk_e_ncf_amb`), 028
  (`estado_dgii` VARCHAR(40)) and 030 (`facturas.pos_idempotency_key` and the other POS columns: the
  confirm and incierto UPDATEs of every e-CF name them) are the release gate of the e-CF write-ahead: all three
  must say `APLICADA` in **every** tenant DB, whether it uses the POS or not.
- **Integration client errors:** every `/api/integracion/*` request and its response is in
  master `integracion_request_log` (master migration 018, `src/IntegracionRequestLog.php`,
  `docs/integrations/integracion-request-log.md`): query it before asking for logs. In `certecf`
  the DGII rejects its own token on `fc.dgii.gov.do/certecf/consultarfce` (401 "The signature is
  invalid"); RFCE status there only comes from the RecepcionFC response saved at emission. Never
  trust the public timbre page (`ConsultaTimbreFC`) in `certecf`: it says "Aceptado" even for
  RFCE the DGII rejected for certification reasons (145 "fase válida", "postulación activa").
- **App clock = DR time** (`src/ZonaHoraria.php`, Nov 2026). The host runs US Central time with
  daylight saving; loading the file sets PHP to `America/Santo_Domingo`, and `Database` /
  `MasterDatabase` set each MySQL session to `-04:00`. Change both or neither:
  `auth_tokens_emitidos.expira_at` is written by PHP and checked against MySQL `NOW()`. Rows written
  before the change are in host time (1 h behind DR during US daylight saving, 2 h outside it).
- **Outgoing DGII token is reused** (Nov 2026): `DgiiAuthService::autenticar()` keeps the DGII login token
  in master `dgii_token_cache` (migration 024, encrypted with `MASTER_ENCRYPTION_KEY`) for up to 30 min instead of
  one login per emission, and retries each login call up to 3 times. A 401/403 on a stored token drops it
  (`DGII_TOKEN_CACHE_RECHAZADO` in `audit_logs`). When a tenant "can't emit", look at `audit_logs`
  (`module = 'dgii-auth'`) and probe `ecf.dgii.gov.do/<ecf|testecf|certecf>/autenticacion/api/autenticacion/semilla`
  before touching code: the DGII's production login flaps (2026-11-28). `DGII_TOKEN_CACHE=false` turns the reuse
  off. See `docs/integrations/dgii-ecf.md`.

## Key architecture

- All `/api/*` → `index.php` → `src/Router.php` (uses `strpos` on FIRST `/api/` occurrence — important for DGII double-`/api/` callback URLs)
- Auth: `X-API-KEY` header for our own clients; Bearer token (from DGII auth flow) for DGII incoming calls
- e-CF emission: `src/Utils/FacturacionElectronica/ECFEmissionService.php`
- Incoming e-CF: `src/Controllers/ecfRecepcionController.php` + `ecfAprobacionComercialController.php` + `ecfAutenticacionController.php`

## DO NOT

- Do not let carriage returns (`\r` → `&#13;`) reach e-CF XML text nodes — DGII's validator
  drops them when re-serializing and rejects with "La firma del XML no es válida" even though
  the signature is valid. Builders normalize `\r` → `\n` in their `el()` helpers, and
  `DgiiReceptionService::assertSinCarriageReturn()` blocks any signed XML that slips through.
- Do not use `<If>` directive in `.htaccess` — server does not support it (breaks all routes)
- Do not wrap DGII auth token response in `{"status":true,"data":{...}}` — must be flat `{"token":"...","expira":"...","expedido":"..."}`
- Do not use `end(explode('/api/', $endpoint))` for routing — DGII URLs have two `/api/` segments
