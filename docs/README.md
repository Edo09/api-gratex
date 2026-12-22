# Documentación — Gratex API

API REST en PHP para facturación electrónica (e-CF) de la DGII (República Dominicana).
Sistema **multi-tenant** en producción; certificación DGII completa. Para el contexto de
asistentes IA ver `CLAUDE.md` en la raíz.

## Por dónde empezar

1. **[setup.md](setup.md)** — levantar el entorno local.
2. **[architecture.md](architecture.md)** — cómo está construido el sistema (multi-tenant,
   ruteo, capa de datos, núcleo e-CF).
3. **[api/facturas.md](api/facturas.md)** — referencia de la API de emisión (el doc más usado).

## Mapa de la documentación

### Raíz
| Doc | Para qué |
|---|---|
| [architecture.md](architecture.md) | Arquitectura: stack, ruteo, multi-tenant (DB-per-tenant), resolvers, núcleo e-CF |
| [setup.md](setup.md) | Entorno de desarrollo local (PHP sin Composer, `.env`, DB, server) |

### `api/` — referencia de endpoints
| Doc | Para qué |
|---|---|
| [api/facturas.md](api/facturas.md) | Emisión e-CF: payloads por tipo (E31–E47), estado DGII, stats, rangos NCF, unidades |
| [api/integracion.md](api/integracion.md) | Modo integración (JSON→XML): contrato de emisión, ACECF, bandejas, webhook — referencia **interna** |
| [api/guia-cliente-integracion.md](api/guia-cliente-integracion.md) | **Entregable al cliente**: guía autocontenida para que su equipo técnico integre (alta, endpoints, tablas DGII, checklist de go-live) |
| [api/integracion-notas-credito-debito.md](api/integracion-notas-credito-debito.md) | **Entregable al cliente** (modo integración): guía rápida para emitir notas de crédito (E34) y de débito (E33) — `informacion_referencia`, `indicador_nota_credito`, ejemplos, errores 502/614 |
| [api/facturas-simples.md](api/facturas-simples.md) | Facturas NO electrónicas (sin e-CF) |
| [api/cotizaciones.md](api/cotizaciones.md) | Cotizaciones: endpoints y los dos formatos (Gratex, Ferretería): cuerpos, totales, numeración y errores 200/404/409/422 |
| [api/conduces.md](api/conduces.md) | Conduces de mercancía (solo Ferretería): endpoints, la fila, número `CON-` que nunca se reusa, eliminar sin borrar, PDF sin precios y errores 401/403/404/422/500 |
| [api/recepcion-aprobacion.md](api/recepcion-aprobacion.md) | e-CF recibidos + aprobación comercial (saliente/entrante); `ecf_recibidos` vs `aprobaciones_comerciales` |
| [api/ncf.md](api/ncf.md) | Endpoint NCF y secuencia legacy `B01` |
| [api/reportes-606-607.md](api/reportes-606-607.md) | Formatos 606 (compras) y 607 (ventas) DGII |
| [api/inventario.md](api/inventario.md) | Inventario (categorías, almacenes) + campos `category_id`/`warehouse_id` de producto, cantidades con decimales, motivos de ajuste y el [control de existencias en las ventas](api/inventario.md#control-de-existencias-en-las-ventas) (`/api/inventario/configuracion`, `422` `STOCK_INSUFICIENTE`) — guía frontend |
| [api/pos.md](api/pos.md) | POS: botón de app.\*, equipos de caja, empleados con PIN y sesiones; encabezados `X-POS-EQUIPO`/`X-POS-SESION` y códigos de error |

### `frontend/` — guías para quien consume la API
| Doc | Para qué |
|---|---|
| [frontend/limites-campos-item-dgii.md](frontend/limites-campos-item-dgii.md) | Límites DGII de los campos de ítem (`nombre_item` 80, `descripcion` 1000) y cómo separarlos |

### `database/`
| Doc | Para qué |
|---|---|
| [database/schema.md](database/schema.md) | Esquema: split master/tenant, todas las tablas, migraciones |

### `modules/`
| Doc | Para qué |
|---|---|
| [modules/gastos.md](modules/gastos.md) | Módulo de gastos (menores + facturas de proveedores), auto-emisión |
| [modules/cobros.md](modules/cobros.md) | Cobros (cuentas por cobrar por cliente): cobro mensual con monto y día propios, pagos parciales o completos (efectivo/transferencia), recurrencia al quedar pagado, estados derivados, dashboard, recordatorios informativos; tablas (migración 038), reglas por defecto, API, permisos y despliegue; y su segundo ámbito, **Cobros de tenants** (la plataforma a sus empresas: `/api/cobros-tenants`, tablas en la master, migración master 021, solo soporte) |
| [modules/cuentas.md](modules/cuentas.md) | Cuentas por cobrar y por pagar: una cuenta por factura o compra a crédito (abonos, vencimiento, estado, antigüedad, saldos iniciales, notas de crédito), API `/api/cuentas-cobrar` y `/api/cuentas-pagar`, condición de pago en Compras; migraciones 046 (tenant) y 029 (master) |
| [modules/branding-plantillas.md](modules/branding-plantillas.md) | Plantillas de Representación Impresa por tenant, branding, logo, diseños a la medida |
| [modules/cotizaciones-formatos.md](modules/cotizaciones-formatos.md) | Formato de cotización por tenant (`tenants.cotizacion_formato`): cómo se elige, contrato, Ferretería (totales, numeración, PDF, conduces) y cómo agregar un formato para un tenant nuevo |
| [modules/representacion-impresa-pos.md](modules/representacion-impresa-pos.md) | Tirilla POS de 80, 76 o 72 mm: `?formato=pos` / `pos76` / `pos72`, alto variable, contenido compartido con la hoja carta |
| [modules/reporte-ventas.md](modules/reporte-ventas.md) | Reporte de ventas de gestión: `/api/reportes/ventas`, detalle y agrupaciones por cliente, forma de pago, usuario, vendedor, caja, tipo de comprobante, día, mes, hora, producto y categoría (estas dos por línea, con sus filas de cuadre); filtros por cliente, vendedor, forma de pago, tipo y caja; totales con devoluciones y descuentos; PDF y Excel; rendimiento (índice 043) y despliegue |
| [modules/roles-permisos.md](modules/roles-permisos.md) | RBAC: roles per-tenant, permisos, gate central, `/api/roles` |
| [modules/acceso-global.md](modules/acceso-global.md) | Usuario de soporte que entra a todas las empresas (`users.acceso_global`, master 019) y usuario de un cliente con varias empresas (`user_tenants`, master 028): `/api/auth/empresas`, `/api/auth/empresa`, bitácora, cómo dar y quitar el acceso |
| [modules/inventario.md](modules/inventario.md) | Inventario: categorías y almacenes, integración con productos, ventas y compras que mueven existencia (ajustes, kardex, valor de inventario) y el [interruptor «Bloquear ventas sin existencia»](modules/inventario.md#control-de-existencias-en-las-ventas): cómo funciona, encender, apagar y límites |
| [modules/auditoria.md](modules/auditoria.md) | Bitácora de auditoría (`audit_logs`): quién hizo qué y cuándo, `AuditLogger`, `GET /api/audit-logs` |
| [modules/emisor.md](modules/emisor.md) | Datos de la empresa (`emisor_config`): `GET /api/emisor` y `PUT /api/emisor` (el administrador edita todo menos RNC y razón social), reglas del XSD, permisos, bitácora y pruebas |

### `business-rules/`
| Doc | Para qué |
|---|---|
| [business-rules/representacion-impresa.md](business-rules/representacion-impresa.md) | Norma DGII de Representación Impresa (qué debe contener el documento) |

### `specs/` — especificaciones de lo que se está construyendo
| Doc | Para qué |
|---|---|
| [specs/pos.md](specs/pos.md) | POS en `pos.fiscalpoint.com.do`: requisitos con criterios de aceptación, registro de decisiones, diseño técnico, fase 0 y plan hasta el piloto (2026-11-05) |
| [specs/reporte-ventas-ampliado.md](specs/reporte-ventas-ampliado.md) | Reporte de ventas ampliado (aprobada 2026-12-08): vistas por vendedor, caja, tipo, día, mes y hora (entrega 1) y por producto y categoría (entrega 2), cinco filtros, devoluciones y descuentos, rendimiento (migración 043), alternativas y decisiones |
| [specs/compras-gastos-pagina.md](specs/compras-gastos-pagina.md) | Registrar gastos y compras en una página (ya no un modal), «solo el total» para un E31 recibido y envío diferido a la DGII (interruptor «Emitir a la DGII» + botón verde «Enviar a la DGII»; aprobada 2026-12-12): alternativas y decisiones |

### `integrations/`
| Doc | Para qué |
|---|---|
| [integrations/dgii-ecf.md](integrations/dgii-ecf.md) | Integración DGII: flujos entrante/saliente, ARECF, auth, bugs resueltos |
| [integrations/multi-tenant-onboarding.md](integrations/multi-tenant-onboarding.md) | Alta de tenants (app/integración), demo, certificación, rutas públicas admin |
| [integrations/alta-tenant-runbook.md](integrations/alta-tenant-runbook.md) | Runbook paso a paso para dar de alta un tenant app: orden de ejecución, verificaciones y troubleshooting |
| [integrations/cert-integracion-runbook.md](integrations/cert-integracion-runbook.md) | Runbook paso a paso para certificar un tenant integración: alta, fases por API con los runners, RI y promoción |
| [integrations/integracion-request-log.md](integrations/integracion-request-log.md) | Bitácora de peticiones de integración (master 018): qué manda cada cliente, qué se le contesta, consultas para ver un error rápido, y el caso del 401 de la consulta RFCE en certecf |
| [integrations/express-release-checklist.md](integrations/express-release-checklist.md) | Checklist de despliegue de Fiscalpoint Express (la API): pruebas en verde, migración master 015, subida del API y las reglas de reversa |
| [integrations/ia-proveedores.md](integrations/ia-proveedores.md) | Lectura de facturas y tickets por foto con IA, para compras y gastos: una cadena de proveedores (Anthropic, OpenAI, Gemini u otro compatible con OpenAI), sus llaves, tope mensual por empresa, piloto, cómo medir un proveedor antes de ponerlo, costo, privacidad por proveedor y despliegue |

### Otros archivos de `docs/`
| Archivo | Para qué |
|---|---|
| `Gratex_API.postman_collection.json` | Colección Postman del API (importar en Postman/Insomnia) |
| `proposals/` | Material comercial (propuestas FiscalPoint en HTML/PDF + assets). No es documentación técnica |

## Documentación co-localizada (junto al código)

- [../db/migrations/README.md](../db/migrations/README.md) — reglas de migraciones tenant/master.
- [../pasos_certificacion_dgii/README.md](../pasos_certificacion_dgii/README.md) — runners de las fases de certificación DGII.
