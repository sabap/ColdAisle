<?php
/**
 * ColdAisle - Request removal of a device from inventory.
 *
 * A role flagged with delete_devices may ask. The request stores a written
 * reason. A different Global Admin approves before the device row is deleted.
 * Decommission / disposal is a separate workflow and is not used here.
 * The audit log is the record that survives the delete.
 */
declare(strict_types=1);

class DeviceDeleteException extends RuntimeException
{
}

class DeviceDeleteService
{
    public const EXPLANATION_MIN = 8;
    public const EXPLANATION_MAX = 2000;

    /** @var array<string,bool> */
    private static array $tables = [];

    /** @var array<string,bool> */
    private static array $columns = [];

    private static bool $ready = false;

    public static function ensureTable(): void
    {
        if (self::$ready) {
            return;
        }
        $exists = Database::fetchValue(
            "SELECT 1 FROM sys.tables WHERE name = ? AND SCHEMA_NAME(schema_id) = 'dbo'",
            ['device_delete_requests']
        );
        if (!$exists) {
            Database::exec(
                "CREATE TABLE device_delete_requests (
                    request_id INT IDENTITY(1,1) PRIMARY KEY,
                    device_id INT NOT NULL,
                    device_label NVARCHAR(200) NOT NULL,
                    device_serial NVARCHAR(100) NULL,
                    device_asset_tag NVARCHAR(100) NULL,
                    cabinet_name NVARCHAR(200) NULL,
                    explanation NVARCHAR(MAX) NOT NULL,
                    status NVARCHAR(20) NOT NULL CONSTRAINT DF_ddr_status DEFAULT 'pending',
                    requested_by INT NOT NULL,
                    requested_by_name NVARCHAR(200) NULL,
                    requested_at DATETIME2 NOT NULL CONSTRAINT DF_ddr_requested DEFAULT SYSUTCDATETIME(),
                    decided_by INT NULL,
                    decided_by_name NVARCHAR(200) NULL,
                    decided_at DATETIME2 NULL,
                    decision_note NVARCHAR(500) NULL,
                    CONSTRAINT CK_ddr_status CHECK (status IN ('pending', 'approved', 'denied', 'cancelled'))
                )"
            );
        }
        $idx = Database::fetchValue(
            "SELECT 1 FROM sys.indexes WHERE name = ? AND object_id = OBJECT_ID(?)",
            ['UX_ddr_one_pending', 'dbo.device_delete_requests']
        );
        if (!$idx) {
            try {
                Database::exec(
                    "CREATE UNIQUE INDEX UX_ddr_one_pending ON device_delete_requests(device_id) WHERE status = 'pending'"
                );
            } catch (Throwable $e) {
                App::log('Device delete pending index skipped: ' . $e->getMessage(), 'warning');
            }
        }
        self::$ready = true;
    }

    public static function canRequest(array $user, ?array $device): bool
    {
        if ($device === null || !AuthManager::can($user, 'delete_devices')) {
            return false;
        }
        return AuthManager::canEditDevice($user, $device);
    }

    public static function canDecide(array $user, array $request): bool
    {
        if (!AuthManager::isGlobalAdmin($user)) {
            return false;
        }
        $uid = (int)($user['user_id'] ?? 0);
        return $uid > 0 && $uid !== (int)($request['requested_by'] ?? 0);
    }

    public static function pendingForDevice(int $deviceId): ?array
    {
        if ($deviceId <= 0) {
            return null;
        }
        self::ensureTable();
        return Database::fetchOne(
            "SELECT * FROM device_delete_requests WHERE device_id = ? AND status = N'pending'",
            [$deviceId]
        );
    }

    /**
     * @return array{ok:bool,message:string,device_id?:int,request_id?:int,removed?:bool}
     */
    public static function request(array $user, int $deviceId, string $explanation): array
    {
        $explanation = trim($explanation);
        $length = function_exists('mb_strlen') ? mb_strlen($explanation) : strlen($explanation);
        if ($length < self::EXPLANATION_MIN || $length > self::EXPLANATION_MAX) {
            return [
                'ok' => false,
                'message' => 'Explain why this device should be deleted. Use at least '
                    . self::EXPLANATION_MIN . ' characters.',
            ];
        }
        if ($deviceId <= 0) {
            return ['ok' => false, 'message' => 'Device not found.'];
        }
        self::ensureTable();
        $device = self::loadDevice($deviceId);
        if (!$device) {
            return ['ok' => false, 'message' => 'Device not found.'];
        }
        if (!self::canRequest($user, $device)) {
            return ['ok' => false, 'message' => 'You do not have permission to request deletion of this device.'];
        }
        if (self::pendingForDevice($deviceId)) {
            return ['ok' => false, 'message' => 'A deletion request is already pending for this device.'];
        }

        $name = self::personName($user);
        $snapshot = self::snapshot($device);
        try {
            $requestId = Database::insert('device_delete_requests', [
                'device_id' => $deviceId,
                'device_label' => $snapshot['label'],
                'device_serial' => $snapshot['serial_no'],
                'device_asset_tag' => $snapshot['asset_tag'],
                'cabinet_name' => $snapshot['cabinet'],
                'explanation' => $explanation,
                'status' => 'pending',
                'requested_by' => (int)$user['user_id'],
                'requested_by_name' => $name !== '' ? $name : null,
            ]);
        } catch (Throwable $e) {
            App::log('Device delete request failed: ' . $e->getMessage(), 'error');
            if (self::pendingForDevice($deviceId)) {
                return ['ok' => false, 'message' => 'A deletion request is already pending for this device.'];
            }
            return ['ok' => false, 'message' => 'The deletion request could not be saved.'];
        }
        if ($requestId <= 0) {
            return ['ok' => false, 'message' => 'The deletion request could not be saved.'];
        }

        AuditService::log(
            (int)$user['user_id'],
            (string)($user['username'] ?? ''),
            'device_delete_request',
            'device',
            $deviceId,
            self::auditDetails($requestId, $snapshot, $explanation, $user, null)
        );

        $notified = 0;
        try {
            $notified = self::notifyGlobalAdmins(
                (int)$user['user_id'],
                'Device deletion needs approval',
                $snapshot['label'] . ' was submitted for deletion. Reason: ' . $explanation,
                $requestId
            );
        } catch (Throwable $e) {
            App::log('Device delete notify failed: ' . $e->getMessage(), 'error');
        }

        $message = $notified > 0
            ? 'Deletion request sent. A different Global Admin has to approve it before this device is removed from inventory.'
            : 'Deletion request recorded. A different Global Admin has to approve it before this device is removed from inventory.';
        return [
            'ok' => true,
            'message' => $message,
            'device_id' => $deviceId,
            'request_id' => $requestId,
        ];
    }

    /**
     * @return array{ok:bool,message:string,device_id?:int,request_id?:int,removed?:bool}
     */
    public static function approve(array $user, int $requestId, string $note = ''): array
    {
        return self::decide($user, $requestId, true, $note);
    }

    /**
     * @return array{ok:bool,message:string,device_id?:int,request_id?:int,removed?:bool}
     */
    public static function deny(array $user, int $requestId, string $note = ''): array
    {
        return self::decide($user, $requestId, false, $note);
    }

    /**
     * @return array{ok:bool,message:string,device_id?:int,request_id?:int,removed?:bool}
     */
    public static function cancel(array $user, int $requestId): array
    {
        self::ensureTable();
        $request = self::find($requestId);
        if (!$request || (string)$request['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'That deletion request is no longer pending.'];
        }
        if ((int)($user['user_id'] ?? 0) !== (int)$request['requested_by']) {
            return ['ok' => false, 'message' => 'Only the person who requested deletion can cancel it.'];
        }
        self::markDecided($requestId, 'cancelled', $user, null);
        $fresh = self::find($requestId);
        if (!$fresh || (string)$fresh['status'] !== 'cancelled') {
            return ['ok' => false, 'message' => 'That deletion request is no longer pending.'];
        }
        $deviceId = (int)$request['device_id'];
        AuditService::log(
            (int)$user['user_id'],
            (string)($user['username'] ?? ''),
            'device_delete_cancelled',
            'device',
            $deviceId,
            self::auditDetails($requestId, self::snapshotFromRequest($request), (string)$request['explanation'], $user, null)
        );
        self::silenceApprovalNotices($requestId);
        return [
            'ok' => true,
            'message' => 'The deletion request was cancelled.',
            'device_id' => $deviceId,
            'request_id' => $requestId,
        ];
    }

    /**
     * @return array{ok:bool,message:string,device_id?:int,request_id?:int,removed?:bool}
     */
    private static function decide(array $user, int $requestId, bool $approve, string $note): array
    {
        self::ensureTable();
        $request = self::find($requestId);
        if (!$request || (string)$request['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'That deletion request is no longer pending.'];
        }
        if (!self::canDecide($user, $request)) {
            return ['ok' => false, 'message' => 'A different Global Admin has to approve this deletion.'];
        }
        $note = trim($note);
        if ($note !== '' && (function_exists('mb_strlen') ? mb_strlen($note) : strlen($note)) > 500) {
            return ['ok' => false, 'message' => 'The decision note must be 500 characters or fewer.'];
        }
        $noteValue = $note !== '' ? $note : null;
        $deviceId = (int)$request['device_id'];
        $snapshot = self::snapshotFromRequest($request);

        if (!$approve) {
            self::markDecided($requestId, 'denied', $user, $noteValue);
            $fresh = self::find($requestId);
            if (!$fresh || (string)$fresh['status'] !== 'denied') {
                return ['ok' => false, 'message' => 'That deletion request is no longer pending.', 'device_id' => $deviceId, 'request_id' => $requestId];
            }
            AuditService::log(
                (int)$user['user_id'],
                (string)($user['username'] ?? ''),
                'device_delete_denied',
                'device',
                $deviceId,
                self::auditDetails($requestId, $snapshot, (string)$request['explanation'], $user, $noteValue)
            );
            self::silenceApprovalNotices($requestId);
            self::notifyUser(
                (int)$request['requested_by'],
                'Device deletion denied',
                $snapshot['label'] . ' was not deleted.'
                    . ($noteValue !== null ? ' Note: ' . $noteValue : ''),
                $requestId
            );
            return [
                'ok' => true,
                'message' => 'The deletion request was denied.',
                'device_id' => $deviceId,
                'request_id' => $requestId,
            ];
        }

        $device = self::loadDevice($deviceId);
        if (!$device) {
            return ['ok' => false, 'message' => 'That device is no longer in inventory.'];
        }

        Database::beginTransaction();
        try {
            self::markDecided($requestId, 'approved', $user, $noteValue);
            $fresh = self::find($requestId);
            if (!$fresh || (string)$fresh['status'] !== 'approved') {
                throw new DeviceDeleteException('That deletion request is no longer pending.');
            }
            $extra = self::purgeDevice($deviceId);
            $details = self::auditDetails($requestId, self::snapshot($device), (string)$request['explanation'], $user, $noteValue);
            foreach ($extra as $key => $value) {
                $details[$key] = $value;
            }
            AuditService::log(
                (int)$user['user_id'],
                (string)($user['username'] ?? ''),
                'device_delete_approved',
                'device',
                $deviceId,
                $details
            );
            AuditService::log(
                (int)$user['user_id'],
                (string)($user['username'] ?? ''),
                'device_delete',
                'device',
                $deviceId,
                $details
            );
            Database::commit();
        } catch (DeviceDeleteException $e) {
            Database::rollBack();
            return ['ok' => false, 'message' => $e->getMessage(), 'device_id' => $deviceId, 'request_id' => $requestId];
        } catch (Throwable $e) {
            Database::rollBack();
            App::log('Device delete failed: ' . $e->getMessage(), 'error');
            return [
                'ok' => false,
                'message' => 'The device could not be deleted. It is still linked to other records.',
                'device_id' => $deviceId,
                'request_id' => $requestId,
            ];
        }

        self::silenceApprovalNotices($requestId);
        try {
            self::notifyUser(
                (int)$request['requested_by'],
                'Device deletion approved',
                $snapshot['label'] . ' was removed from inventory.',
                $requestId
            );
        } catch (Throwable $e) {
            App::log('Device delete notify failed: ' . $e->getMessage(), 'error');
        }
        return [
            'ok' => true,
            'message' => 'The device was deleted from inventory.',
            'device_id' => $deviceId,
            'request_id' => $requestId,
            'removed' => true,
        ];
    }

    /**
     * @param array<string,mixed> $device
     * @return array{label:string,serial_no:?string,asset_tag:?string,cabinet:?string}
     */
    private static function snapshot(array $device): array
    {
        $label = trim((string)($device['label'] ?? ''));
        if ($label === '') {
            $label = 'Device ' . (int)($device['device_id'] ?? 0);
        }
        return [
            'label' => self::clip($label, 200),
            'serial_no' => self::nullableClip($device['serial_no'] ?? null, 100),
            'asset_tag' => self::nullableClip($device['asset_tag'] ?? null, 100),
            'cabinet' => self::nullableClip($device['cabinet_name'] ?? null, 200),
        ];
    }

    /**
     * @param array<string,mixed> $request
     * @return array{label:string,serial_no:?string,asset_tag:?string,cabinet:?string}
     */
    private static function snapshotFromRequest(array $request): array
    {
        return [
            'label' => (string)($request['device_label'] ?? ''),
            'serial_no' => self::nullableClip($request['device_serial'] ?? null, 100),
            'asset_tag' => self::nullableClip($request['device_asset_tag'] ?? null, 100),
            'cabinet' => self::nullableClip($request['cabinet_name'] ?? null, 200),
        ];
    }

    /**
     * @param array{label:string,serial_no:?string,asset_tag:?string,cabinet:?string} $snapshot
     * @return array<string,mixed>
     */
    private static function auditDetails(int $requestId, array $snapshot, string $explanation, array $actor, ?string $note): array
    {
        $details = [
            'request_id' => $requestId,
            'label' => $snapshot['label'],
            'serial_no' => $snapshot['serial_no'],
            'asset_tag' => $snapshot['asset_tag'],
            'cabinet' => $snapshot['cabinet'],
            'explanation' => $explanation,
            'actor_id' => (int)($actor['user_id'] ?? 0),
            'actor_name' => self::personName($actor),
        ];
        if ($note !== null && $note !== '') {
            $details['decision_note'] = $note;
        }
        return $details;
    }

    /** @return array<string,mixed>|null */
    private static function loadDevice(int $deviceId): ?array
    {
        return Database::fetchOne(
            'SELECT d.device_id, d.label, d.serial_no, d.asset_tag, d.department_id, d.cabinet_id,
                    c.name AS cabinet_name
             FROM devices d
             LEFT JOIN cabinets c ON c.cabinet_id = d.cabinet_id
             WHERE d.device_id = ?',
            [$deviceId]
        );
    }

    /** @return array<string,mixed>|null */
    private static function find(int $requestId): ?array
    {
        if ($requestId <= 0) {
            return null;
        }
        return Database::fetchOne(
            'SELECT * FROM device_delete_requests WHERE request_id = ?',
            [$requestId]
        );
    }

    private static function markDecided(int $requestId, string $status, array $user, ?string $note): void
    {
        $name = self::personName($user);
        Database::query(
            "UPDATE device_delete_requests
             SET status = ?, decided_by = ?, decided_by_name = ?, decided_at = SYSUTCDATETIME(), decision_note = ?
             WHERE request_id = ? AND status = N'pending'",
            [$status, (int)($user['user_id'] ?? 0), $name !== '' ? $name : null, $note, $requestId]
        );
    }

    /**
     * Detach rows that would block DELETE FROM devices, then remove the device.
     *
     * @return array<string,mixed>
     */
    private static function purgeDevice(int $deviceId): array
    {
        $extra = [];
        $disposalIds = self::columnIds('disposals', 'disposal_id', 'device_id', $deviceId);
        if ($disposalIds !== []) {
            $extra['disposal_count'] = count($disposalIds);
            $extra['disposal_ids'] = array_slice($disposalIds, 0, 20);
        }
        $workItems = self::columnIds('work_order_items', 'item_id', 'device_id', $deviceId);
        if ($workItems !== []) {
            $extra['work_order_items'] = count($workItems);
        }

        $portIds = self::columnIds('device_ports', 'port_id', 'device_id', $deviceId);
        if ($portIds !== []) {
            self::releaseForeignKeys('device_ports', 'port_id', $portIds);
        }
        self::releaseForeignKeys('devices', 'device_id', [$deviceId]);
        self::forgetLooseLinks($deviceId);

        Database::query('DELETE FROM devices WHERE device_id = ?', [$deviceId]);
        $still = Database::fetchValue('SELECT device_id FROM devices WHERE device_id = ?', [$deviceId]);
        if ($still) {
            throw new DeviceDeleteException('The device could not be deleted. It is still linked to other records.');
        }
        return $extra;
    }

    /**
     * @param list<int> $ids
     */
    private static function releaseForeignKeys(string $parentTable, string $parentColumn, array $ids): void
    {
        $rows = Database::fetchAll(
            "SELECT OBJECT_NAME(fk.parent_object_id) AS child_table,
                    COL_NAME(fc.parent_object_id, fc.parent_column_id) AS child_col,
                    fk.delete_referential_action_desc AS on_delete,
                    c.is_nullable
             FROM sys.foreign_keys fk
             INNER JOIN sys.foreign_key_columns fc ON fc.constraint_object_id = fk.object_id
             INNER JOIN sys.columns c ON c.object_id = fc.parent_object_id AND c.column_id = fc.parent_column_id
             WHERE OBJECT_NAME(fk.referenced_object_id) = ?
               AND COL_NAME(fc.referenced_object_id, fc.referenced_column_id) = ?",
            [$parentTable, $parentColumn]
        );
        foreach ($rows as $row) {
            $action = strtoupper((string)($row['on_delete'] ?? ''));
            if ($action === 'CASCADE') {
                continue;
            }
            $child = (string)($row['child_table'] ?? '');
            $col = (string)($row['child_col'] ?? '');
            if ($child === '' || $child === 'device_delete_requests') {
                continue;
            }
            $nullable = (int)($row['is_nullable'] ?? 0) === 1 || $action === 'SET_NULL';
            if ($nullable && (int)($row['is_nullable'] ?? 0) === 1) {
                self::nullIn($child, $col, $ids);
            } else {
                self::deleteIn($child, $col, $ids);
            }
        }
    }

    private static function forgetLooseLinks(int $deviceId): void
    {
        foreach ([
            ['alert_subscriptions', 'device_id'],
            ['env_sensors', 'device_id'],
            ['firewalls', 'device_id'],
            ['ipam_addresses', 'device_id'],
            ['pdu_breakers', 'connected_device_id'],
        ] as [$table, $column]) {
            if (self::columnExists($table, $column)) {
                Database::query(
                    'UPDATE ' . self::quoteIdent($table) . ' SET ' . self::quoteIdent($column) . ' = NULL WHERE ' . self::quoteIdent($column) . ' = ?',
                    [$deviceId]
                );
            }
        }
        if (self::columnExists('devices', 'parent_device_id')) {
            Database::query('UPDATE devices SET parent_device_id = NULL WHERE parent_device_id = ?', [$deviceId]);
        }
        foreach (['asset_events', 'device_notes', 'device_snmp_readings', 'work_order_items'] as $table) {
            if (self::columnExists($table, 'device_id')) {
                Database::query(
                    'DELETE FROM ' . self::quoteIdent($table) . ' WHERE device_id = ?',
                    [$deviceId]
                );
            }
        }
        if (self::columnExists('device_power_supplies', 'device_id')) {
            $supplyIds = self::columnIds('device_power_supplies', 'power_supply_id', 'device_id', $deviceId);
            if ($supplyIds !== [] && self::columnExists('pdu_outlets', 'device_power_supply_id')) {
                self::nullIn('pdu_outlets', 'device_power_supply_id', $supplyIds);
            }
            Database::query('DELETE FROM device_power_supplies WHERE device_id = ?', [$deviceId]);
        }
        if (self::columnExists('snmp_thresholds', 'entity_id') && self::columnExists('snmp_thresholds', 'entity_type')) {
            Database::query(
                "DELETE FROM snmp_thresholds WHERE entity_type = N'device' AND entity_id = ?",
                [$deviceId]
            );
        }
        if (self::columnExists('snmp_threshold_state', 'entity_id') && self::columnExists('snmp_threshold_state', 'entity_type')) {
            Database::query(
                "DELETE FROM snmp_threshold_state WHERE entity_type = N'device' AND entity_id = ?",
                [$deviceId]
            );
        }
        if (self::columnExists('import_id_map', 'local_id') && self::columnExists('import_id_map', 'entity_type')) {
            Database::query(
                "DELETE FROM import_id_map WHERE entity_type = N'device' AND local_id = ?",
                [$deviceId]
            );
        }
    }

    /**
     * @return list<int>
     */
    private static function columnIds(string $table, string $idColumn, string $matchColumn, int $deviceId): array
    {
        if (!self::columnExists($table, $idColumn) || !self::columnExists($table, $matchColumn)) {
            return [];
        }
        $rows = Database::fetchAll(
            'SELECT ' . self::quoteIdent($idColumn) . ' AS id FROM ' . self::quoteIdent($table)
            . ' WHERE ' . self::quoteIdent($matchColumn) . ' = ?',
            [$deviceId]
        );
        $out = [];
        foreach ($rows as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     */
    private static function nullIn(string $table, string $column, array $ids): void
    {
        self::chunk($ids, function (array $chunk) use ($table, $column): void {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            Database::query(
                'UPDATE ' . self::quoteIdent($table) . ' SET ' . self::quoteIdent($column)
                . ' = NULL WHERE ' . self::quoteIdent($column) . " IN ($ph)",
                $chunk
            );
        });
    }

    /**
     * @param list<int> $ids
     */
    private static function deleteIn(string $table, string $column, array $ids): void
    {
        self::chunk($ids, function (array $chunk) use ($table, $column): void {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            Database::query(
                'DELETE FROM ' . self::quoteIdent($table) . ' WHERE ' . self::quoteIdent($column) . " IN ($ph)",
                $chunk
            );
        });
    }

    /**
     * @param list<int> $ids
     * @param callable(list<int>):void $fn
     */
    private static function chunk(array $ids, callable $fn): void
    {
        $clean = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $clean[$id] = $id;
            }
        }
        foreach (array_chunk(array_values($clean), 400) as $chunk) {
            $fn($chunk);
        }
    }

    private static function silenceApprovalNotices(int $requestId): void
    {
        try {
            Database::query(
                "UPDATE notifications SET is_read = 1
                 WHERE entity_type = N'device_delete_request' AND entity_id = ? AND is_read = 0",
                [$requestId]
            );
        } catch (Throwable $e) {
            App::log('Device delete notice clear failed: ' . $e->getMessage(), 'warning');
        }
    }

    private static function notifyGlobalAdmins(int $exceptUserId, string $title, string $message, int $requestId): int
    {
        $rows = Database::fetchAll(
            "SELECT u.user_id
             FROM users u
             INNER JOIN roles r ON r.role_id = u.role_id
             WHERE u.is_active = 1
               AND u.user_id <> ?
               AND (
                    r.name IN (N'Global Admin', N'Administrator')
                    OR r.permissions LIKE ?
                    OR (r.permissions LIKE ? AND r.permissions LIKE ?)
               )",
            [$exceptUserId, '%"*"%', '%manage_settings%', '%manage_users%']
        );
        $sent = 0;
        $seen = [];
        foreach ($rows as $row) {
            $uid = (int)($row['user_id'] ?? 0);
            if ($uid <= 0 || isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;
            self::notifyUser($uid, $title, $message, $requestId);
            $sent++;
        }
        return $sent;
    }

    private static function notifyUser(int $userId, string $title, string $message, int $requestId): void
    {
        if ($userId <= 0) {
            return;
        }
        Database::insert('notifications', [
            'user_id' => $userId,
            'title' => self::clip($title, 200),
            'message' => $message,
            'category' => 'device_delete',
            'entity_type' => 'device_delete_request',
            'entity_id' => $requestId,
        ]);
    }

    private static function personName(array $user): string
    {
        $name = trim((string)($user['display_name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($user['username'] ?? ''));
        }
        return self::clip($name, 200);
    }

    private static function clip(string $value, int $max): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max);
        }
        return substr($value, 0, $max);
    }

    private static function nullableClip(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string)$value);
        if ($text === '') {
            return null;
        }
        return self::clip($text, $max);
    }

    private static function quoteIdent(string $name): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            throw new DeviceDeleteException('The device could not be deleted. It is still linked to other records.');
        }
        return '[' . $name . ']';
    }

    private static function tableExists(string $table): bool
    {
        if (isset(self::$tables[$table])) {
            return self::$tables[$table];
        }
        $found = Database::fetchValue(
            "SELECT 1 FROM sys.tables WHERE name = ? AND SCHEMA_NAME(schema_id) = 'dbo'",
            [$table]
        );
        return self::$tables[$table] = (bool)$found;
    }

    private static function columnExists(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (isset(self::$columns[$key])) {
            return self::$columns[$key];
        }
        if (!self::tableExists($table)) {
            return self::$columns[$key] = false;
        }
        $found = Database::fetchValue(
            "SELECT 1
             FROM sys.columns c
             INNER JOIN sys.tables t ON t.object_id = c.object_id
             WHERE t.name = ? AND SCHEMA_NAME(t.schema_id) = 'dbo' AND c.name = ?",
            [$table, $column]
        );
        return self::$columns[$key] = (bool)$found;
    }
}
