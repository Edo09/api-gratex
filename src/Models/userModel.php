<?php
require_once(__DIR__ . '/../Database.php');
require_once(__DIR__ . '/../MasterDatabase.php');
require_once(__DIR__ . '/../AccesoGlobal.php');

/**
 * userModel — gestion de usuarios de un tenant (RBAC).
 *
 * En multi-tenant los usuarios viven en el MASTER (gratex_master) y se filtran
 * por tenant_id; en single-tenant viven en la DB del tenant (sin filtro). Mismo
 * patron de conexion que authModel.
 *
 * La CREACION se hace con authModel::registerUser (valida email global / username
 * por tenant + hashea). Este modelo cubre list/get/update/delete.
 */
class userModel
{
    private $conexion;

    public function __construct()
    {
        $this->conexion = self::multiTenant()
            ? MasterDatabase::getInstance()->getConnection()
            : Database::getInstance()->getConnection();
    }

    private static function multiTenant(): bool
    {
        return filter_var(
            getenv('MULTI_TENANT_ENABLED') ?: ($_ENV['MULTI_TENANT_ENABLED'] ?? false),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    private const COLS = 'id, email, username, name, last_name, role, created_at';

    /** Lista los usuarios del tenant (sin password). */
    public function listUsers(?int $tenantId): array
    {
        if (self::multiTenant()) {
            $stmt = $this->conexion->prepare('SELECT ' . self::COLS . ' FROM users WHERE tenant_id = :tid ORDER BY id');
            $stmt->execute([':tid' => (int) $tenantId]);
        } else {
            $stmt = $this->conexion->query('SELECT ' . self::COLS . ' FROM users ORDER BY id');
        }
        return $stmt->fetchAll();
    }

    /** Un usuario del tenant (sin password) o null. */
    public function getUser(?int $tenantId, int $id): ?array
    {
        if (self::multiTenant()) {
            $stmt = $this->conexion->prepare('SELECT ' . self::COLS . ' FROM users WHERE id = :id AND tenant_id = :tid LIMIT 1');
            $stmt->execute([':id' => $id, ':tid' => (int) $tenantId]);
        } else {
            $stmt = $this->conexion->prepare('SELECT ' . self::COLS . ' FROM users WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
        }
        return $stmt->fetch() ?: null;
    }

    /**
     * ¿Es un usuario de soporte (master.users.acceso_global = 1, docs/modules/acceso-global.md)?
     * Entra a TODAS las empresas: quien pudiera cambiarle la clave, el correo o el rol desde
     * la app de su empresa se quedaria con ese acceso. Sin multi-tenant no hay soporte.
     */
    private function esUsuarioSoporte(int $id): bool
    {
        return self::multiTenant() && AccesoGlobal::tieneAcceso($this->conexion, $id);
    }

    /**
     * ¿Entra el usuario a mas de una empresa (tiene filas en master.user_tenants, migracion 028)?
     * Quien pudiera cambiarle la clave, el correo o el rol desde la app de una de sus empresas se
     * quedaria con su acceso a las demas: se protege como la cuenta de soporte, solo que sin los
     * otros poderes de soporte. Sin multi-tenant, o con el master sin la 028, no hay nadie asi.
     */
    private function esUsuarioMultiempresa(int $id): bool
    {
        return self::multiTenant() && AccesoGlobal::tieneEmpresasExtra($this->conexion, $id);
    }

    /**
     * Actualiza campos de un usuario del tenant. Solo campos enviados.
     * $fields: name, last_name, email, username, role, password (cualquier subconjunto).
     * Un usuario de soporte o con varias empresas (user_tenants) solo lo cambia el mismo
     * ($actorId), y nunca su rol: lo demas, por SQL en la master.
     * @param ?int $actorId el usuario que hace el cambio (el de la sesion)
     * @return array ['success', null] | ['error', mensaje] | ['error', mensaje, 403] (usuario de soporte o con varias empresas)
     */
    public function updateUser(?int $tenantId, int $id, array $fields, ?int $actorId = null): array
    {
        $current = $this->getUser($tenantId, $id);
        if (!$current) {
            // Otro administrador lo borro mientras se editaba (o no es de esta empresa).
            return ['error', 'Ese usuario ya no existe. Recarga la lista.'];
        }
        // Soporte o varias empresas: el mensaje depende de cual es (con las dos cosas gana el de soporte).
        $soporte = $this->esUsuarioSoporte($id);
        if ($soporte || $this->esUsuarioMultiempresa($id)) {
            if ($actorId !== $id) {
                return ['error', $soporte ? AccesoGlobal::MSG_USUARIO_SOPORTE : AccesoGlobal::MSG_USUARIO_MULTIEMPRESA, 403];
            }
            if (isset($fields['role']) && trim((string) $fields['role']) !== (string) $current['role']) {
                return ['error', $soporte ? AccesoGlobal::MSG_ROL_SOPORTE : AccesoGlobal::MSG_ROL_MULTIEMPRESA, 403];
            }
        }

        // Unicidad: email y username globales (excluyendo al propio usuario).
        if (isset($fields['email']) && $fields['email'] !== $current['email']) {
            if (!filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
                return ['error', 'El correo no es válido. Revísalo (por ejemplo: nombre@empresa.com).'];
            }
            $chk = $this->conexion->prepare('SELECT id FROM users WHERE email = :e AND id <> :id LIMIT 1');
            $chk->execute([':e' => $fields['email'], ':id' => $id]);
            if ($chk->fetch()) {
                return ['error', 'Ya existe otro usuario con ese correo. Usa otro correo.'];
            }
        }
        if (isset($fields['username']) && $fields['username'] !== $current['username']) {
            $chk = $this->conexion->prepare('SELECT id FROM users WHERE username = :u AND id <> :id LIMIT 1');
            $chk->execute([':u' => $fields['username'], ':id' => $id]);
            if ($chk->fetch()) {
                return ['error', 'Ese nombre de usuario ya está en uso. Elige otro.'];
            }
        }

        $allowed = ['name', 'last_name', 'email', 'username', 'role'];
        $sets = [];
        $params = [':id' => $id];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $fields) && $fields[$col] !== null) {
                $sets[] = "{$col} = :{$col}";
                $params[":{$col}"] = $fields[$col];
            }
        }
        if (isset($fields['password']) && trim((string) $fields['password']) !== '') {
            $sets[] = 'password = :password';
            $params[':password'] = password_hash($fields['password'], PASSWORD_BCRYPT, ['cost' => 10]);
        }
        if (!$sets) {
            return ['success', null];
        }

        try {
            $sql = 'UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = :id';
            $this->conexion->prepare($sql)->execute($params);
            return ['success', null];
        } catch (PDOException $e) {
            error_log('[userModel] updateUser ' . $id . ': ' . $e->getMessage());
            return ['error', 'No se pudieron guardar los cambios del usuario. Inténtalo de nuevo.'];
        }
    }

    /** Borra un usuario del tenant. Un usuario de soporte o con varias empresas no se borra desde la app (403). */
    public function deleteUser(?int $tenantId, int $id): array
    {
        if (!$this->getUser($tenantId, $id)) {
            return ['error', 'Ese usuario ya no existe. Recarga la lista.'];
        }
        if ($this->esUsuarioSoporte($id)) {
            return ['error', AccesoGlobal::MSG_USUARIO_SOPORTE, 403];
        }
        if ($this->esUsuarioMultiempresa($id)) {
            return ['error', AccesoGlobal::MSG_USUARIO_MULTIEMPRESA, 403];
        }
        try {
            $this->conexion->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
            return ['success', null];
        } catch (PDOException $e) {
            error_log('[userModel] deleteUser ' . $id . ': ' . $e->getMessage());
            return ['error', 'No se pudo eliminar el usuario. Inténtalo de nuevo.'];
        }
    }
}
