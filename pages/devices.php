<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/App.php';
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/power_helpers.php';
require_once dirname(__DIR__) . '/src/Services/SnmpDiscover.php';
App::boot();
$user = App::requirePermission('view_devices');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$action = $_GET['action'] ?? '';

$deviceTypes = [
    'server' => 'Server',
    'pdu' => 'PDU',
    'router' => 'Router',
    'network_switch' => 'Network Switch',
    'patch_panel' => 'Patch panel',
    'storage_array' => 'Storage array',
    'storage_switch' => 'Storage switch',
    'kvm' => 'KVM',
    'monitor' => 'Monitor',
    'nvr' => 'NVR',
    'chassis' => 'Chassis',
    'ups' => 'UPS',
    'firewall' => 'Firewall',
    'env_monitor' => 'Environmental monitor',
    'env_module' => 'Env expansion module',
    'other' => 'Other',
];

$deviceStatuses = [
    'production' => 'Production',
    'testing' => 'Testing',
    'development' => 'Development',
    'reserved' => 'Reserved',
    'spare' => 'Spare',
    'decommissioning' => 'Decommissioning',
    'disposed' => 'Disposed',
];

$cabinets = Database::fetchAll(
    'SELECT c.cabinet_id, c.name, c.u_height, c.row_id,
            r.name AS room_name, r.room_id,
            dc.name AS dc_name, dc.datacenter_id,
            cr.name AS row_name,
            z.name AS zone_name, z.zone_id
     FROM cabinets c
     INNER JOIN rooms r ON r.room_id = c.room_id
     INNER JOIN datacenters dc ON dc.datacenter_id = r.datacenter_id
     LEFT JOIN cabinet_rows cr ON cr.row_id = c.row_id
     LEFT JOIN power_zones z ON z.zone_id = cr.zone_id
     WHERE c.is_active = 1
     ORDER BY dc.name, c.name'
);

$departments = Database::fetchAll(
    'SELECT department_id, name FROM departments WHERE is_active = 1 ORDER BY name'
);

// Contacts for primary-contact dropdown (also merged with users per department)
$contacts = [];
try {
    $contacts = Database::fetchAll(
        'SELECT contact_id, department_id, first_name, last_name, email
         FROM contacts WHERE is_active = 1
         ORDER BY last_name, first_name'
    );
} catch (Throwable $e) {
    $contacts = [];
}
// Active users — used as contact candidates when a department is selected
$usersAsContacts = [];
try {
    $usersAsContacts = Database::fetchAll(
        "SELECT user_id, department_id, display_name, username, email
         FROM users WHERE is_active = 1
         ORDER BY display_name, username"
    );
} catch (Throwable $e) {
    $usersAsContacts = [];
}

// Parent device candidates (chassis etc.)
$parentDevices = Database::fetchAll(
    "SELECT device_id, label, device_type FROM devices
     WHERE is_active = 1 AND device_type IN ('chassis','server','other')
     ORDER BY label"
);

// Templates (table may be empty) — include fields for auto-fill
$templates = [];
try {
    $templates = Database::fetchAll(
        'SELECT t.template_id, t.model, t.device_type, t.manufacturer_id, t.u_height,
                t.weight_kg, t.watts, t.num_power_ports, t.num_data_ports, t.snmp_template,
                t.power_supplies_json, m.name AS manufacturer_name
         FROM device_templates t
         LEFT JOIN manufacturers m ON m.manufacturer_id = t.manufacturer_id
         WHERE t.is_active = 1
         ORDER BY m.name, t.model'
    );
} catch (Throwable $e) {
    try {
        $templates = Database::fetchAll(
            'SELECT t.template_id, t.model, t.device_type, t.manufacturer_id, t.u_height,
                    t.weight_kg, t.watts, t.num_power_ports, t.num_data_ports, t.snmp_template,
                    m.name AS manufacturer_name
             FROM device_templates t
             LEFT JOIN manufacturers m ON m.manufacturer_id = t.manufacturer_id
             WHERE t.is_active = 1
             ORDER BY m.name, t.model'
        );
    } catch (Throwable $e2) {
        $templates = [];
    }
}

function device_empty_to_null($v)
{
    if ($v === null) {
        return null;
    }
    if (is_string($v) && trim($v) === '') {
        return null;
    }
    return $v;
}

// ---- Save device ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_device') {
    if (!App::verifyCsrf($_POST['_csrf'] ?? '')) {
        App::flash('error', 'Session expired or invalid form token. Please try Save again.');
        $redirId = (int)($_POST['device_id'] ?? 0);
        App::redirect($redirId > 0 ? 'pages/devices.php?id=' . $redirId . '&action=edit' : 'pages/devices.php?action=new');
    }
    $existingForAuth = null;
    if (!empty($_POST['device_id'])) {
        $existingForAuth = Database::fetchOne(
            'SELECT device_id, department_id, label FROM devices WHERE device_id = ?',
            [(int)$_POST['device_id']]
        );
        if (!$existingForAuth) {
            App::flash('error', 'Device not found.');
            App::redirect('pages/devices.php');
        }
        if (!AuthManager::canEditDevice($user, $existingForAuth)) {
            App::flash('error', 'You do not have permission to edit this device (department ownership).');
            App::redirect('pages/devices.php?id=' . (int)$_POST['device_id']);
        }
    } elseif (!AuthManager::canEditDevice($user, null)) {
        App::flash('error', 'You do not have permission to create devices.');
        App::redirect('pages/devices.php');
    }

    $mount = strtolower((string)($_POST['mount_side'] ?? 'front'));
    $backSide = ($mount === 'rear' || $mount === 'back') ? 1 : 0;

    $data = [
        'label' => trim((string)($_POST['label'] ?? '')),
        'cabinet_id' => $_POST['cabinet_id'] !== '' ? (int)$_POST['cabinet_id'] : null,
        'position_u' => $_POST['position_u'] !== '' ? (int)$_POST['position_u'] : null,
        'u_height' => max(1, (int)($_POST['u_height'] ?? 1)),
        'half_depth' => !empty($_POST['half_depth']) ? 1 : 0,
        'back_side' => $backSide,
        'weight_kg' => $_POST['weight_kg'] !== '' ? (float)$_POST['weight_kg'] : null,
        'num_data_ports' => $_POST['num_data_ports'] !== '' ? (int)$_POST['num_data_ports'] : null,
        // num_power_ports retired — power is modeled via device_power_supplies
        'template_id' => $_POST['template_id'] !== '' ? (int)$_POST['template_id'] : null,
        'parent_device_id' => $_POST['parent_device_id'] !== '' ? (int)$_POST['parent_device_id'] : null,
        'manufacture_date' => device_empty_to_null($_POST['manufacture_date'] ?? null),
        'model' => device_empty_to_null($_POST['model'] ?? null),
        'manufacturer' => device_empty_to_null($_POST['manufacturer'] ?? null),
        'device_type' => $_POST['device_type'] ?? 'server',
        'asset_tag' => device_empty_to_null($_POST['asset_tag'] ?? null),
        'primary_ip' => device_empty_to_null($_POST['primary_ip'] ?? null),
        'serial_no' => device_empty_to_null($_POST['serial_no'] ?? null),
        'install_date' => device_empty_to_null($_POST['install_date'] ?? null),
        'warranty_provider' => device_empty_to_null($_POST['warranty_provider'] ?? null),
        'warranty_end' => device_empty_to_null($_POST['warranty_end'] ?? null),
        'po_number' => device_empty_to_null($_POST['po_number'] ?? null),
        'purchase_date' => device_empty_to_null($_POST['purchase_date'] ?? null),
        'purchase_cost' => ($_POST['purchase_cost'] ?? '') !== '' ? (float)$_POST['purchase_cost'] : null,
        'purchase_vendor' => device_empty_to_null($_POST['purchase_vendor'] ?? null),
        'rma_number' => device_empty_to_null($_POST['rma_number'] ?? null),
        'rma_status' => device_empty_to_null($_POST['rma_status'] ?? null),
        'rma_notes' => device_empty_to_null($_POST['rma_notes'] ?? null),
        'department_id' => $_POST['department_id'] !== '' ? (int)$_POST['department_id'] : null,
        'nominal_watts' => $_POST['nominal_watts'] !== '' ? (float)$_POST['nominal_watts'] : null,
        'status' => $_POST['status'] ?? 'production',
        'owner_contact_id' => null,
        'tags' => device_empty_to_null($_POST['tags'] ?? null),
        'snmp_version' => device_empty_to_null($_POST['snmp_version'] ?? null),
        'snmp_community' => device_empty_to_null($_POST['snmp_community'] ?? null),
        'snmp_fail_count' => (isset($_POST['snmp_fail_count']) && $_POST['snmp_fail_count'] !== '')
            ? (int)$_POST['snmp_fail_count'] : 0,
        'snmp_v3_profile_id' => !empty($_POST['snmp_v3_profile_id']) ? (int)$_POST['snmp_v3_profile_id'] : null,
        'snmp_v3_user' => device_empty_to_null($_POST['snmp_v3_user'] ?? null),
        'snmp_v3_sec_level' => device_empty_to_null($_POST['snmp_v3_sec_level'] ?? null),
        'snmp_v3_auth_proto' => device_empty_to_null($_POST['snmp_v3_auth_proto'] ?? null),
        'snmp_v3_auth_pass' => device_empty_to_null($_POST['snmp_v3_auth_pass'] ?? null),
        'snmp_v3_priv_proto' => device_empty_to_null($_POST['snmp_v3_priv_proto'] ?? null),
        'snmp_v3_priv_pass' => device_empty_to_null($_POST['snmp_v3_priv_pass'] ?? null),
        'snmp_v3_context' => device_empty_to_null($_POST['snmp_v3_context'] ?? null),
        'snmp_engine_id' => class_exists('SnmpDiscover')
            ? SnmpDiscover::engineIdFromPost($_POST['snmp_engine_id'] ?? null)
            : device_empty_to_null($_POST['snmp_engine_id'] ?? null),
        'hostname' => device_empty_to_null($_POST['hostname'] ?? null),
        'mgmt_ip' => device_empty_to_null($_POST['mgmt_ip'] ?? null),
        'idrac_host' => device_empty_to_null($_POST['idrac_host'] ?? null),
    ];

    // Prevent self-parent
    if (!empty($_POST['device_id']) && (int)$data['parent_device_id'] === (int)$_POST['device_id']) {
        $data['parent_device_id'] = null;
    }

    // Normalize version early (posted value wins over any lingering v3 profile)
    $snmpVerPosted = strtolower(trim((string)($data['snmp_version'] ?? '')));
    if ($snmpVerPosted === 'v1') {
        $snmpVerPosted = '1';
        $data['snmp_version'] = '1';
    }
    if ($snmpVerPosted === 'v2c' || $snmpVerPosted === '2') {
        $snmpVerPosted = '2c';
        $data['snmp_version'] = '2c';
    }
    if ($snmpVerPosted === 'v3' || $snmpVerPosted === '3.0') {
        $snmpVerPosted = '3';
        $data['snmp_version'] = '3';
    }
    // Profile / v3 user posted without version → treat as SNMPv3 (broken edit UI used to post version blank)
    if ($snmpVerPosted === ''
        && (!empty($data['snmp_v3_profile_id']) || !empty($data['snmp_v3_user']) || !empty($data['snmp_v3_sec_level']))
    ) {
        $snmpVerPosted = '3';
        $data['snmp_version'] = '3';
    }
    $wantsV3 = ($snmpVerPosted === '3');

    // Switching to v1/v2c/disabled: drop profile so it cannot force version back to 3 on save
    if (!$wantsV3) {
        $data['snmp_v3_profile_id'] = null;
    }

    // If model/manufacturer left blank but a device template is linked, copy from template
    // (properties page already shows template model; Discover needs these on the device row)
    if ((!empty($data['template_id'])) && (empty($data['model']) || empty($data['manufacturer']))) {
        try {
            $tplId = (int)$data['template_id'];
            $tplRow = Database::fetchOne(
                'SELECT t.model, m.name AS manufacturer_name
                 FROM device_templates t
                 LEFT JOIN manufacturers m ON m.manufacturer_id = t.manufacturer_id
                 WHERE t.template_id = ?',
                [$tplId]
            );
            if ($tplRow) {
                if (empty($data['model']) && trim((string)($tplRow['model'] ?? '')) !== '') {
                    $data['model'] = trim((string)$tplRow['model']);
                }
                if (empty($data['manufacturer']) && trim((string)($tplRow['manufacturer_name'] ?? '')) !== '') {
                    $data['manufacturer'] = trim((string)$tplRow['manufacturer_name']);
                }
            }
        } catch (Throwable $e) {
            // ignore
        }
    }

    // Apply SNMPv3 credential profile only when version is explicitly SNMPv3
    $appliedSnmpProfile = false;
    if ($wantsV3 && !empty($data['snmp_v3_profile_id'])) {
        try {
            $prof = Database::fetchOne(
                'SELECT * FROM snmp_v3_profiles WHERE profile_id = ? AND is_active = 1',
                [(int)$data['snmp_v3_profile_id']]
            );
            if ($prof) {
                $data['snmp_version'] = '3';
                $secName = trim((string)($prof['security_name'] ?? ''));
                if ($secName !== '') {
                    $data['snmp_v3_user'] = $secName;
                }
                $lvl = trim((string)($prof['security_level'] ?? ''));
                if ($lvl !== '') {
                    $data['snmp_v3_sec_level'] = $lvl;
                }
                $authProto = strtoupper(trim((string)($prof['auth_protocol'] ?? '')));
                if ($authProto !== '') {
                    $data['snmp_v3_auth_proto'] = $authProto;
                }
                $privProto = strtoupper(trim((string)($prof['priv_protocol'] ?? '')));
                if ($privProto !== '') {
                    $data['snmp_v3_priv_proto'] = $privProto;
                }
                // Context may intentionally be blank on the profile
                if (array_key_exists('context_name', $prof)) {
                    $ctx = $prof['context_name'];
                    $data['snmp_v3_context'] = ($ctx === null || trim((string)$ctx) === '')
                        ? null
                        : trim((string)$ctx);
                }
                if (!empty($prof['auth_passphrase'])) {
                    $data['snmp_v3_auth_pass'] = $prof['auth_passphrase']; // already sealed
                }
                if (!empty($prof['priv_passphrase'])) {
                    $data['snmp_v3_priv_pass'] = $prof['priv_passphrase'];
                }
                $appliedSnmpProfile = true;
            } else {
                App::log(
                    'Device save: snmp_v3_profile_id=' . (int)$data['snmp_v3_profile_id']
                    . ' not found or inactive; SNMPv3 fields left as posted',
                    'warning'
                );
            }
        } catch (Throwable $e) {
            App::log('Device save SNMPv3 profile apply failed: ' . $e->getMessage(), 'error');
        }
    }

    // Normalize free-typed / profile-copied protocol names for stable select matching
    if (!empty($data['snmp_v3_auth_proto'])) {
        $data['snmp_v3_auth_proto'] = strtoupper((string)$data['snmp_v3_auth_proto']);
    }
    if (!empty($data['snmp_v3_priv_proto'])) {
        $data['snmp_v3_priv_proto'] = strtoupper((string)$data['snmp_v3_priv_proto']);
    }
    // Only auto-promote to v3 when version was left blank (not when user chose 1/2c)
    if ($snmpVerPosted === ''
        && (!empty($data['snmp_v3_user']) || !empty($data['snmp_v3_profile_id']) || !empty($data['snmp_v3_sec_level']))
    ) {
        $data['snmp_version'] = '3';
    }

    // On edit: blank secret fields mean "keep existing" (unless a profile just supplied them)
    if (!empty($_POST['device_id'])) {
        $prevDev = Database::fetchOne(
            'SELECT snmp_community, snmp_v3_auth_pass, snmp_v3_priv_pass FROM devices WHERE device_id = ?',
            [(int)$_POST['device_id']]
        );
        if ($prevDev) {
            if (($data['snmp_community'] === null || $data['snmp_community'] === '')
                && !empty($prevDev['snmp_community'])) {
                $data['snmp_community'] = $prevDev['snmp_community'];
            }
            if (!$appliedSnmpProfile
                && ($data['snmp_v3_auth_pass'] === null || $data['snmp_v3_auth_pass'] === '')
                && !empty($prevDev['snmp_v3_auth_pass'])) {
                $data['snmp_v3_auth_pass'] = $prevDev['snmp_v3_auth_pass'];
            }
            if (!$appliedSnmpProfile
                && ($data['snmp_v3_priv_pass'] === null || $data['snmp_v3_priv_pass'] === '')
                && !empty($prevDev['snmp_v3_priv_pass'])) {
                $data['snmp_v3_priv_pass'] = $prevDev['snmp_v3_priv_pass'];
            }
        }
    }

    // Seal SNMP secrets at rest (already-encrypted profile/device values unchanged)
    $data = Crypto::sealFields($data, ['snmp_community', 'snmp_v3_auth_pass', 'snmp_v3_priv_pass']);

    // A Firewall device omits these inputs. Keep the row that is already stored.
    if (!empty($_POST['device_id']) && !isset($_POST['snmp_form'])) {
        $prevSnmp = Database::fetchOne(
            'SELECT snmp_version, snmp_community, snmp_fail_count, snmp_v3_profile_id, snmp_v3_user,
                    snmp_v3_sec_level, snmp_v3_auth_proto, snmp_v3_auth_pass, snmp_v3_priv_proto,
                    snmp_v3_priv_pass, snmp_v3_context, snmp_engine_id
             FROM devices WHERE device_id = ?',
            [(int)$_POST['device_id']]
        );
        if ($prevSnmp) {
            foreach ([
                'snmp_version', 'snmp_community', 'snmp_fail_count', 'snmp_v3_profile_id', 'snmp_v3_user',
                'snmp_v3_sec_level', 'snmp_v3_auth_proto', 'snmp_v3_auth_pass', 'snmp_v3_priv_proto',
                'snmp_v3_priv_pass', 'snmp_v3_context', 'snmp_engine_id',
            ] as $snmpCol) {
                $data[$snmpCol] = $prevSnmp[$snmpCol];
            }
        }
    }

    // Resolve primary contact: plain contact_id, or "user:123" → ensure contacts row
    $contactRaw = trim((string)($_POST['owner_contact_id'] ?? ''));
    if ($contactRaw !== '') {
        if (preg_match('/^user:(\d+)$/', $contactRaw, $m)) {
            $uidContact = (int)$m[1];
            $uRow = Database::fetchOne(
                'SELECT user_id, display_name, username, email, department_id FROM users WHERE user_id = ? AND is_active = 1',
                [$uidContact]
            );
            if ($uRow) {
                $email = trim((string)($uRow['email'] ?? ''));
                $existingCt = null;
                if ($email !== '') {
                    $existingCt = Database::fetchOne(
                        'SELECT contact_id FROM contacts WHERE LOWER(email) = LOWER(?) AND is_active = 1',
                        [$email]
                    );
                }
                if ($existingCt) {
                    $data['owner_contact_id'] = (int)$existingCt['contact_id'];
                } else {
                    $name = trim((string)($uRow['display_name'] ?? ''));
                    if ($name === '') {
                        $name = (string)($uRow['username'] ?? 'User');
                    }
                    $parts = preg_split('/\s+/', $name, 2);
                    $first = $parts[0] ?? 'User';
                    $last = $parts[1] ?? ($uRow['username'] ?? '');
                    $newCid = Database::insert('contacts', [
                        'department_id' => !empty($uRow['department_id']) ? (int)$uRow['department_id'] : ($data['department_id'] ?? null),
                        'first_name' => $first,
                        'last_name' => $last !== '' ? $last : '—',
                        'email' => $email !== '' ? $email : null,
                        'title' => 'User account',
                        'is_active' => 1,
                    ]);
                    if (!$newCid && $email !== '') {
                        $found = Database::fetchOne(
                            'SELECT TOP 1 contact_id FROM contacts WHERE LOWER(email) = LOWER(?) ORDER BY contact_id DESC',
                            [$email]
                        );
                        $newCid = $found ? (int)$found['contact_id'] : 0;
                    }
                    $data['owner_contact_id'] = $newCid ?: null;
                }
            }
        } else {
            $data['owner_contact_id'] = (int)$contactRaw ?: null;
        }
    }

    // Department-scoped users cannot reassign devices out of their department
    if (!AuthManager::isAdmin($user) && !empty($user['department_id'])) {
        $userDept = (int)$user['department_id'];
        if ($data['department_id'] === null) {
            $data['department_id'] = $userDept;
        } elseif ((int)$data['department_id'] !== $userDept) {
            App::flash('error', 'You can only assign devices to your own department.');
            $redir = !empty($_POST['device_id'])
                ? 'pages/devices.php?id=' . (int)$_POST['device_id'] . '&action=edit'
                : 'pages/devices.php?action=new';
            App::redirect($redir);
        }
    }

    try {
        if ($data['label'] === '') {
            throw new RuntimeException('Device Name is required.');
        }
        if (!isset($deviceTypes[$data['device_type']])) {
            $data['device_type'] = 'other';
        }
        if (!isset($deviceStatuses[$data['status']])) {
            $data['status'] = 'production';
        }

        // U conflict check
        if ($data['cabinet_id'] && $data['position_u'] !== null) {
            $exclude = !empty($_POST['device_id']) ? (int)$_POST['device_id'] : 0;
            // Chassis children: position_u is slot # — do not check against rack U map
            $isChild = !empty($data['parent_device_id']);
            if (!$isChild) {
                $others = Database::fetchAll(
                    'SELECT device_id, label, device_type, position_u, u_height, manufacturer, model
                     FROM devices
                     WHERE cabinet_id = ? AND is_active = 1 AND position_u IS NOT NULL
                       AND parent_device_id IS NULL' .
                    ($exclude ? ' AND device_id <> ' . $exclude : ''),
                    [$data['cabinet_id']]
                );
                $end = $data['position_u'] + max(1, (int)$data['u_height']) - 1;
                $conflicts = [];
                foreach ($others as $o) {
                    $os = (int)$o['position_u'];
                    $oe = $os + max(1, (int)$o['u_height']) - 1;
                    if ($data['position_u'] <= $oe && $end >= $os) {
                        $conflicts[] = $o;
                    }
                }
                if ($conflicts) {
                    $isEnvType = in_array((string)$data['device_type'], ['env_monitor', 'env_module'], true);
                    // Creating env gear into occupied U: offer merge instead of silent fail
                    if ($isEnvType && empty($_POST['device_id']) && empty($_POST['force_u_overlap'])) {
                        $primary = $conflicts[0];
                        $names = array_map(static fn($c) => (string)$c['label'], $conflicts);
                        $_SESSION['env_merge_conflict'] = [
                            'existing_device_id' => (int)$primary['device_id'],
                            'existing_label' => (string)$primary['label'],
                            'existing_type' => (string)($primary['device_type'] ?? ''),
                            'cabinet_id' => (int)$data['cabinet_id'],
                            'position_u' => (int)$data['position_u'],
                            'u_height' => max(1, (int)$data['u_height']),
                            'new_label' => (string)$data['label'],
                            'new_type' => (string)$data['device_type'],
                            'conflict_labels' => $names,
                        ];
                        App::flash(
                            'warning',
                            'U-space already occupied by ' . implode(', ', $names)
                            . '. Open the existing device to use it as the environmental host (recommended),'
                            . ' or confirm force-create if this is intentional.'
                        );
                        App::redirect(
                            'pages/devices.php?action=new&env_merge=1'
                            . '&cabinet_id=' . (int)$data['cabinet_id']
                            . '&position_u=' . (int)$data['position_u']
                            . '&device_type=' . rawurlencode((string)$data['device_type'])
                        );
                    }
                    throw new RuntimeException(
                        'U-space conflict with ' . implode(', ', array_map(static fn($c) => $c['label'], $conflicts))
                    );
                }
            }
        }

        if (!empty($_POST['device_id'])) {
            $did = (int)$_POST['device_id'];
            $before = null;
            try {
                $before = Database::fetchOne('SELECT * FROM devices WHERE device_id = ?', [$did]);
            } catch (Throwable $e) {
                $before = null;
            }
            $data['updated_at'] = date('Y-m-d H:i:s');
            Database::update('devices', $data, 'device_id = :id', [':id' => $did]);
            if (class_exists('AssetLifecycleService')) {
                AssetLifecycleService::logDeviceChanges($before, $data, $did, [
                    'user_id' => (int)$user['user_id'],
                    'username' => (string)($user['username'] ?? ''),
                ]);
            }
            AuditService::log((int)$user['user_id'], $user['username'], 'update', 'device', $did);
            $msg = 'Device updated.';
            if ($appliedSnmpProfile) {
                $msg = 'Device updated. SNMPv3 credentials applied from the selected profile.';
            } elseif ((string)($data['snmp_version'] ?? '') === '3' && empty($data['snmp_v3_user'])) {
                $msg = 'Device updated. SNMPv3 version is set but no user/security name was saved — select a profile or enter the v3 user.';
            }
            App::flash('success', $msg);
            App::redirect('pages/devices.php?id=' . $did);
        } else {
            $data['is_active'] = 1;
            $did = Database::insert('devices', $data);
            if (!$did) {
                $row = Database::fetchOne(
                    'SELECT TOP 1 device_id FROM devices WHERE label = ? ORDER BY device_id DESC',
                    [$data['label']]
                );
                $did = $row ? (int)$row['device_id'] : 0;
            }
            if ($did && class_exists('AssetLifecycleService')) {
                AssetLifecycleService::logDeviceChanges(null, $data, (int)$did, [
                    'user_id' => (int)$user['user_id'],
                    'username' => (string)($user['username'] ?? ''),
                ]);
            }
            // Auto-create data ports from count (power uses device_power_supplies)
            $dp = (int)($data['num_data_ports'] ?? 0);
            if ($dp > 0 && class_exists('CablePlantService')) {
                CablePlantService::insertDataPorts(
                    (int)$did,
                    (string)($data['device_type'] ?? 'server'),
                    isset($data['model']) ? (string)$data['model'] : null,
                    $dp
                );
            } else {
                for ($i = 1; $i <= $dp; $i++) {
                    Database::insert('device_ports', [
                        'device_id' => $did,
                        'port_type' => 'data',
                        'port_number' => $i,
                        'label' => 'Eth' . $i,
                        'media_type' => 'RJ45',
                    ]);
                }
            }
            // Create PSUs from template (name / watts / connector; no PDU map yet)
            $psuDefs = [];
            $tid = (int)($data['template_id'] ?? 0);
            if ($tid > 0) {
                try {
                    $tplRow = Database::fetchOne('SELECT * FROM device_templates WHERE template_id = ?', [$tid]);
                    if ($tplRow) {
                        $psuDefs = power_template_psu_defs($tplRow);
                    }
                } catch (Throwable $e) {
                    $psuDefs = [];
                }
            }
            if ($psuDefs) {
                try {
                    power_create_device_psus($did, $psuDefs);
                } catch (Throwable $e) {
                    App::log('Create device PSUs: ' . $e->getMessage(), 'error');
                }
            }
            AuditService::log((int)$user['user_id'], $user['username'], 'create', 'device', $did);
            App::flash('success', 'Device created.');
            App::redirect('pages/devices.php?id=' . $did);
        }
    } catch (Throwable $e) {
        App::flash('error', $e->getMessage());
        if (!empty($_POST['device_id'])) {
            App::redirect('pages/devices.php?id=' . (int)$_POST['device_id']);
        }
        App::redirect('pages/devices.php?action=new');
    }
}

// ---- Add timestamped note ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && App::verifyCsrf($_POST['_csrf'] ?? '') && ($_POST['action'] ?? '') === 'add_note') {
    $did = (int)($_POST['device_id'] ?? 0);
    $text = trim((string)($_POST['note_text'] ?? ''));
    try {
        if ($did <= 0 || $text === '') {
            throw new RuntimeException('Note text is required.');
        }
        $noteDev = Database::fetchOne('SELECT device_id, department_id FROM devices WHERE device_id = ?', [$did]);
        if (!$noteDev || !AuthManager::canEditDevice($user, $noteDev)) {
            throw new RuntimeException('You do not have permission to add notes on this device.');
        }
        Database::insert('device_notes', [
            'device_id' => $did,
            'user_id' => (int)$user['user_id'],
            'username' => $user['username'] ?? null,
            'note_text' => $text,
        ]);
        if (class_exists('AssetLifecycleService')) {
            AssetLifecycleService::logEvent(
                $did,
                AssetLifecycleService::EVENT_NOTE,
                mb_substr($text, 0, 200),
                ['user_id' => (int)$user['user_id'], 'username' => (string)($user['username'] ?? '')],
                null,
                null,
                $text
            );
        }
        App::flash('success', 'Note added.');
    } catch (Throwable $e) {
        App::flash('error', $e->getMessage());
    }
    App::redirect('pages/devices.php?id=' . $did);
}

// ---- Add chain-of-custody / lifecycle event ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && App::verifyCsrf($_POST['_csrf'] ?? '') && ($_POST['action'] ?? '') === 'add_lifecycle_event') {
    $did = (int)($_POST['device_id'] ?? 0);
    $summary = trim((string)($_POST['event_summary'] ?? ''));
    $notes = trim((string)($_POST['event_notes'] ?? ''));
    $eventType = trim((string)($_POST['event_type'] ?? AssetLifecycleService::EVENT_CUSTODY));
    try {
        if ($did <= 0 || $summary === '') {
            throw new RuntimeException('Event summary is required.');
        }
        $evDev = Database::fetchOne('SELECT device_id, department_id FROM devices WHERE device_id = ?', [$did]);
        if (!$evDev || !AuthManager::canEditDevice($user, $evDev)) {
            throw new RuntimeException('You do not have permission to log events on this device.');
        }
        if (!class_exists('AssetLifecycleService')) {
            throw new RuntimeException('Lifecycle service unavailable.');
        }
        $labels = AssetLifecycleService::eventLabels();
        if (!isset($labels[$eventType])) {
            $eventType = AssetLifecycleService::EVENT_CUSTODY;
        }
        AssetLifecycleService::logEvent(
            $did,
            $eventType,
            $summary,
            ['user_id' => (int)$user['user_id'], 'username' => (string)($user['username'] ?? '')],
            null,
            null,
            $notes !== '' ? $notes : null
        );
        App::flash('success', 'Lifecycle event logged.');
    } catch (Throwable $e) {
        App::flash('error', $e->getMessage());
    }
    App::redirect('pages/devices.php?id=' . $did . '#lifecycle-events');
}

// ---- Port update ----
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_port' && App::verifyCsrf($_POST['_csrf'] ?? '')) {
    Database::update('device_ports', [
        'label' => $_POST['label'] ?? null,
        'media_type' => $_POST['media_type'] ?? null,
        'speed' => $_POST['speed'] ?? null,
        'notes' => $_POST['notes'] ?? null,
    ], 'port_id = :id', [':id' => (int)$_POST['port_id']]);
    App::flash('success', 'Port updated.');
    App::redirect('pages/devices.php?id=' . (int)$_POST['device_id']);
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && App::verifyCsrf($_POST['_csrf'] ?? '')
    && in_array((string)($_POST['action'] ?? ''), [
        'request_device_delete',
        'cancel_device_delete',
        'approve_device_delete',
        'deny_device_delete',
    ], true)
) {
    $delAction = (string)$_POST['action'];
    $postedDeviceId = (int)($_POST['device_id'] ?? 0);
    $postedRequestId = (int)($_POST['request_id'] ?? 0);
    try {
        if ($delAction === 'request_device_delete') {
            $result = DeviceDeleteService::request($user, $postedDeviceId, (string)($_POST['explanation'] ?? ''));
        } elseif ($delAction === 'cancel_device_delete') {
            $result = DeviceDeleteService::cancel($user, $postedRequestId);
        } elseif ($delAction === 'approve_device_delete') {
            $result = DeviceDeleteService::approve($user, $postedRequestId, (string)($_POST['decision_note'] ?? ''));
        } else {
            $result = DeviceDeleteService::deny($user, $postedRequestId, (string)($_POST['decision_note'] ?? ''));
        }
    } catch (Throwable $e) {
        App::log('Device delete action failed: ' . $e->getMessage(), 'error');
        $result = ['ok' => false, 'message' => 'The deletion request could not be saved.'];
    }
    App::flash(!empty($result['ok']) ? 'success' : 'error', (string)($result['message'] ?? 'The deletion request could not be saved.'));
    if (!empty($result['removed'])) {
        App::redirect('pages/devices.php');
    }
    $backId = (int)($result['device_id'] ?? $postedDeviceId);
    App::redirect($backId > 0 ? 'pages/devices.php?id=' . $backId : 'pages/devices.php');
}

// ---- Device detail (view) or form (new / edit) ----
if ($action === 'new' || $id) {
    $device = null;
    if ($id) {
        try {
            $device = Database::fetchOne(
                'SELECT d.*,
                        t.front_picture AS tpl_front,
                        t.rear_picture AS tpl_rear,
                        t.model AS tpl_model,
                        t.device_type AS tpl_device_type,
                        mfr.name AS tpl_manufacturer,
                        dep.name AS department_name,
                        dep.color_hex AS department_color,
                        ct.first_name AS contact_first,
                        ct.last_name AS contact_last,
                        ct.email AS contact_email,
                        pd.label AS parent_label,
                        pd.position_u AS parent_position_u
                 FROM devices d
                 LEFT JOIN device_templates t ON t.template_id = d.template_id
                 LEFT JOIN manufacturers mfr ON mfr.manufacturer_id = t.manufacturer_id
                 LEFT JOIN departments dep ON dep.department_id = d.department_id
                 LEFT JOIN contacts ct ON ct.contact_id = d.owner_contact_id
                 LEFT JOIN devices pd ON pd.device_id = d.parent_device_id
                 WHERE d.device_id = ?',
                [$id]
            );
        } catch (Throwable $e) {
            $device = Database::fetchOne('SELECT * FROM devices WHERE device_id = ?', [$id]);
        }
    }
    if ($id && !$device) {
        App::flash('error', 'Device not found.');
        App::redirect('pages/devices.php');
    }

    $ports = $id ? Database::fetchAll(
        'SELECT * FROM device_ports WHERE device_id = ? ORDER BY port_type, port_number',
        [$id]
    ) : [];

    // Enrich data ports with cable peer (best-effort)
    $dataPortLinks = [];
    if ($id) {
        try {
            $dataPortLinks = Database::fetchAll(
                "SELECT p.port_id, p.port_number, p.label, p.media_type, p.speed, p.notes,
                        c.cable_id, c.cable_label, c.media_type AS cable_media, c.speed AS cable_speed,
                        c.length_m, c.path_id, c.path_route_json, c.color_hex AS cable_color,
                        c.a_port_id AS cable_a_port_id, c.b_port_id AS cable_b_port_id,
                        c.cable_role, c.circuit_id,
                        peer.port_id AS peer_port_id,
                        peer.label AS peer_port_label,
                        peer.port_number AS peer_port_number,
                        peer_dev.device_id AS peer_device_id,
                        peer_dev.label AS peer_device_label,
                        peer_dev.cabinet_id AS peer_cabinet_id,
                        peer_cab.name AS peer_cabinet_name,
                        peer_cab.room_id AS peer_room_id,
                        local_cab.name AS local_cabinet_name,
                        local_cab.room_id AS local_room_id,
                        local_cab.cabinet_id AS local_cabinet_id
                 FROM device_ports p
                 INNER JOIN devices dself ON dself.device_id = p.device_id
                 LEFT JOIN cabinets local_cab ON local_cab.cabinet_id = dself.cabinet_id
                 LEFT JOIN cables c ON (c.a_port_id = p.port_id OR c.b_port_id = p.port_id)
                      AND (c.status IS NULL OR c.status <> 'retired')
                 LEFT JOIN device_ports peer ON peer.port_id = CASE
                        WHEN c.a_port_id = p.port_id THEN c.b_port_id
                        WHEN c.b_port_id = p.port_id THEN c.a_port_id
                        ELSE NULL END
                 LEFT JOIN devices peer_dev ON peer_dev.device_id = peer.device_id
                 LEFT JOIN cabinets peer_cab ON peer_cab.cabinet_id = peer_dev.cabinet_id
                 WHERE p.device_id = ? AND p.port_type = 'data'
                 ORDER BY p.port_number",
                [$id]
            );
        } catch (Throwable $e) {
            $dataPortLinks = array_values(array_filter($ports, static fn($p) => ($p['port_type'] ?? '') === 'data'));
        }
    }

    $deviceNotes = [];
    if ($id) {
        try {
            $deviceNotes = Database::fetchAll(
                'SELECT * FROM device_notes WHERE device_id = ? ORDER BY created_at DESC',
                [$id]
            );
        } catch (Throwable $e) {
            $deviceNotes = [];
        }
    }

    $lifecycleEvents = [];
    if ($id && class_exists('AssetLifecycleService')) {
        $lifecycleEvents = AssetLifecycleService::listEvents((int)$id, 80);
    }

    // Power supplies + PDUs in same cabinet (for mapping)
    $powerSupplies = [];
    $cabinetPdus = [];
    if ($id && $device) {
        try {
            $powerSupplies = Database::fetchAll(
                'SELECT ps.*,
                        p.name AS pdu_name,
                        o.outlet_number,
                        o.outlet_type AS pdu_outlet_type
                 FROM device_power_supplies ps
                 LEFT JOIN pdus p ON p.pdu_id = ps.pdu_id
                 LEFT JOIN pdu_outlets o ON o.outlet_id = ps.pdu_outlet_id
                 WHERE ps.device_id = ?
                 ORDER BY ps.sort_order, ps.power_supply_id',
                [$id]
            );
        } catch (Throwable $e) {
            $powerSupplies = [];
        }
        $cabForPdu = (int)($device['cabinet_id'] ?? 0);
        if ($cabForPdu) {
            try {
                $cabinetPdus = Database::fetchAll(
                    'SELECT pdu_id, name, num_outlets FROM pdus
                     WHERE cabinet_id = ? AND is_active = 1 ORDER BY name',
                    [$cabForPdu]
                );
                foreach ($cabinetPdus as &$cp) {
                    $cp['outlets'] = Database::fetchAll(
                        'SELECT outlet_id, outlet_number, outlet_type, rated_amps,
                                connected_device_id, device_power_supply_id
                         FROM pdu_outlets WHERE pdu_id = ? ORDER BY outlet_number',
                        [(int)$cp['pdu_id']]
                    );
                }
                unset($cp);
            } catch (Throwable $e) {
                $cabinetPdus = [];
            }
        }
    }

    $nemaTypes = power_device_connector_types();

    $snmpProfiles = [];
    try {
        $snmpProfiles = Database::fetchAll(
            'SELECT profile_id, name, security_name, security_level,
                    auth_protocol, auth_passphrase, priv_protocol, priv_passphrase, context_name
             FROM snmp_v3_profiles WHERE is_active = 1 ORDER BY name'
        );
    } catch (Throwable $e) {
        $snmpProfiles = [];
    }

    // Location context from cabinet
    $loc = [
        'dc_name' => '',
        'zone_name' => '',
        'row_name' => '',
        'cabinet_name' => '',
        'room_name' => '',
        'room_id' => 0,
    ];
    $cabId = (int)($_GET['cabinet_id'] ?? ($device['cabinet_id'] ?? 0));
    foreach ($cabinets as $c) {
        if ((int)$c['cabinet_id'] === $cabId) {
            $loc = [
                'dc_name' => $c['dc_name'] ?? '',
                'zone_name' => $c['zone_name'] ?? '',
                'row_name' => $c['row_name'] ?? '',
                'cabinet_name' => $c['name'] ?? '',
                'room_name' => $c['room_name'] ?? '',
                'room_id' => (int)($c['room_id'] ?? 0),
            ];
            break;
        }
    }

    $defaults = [
        'cabinet_id' => $_GET['cabinet_id'] ?? ($device['cabinet_id'] ?? ''),
        'position_u' => $_GET['position_u'] ?? ($device['position_u'] ?? ''),
        'device_type' => $_GET['device_type'] ?? ($device['device_type'] ?? 'server'),
        'label' => $device['label'] ?? '',
    ];

    // Prefer explicit ?mount=rear from rack rear elevation empty-slot clicks
    if (isset($_GET['mount']) && !$device) {
        $mountSide = strtolower((string)$_GET['mount']) === 'rear' ? 'rear' : 'front';
    } else {
        $mountSide = !empty($device['back_side']) ? 'rear' : 'front';
    }

    // JSON for cabinet location map (client-side DC/Row/Zone update)
    $cabLocMap = [];
    foreach ($cabinets as $c) {
        $cabLocMap[(int)$c['cabinet_id']] = [
            'dc' => $c['dc_name'] ?? '',
            'zone' => $c['zone_name'] ?? '',
            'row' => $c['row_name'] ?? '',
            'name' => $c['name'] ?? '',
        ];
    }

    $mediaUrl = static function (?string $rel): string {
        if (!$rel) {
            return '';
        }
        $rel = ltrim(str_replace('\\', '/', $rel), '/');
        return App::url('media.php?f=' . rawurlencode($rel));
    };

    // ========== CLEAN VIEW MODE (existing device, not editing) ==========
    if ($device && $action !== 'edit' && $action !== 'new') {
        $frontImg = $mediaUrl($device['tpl_front'] ?? null);
        $rearImg = $mediaUrl($device['tpl_rear'] ?? null);
        $typeLabel = $deviceTypes[$device['device_type'] ?? ''] ?? ($device['device_type'] ?? '—');
        $statusLabel = $deviceStatuses[$device['status'] ?? ''] ?? ($device['status'] ?? '—');
        $posU = $device['position_u'] !== null ? (int)$device['position_u'] : null;
        $uH = max(1, (int)($device['u_height'] ?? 1));
        if (!empty($device['parent_device_id'])) {
            $parentU = $device['parent_position_u'] !== null && $device['parent_position_u'] !== ''
                ? (int)$device['parent_position_u'] : null;
            if ($parentU !== null && $posU !== null) {
                $uRange = 'U' . $parentU . '-' . $posU . ' (chassis slot)';
            } elseif ($posU !== null) {
                $uRange = 'Slot ' . $posU . ' (in chassis)';
            } else {
                $uRange = 'Chassis child';
            }
            $mountLabel = 'Child of chassis';
        } else {
            $uRange = $posU !== null ? ('U' . $posU . '–' . ($posU + $uH - 1)) : '—';
            $half = !empty($device['half_depth']);
            $mountLabel = $half
                ? (!empty($device['back_side']) ? 'Half-depth · Rear' : 'Half-depth · Front')
                : 'Full depth';
        }
        // Environmental sensors hosted by this device (AP9340 probes, etc.)
        $envSensors = [];
        try {
            $envSensors = Database::fetchAll(
                'SELECT sensor_id, name, sensor_kind, placement, last_value, last_humidity, unit, last_seen_at,
                        warn_high, crit_high, warn_low, crit_low, snmp_index
                 FROM env_sensors
                 WHERE is_active = 1 AND device_id = ?
                 ORDER BY name',
                [(int)$device['device_id']]
            );
        } catch (Throwable $e) {
            $envSensors = [];
        }
        $isEnvHostType = in_array((string)($device['device_type'] ?? ''), ['env_monitor', 'env_module'], true);

        // Child devices of this chassis (blades / modules)
        $childDevices = [];
        try {
            $childDevices = Database::fetchAll(
                'SELECT d.device_id, d.label, d.position_u, d.primary_ip, d.mgmt_ip, d.manufacturer, d.model,
                        t.model AS tpl_model, m.name AS tpl_manufacturer
                 FROM devices d
                 LEFT JOIN device_templates t ON t.template_id = d.template_id
                 LEFT JOIN manufacturers m ON m.manufacturer_id = t.manufacturer_id
                 WHERE d.parent_device_id = ? AND d.is_active = 1
                 ORDER BY d.position_u, d.label',
                [$id]
            );
        } catch (Throwable $e) {
            $childDevices = [];
        }
        $dataPorts = array_values(array_filter($ports, static fn($p) => ($p['port_type'] ?? '') === 'data'));
        $numPower = count($powerSupplies);
        $numData = max(
            (int)($device['num_data_ports'] ?? 0),
            count($dataPortLinks) ?: count($dataPorts)
        );
        // Index data links by port number
        $dataByNum = [];
        foreach ($dataPortLinks as $dp) {
            $dataByNum[(int)$dp['port_number']] = $dp;
        }
        foreach ($dataPorts as $dp) {
            $n = (int)$dp['port_number'];
            if (!isset($dataByNum[$n])) {
                $dataByNum[$n] = $dp;
            }
        }
        $contactName = trim(($device['contact_last'] ?? '') . ', ' . ($device['contact_first'] ?? ''), ' ,');
        if ($contactName === '' || $contactName === ',') {
            $contactName = '—';
        } elseif (!empty($device['contact_email'])) {
            $contactName .= ' · ' . $device['contact_email'];
        }

        $dash = static function ($v): string {
            if ($v === null || $v === '') {
                return '—';
            }
            return App::e((string)$v);
        };

        $canEditThis = AuthManager::canEditDevice($user, $device);
        $deleteRequest = null;
        $canRequestDelete = false;
        try {
            $deleteRequest = DeviceDeleteService::pendingForDevice((int)$device['device_id']);
            $canRequestDelete = DeviceDeleteService::canRequest($user, $device);
        } catch (Throwable $e) {
            $deleteRequest = null;
            $canRequestDelete = false;
        }
        $deleteIsRequester = $deleteRequest && (int)$deleteRequest['requested_by'] === (int)$user['user_id'];
        $deleteCanDecide = $deleteRequest ? DeviceDeleteService::canDecide($user, $deleteRequest) : false;
        $deptColor = trim((string)($device['department_color'] ?? ''));
        if ($deptColor !== '' && $deptColor[0] !== '#') {
            $deptColor = '#' . $deptColor;
        }
        if ($deptColor !== '' && !preg_match('/^#[0-9A-Fa-f]{6}$/', $deptColor)) {
            $deptColor = '';
        }

        layout_header('Device: ' . $device['label'], $user, 'devices');
        ?>
        <div class="flex-between mb-2">
            <div>
                <span class="badge badge-info"><?= App::e($typeLabel) ?></span>
                <span class="badge <?= ($device['status'] ?? '') === 'production' ? 'badge-success' : 'badge-warning' ?>">
                    <?= App::e($statusLabel) ?>
                </span>
                <?php if (!empty($device['department_name'])): ?>
                    <span class="dept-chip" style="margin-left:.35rem">
                        <?php if ($deptColor !== ''): ?>
                            <span class="dept-swatch sm" style="background:<?= App::e($deptColor) ?>"></span>
                        <?php endif; ?>
                        <?= App::e($device['department_name']) ?>
                    </span>
                <?php endif; ?>
                <?php if ($loc['cabinet_name']): ?>
                    <span class="text-muted" style="margin-left:.35rem;font-size:.9rem">
                        <?= App::e(trim($loc['dc_name'] . ' / ' . $loc['room_name'] . ' / ' . $loc['cabinet_name'], ' /')) ?>
                        · <?= App::e($uRange) ?>
                    </span>
                <?php endif; ?>
            </div>
            <div class="flex gap-1" style="flex-wrap:wrap;align-items:center">
                <?php
                $canIcmpDev = $canEditThis || AuthManager::canEditSnmp($user);
                if (is_file(dirname(__DIR__) . '/src/Services/IcmpMonitorService.php')) {
                    require_once dirname(__DIR__) . '/src/Services/IcmpMonitorService.php';
                }
                $icmpHostDev = class_exists('IcmpMonitorService')
                    ? IcmpMonitorService::hostFromDevice($device)
                    : (trim((string)($device['mgmt_ip'] ?? '')) !== ''
                        ? trim((string)$device['mgmt_ip'])
                        : trim((string)($device['primary_ip'] ?? '')));
                $icmpMonDev = !empty($device['icmp_monitor']);
                $icmpStDev = class_exists('IcmpMonitorService')
                    ? IcmpMonitorService::statusFromRow('device', $device)
                    : ['status' => 'off', 'label' => '—', 'rtt' => null, 'at' => null, 'host' => $icmpHostDev, 'error' => null];
                if ($canIcmpDev):
                    ?>
                <label class="snmp-toggle" title="<?= $icmpHostDev !== ''
                    ? 'Ping OS address ' . App::e($icmpHostDev) . ' (mgmt/primary — not iDRAC; 3 packets · DOWN after 3 fails)'
                    : 'Set management IP or primary IP (OS) first — iDRAC is not used for ICMP up/down' ?>">
                    <input type="checkbox" id="devIcmpMonitorToggle"
                        <?= $icmpMonDev ? 'checked' : '' ?>
                        <?= $icmpHostDev !== '' ? '' : 'disabled' ?>>
                    <span class="snmp-switch" aria-hidden="true"></span>
                    <span class="snmp-toggle-label" id="devIcmpMonitorLabel">
                        Monitor via ICMP <?= $icmpMonDev ? 'on' : 'off' ?>
                    </span>
                </label>
                <span class="icmp-status icmp-status-<?= App::e((string)($icmpStDev['status'] ?? 'off')) ?>" id="devIcmpStatus"
                      title="<?= App::e(trim(($icmpStDev['host'] ?? '') . ' · ' . ($icmpStDev['at'] ?? '') . ' · ' . ($icmpStDev['error'] ?? ''), ' ·')) ?>">
                    <?= App::e((string)($icmpStDev['label'] ?? '—')) ?>
                    <?php if (!empty($icmpStDev['rtt'])): ?> · <?= App::e((string)$icmpStDev['rtt']) ?><?php endif; ?>
                </span>
                <button type="button" class="btn btn-secondary btn-sm" id="btnDevIcmpPing"
                    <?= $icmpHostDev !== '' ? '' : 'disabled' ?>>Ping now</button>
                <?php
                $testingModeDev = class_exists('IcmpMonitorService') && IcmpMonitorService::testingModeEnabled();
                if ($testingModeDev):
                    ?>
                <button type="button" class="btn btn-warning btn-sm" id="btnDevIcmpSimDown"
                    title="Testing mode: force ICMP DOWN and fire [TEST] alert"
                    <?= $icmpHostDev !== '' ? '' : 'disabled' ?>>Simulate outage</button>
                <button type="button" class="btn btn-secondary btn-sm" id="btnDevIcmpSimUp"
                    title="Testing mode: clear simulated DOWN and fire recovery alert"
                    <?= $icmpHostDev !== '' ? '' : 'disabled' ?>>Simulate recovery</button>
                <?php endif; ?>
                <?php endif; ?>
                <a class="btn btn-secondary" href="<?= App::e(App::url('pages/devices.php')) ?>">← Devices</a>
                <?php if (!empty($device['cabinet_id'])): ?>
                    <a class="btn btn-secondary" href="<?= App::e(App::url('pages/cabinets.php?id=' . (int)$device['cabinet_id'])) ?>">Cabinet</a>
                <?php endif; ?>
                <?php if ($canEditThis): ?>
                    <a class="btn btn-primary" href="<?= App::e(App::url('pages/devices.php?id=' . (int)$device['device_id'] . '&action=edit')) ?>">Edit</a>
                    <?php
                    $devStatus = (string)($device['status'] ?? '');
                    $openDecomId = null;
                    try {
                        $openDecom = Database::fetchOne(
                            "SELECT disposal_id FROM disposals
                             WHERE device_id = ? AND status NOT IN ('completed','cancelled')
                             ORDER BY disposal_id DESC",
                            [(int)$device['device_id']]
                        );
                        $openDecomId = $openDecom ? (int)$openDecom['disposal_id'] : null;
                    } catch (Throwable $e) {
                        $openDecomId = null;
                    }
                    $canDecommission = $devStatus !== 'disposed' && !$openDecomId;
                    $canWorkOrder = AuthManager::canEditWorkOrders($user) && $devStatus !== 'disposed';
                    ?>
                    <?php if ($canWorkOrder): ?>
                        <a class="btn btn-secondary"
                           href="<?= App::e(App::url('pages/work_orders.php?action=new&device_id=' . (int)$device['device_id'])) ?>">
                            Move / work order
                        </a>
                    <?php endif; ?>
                    <?php if ($openDecomId): ?>
                        <a class="btn btn-warning" href="<?= App::e(App::url('pages/disposals.php?id=' . $openDecomId)) ?>">Open decommission</a>
                    <?php elseif ($canDecommission): ?>
                        <a class="btn btn-warning" href="<?= App::e(App::url('pages/disposals.php?action=start&device_id=' . (int)$device['device_id'])) ?>">Decommission</a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
        $devJump = [
            ['id' => 'device-overview', 'label' => 'Overview'],
            ['id' => 'device-power', 'label' => 'Power'],
            ['id' => 'deviceDataConnections', 'label' => 'Ports'],
        ];
        if (!empty($envSensors) || !empty($isEnvHostType)) {
            $devJump[] = ['id' => 'deviceEnvCard', 'label' => 'Env'];
        }
        $devIsFirewall = strtolower((string)($device['device_type'] ?? '')) === 'firewall';
        if ($devIsFirewall) {
            $devJump[] = ['id' => 'deviceFirewallCard', 'label' => 'Firewall'];
        } else {
            $devJump[] = ['id' => 'deviceSnmpCard', 'label' => 'SNMP'];
        }
        $devJump[] = ['id' => 'lifecycle-events', 'label' => 'Lifecycle'];
        layout_page_jump($devJump, 'Device sections');
        ?>

        <?php if ($deleteRequest): ?>
        <div class="card mb-2" id="device-delete">
            <div class="card-header"><h2>Deletion requested</h2></div>
            <div class="card-body">
                <p class="mb-0">
                    <?= App::e((string)($deleteRequest['requested_by_name'] ?: 'A user')) ?>
                    asked to remove this device from inventory on
                    <?= App::e((string)$deleteRequest['requested_at']) ?>.
                    This is not a decommission.
                </p>
                <p class="device-delete-reason"><?= App::e((string)$deleteRequest['explanation']) ?></p>
                <?php if ($deleteCanDecide): ?>
                    <div class="device-delete-actions">
                        <form method="post" onsubmit="return confirm('Delete this device from inventory? This does not decommission it.');">
                            <input type="hidden" name="_csrf" value="<?= App::e(App::csrfToken()) ?>">
                            <input type="hidden" name="action" value="approve_device_delete">
                            <input type="hidden" name="request_id" value="<?= (int)$deleteRequest['request_id'] ?>">
                            <input type="hidden" name="device_id" value="<?= (int)$device['device_id'] ?>">
                            <button class="btn btn-danger btn-sm" type="submit">Approve and delete</button>
                        </form>
                        <form method="post" class="device-delete-actions" style="margin-top:0">
                            <input type="hidden" name="_csrf" value="<?= App::e(App::csrfToken()) ?>">
                            <input type="hidden" name="action" value="deny_device_delete">
                            <input type="hidden" name="request_id" value="<?= (int)$deleteRequest['request_id'] ?>">
                            <input type="hidden" name="device_id" value="<?= (int)$device['device_id'] ?>">
                            <input class="form-control" name="decision_note" maxlength="500" placeholder="Note (optional)">
                            <button class="btn btn-secondary btn-sm" type="submit">Deny</button>
                        </form>
                    </div>
                <?php elseif ($deleteIsRequester): ?>
                    <p class="text-muted mb-0">Waiting for a different Global Admin to approve this request.</p>
                    <form method="post" class="device-delete-actions">
                        <input type="hidden" name="_csrf" value="<?= App::e(App::csrfToken()) ?>">
                        <input type="hidden" name="action" value="cancel_device_delete">
                        <input type="hidden" name="request_id" value="<?= (int)$deleteRequest['request_id'] ?>">
                        <input type="hidden" name="device_id" value="<?= (int)$device['device_id'] ?>">
                        <button class="btn btn-ghost btn-sm" type="submit">Cancel request</button>
                    </form>
                <?php else: ?>
                    <p class="text-muted mb-0">Waiting for a different Global Admin to approve this request.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php elseif ($canRequestDelete): ?>
        <details class="device-delete-fold">
            <summary class="btn btn-danger btn-sm">Request deletion</summary>
            <form method="post" class="device-delete-panel">
                <input type="hidden" name="_csrf" value="<?= App::e(App::csrfToken()) ?>">
                <input type="hidden" name="action" value="request_device_delete">
                <input type="hidden" name="device_id" value="<?= (int)$device['device_id'] ?>">
                <p class="text-muted">This removes the device from inventory. It does not start a decommission. A written reason is required, and a different Global Admin has to approve it.</p>
                <label for="deviceDeleteExplanation">Why this device should be deleted</label>
                <textarea class="form-control" id="deviceDeleteExplanation" name="explanation" required minlength="8" maxlength="2000" rows="3"></textarea>
                <div class="device-delete-actions">
                    <button class="btn btn-danger btn-sm" type="submit">Submit request</button>
                </div>
            </form>
        </details>
        <?php endif; ?>

        <div class="device-view-grid">
            <!-- Left: images -->
            <div class="device-view-left">
                <div class="card device-img-card">
                    <div class="card-header"><h2>Front</h2></div>
                    <div class="card-body device-img-body">
                        <?php if ($frontImg !== ''): ?>
                            <img src="<?= App::e($frontImg) ?>" alt="Front of <?= App::e($device['label']) ?>" class="device-face-img">
                        <?php else: ?>
                            <div class="device-img-placeholder">No front image<br><span class="text-muted">Set on device template</span></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="card device-img-card">
                    <div class="card-header"><h2>Rear</h2></div>
                    <div class="card-body device-img-body">
                        <?php if ($rearImg !== ''): ?>
                            <img src="<?= App::e($rearImg) ?>" alt="Rear of <?= App::e($device['label']) ?>" class="device-face-img">
                        <?php else: ?>
                            <div class="device-img-placeholder">No rear image<br><span class="text-muted">Set on device template</span></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Right: property panes -->
            <div class="device-view-right">
                <div class="card view-pane" id="device-overview">
                    <div class="card-header"><h2>Physical infrastructure</h2></div>
                    <div class="card-body">
                        <dl class="view-dl">
                            <div><dt>Class / type</dt><dd><?= App::e($typeLabel) ?></dd></div>
                            <div><dt>Manufacturer</dt><dd><?= $dash(
                                (trim((string)($device['manufacturer'] ?? '')) !== ''
                                    ? $device['manufacturer']
                                    : ($device['tpl_manufacturer'] ?? null))
                            ) ?><?php if (trim((string)($device['manufacturer'] ?? '')) === '' && !empty($device['tpl_manufacturer'])): ?>
                                <span class="view-derived">(from template)</span>
                            <?php endif; ?></dd></div>
                            <div><dt>Model</dt><dd><?= $dash($device['model'] ?? ($device['tpl_model'] ?? null)) ?><?php
                                if (trim((string)($device['model'] ?? '')) === '' && !empty($device['tpl_model'])): ?>
                                <span class="view-derived">(from template)</span>
                            <?php endif; ?></dd></div>
                            <div><dt>Template</dt><dd><?= !empty($device['template_id']) ? $dash($device['tpl_model'] ?? ('#' . $device['template_id'])) : '—' ?></dd></div>
                            <div><dt>Height</dt><dd><?= (int)$uH ?>U</dd></div>
                            <div><dt>Weight</dt><dd><?= $device['weight_kg'] !== null && $device['weight_kg'] !== '' ? App::e((string)$device['weight_kg']) . ' kg' : '—' ?></dd></div>
                            <div><dt>U position</dt><dd><?= App::e($uRange) ?></dd></div>
                            <div><dt>Mount</dt><dd><?= App::e($mountLabel) ?></dd></div>
                            <div><dt>Cabinet</dt><dd>
                                <?php if (!empty($device['cabinet_id'])): ?>
                                    <a href="<?= App::e(App::url('pages/cabinets.php?id=' . (int)$device['cabinet_id'])) ?>"><?= App::e($loc['cabinet_name'] ?: ('#' . $device['cabinet_id'])) ?></a>
                                <?php else: ?>—<?php endif; ?>
                            </dd></div>
                            <div><dt>Data center</dt><dd class="text-muted-dd"><?= $dash($loc['dc_name'] ?: null) ?> <span class="view-derived">(from cabinet)</span></dd></div>
                            <div><dt>Room</dt><dd class="text-muted-dd"><?= $dash($loc['room_name'] ?: null) ?> <span class="view-derived">(from cabinet)</span></dd></div>
                            <div><dt>Row</dt><dd class="text-muted-dd"><?= $dash($loc['row_name'] ?: null) ?> <span class="view-derived">(from cabinet)</span></dd></div>
                            <div><dt>Zone</dt><dd class="text-muted-dd"><?= $dash($loc['zone_name'] ?: null) ?> <span class="view-derived">(from row)</span></dd></div>
                            <div><dt>Parent chassis</dt><dd>
                                <?php if (!empty($device['parent_device_id'])): ?>
                                    <a href="<?= App::e(App::url('pages/devices.php?id=' . (int)$device['parent_device_id'])) ?>"><?= App::e($device['parent_label'] ?? ('#' . $device['parent_device_id'])) ?></a>
                                <?php else: ?>—<?php endif; ?>
                            </dd></div>
                            <div><dt>Wattage draw</dt><dd><?= $device['nominal_watts'] !== null && $device['nominal_watts'] !== '' ? App::e((string)$device['nominal_watts']) . ' W' : '—' ?></dd></div>
                            <div><dt>Data ports</dt><dd><?= (int)($device['num_data_ports'] ?? count($dataPorts)) ?></dd></div>
                            <div><dt>Power supplies</dt><dd><?= count($powerSupplies) ?></dd></div>
                        </dl>
                    </div>
                </div>

                <?php if ($childDevices): ?>
                <div class="card view-pane">
                    <div class="card-header"><h2>Child devices (<?= count($childDevices) ?>)</h2></div>
                    <div class="card-body flush">
                        <table class="data cabinet-device-table">
                            <thead>
                            <tr>
                                <th>Slot</th>
                                <th>Name</th>
                                <th>Make</th>
                                <th>Model</th>
                                <th>IP</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php
                            $parentUForKids = $device['position_u'] !== null ? (int)$device['position_u'] : null;
                            foreach ($childDevices as $ch):
                                $slot = $ch['position_u'] !== null ? (int)$ch['position_u'] : null;
                                $slotLabel = ($parentUForKids !== null && $slot !== null)
                                    ? ('U' . $parentUForKids . '-' . $slot)
                                    : ($slot !== null ? (string)$slot : '—');
                                $chMake = trim((string)($ch['manufacturer'] ?? '')) !== ''
                                    ? (string)$ch['manufacturer']
                                    : (string)($ch['tpl_manufacturer'] ?? '');
                                $chModel = trim((string)($ch['model'] ?? '')) !== ''
                                    ? (string)$ch['model']
                                    : (string)($ch['tpl_model'] ?? '');
                                $chIp = trim((string)($ch['primary_ip'] ?? ''));
                                if ($chIp === '') {
                                    $chIp = trim((string)($ch['mgmt_ip'] ?? ''));
                                }
                                ?>
                                <tr class="cabinet-device-child">
                                    <td class="cabinet-device-slot"><?= App::e($slotLabel) ?></td>
                                    <td>
                                        <a href="<?= App::e(App::url('pages/devices.php?id=' . (int)$ch['device_id'])) ?>"><?= App::e($ch['label']) ?></a>
                                    </td>
                                    <td><?= $chMake !== '' ? App::e($chMake) : '—' ?></td>
                                    <td><?= $chModel !== '' ? App::e($chModel) : '—' ?></td>
                                    <td><?= $chIp !== '' ? App::e($chIp) : '—' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php endif; ?>

                <div class="card view-pane">
                    <div class="card-header"><h2>Asset tracking</h2></div>
                    <div class="card-body">
                        <dl class="view-dl">
                            <div><dt>Device ID</dt><dd><code><?= (int)$device['device_id'] ?></code></dd></div>
                            <div><dt>Status</dt><dd><span class="badge"><?= App::e($statusLabel) ?></span></dd></div>
                            <div><dt>Name</dt><dd><strong><?= App::e($device['label'] ?? '') ?></strong></dd></div>
                            <div><dt>Hostname</dt><dd><?= $dash($device['hostname'] ?? null) ?></dd></div>
                            <div><dt>Serial number</dt><dd><?= $dash($device['serial_no'] ?? null) ?></dd></div>
                            <div><dt>Asset tag</dt><dd><?= $dash($device['asset_tag'] ?? null) ?></dd></div>
                            <div><dt>Primary IP</dt><dd><?= $dash($device['primary_ip'] ?? null) ?></dd></div>
                            <div><dt>Management IP</dt><dd><?= $dash($device['mgmt_ip'] ?? null) ?></dd></div>
                            <?php
                            $idracHostView = trim((string)($device['idrac_host'] ?? ''));
                            $showIdracView = $idracHostView !== ''
                                || SnmpDiscover::isDellManufacturer($device['manufacturer'] ?? null);
                            if ($showIdracView):
                                $idracUrl = $idracHostView !== ''
                                    ? SnmpDiscover::idracWebUrl($idracHostView)
                                    : null;
                                ?>
                            <div><dt>iDRAC</dt><dd>
                                <?php if ($idracUrl): ?>
                                    <a href="<?= App::e($idracUrl) ?>" target="_blank" rel="noopener noreferrer"
                                       title="Open iDRAC web interface in a new tab">
                                        <?= App::e($idracHostView) ?>
                                    </a>
                                    <span class="text-muted" style="font-size:.8rem"> · opens in new tab</span>
                                <?php elseif ($idracHostView !== ''): ?>
                                    <?= App::e($idracHostView) ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </dd></div>
                            <?php endif; ?>
                            <div><dt>Manufacture date</dt><dd><?= $dash($device['manufacture_date'] ?? null) ?></dd></div>
                            <div><dt>Install date</dt><dd><?= $dash($device['install_date'] ?? null) ?></dd></div>
                            <div><dt>Warranty company</dt><dd><?= $dash($device['warranty_provider'] ?? null) ?></dd></div>
                            <div><dt>Warranty expiration</dt><dd>
                                <?php
                                $wEnd = $device['warranty_end'] ?? null;
                                $wDays = class_exists('AssetLifecycleService')
                                    ? AssetLifecycleService::daysUntil($wEnd !== null ? (string)$wEnd : null)
                                    : null;
                                $wBadge = class_exists('AssetLifecycleService')
                                    ? AssetLifecycleService::warrantyBadge($wDays)
                                    : ['label' => '', 'class' => ''];
                                echo $dash($wEnd);
                                if ($wEnd && $wBadge['label'] !== '—'): ?>
                                    <span class="badge <?= App::e($wBadge['class']) ?>" style="margin-left:.35rem"><?= App::e($wBadge['label']) ?></span>
                                <?php endif; ?>
                            </dd></div>
                            <div><dt>PO number</dt><dd><?= $dash($device['po_number'] ?? null) ?></dd></div>
                            <div><dt>Purchase date</dt><dd><?= $dash($device['purchase_date'] ?? null) ?></dd></div>
                            <div><dt>Purchase vendor</dt><dd><?= $dash($device['purchase_vendor'] ?? null) ?></dd></div>
                            <div><dt>Purchase cost</dt><dd>
                                <?php if (isset($device['purchase_cost']) && $device['purchase_cost'] !== null && $device['purchase_cost'] !== ''): ?>
                                    <?= App::e(number_format((float)$device['purchase_cost'], 2)) ?>
                                <?php else: ?>—<?php endif; ?>
                            </dd></div>
                            <div><dt>RMA</dt><dd>
                                <?php
                                $rmaNo = trim((string)($device['rma_number'] ?? ''));
                                $rmaSt = trim((string)($device['rma_status'] ?? ''));
                                if ($rmaNo === '' && ($rmaSt === '' || $rmaSt === 'none')): ?>
                                    —
                                <?php else: ?>
                                    <?= App::e($rmaNo !== '' ? $rmaNo : '—') ?>
                                    <?php if ($rmaSt !== '' && $rmaSt !== 'none'): ?>
                                        <span class="badge"><?= App::e($rmaSt) ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </dd></div>
                            <?php if (!empty($device['rma_notes'])): ?>
                            <div class="full"><dt>RMA notes</dt><dd><?= nl2br(App::e((string)$device['rma_notes'])) ?></dd></div>
                            <?php endif; ?>
                            <div><dt>Department owner</dt><dd>
                                <?php if (!empty($device['department_name'])): ?>
                                    <span class="dept-chip">
                                        <?php if ($deptColor !== ''): ?>
                                            <span class="dept-swatch sm" style="background:<?= App::e($deptColor) ?>"></span>
                                        <?php endif; ?>
                                        <?= App::e($device['department_name']) ?>
                                    </span>
                                <?php else: ?>—<?php endif; ?>
                            </dd></div>
                            <div><dt>Primary contact</dt><dd><?= App::e($contactName) ?></dd></div>
                            <div class="full"><dt>Tags</dt><dd>
                                <?php
                                $tags = array_filter(array_map('trim', explode(',', (string)($device['tags'] ?? ''))));
                                if ($tags):
                                    foreach ($tags as $tag): ?>
                                        <span class="badge badge-info" style="margin:0 .25rem .25rem 0"><?= App::e($tag) ?></span>
                                    <?php endforeach;
                                else: ?>
                                    —
                                <?php endif; ?>
                            </dd></div>
                        </dl>
                    </div>
                </div>

                <div class="card view-pane">
                    <div class="card-header flex-between" style="width:100%">
                        <h2 style="margin:0">Notes</h2>
                    </div>
                    <div class="card-body">
                        <?php if ($deviceNotes): ?>
                            <ul class="view-notes-list">
                                <?php foreach ($deviceNotes as $n): ?>
                                    <li>
                                        <div class="view-note-meta">
                                            <span><?= App::e($n['created_at'] ?? '') ?></span>
                                            <span><?= App::e($n['username'] ?? '—') ?></span>
                                        </div>
                                        <div class="view-note-text"><?= nl2br(App::e($n['note_text'] ?? '')) ?></div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p class="text-muted mb-1">No notes yet.</p>
                        <?php endif; ?>
                        <?php if (!empty($device['notes'])): ?>
                            <details class="mt-1">
                                <summary class="text-muted" style="cursor:pointer;font-size:.85rem">Legacy freeform notes</summary>
                                <pre class="view-legacy-notes"><?= App::e($device['notes']) ?></pre>
                            </details>
                        <?php endif; ?>
                        <?php if ($canEditThis): ?>
                        <form method="post" class="view-add-note">
                            <input type="hidden" name="_csrf" value="<?= App::e(App::csrfToken()) ?>">
                            <input type="hidden" name="action" value="add_note">
                            <input type="hidden" name="device_id" value="<?= (int)$device['device_id'] ?>">
                            <textarea class="form-control" name="note_text" rows="2" required placeholder="Add a note…"></textarea>
                            <button class="btn btn-sm btn-secondary" type="submit">Add note</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card view-pane" id="lifecycle-events">
                    <div class="card-header"><h2>Lifecycle &amp; chain of custody</h2></div>
                    <div class="card-body flush">
                        <?php
                        $eventLabels = class_exists('AssetLifecycleService')
                            ? AssetLifecycleService::eventLabels()
                            : [];
                        if ($lifecycleEvents): ?>
                            <table class="data">
                                <thead>
                                <tr><th>When</th><th>Type</th><th>Summary</th><th>By</th></tr>
                                </thead>
                                <tbody>
                                <?php foreach ($lifecycleEvents as $ev):
                                    $etype = (string)($ev['event_type'] ?? '');
                                    $elab = $eventLabels[$etype] ?? $etype;
                                    ?>
                                    <tr>
                                        <td class="text-muted" style="white-space:nowrap;font-size:.8rem">
                                            <?= App::e((string)($ev['occurred_at'] ?? '')) ?>
                                        </td>
                                        <td><span class="badge"><?= App::e($elab) ?></span></td>
                                        <td>
                                            <?= App::e((string)($ev['summary'] ?? '')) ?>
                                            <?php if (!empty($ev['notes'])): ?>
                                                <div class="text-muted" style="font-size:.8rem;margin-top:.2rem">
                                                    <?= nl2br(App::e((string)$ev['notes'])) ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($ev['from_value']) || !empty($ev['to_value'])): ?>
                                                <div class="text-muted" style="font-size:.75rem">
                                                    <?= App::e((string)($ev['from_value'] ?? '—')) ?>
                                                    → <?= App::e((string)($ev['to_value'] ?? '—')) ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= App::e((string)($ev['performed_by_name'] ?? '—')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php else: ?>
                            <p class="text-muted" style="padding:1rem;margin:0">
                                No lifecycle events yet. Status, location, ownership, warranty, PO, and RMA changes are logged automatically.
                            </p>
                        <?php endif; ?>
                        <?php if ($canEditThis && class_exists('AssetLifecycleService')): ?>
                        <form method="post" class="form-grid" style="padding:.85rem;border-top:1px solid var(--border, #334155)">
                            <input type="hidden" name="_csrf" value="<?= App::e(App::csrfToken()) ?>">
                            <input type="hidden" name="action" value="add_lifecycle_event">
                            <input type="hidden" name="device_id" value="<?= (int)$device['device_id'] ?>">
                            <div class="form-row"><label>Type</label>
                                <select class="form-control" name="event_type">
                                    <?php foreach ([
                                        AssetLifecycleService::EVENT_CUSTODY => 'Chain of custody',
                                        AssetLifecycleService::EVENT_RMA => 'RMA',
                                        AssetLifecycleService::EVENT_NOTE => 'Note',
                                        AssetLifecycleService::EVENT_OWNERSHIP => 'Ownership',
                                        AssetLifecycleService::EVENT_LOCATION => 'Location',
                                    ] as $ek => $el): ?>
                                        <option value="<?= App::e($ek) ?>"><?= App::e($el) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-row full"><label>Summary *</label>
                                <input class="form-control" name="event_summary" required
                                       placeholder="e.g. Handed to ITAD courier — BOL 12345"></div>
                            <div class="form-row full"><label>Notes</label>
                                <textarea class="form-control" name="event_notes" rows="2"
                                          placeholder="Optional detail"></textarea></div>
                            <div class="form-row">
                                <button class="btn btn-sm btn-secondary" type="submit">Log event</button>
                            </div>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card view-pane" id="device-power">
                    <div class="card-header"><h2>Power supplies</h2></div>
                    <div class="card-body flush">
                        <?php if ($numPower <= 0): ?>
                            <p class="text-muted" style="padding:1rem;margin:0">No power supplies defined. Add them when editing the device (or apply a template with PSUs).</p>
                        <?php else: ?>
                            <table class="data">
                                <thead>
                                <tr>
                                    <th>#</th><th>Name</th><th>Watts</th><th>Connector</th>
                                    <th>PDU</th><th>Plug #</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($powerSupplies as $i => $ps):
                                    $name = $ps['name'] ?? ('PSU-' . ($i + 1));
                                    $watts = $ps['watts'] ?? null;
                                    $conn = $ps['connector_type'] ?? null;
                                    $pduName = $ps['pdu_name'] ?? null;
                                    $pduIdLink = !empty($ps['pdu_id']) ? (int)$ps['pdu_id'] : 0;
                                    $plug = $ps['outlet_number'] ?? null;
                                    ?>
                                    <tr>
                                        <td><?= $i + 1 ?></td>
                                        <td><?= App::e($name) ?></td>
                                        <td><?= $watts !== null && $watts !== '' ? App::e((string)$watts) . ' W' : '—' ?></td>
                                        <td><?= $dash($conn) ?></td>
                                        <td><?php
                                            if ($pduName && $pduIdLink):
                                                ?><a href="<?= App::e(App::url('pages/power_pdus.php?id=' . $pduIdLink)) ?>"><?= App::e($pduName) ?></a><?php
                                            else:
                                                echo $dash($pduName);
                                            endif;
                                        ?></td>
                                        <td><?= $plug !== null && $plug !== '' ? '#' . App::e((string)$plug) : '—' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                </div>

                <?php
                $devTypeKey = strtolower((string)($device['device_type'] ?? ''));
                $isSwitchLike = str_contains($devTypeKey, 'switch')
                    || str_contains($devTypeKey, 'router')
                    || $devTypeKey === 'chassis'
                    || $devTypeKey === 'patch_panel';
                $connectedCableIds = [];
                foreach ($dataByNum as $dpRow) {
                    if (!empty($dpRow['cable_id'])) {
                        $connectedCableIds[] = (int)$dpRow['cable_id'];
                    }
                }
                $connectedCableIds = array_values(array_unique($connectedCableIds));
                $roomIdForPath = (int)($loc['room_id'] ?? 0);
                $fpBase = App::url('pages/floorplan.php');
                $canEditCablesHere = AuthManager::canEditCables($user)
                    || AuthManager::canEditInfrastructure($user)
                    || AuthManager::canManageDevices($user)
                    || AuthManager::isAdmin($user);

                // Raceway code map for path labels (this room + peer rooms)
                $pathCodeById = [];
                try {
                    $pathRows = Database::fetchAll(
                        'SELECT path_id, path_code, name, room_id FROM cable_paths
                         WHERE is_active = 1 OR is_active IS NULL
                         ORDER BY path_code, name'
                    );
                    foreach ($pathRows as $pr) {
                        $pid = (int)($pr['path_id'] ?? 0);
                        if ($pid < 1) {
                            continue;
                        }
                        $code = trim((string)($pr['path_code'] ?? ''));
                        if ($code === '') {
                            $code = trim((string)($pr['name'] ?? ('#' . $pid)));
                        }
                        $pathCodeById[$pid] = $code;
                    }
                } catch (Throwable $e) {
                    $pathCodeById = [];
                }
                $mediaPresetsDev = class_exists('CablePlantService') ? CablePlantService::mediaPresets() : [];
                $speedOptsDev = class_exists('CablePlantService') ? CablePlantService::speedOptions() : [];
                $racewaysForJs = [];
                try {
                    $racewayRows = Database::fetchAll(
                        'SELECT path_id, path_code, name, room_id, media_class, path_kind
                         FROM cable_paths
                         WHERE (is_active = 1 OR is_active IS NULL)
                         ORDER BY path_code, name'
                    );
                    foreach ($racewayRows as $rr) {
                        $code = trim((string)($rr['path_code'] ?? ''));
                        if ($code === '') {
                            $code = trim((string)($rr['name'] ?? ''));
                        }
                        $racewaysForJs[] = [
                            'path_id' => (int)$rr['path_id'],
                            'code' => $code,
                            'name' => (string)($rr['name'] ?? ''),
                            'room_id' => (int)($rr['room_id'] ?? 0),
                            'media_class' => (string)($rr['media_class'] ?? ''),
                            'path_kind' => (string)($rr['path_kind'] ?? ''),
                        ];
                    }
                } catch (Throwable $e) {
                    $racewaysForJs = [];
                }
                ?>
                <div class="card view-pane" id="deviceDataConnections">
                    <div class="card-header flex-between">
                        <h2>Data connections</h2>
                        <div class="flex gap-1" style="flex-wrap:wrap">
                            <?php if ($connectedCableIds && !$isSwitchLike): ?>
                                <a class="btn btn-secondary btn-sm"
                                   href="<?= App::e($fpBase . '?' . http_build_query(array_filter([
                                       'room_id' => $roomIdForPath > 0 ? $roomIdForPath : null,
                                       'device_id' => (int)$device['device_id'],
                                       'show_routes' => 1,
                                       'calculate' => 1,
                                   ]))) ?>"
                                   title="Draw all connection routes on the floor plan (assigned path or shortest raceway route)">
                                    Show cable paths
                                </a>
                            <?php elseif ($isSwitchLike && $connectedCableIds): ?>
                                <span class="text-muted" style="font-size:.78rem;align-self:center"
                                      title="Switches and routers need a path per connection">
                                    Pick a connection to show its path
                                </span>
                            <?php endif; ?>
                            <a class="btn btn-ghost btn-sm" href="<?= App::e(App::url('pages/cables.php')) ?>">Cabling</a>
                        </div>
                    </div>
                    <div class="card-body flush">
                        <?php if ($numData <= 0): ?>
                            <p class="text-muted" style="padding:1rem;margin:0">No data ports defined. Set “Number of Data ports” when editing.</p>
                        <?php else: ?>
                            <table class="data">
                                <thead>
                                <tr>
                                    <th>#</th><th>Label</th><th>Media</th><th>Speed</th>
                                    <th>Connected to</th><th>Raceway path</th><th></th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php for ($i = 1; $i <= $numData; $i++):
                                    $dp = $dataByNum[$i] ?? null;
                                    $peer = '—';
                                    if ($dp && !empty($dp['peer_device_id'])) {
                                        $peer = '<a href="' . App::e(App::url('pages/devices.php?id=' . (int)$dp['peer_device_id'])) . '">'
                                            . App::e($dp['peer_device_label'] ?? ('Device #' . $dp['peer_device_id']))
                                            . '</a>';
                                        if (!empty($dp['peer_port_label']) || !empty($dp['peer_port_number'])) {
                                            $peer .= ' <span class="text-muted">· '
                                                . App::e($dp['peer_port_label'] ?? ('Port ' . $dp['peer_port_number']))
                                                . '</span>';
                                        }
                                        if (!empty($dp['peer_cabinet_name'])) {
                                            $peer .= '<div class="text-muted" style="font-size:.72rem">'
                                                . App::e((string)$dp['peer_cabinet_name']) . '</div>';
                                        }
                                    }
                                    $routeLabel = '';
                                    $pathIdsLocal = [];
                                    if ($dp && !empty($dp['cable_id']) && class_exists('CableRouteService')) {
                                        $pathIdsLocal = CableRouteService::pathIdsFromPortPerspective([
                                            'path_route_json' => $dp['path_route_json'] ?? null,
                                            'path_id' => $dp['path_id'] ?? null,
                                            'a_port_id' => $dp['cable_a_port_id'] ?? null,
                                            'b_port_id' => $dp['cable_b_port_id'] ?? null,
                                        ], (int)$dp['port_id']);
                                        $routeLabel = CableRouteService::routeLabelFromPort(
                                            [
                                                'path_route_json' => $dp['path_route_json'] ?? null,
                                                'path_id' => $dp['path_id'] ?? null,
                                                'a_port_id' => $dp['cable_a_port_id'] ?? null,
                                                'b_port_id' => $dp['cable_b_port_id'] ?? null,
                                            ],
                                            (int)$dp['port_id'],
                                            $pathCodeById,
                                            (string)($dp['local_cabinet_name'] ?? $loc['cabinet_name'] ?? ''),
                                            (string)($dp['peer_cabinet_name'] ?? '')
                                        );
                                    }
                                    $pathCell = '—';
                                    if ($routeLabel !== '') {
                                        $pathCell = '<span style="font-size:.82rem" title="'
                                            . App::e($routeLabel) . '">' . App::e($routeLabel) . '</span>';
                                    } elseif ($dp && !empty($dp['cable_id'])) {
                                        $pathCell = '<span class="text-muted" style="font-size:.78rem">No path set</span>';
                                    }
                                    $actions = '';
                                    if ($dp && !empty($dp['cable_id'])) {
                                        $cid = (int)$dp['cable_id'];
                                        $pathHref = $fpBase . '?' . http_build_query(array_filter([
                                            'room_id' => $roomIdForPath > 0 ? $roomIdForPath : null,
                                            'cable_id' => $cid,
                                            'show_routes' => 1,
                                            'calculate' => 1,
                                        ]));
                                        $actions .= '<a class="btn btn-ghost btn-sm" href="' . App::e($pathHref)
                                            . '" title="Draw on floor plan">Show</a> ';
                                    }
                                    if ($canEditCablesHere && $dp && !empty($dp['port_id'])) {
                                        $actions .= '<button type="button" class="btn btn-secondary btn-sm btn-port-connect"
                                            data-port-id="' . (int)$dp['port_id'] . '"
                                            data-port-number="' . (int)($dp['port_number'] ?? $i) . '"
                                            data-port-label="' . App::e((string)($dp['label'] ?? ('Port ' . $i))) . '"
                                            data-media="' . App::e((string)($dp['cable_media'] ?? $dp['media_type'] ?? '')) . '"
                                            data-speed="' . App::e((string)($dp['cable_speed'] ?? $dp['speed'] ?? '')) . '"
                                            data-cable-id="' . (int)($dp['cable_id'] ?? 0) . '"
                                            data-cable-label="' . App::e((string)($dp['cable_label'] ?? '')) . '"
                                            data-peer-device="' . (int)($dp['peer_device_id'] ?? 0) . '"
                                            data-peer-port="' . (int)($dp['peer_port_id'] ?? 0) . '"
                                            data-local-cabinet="' . (int)($dp['local_cabinet_id'] ?? $device['cabinet_id'] ?? 0) . '"
                                            data-path-ids="' . App::e(implode(',', $pathIdsLocal)) . '"
                                            >' . (!empty($dp['cable_id']) ? 'Edit' : 'Connect') . '</button>';
                                    } elseif (!$dp) {
                                        $actions = '<span class="text-muted" style="font-size:.75rem">No port row</span>';
                                    }
                                    ?>
                                    <tr class="<?= $dp ? '' : 'row-empty' ?>">
                                        <td><?= $i ?></td>
                                        <td><?= App::e($dp['label'] ?? ('Port ' . $i)) ?></td>
                                        <td><?= $dash($dp['cable_media'] ?? $dp['media_type'] ?? null) ?></td>
                                        <td><?= $dash($dp['cable_speed'] ?? $dp['speed'] ?? null) ?></td>
                                        <td><?= $peer ?></td>
                                        <td style="max-width:18rem"><?= $pathCell ?></td>
                                        <td style="white-space:nowrap"><?= $actions ?></td>
                                    </tr>
                                <?php endfor; ?>
                                </tbody>
                            </table>
                            <p class="text-muted" style="font-size:.75rem;padding:.5rem 1rem;margin:0">
                                <strong>Connect / Edit</strong> sets the far-end port and ordered raceway hops
                                (e.g. RS-A → IRC-AB.1 → IRC-BC.1 → IRC-CD.1 → RS-D). One cable record links both
                                ends — the peer device shows the <em>exact reverse</em> path automatically.
                                <strong>Show</strong> draws the route on the floor plan.
                            </p>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($canEditCablesHere && $numData > 0): ?>
                <div class="modal-overlay" id="portConnectModal" hidden>
                    <div class="modal-panel modal-panel-glass modal-panel-glass-wide" role="dialog" aria-modal="true" aria-labelledby="portConnectTitle">
                        <div class="modal-header">
                            <h2 id="portConnectTitle">Connect port</h2>
                            <button type="button" class="modal-close" id="portConnectClose" aria-label="Close">&times;</button>
                        </div>
                        <div class="modal-body">
                            <p class="text-muted" style="font-size:.85rem;margin-top:0" id="portConnectSubtitle">
                                Link this port to a peer and document the multi-hop raceway run.
                            </p>
                            <div class="form-grid">
                                <div class="form-row full">
                                    <label>Peer device</label>
                                    <input class="form-control" type="search" id="pcPeerDeviceFilter" placeholder="Filter devices…" autocomplete="off">
                                    <select class="form-control" id="pcPeerDevice" size="8" style="margin-top:.35rem">
                                        <option value="">Loading devices…</option>
                                    </select>
                                </div>
                                <div class="form-row full">
                                    <label>Peer port</label>
                                    <select class="form-control" id="pcPeerPort">
                                        <option value="">— select device first —</option>
                                    </select>
                                </div>
                                <div class="form-row">
                                    <label>Media</label>
                                    <select class="form-control" id="pcMedia">
                                        <option value="">—</option>
                                        <?php foreach ($mediaPresetsDev as $mp): ?>
                                            <option value="<?= App::e($mp['value']) ?>"><?= App::e($mp['label']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-row">
                                    <label>Speed</label>
                                    <select class="form-control" id="pcSpeed">
                                        <option value="">—</option>
                                        <?php foreach ($speedOptsDev as $sp): ?>
                                            <option value="<?= App::e($sp) ?>"><?= App::e($sp) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-row full">
                                    <label>Cable label</label>
                                    <input class="form-control" id="pcCableLabel" placeholder="Optional tag / barcode">
                                </div>
                                <div class="form-row full">
                                    <label>Raceway network (for calculate + hop list)</label>
                                    <select class="form-control" id="pcRacewayNetwork">
                                        <option value="all">All raceways</option>
                                        <option value="fiber_u_channel" selected>Fiber U-channel</option>
                                        <option value="fiber">Fiber (U-channel + trough)</option>
                                        <option value="fiber_raceway">Fiber trough only</option>
                                        <option value="ladder">Ladder tray</option>
                                        <option value="conduit">Conduit</option>
                                    </select>
                                    <p class="text-muted" style="font-size:.72rem;margin:.2rem 0 0">
                                        Shortest-path uses only this network. Hop picker prefers matching raceways.
                                    </p>
                                </div>
                                <div class="form-row full">
                                    <label>Raceway path (local → peer order)</label>
                                    <div class="flex gap-1" style="flex-wrap:wrap;align-items:center;margin-bottom:.35rem">
                                        <select class="form-control" id="pcHopPick" style="flex:1;min-width:12rem">
                                            <option value="">— add raceway hop —</option>
                                        </select>
                                        <button type="button" class="btn btn-secondary btn-sm" id="pcHopAdd">Add hop</button>
                                        <button type="button" class="btn btn-secondary btn-sm" id="pcCalcPath"
                                                title="Shortest raceway sequence on the selected network">Calculate shortest path</button>
                                        <button type="button" class="btn btn-ghost btn-sm" id="pcHopClear">Clear</button>
                                    </div>
                                    <ol id="pcHopList" style="margin:.25rem 0 0;padding-left:1.25rem;font-size:.88rem;min-height:2rem"></ol>
                                    <p class="text-muted" style="font-size:.75rem;margin:.35rem 0 0" id="pcHopHint">
                                        Example: RS-A → IRC-AB.1 → IRC-BC.1 → IRC-CD.1 → RS-D
                                    </p>
                                </div>
                            </div>
                            <div id="pcError" class="alert alert-error" hidden style="margin-top:.75rem"></div>
                        </div>
                        <div class="modal-footer flex gap-1" style="justify-content:flex-end;flex-wrap:wrap">
                            <button type="button" class="btn btn-danger btn-sm" id="pcDisconnect" hidden>Disconnect</button>
                            <button type="button" class="btn btn-ghost" id="pcCancel">Cancel</button>
                            <button type="button" class="btn btn-primary" id="pcSave">Save connection</button>
                        </div>
                    </div>
                </div>
                <script>
                (function () {
                    var deviceId = <?= (int)$device['device_id'] ?>;
                    var localCabinetId = <?= (int)($device['cabinet_id'] ?? 0) ?>;
                    var localRoomId = <?= (int)$roomIdForPath ?>;
                    var raceways = <?= json_encode($racewaysForJs, JSON_UNESCAPED_UNICODE) ?>;
                    var modal = document.getElementById('portConnectModal');
                    if (!modal || !window.ColdAisle) return;

                    var state = {
                        localPortId: 0,
                        localPortLabel: '',
                        cableId: 0,
                        hopIds: [],
                        devices: [],
                        peerCabinetId: 0,
                    };

                    var el = {
                        title: document.getElementById('portConnectTitle'),
                        sub: document.getElementById('portConnectSubtitle'),
                        filter: document.getElementById('pcPeerDeviceFilter'),
                        device: document.getElementById('pcPeerDevice'),
                        port: document.getElementById('pcPeerPort'),
                        media: document.getElementById('pcMedia'),
                        speed: document.getElementById('pcSpeed'),
                        label: document.getElementById('pcCableLabel'),
                        network: document.getElementById('pcRacewayNetwork'),
                        hopPick: document.getElementById('pcHopPick'),
                        hopList: document.getElementById('pcHopList'),
                        hopHint: document.getElementById('pcHopHint'),
                        err: document.getElementById('pcError'),
                        disc: document.getElementById('pcDisconnect'),
                        save: document.getElementById('pcSave'),
                    };

                    function hopMatchesNetwork(r, net) {
                        net = String(net || 'all').toLowerCase();
                        if (!net || net === 'all') return true;
                        var k = String(r.path_kind || '').toLowerCase();
                        if (k === 'fiber_trough') k = 'fiber_raceway';
                        if (k === 'tray') k = 'ladder';
                        if (net === 'fiber') return k === 'fiber_u_channel' || k === 'fiber_raceway';
                        if (net === 'ladder') return k === 'ladder' || k === 'raceway';
                        return k === net;
                    }

                    function showErr(msg) {
                        if (!el.err) return;
                        if (!msg) { el.err.hidden = true; el.err.textContent = ''; return; }
                        el.err.hidden = false;
                        el.err.textContent = msg;
                    }

                    function racewayById(id) {
                        id = Number(id);
                        for (var i = 0; i < raceways.length; i++) {
                            if (Number(raceways[i].path_id) === id) return raceways[i];
                        }
                        return null;
                    }

                    function fillHopPick() {
                        if (!el.hopPick) return;
                        var preferRoom = localRoomId || 0;
                        var net = el.network ? el.network.value : 'all';
                        var opts = raceways.slice().filter(function (r) {
                            return hopMatchesNetwork(r, net);
                        }).sort(function (a, b) {
                            var ar = Number(a.room_id) === preferRoom ? 0 : 1;
                            var br = Number(b.room_id) === preferRoom ? 0 : 1;
                            if (ar !== br) return ar - br;
                            return String(a.code).localeCompare(String(b.code));
                        });
                        // If filter emptied the list, fall back to all
                        if (!opts.length && net !== 'all') {
                            opts = raceways.slice().sort(function (a, b) {
                                return String(a.code).localeCompare(String(b.code));
                            });
                        }
                        el.hopPick.innerHTML = '<option value="">— add raceway hop —</option>';
                        opts.forEach(function (r) {
                            var o = document.createElement('option');
                            o.value = String(r.path_id);
                            var kindTag = r.path_kind ? (' [' + r.path_kind.replace('fiber_', '') + ']') : '';
                            o.textContent = r.code + kindTag + (r.name && r.name !== r.code ? (' · ' + r.name) : '');
                            el.hopPick.appendChild(o);
                        });
                    }

                    function renderHops() {
                        if (!el.hopList) return;
                        el.hopList.innerHTML = '';
                        state.hopIds.forEach(function (id, idx) {
                            var r = racewayById(id);
                            var li = document.createElement('li');
                            li.style.marginBottom = '.25rem';
                            var label = r ? r.code : ('#' + id);
                            li.innerHTML =
                                '<strong>' + label + '</strong> ' +
                                '<button type="button" class="btn btn-ghost btn-sm hop-up" data-i="' + idx + '" title="Move up">↑</button>' +
                                '<button type="button" class="btn btn-ghost btn-sm hop-down" data-i="' + idx + '" title="Move down">↓</button>' +
                                '<button type="button" class="btn btn-ghost btn-sm hop-rm" data-i="' + idx + '" title="Remove">×</button>';
                            el.hopList.appendChild(li);
                        });
                        if (el.hopHint) {
                            var codes = state.hopIds.map(function (id) {
                                var r = racewayById(id);
                                return r ? r.code : ('#' + id);
                            });
                            el.hopHint.textContent = codes.length
                                ? ('Path: ' + codes.join(' → ') + '  ·  peer end will show the reverse order')
                                : 'Example: RS-A → IRC-AB.1 → IRC-BC.1 → IRC-CD.1 → RS-D';
                        }
                    }

                    el.hopList && el.hopList.addEventListener('click', function (e) {
                        var t = e.target;
                        if (!t || !t.getAttribute) return;
                        var i = Number(t.getAttribute('data-i'));
                        if (t.classList.contains('hop-rm')) {
                            state.hopIds.splice(i, 1);
                            renderHops();
                        } else if (t.classList.contains('hop-up') && i > 0) {
                            var tmp = state.hopIds[i - 1];
                            state.hopIds[i - 1] = state.hopIds[i];
                            state.hopIds[i] = tmp;
                            renderHops();
                        } else if (t.classList.contains('hop-down') && i < state.hopIds.length - 1) {
                            var tmp2 = state.hopIds[i + 1];
                            state.hopIds[i + 1] = state.hopIds[i];
                            state.hopIds[i] = tmp2;
                            renderHops();
                        }
                    });

                    document.getElementById('pcHopAdd') && document.getElementById('pcHopAdd').addEventListener('click', function () {
                        var v = Number(el.hopPick && el.hopPick.value);
                        if (!(v > 0)) return;
                        state.hopIds.push(v);
                        renderHops();
                        if (el.hopPick) el.hopPick.value = '';
                    });
                    document.getElementById('pcHopClear') && document.getElementById('pcHopClear').addEventListener('click', function () {
                        state.hopIds = [];
                        renderHops();
                    });

                    function setSelectValue(sel, val) {
                        if (!sel) return;
                        var s = val == null ? '' : String(val);
                        for (var i = 0; i < sel.options.length; i++) {
                            if (sel.options[i].value === s) { sel.selectedIndex = i; return; }
                        }
                    }

                    function renderDeviceOptions(filter) {
                        filter = (filter || '').toLowerCase().trim();
                        if (!el.device) return;
                        var cur = el.device.value;
                        el.device.innerHTML = '';
                        var blank = document.createElement('option');
                        blank.value = '';
                        blank.textContent = '— select peer device —';
                        el.device.appendChild(blank);
                        state.devices.forEach(function (d) {
                            if (Number(d.device_id) === deviceId) return;
                            var lab = String(d.label || '') + (d.cabinet_name ? (' · ' + d.cabinet_name) : '');
                            if (filter && lab.toLowerCase().indexOf(filter) < 0) return;
                            var o = document.createElement('option');
                            o.value = String(d.device_id);
                            o.textContent = lab;
                            o.setAttribute('data-cabinet', String(d.cabinet_id || 0));
                            el.device.appendChild(o);
                        });
                        if (cur) setSelectValue(el.device, cur);
                    }

                    function loadDevices() {
                        return ColdAisle.api('api/devices.php').then(function (data) {
                            state.devices = data.devices || [];
                            renderDeviceOptions(el.filter ? el.filter.value : '');
                        });
                    }

                    function loadPeerPorts(peerDeviceId, selectPortId) {
                        if (!el.port) return Promise.resolve();
                        el.port.innerHTML = '<option value="">Loading…</option>';
                        if (!(peerDeviceId > 0)) {
                            el.port.innerHTML = '<option value="">— select device first —</option>';
                            return Promise.resolve();
                        }
                        return ColdAisle.api('api/ports.php?device_id=' + encodeURIComponent(peerDeviceId)).then(function (data) {
                            var ports = (data.ports || []).filter(function (p) {
                                return String(p.port_type || 'data') === 'data';
                            });
                            el.port.innerHTML = '';
                            var blank = document.createElement('option');
                            blank.value = '';
                            blank.textContent = '— select port —';
                            el.port.appendChild(blank);
                            ports.forEach(function (p) {
                                var busy = p.cable_id && Number(p.cable_id) > 0
                                    && Number(p.peer_port_id || 0) !== state.localPortId;
                                var o = document.createElement('option');
                                o.value = String(p.port_id);
                                o.textContent = (p.label || ('Port ' + p.port_number))
                                    + (p.speed ? (' · ' + p.speed) : '')
                                    + (busy ? ' (in use)' : '');
                                if (busy) o.disabled = true;
                                el.port.appendChild(o);
                            });
                            if (selectPortId) setSelectValue(el.port, selectPortId);
                        }).catch(function (e) {
                            el.port.innerHTML = '<option value="">' + ((e && e.message) || 'Failed to load ports') + '</option>';
                        });
                    }

                    el.device && el.device.addEventListener('change', function () {
                        var id = Number(el.device.value || 0);
                        var opt = el.device.options[el.device.selectedIndex];
                        state.peerCabinetId = opt ? Number(opt.getAttribute('data-cabinet') || 0) : 0;
                        loadPeerPorts(id, 0);
                    });
                    el.filter && el.filter.addEventListener('input', function () {
                        renderDeviceOptions(el.filter.value);
                    });

                    el.network && el.network.addEventListener('change', function () { fillHopPick(); });

                    document.getElementById('pcCalcPath') && document.getElementById('pcCalcPath').addEventListener('click', function () {
                        var fromCab = localCabinetId || 0;
                        var toCab = state.peerCabinetId || 0;
                        // If peer port selected, resolve cabinet from device list
                        if (!(toCab > 0) && el.device && el.device.value) {
                            var o = el.device.options[el.device.selectedIndex];
                            toCab = o ? Number(o.getAttribute('data-cabinet') || 0) : 0;
                        }
                        if (!(fromCab > 0) || !(toCab > 0)) {
                            showErr('Both devices need cabinets on the floor plan to calculate a path.');
                            return;
                        }
                        if (fromCab === toCab) {
                            showErr('Same cabinet — no raceway path needed for intra-rack links. Clear hops or leave empty.');
                            return;
                        }
                        showErr('');
                        var net = el.network ? el.network.value : 'all';
                        ColdAisle.api('api/cables.php?entity=routes', {
                            method: 'POST',
                            body: {
                                action: 'calculate',
                                from_cabinet_id: fromCab,
                                to_cabinet_id: toCab,
                                network: net,
                            },
                        }).then(function (data) {
                            state.hopIds = (data.path_ids || []).map(Number).filter(function (n) { return n > 0; });
                            renderHops();
                            ColdAisle.toast(data.message || 'Path calculated', 'success');
                        }).catch(function (e) {
                            showErr((e && e.message) || 'No route found');
                        });
                    });

                    function openModal(btn) {
                        state.localPortId = Number(btn.getAttribute('data-port-id') || 0);
                        state.localPortLabel = btn.getAttribute('data-port-label') || '';
                        state.cableId = Number(btn.getAttribute('data-cable-id') || 0);
                        state.hopIds = String(btn.getAttribute('data-path-ids') || '')
                            .split(',').map(Number).filter(function (n) { return n > 0; });
                        var peerDev = Number(btn.getAttribute('data-peer-device') || 0);
                        var peerPort = Number(btn.getAttribute('data-peer-port') || 0);
                        localCabinetId = Number(btn.getAttribute('data-local-cabinet') || localCabinetId) || localCabinetId;

                        if (el.title) {
                            el.title.textContent = (state.cableId > 0 ? 'Edit connection · ' : 'Connect · ')
                                + state.localPortLabel;
                        }
                        if (el.sub) {
                            el.sub.textContent = 'Document the far end and ordered raceway hops from this port toward the peer. '
                                + 'Saving links both ends; the peer shows the reverse path.';
                        }
                        setSelectValue(el.media, btn.getAttribute('data-media') || '');
                        setSelectValue(el.speed, btn.getAttribute('data-speed') || '');
                        if (el.label) el.label.value = btn.getAttribute('data-cable-label') || '';
                        if (el.disc) el.disc.hidden = !(state.cableId > 0);
                        showErr('');
                        fillHopPick();
                        renderHops();
                        modal.hidden = false;

                        loadDevices().then(function () {
                            if (peerDev > 0) {
                                setSelectValue(el.device, peerDev);
                                var o = el.device && el.device.options[el.device.selectedIndex];
                                state.peerCabinetId = o ? Number(o.getAttribute('data-cabinet') || 0) : 0;
                                return loadPeerPorts(peerDev, peerPort);
                            }
                            return loadPeerPorts(0, 0);
                        }).catch(function (e) {
                            showErr((e && e.message) || 'Could not load devices');
                        });
                    }

                    function closeModal() {
                        modal.hidden = true;
                    }

                    document.querySelectorAll('.btn-port-connect').forEach(function (btn) {
                        btn.addEventListener('click', function () { openModal(btn); });
                    });
                    document.getElementById('portConnectClose') && document.getElementById('portConnectClose').addEventListener('click', closeModal);
                    document.getElementById('pcCancel') && document.getElementById('pcCancel').addEventListener('click', closeModal);
                    modal.addEventListener('click', function (e) {
                        if (e.target === modal) closeModal();
                    });

                    el.save && el.save.addEventListener('click', function () {
                        var peerPortId = Number(el.port && el.port.value);
                        if (!(state.localPortId > 0) || !(peerPortId > 0)) {
                            showErr('Select a peer device and port.');
                            return;
                        }
                        el.save.disabled = true;
                        showErr('');
                        ColdAisle.api('api/cables.php?entity=connection', {
                            method: 'POST',
                            body: {
                                action: 'upsert',
                                local_port_id: state.localPortId,
                                peer_port_id: peerPortId,
                                path_ids: state.hopIds.slice(),
                                route_source: 'manual',
                                media_type: el.media ? el.media.value : '',
                                speed: el.speed ? el.speed.value : '',
                                cable_label: el.label ? el.label.value : '',
                                sync_port_attrs: true,
                            },
                        }).then(function (data) {
                            el.save.disabled = false;
                            ColdAisle.toast(data.message || 'Connection saved', 'success');
                            window.location.reload();
                        }).catch(function (e) {
                            el.save.disabled = false;
                            showErr((e && e.message) || 'Save failed');
                        });
                    });

                    el.disc && el.disc.addEventListener('click', function () {
                        if (!confirm('Disconnect this port? The peer end will also be cleared.')) return;
                        el.disc.disabled = true;
                        ColdAisle.api('api/cables.php?entity=connection', {
                            method: 'POST',
                            body: { action: 'disconnect', port_id: state.localPortId },
                        }).then(function (data) {
                            ColdAisle.toast(data.message || 'Disconnected', 'success');
                            window.location.reload();
                        }).catch(function (e) {
                            el.disc.disabled = false;
                            showErr((e && e.message) || 'Disconnect failed');
                        });
                    });
                })();
                </script>
                <?php endif; ?>

                <?php
                $canEditEnv = AuthManager::canEditCooling($user);
                $canViewEnv = AuthManager::can($user, 'view_cooling');
                if ($envSensors || $isEnvHostType):
                    require_once dirname(__DIR__) . '/includes/cooling_helpers.php';
                    $envKinds = env_sensor_kinds();
                    $envPlacements = env_sensor_placements();
                ?>
                <div class="card view-pane" id="deviceEnvCard">
                    <div class="card-header flex-between">
                        <h2>Environment</h2>
                        <div class="flex gap-1" style="flex-wrap:wrap">
                            <?php if ($canEditEnv): ?>
                            <button type="button" class="btn btn-primary btn-sm"
                                    data-ca-modal-open="addEnvSensorDevice"
                                    id="btnAddEnvSensorDevice">
                                Add sensor
                            </button>
                            <?php endif; ?>
                            <?php if ($canViewEnv): ?>
                            <a class="btn btn-secondary btn-sm"
                               href="<?= App::e(App::url('pages/env_sensors.php?device_id=' . (int)$device['device_id'])) ?>">
                                All sensors
                            </a>
                            <a class="btn btn-ghost btn-sm" href="<?= App::e(App::url('pages/cooling.php')) ?>">Cooling dashboard</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body" style="<?= $envSensors ? 'padding:0' : '' ?>">
                        <?php if (!$envSensors): ?>
                            <p class="text-muted mb-0" style="font-size:.88rem">
                                No environmental points linked to this device yet.
                                <?php if ($canEditEnv): ?>
                                    Use <strong>Add sensor</strong> to create probes here (popup).
                                    SNMP OIDs are optional — the site template on this device feeds values later.
                                <?php elseif ($isEnvHostType): ?>
                                    This is an environmental host — ask an editor to add probes, or open Cooling → Env sensors.
                                <?php else: ?>
                                    Link sensors with host type <strong>Device</strong> to attach probes here.
                                <?php endif; ?>
                            </p>
                        <?php else: ?>
                            <table class="table table-sm">
                                <thead>
                                <tr>
                                    <th>Sensor</th>
                                    <th>Kind</th>
                                    <th>Placement</th>
                                    <th>Last value</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($envSensors as $es):
                                    $ev = $es['last_value'] !== null && $es['last_value'] !== '' ? (float)$es['last_value'] : null;
                                    $est = env_sensor_threshold_status($ev, $es);
                                    $ebadge = match ($est) {
                                        'crit' => 'badge-danger',
                                        'warn' => 'badge-warning',
                                        'ok' => 'badge-success',
                                        default => 'badge-muted',
                                    };
                                    ?>
                                    <tr>
                                        <td>
                                            <a href="<?= App::e(App::url('pages/env_sensors.php?id=' . (int)$es['sensor_id'])) ?>">
                                                <?= App::e($es['name']) ?>
                                            </a>
                                        </td>
                                        <td><?= App::e($envKinds[$es['sensor_kind'] ?? ''] ?? ($es['sensor_kind'] ?? '—')) ?></td>
                                        <td class="text-muted" style="font-size:.85rem">
                                            <?= App::e($envPlacements[$es['placement'] ?? ''] ?? ($es['placement'] ?? '—')) ?>
                                        </td>
                                        <td>
                                            <?php if ($ev !== null): ?>
                                                <?php
                                                $ekind = (string)($es['sensor_kind'] ?? '');
                                                $edisp = $ev;
                                                $eunit = (string)($es['unit'] ?? '');
                                                if ($ekind !== 'humidity' && class_exists('TempUnitService')
                                                    && TempUnitService::isTempKind($ekind)
                                                ) {
                                                    $edisp = TempUnitService::fromC($ev) ?? $ev;
                                                    $eunit = TempUnitService::symbol();
                                                }
                                                ?>
                                                <?= App::e(rtrim(rtrim(number_format((float)$edisp, 2, '.', ''), '0'), '.')) ?>
                                                <?php
                                                $eh = $es['last_humidity'] ?? null;
                                                if ($ekind === 'temp_humidity' && $eh !== null && $eh !== ''):
                                                    ?>
                                                    <?= App::e(class_exists('TempUnitService') ? TempUnitService::symbol() : '°C') ?>
                                                    / <?= App::e(rtrim(rtrim(number_format((float)$eh, 1, '.', ''), '0'), '.')) ?>%RH
                                                <?php else: ?>
                                                    <?= App::e($eunit) ?>
                                                <?php endif; ?>
                                                <span class="badge <?= $ebadge ?>"><?= App::e($est) ?></span>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <p class="text-muted" style="font-size:.75rem;padding:.5rem 1rem;margin:0">
                                Metrics are stored on env sensors. SNMP Discover / site templates on this device will feed values in a later poll slice.
                            </p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($canEditEnv):
                    // Dropdown data for shared add-sensor modal
                    $kinds = env_sensor_kinds();
                    $hosts = env_sensor_hosts();
                    $placements = env_sensor_placements();
                    $rooms = [];
                    $coolingUnits = [];
                    $pdus = [];
                    $cabinets = [];
                    $devices = [];
                    try {
                        $rooms = Database::fetchAll(
                            'SELECT r.room_id, r.name, dc.name AS dc_name
                             FROM rooms r
                             INNER JOIN datacenters dc ON dc.datacenter_id = r.datacenter_id
                             ORDER BY dc.name, r.name'
                        );
                        $coolingUnits = Database::fetchAll(
                            'SELECT cooling_unit_id, name FROM cooling_units WHERE is_active = 1 ORDER BY name'
                        );
                        $pdus = Database::fetchAll(
                            'SELECT pdu_id, name FROM pdus WHERE is_active = 1 ORDER BY name'
                        );
                        $cabinets = Database::fetchAll(
                            'SELECT cabinet_id, name FROM cabinets WHERE is_active = 1 ORDER BY name'
                        );
                        $devices = Database::fetchAll(
                            "SELECT device_id, label, device_type, cabinet_id, position_u, manufacturer, model, mgmt_ip, primary_ip
                             FROM devices WHERE is_active = 1
                             ORDER BY
                               CASE WHEN device_type IN ('env_monitor','env_module') THEN 0 ELSE 1 END,
                               label"
                        );
                    } catch (Throwable $e) {
                        // partial ok
                    }
                    $edit = [
                        'host_type' => 'device',
                        'device_id' => (int)$device['device_id'],
                        'cabinet_id' => !empty($device['cabinet_id']) ? (int)$device['cabinet_id'] : null,
                        'sensor_kind' => 'temp_humidity',
                        'unit' => '°C / %RH',
                    ];
                    $modalId = 'addEnvSensorDevice';
                    $autoOpen = false;
                    require __DIR__ . '/_env_sensor_add_modal.php';
                endif; ?>
                <?php endif; ?>

                <?php if (!empty($devIsFirewall)): ?>
                <?php
                    require_once dirname(__DIR__) . '/src/Services/FirewallHistory.php';
                    $fwMatch = FirewallHistory::matchDevice(
                        (int)$device['device_id'],
                        isset($device['mgmt_ip']) ? (string)$device['mgmt_ip'] : null,
                        isset($device['primary_ip']) ? (string)$device['primary_ip'] : null
                    );
                    $canViewFw = AuthManager::can($user, 'view_firewalls');
                    $canEditFw = AuthManager::can($user, 'edit_firewalls');
                ?>
                <div class="card view-pane" id="deviceFirewallCard">
                    <div class="card-header"><h2>Firewall</h2></div>
                    <div class="card-body">
                        <p style="margin-top:0">SNMP for this firewall is on the Firewalls page. This record keeps the rack location. Charts, interface status, and credentials stay with the firewall.</p>
                        <?php if ($fwMatch && $canViewFw): ?>
                            <p>
                                <a class="btn btn-primary" href="<?= App::e(App::url('pages/firewalls.php?id=' . (int)$fwMatch['firewall_id'])) ?>">
                                    Open <?= App::e((string)($fwMatch['name'] ?? 'firewall')) ?>
                                </a>
                            </p>
                            <?php if (($fwMatch['match'] ?? '') === 'ip' && empty($fwMatch['device_id'])): ?>
                                <p class="text-muted">This address matches that firewall. Open it and choose this rack device to link them.</p>
                            <?php elseif (($fwMatch['match'] ?? '') === 'ip' && (int)($fwMatch['device_id'] ?? 0) !== (int)$device['device_id']): ?>
                                <p class="text-muted">This address is already linked to another rack device.</p>
                            <?php endif; ?>
                        <?php elseif (!$fwMatch && $canEditFw): ?>
                            <p>
                                <a class="btn btn-primary" href="<?= App::e(App::url('pages/firewalls.php?action=new&device_id=' . (int)$device['device_id'])) ?>">
                                    Add this firewall
                                </a>
                            </p>
                        <?php else: ?>
                            <p class="text-muted">No firewall is linked yet.</p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php elseif (!empty($device['snmp_version'])
                    || !empty($device['snmp_v3_profile_id'])
                    || !empty($device['snmp_v3_user'])
                    || !empty($device['snmp_site_template_id'])):
                    $siteTpl = null;
                    $siteTplId = (int)($device['snmp_site_template_id'] ?? 0);
                    if ($siteTplId > 0) {
                        try {
                            $siteTpl = Database::fetchOne(
                                'SELECT template_id, name, vendor, model, oid_map, source, updated_at
                                 FROM snmp_site_oid_templates WHERE template_id = ?',
                                [$siteTplId]
                            ); // name kept for uniqueness; UI shows vendor/model
                        } catch (Throwable $e) {
                            $siteTpl = null;
                        }
                    }
                    $siteOidCount = 0;
                    if ($siteTpl && !empty($siteTpl['oid_map'])) {
                        $m = json_decode((string)$siteTpl['oid_map'], true);
                        if (is_array($m)) {
                            foreach ($m as $k => $v) {
                                if (!is_string($k) || str_starts_with($k, '_')) {
                                    continue;
                                }
                                if (is_string($v) && $v !== '') {
                                    $siteOidCount++;
                                }
                            }
                        }
                    }
                    $autoPoll = !empty($device['snmp_auto_poll']);
                    $snmpPrereqs = SnmpDiscover::discoverPrereqs($device);
                    $discoverHost = $snmpPrereqs['host'];
                    $usesIdracHost = !empty($snmpPrereqs['uses_idrac']);
                    $discoverReady = $snmpPrereqs['ok'];
                    $canSnmpActions = $canEditThis || AuthManager::canEditSnmp($user);
                    $idracWebUrlSnmp = null;
                    if ($usesIdracHost || trim((string)($device['idrac_host'] ?? '')) !== '') {
                        $idracWebUrlSnmp = SnmpDiscover::idracWebUrl($device['idrac_host'] ?? null);
                    }
                ?>
                <div class="card view-pane" id="deviceSnmpCard">
                    <div class="card-header flex-between">
                        <h2>SNMP</h2>
                        <?php if ($canSnmpActions): ?>
                        <div class="flex gap-1" style="align-items:center;flex-wrap:wrap">
                            <label class="snmp-toggle" title="<?= $siteTplId > 0
                                ? 'Include this device in the SNMP scheduler (site OID template)'
                                : 'Run Discover OIDs first to assign a site template' ?>">
                                <input type="checkbox" id="snmpAutoPollToggle"
                                    <?= $autoPoll ? 'checked' : '' ?>
                                    <?= $siteTplId > 0 ? '' : 'disabled' ?>>
                                <span class="snmp-switch" aria-hidden="true"></span>
                                <span class="snmp-toggle-label" id="snmpAutoPollLabel">
                                    Scheduled poll <?= $autoPoll ? 'on' : 'off' ?>
                                </span>
                            </label>
                            <button type="button" class="btn btn-secondary btn-sm" id="btnSnmpDiscover"
                                title="<?= $discoverReady
                                    ? 'Walk SNMP and propose a site OID template'
                                    : 'Needs manufacturer, model, and iDRAC/IP — click for details' ?>">
                                Discover OIDs
                            </button>
                            <button type="button" class="btn btn-primary btn-sm" id="btnSnmpPollNow"
                                <?= $siteTplId > 0 ? '' : 'disabled title="Assign a site OID template first (Discover OIDs)"' ?>>
                                Poll now
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="card-body">
                        <?php
                        $snmpProfName = null;
                        $snmpProfIdView = (int)($device['snmp_v3_profile_id'] ?? 0);
                        if ($snmpProfIdView > 0) {
                            try {
                                $snmpProfName = Database::fetchValue(
                                    'SELECT name FROM snmp_v3_profiles WHERE profile_id = ?',
                                    [$snmpProfIdView]
                                );
                            } catch (Throwable $e) {
                                $snmpProfName = null;
                            }
                        }
                        $viewSnmpVer = strtolower(trim((string)($device['snmp_version'] ?? '')));
                        if (in_array($viewSnmpVer, ['v3', '3', '3.0'], true)) {
                            $viewSnmpVer = '3';
                        } elseif (in_array($viewSnmpVer, ['v2c', '2c', '2', 'v2'], true)) {
                            $viewSnmpVer = '2c';
                        } elseif (in_array($viewSnmpVer, ['v1', '1'], true)) {
                            $viewSnmpVer = '1';
                        }
                        $isV3 = $viewSnmpVer === '3'
                            || !empty($device['snmp_v3_profile_id'])
                            || !empty($device['snmp_v3_user']);
                        ?>
                        <dl class="view-dl">
                            <div><dt>Version</dt><dd><?= App::e($viewSnmpVer !== '' ? $viewSnmpVer : (string)$device['snmp_version']) ?></dd></div>
                            <div><dt>SNMP host</dt><dd>
                                <?php if ($discoverHost !== ''): ?>
                                    <?= App::e($discoverHost) ?>
                                    <?php if ($usesIdracHost): ?>
                                        <span class="badge badge-info" style="margin-left:.35rem">iDRAC</span>
                                        <?php if ($idracWebUrlSnmp): ?>
                                            · <a href="<?= App::e($idracWebUrlSnmp) ?>" target="_blank" rel="noopener noreferrer">Open iDRAC</a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </dd></div>
                            <?php if ($isV3): ?>
                            <div><dt>v3 profile</dt><dd>
                                <?php if ($snmpProfName): ?>
                                    <?= App::e((string)$snmpProfName) ?>
                                <?php elseif ($snmpProfIdView > 0): ?>
                                    #<?= $snmpProfIdView ?>
                                <?php else: ?>
                                    <span class="text-muted">Manual (no profile)</span>
                                <?php endif; ?>
                            </dd></div>
                            <div><dt>v3 user</dt><dd><?= App::e((string)($device['snmp_v3_user'] ?? '—') ?: '—') ?></dd></div>
                            <div><dt>Security level</dt><dd><?= App::e((string)($device['snmp_v3_sec_level'] ?? '—') ?: '—') ?></dd></div>
                            <div><dt>Auth / Priv</dt><dd>
                                <?= App::e((string)($device['snmp_v3_auth_proto'] ?? '—') ?: '—') ?>
                                / <?= App::e((string)($device['snmp_v3_priv_proto'] ?? '—') ?: '—') ?>
                                <?php if (!empty($device['snmp_v3_auth_pass'])): ?> · auth ••••<?php endif; ?>
                                <?php if (!empty($device['snmp_v3_priv_pass'])): ?> · priv ••••<?php endif; ?>
                            </dd></div>
                            <?php if (!empty($device['snmp_v3_context'])): ?>
                            <div><dt>Context</dt><dd><?= App::e((string)$device['snmp_v3_context']) ?></dd></div>
                            <?php endif; ?>
                            <?php if (!empty($device['snmp_engine_id'])): ?>
                            <div><dt>Engine ID</dt><dd><code><?= App::e((string)$device['snmp_engine_id']) ?></code></dd></div>
                            <?php endif; ?>
                            <?php endif; ?>
                            <div><dt>Site OID template</dt><dd id="snmpTplName">
                                <?php if ($siteTpl):
                                    $devTplLabel = trim(($siteTpl['vendor'] ?? '') . ' / ' . ($siteTpl['model'] ?? ''), ' /');
                                    if ($devTplLabel === '') {
                                        $devTplLabel = (string)($siteTpl['name'] ?? '');
                                    }
                                    ?>
                                    <strong><?= App::e($devTplLabel) ?></strong>
                                <?php else: ?>
                                    <span class="text-muted">None — run Discover OIDs</span>
                                <?php endif; ?>
                                · <a href="<?= App::e(App::url('pages/snmp.php#oid-templates')) ?>">OID templates</a>
                            </dd></div>
                            <div><dt>Last poll</dt><dd id="snmpLastPoll">
                                <?php
                                if (!empty($device['snmp_last_poll_at'])) {
                                    echo App::e((string)$device['snmp_last_poll_at']);
                                    $bits = [];
                                    if ($device['snmp_last_poll_watts'] !== null && $device['snmp_last_poll_watts'] !== '') {
                                        $w = (float)$device['snmp_last_poll_watts'];
                                        $bits[] = $w >= 1000
                                            ? number_format($w / 1000, 3) . ' kW'
                                            : rtrim(rtrim(sprintf('%.2F', $w), '0'), '.') . ' W';
                                    }
                                    if ($device['snmp_last_poll_amps'] !== null && $device['snmp_last_poll_amps'] !== '') {
                                        $bits[] = rtrim(rtrim(sprintf('%.2F', (float)$device['snmp_last_poll_amps']), '0'), '.') . ' A';
                                    }
                                    if ($bits) {
                                        echo ' · ' . App::e(implode(' · ', $bits));
                                    }
                                } else {
                                    echo '—';
                                }
                                ?>
                            </dd></div>
                        </dl>
                        <?php
                        $liveMetrics = [];
                        if (!empty($device['last_poll_json'])) {
                            $liveSnap = json_decode((string)$device['last_poll_json'], true);
                            if (is_array($liveSnap) && !empty($liveSnap['metrics']) && is_array($liveSnap['metrics'])) {
                                $liveMetrics = $liveSnap['metrics'];
                            }
                        }
                        $oidMapLive = [];
                        if ($siteTpl && !empty($siteTpl['oid_map'])) {
                            $oidMapLive = json_decode((string)$siteTpl['oid_map'], true) ?: [];
                            if (!is_array($oidMapLive)) {
                                $oidMapLive = [];
                            }
                        }
                        $liveRows = [];
                        $chartKeys = [];
                        if (class_exists('DeviceSnmpHistoryService') && ($liveMetrics || $oidMapLive)) {
                            $keys = array_unique(array_merge(array_keys($oidMapLive), array_keys($liveMetrics)));
                            foreach ($keys as $mk) {
                                $mk = (string)$mk;
                                if ($mk === '' || str_starts_with($mk, '_')) {
                                    continue;
                                }
                                $sample = $liveMetrics[$mk] ?? $liveMetrics[strtolower($mk)] ?? null;
                                $split = DeviceSnmpHistoryService::splitSample($sample);
                                $liveRows[] = [
                                    'key' => $mk,
                                    'label' => DeviceSnmpHistoryService::labelFor($mk),
                                    'display' => DeviceSnmpHistoryService::formatDisplay($mk, $split['raw'], $split['numeric']),
                                    'chart' => DeviceSnmpHistoryService::shouldChart($mk, $oidMapLive),
                                    'unit' => DeviceSnmpHistoryService::unitFor($mk),
                                ];
                                if (DeviceSnmpHistoryService::shouldChart($mk, $oidMapLive)) {
                                    $chartKeys[] = $mk;
                                }
                            }
                        }
                        $chartColors = ['#38bdf8', '#a78bfa', '#34d399', '#fbbf24', '#fb923c', '#f472b6'];
                        ?>
                        <?php if ($liveRows): ?>
                            <h3 style="font-size:.9rem;margin:1rem 0 .4rem">Live SNMP fields</h3>
                            <p class="text-muted" style="font-size:.75rem;margin:0 0 .5rem">
                                From the last poll of this device’s site OID template — add more fields in Discover.
                            </p>
                            <dl class="view-dl" id="snmpLiveFields">
                                <?php foreach ($liveRows as $lr): ?>
                                    <div><dt><?= App::e($lr['label']) ?></dt><dd><?= App::e($lr['display']) ?></dd></div>
                                <?php endforeach; ?>
                            </dl>
                        <?php elseif ($siteTplId > 0): ?>
                            <p class="text-muted" id="snmpLiveFieldsHint" style="font-size:.8rem;margin:.75rem 0 0">
                                Poll now (or enable scheduled poll) to fill live fields and start history for CPU / memory / other gauges.
                            </p>
                        <?php endif; ?>
                        <?php if ($chartKeys && $siteTplId > 0): ?>
                            <div class="power-history-wide mb-0" style="margin-top:.85rem"
                                 data-power-history data-scope="device_snmp"
                                 data-id="<?= (int)$device['device_id'] ?>" data-hours="24">
                                <h3 style="font-size:.9rem;margin:0 0 .45rem">History (24h)</h3>
                                <?php foreach ($chartKeys as $ci => $ck): ?>
                                    <div class="power-chart" data-metric="<?= App::e($ck) ?>"
                                         data-unit="<?= App::e(class_exists('DeviceSnmpHistoryService') ? DeviceSnmpHistoryService::unitFor($ck) : '%') ?>"
                                         data-label="<?= App::e(class_exists('DeviceSnmpHistoryService') ? DeviceSnmpHistoryService::labelFor($ck) : $ck) ?>"
                                         data-color="<?= App::e($chartColors[$ci % count($chartColors)]) ?>"
                                         data-height="120" data-outages="0" data-hide-empty="1"></div>
                                <?php endforeach; ?>
                            </div>
                            <script src="<?= App::e(App::url('assets/js/power-charts.js')) ?>?v=10"></script>
                        <?php endif; ?>
                        <?php if (!$discoverReady && $canSnmpActions): ?>
                            <p class="text-muted snmp-poll-stats">
                                Discover needs manufacturer, model, and
                                <?= SnmpDiscover::isDellManufacturer($device['manufacturer'] ?? null)
                                    ? 'iDRAC host (preferred), management IP, or primary IP'
                                    : 'management/primary IP' ?>.
                            </p>
                        <?php elseif ($siteTplId < 1 && $canSnmpActions): ?>
                            <p class="text-muted snmp-poll-stats">
                                Scheduled poll unlocks after Discover OIDs creates/assigns a site template.
                            </p>
                        <?php elseif ($siteTplId > 0 && $canSnmpActions && in_array((string)($device['device_type'] ?? ''), ['env_monitor', 'env_module'], true)): ?>
                            <p class="text-muted snmp-poll-stats">
                                <strong>Env host:</strong> keep <em>Scheduled poll</em> on so linked env sensors
                                refresh via the Windows task (<code>poll_snmp.php</code>).
                                Saving a new site template turns scheduled poll on automatically for env devices.
                            </p>
                        <?php elseif ($usesIdracHost && $canSnmpActions): ?>
                            <p class="text-muted snmp-poll-stats">
                                <strong>Dell iDRAC:</strong> Discover / Poll target this BMC address
                                (not the OS primary IP). iDRAC often still requires a community name
                                configured on the controller even when using SNMPv3.
                            </p>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($canSnmpActions): ?>
                <div class="modal-overlay modal-overlay-glass" id="snmpDiscoverModal" hidden>
                    <div class="modal-panel modal-panel-glass modal-panel-glass-wide" role="dialog" aria-modal="true" aria-labelledby="snmpDiscoverTitle">
                        <div class="modal-header">
                            <h2 id="snmpDiscoverTitle">Discover OIDs</h2>
                            <button type="button" class="modal-close" id="snmpDiscoverClose" aria-label="Close">&times;</button>
                        </div>
                        <div class="modal-body">
                            <div id="snmpDiscoverLoading" hidden>
                                <p class="text-muted">Walking SNMP roots… this may take up to a minute.</p>
                            </div>
                            <div id="snmpDiscoverError" class="alert alert-error" hidden></div>
                            <div id="snmpDiscoverResults" hidden>
                                <dl class="snmp-discover-meta">
                                    <div><dt>Host</dt><dd id="snmpDiscHost">—</dd></div>
                                    <div><dt>Ruleset</dt><dd id="snmpDiscRuleset">—</dd></div>
                                    <div><dt>Template name</dt><dd id="snmpDiscTplName">—</dd></div>
                                    <div><dt>Walk count</dt><dd id="snmpDiscWalk">—</dd></div>
                                    <div><dt>sysDescr</dt><dd id="snmpDiscSys">—</dd></div>
                                </dl>
                                <p id="snmpDiscMessage" class="text-muted" style="font-size:.9rem;margin-top:0"></p>

                                <h3 style="font-size:.95rem;margin:1rem 0 .4rem">Proposed OID map</h3>
                                <p class="text-muted" style="font-size:.75rem;margin:0 0 .5rem">
                                    This map is the template. Empty metrics are skipped. The walk dump stays folded below.
                                </p>
                                <ul class="snmp-map-list" id="snmpProposedMap"></ul>

                                <details class="snmp-candidates" id="snmpCandidatesWrap">
                                    <summary>Other SNMP values <span class="snmp-cand-count text-muted"></span></summary>
                                    <p class="snmp-cand-help">The proposed map above is what gets saved. Open this only if a metric is missing from the walk.</p>
                                    <input class="form-control snmp-cand-filter" type="search" placeholder="Filter name, OID, hint…">
                                    <div class="snmp-cand-table-wrap">
                                    <table class="snmp-oid-table">
                                        <thead>
                                            <tr>
                                                <th>Name</th>
                                                <th>OID</th>
                                                <th>Value</th>
                                                <th>Hint</th>
                                                <th>Score</th>
                                                <th></th>
                                            </tr>
                                        </thead>
                                        <tbody id="snmpCandidateBody"></tbody>
                                    </table>
                                    </div>
                                </details>
                                <div id="snmpExistsWarn" class="alert alert-warning" hidden style="margin-top:.85rem"></div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" id="snmpDiscoverCancel">Close</button>
                            <button type="button" class="btn btn-warning" id="snmpDiscoverOverwrite" hidden>Overwrite template</button>
                            <button type="button" class="btn btn-primary" id="snmpDiscoverCreate" disabled>Create template</button>
                        </div>
                    </div>
                </div>
                <script>
                (function () {
                    var deviceId = <?= (int)$device['device_id'] ?>;
                    var hasTemplate = <?= $siteTplId > 0 ? 'true' : 'false' ?>;
                    var modal = document.getElementById('snmpDiscoverModal');
                    var btnDiscover = document.getElementById('btnSnmpDiscover');
                    var btnPoll = document.getElementById('btnSnmpPollNow');
                    var autoToggle = document.getElementById('snmpAutoPollToggle');
                    var autoLabel = document.getElementById('snmpAutoPollLabel');
                    var loadingEl = document.getElementById('snmpDiscoverLoading');
                    var errEl = document.getElementById('snmpDiscoverError');
                    var resEl = document.getElementById('snmpDiscoverResults');
                    var createBtn = document.getElementById('snmpDiscoverCreate');
                    var overwriteBtn = document.getElementById('snmpDiscoverOverwrite');
                    var existsWarn = document.getElementById('snmpExistsWarn');
                    var lastDiscover = null;

                    function toast(msg, type) {
                        if (window.ColdAisle && ColdAisle.toast) ColdAisle.toast(msg, type || 'info');
                        else alert(msg);
                    }
                    var discoverReady = <?= $discoverReady ? 'true' : 'false' ?>;
                    var discoverMissing = <?= json_encode(array_values($snmpPrereqs['missing'] ?? []), JSON_UNESCAPED_SLASHES) ?>;
                    function api(body, timeoutMs) {
                        if (!window.ColdAisle || typeof ColdAisle.api !== 'function') {
                            return Promise.reject(new Error('ColdAisle API helper not loaded — hard-refresh the page (Ctrl+F5).'));
                        }
                        var opts = { method: 'POST', body: body };
                        if (timeoutMs) opts.timeoutMs = timeoutMs;
                        return ColdAisle.api('api/snmp_device.php', opts);
                    }
                    var deviceLabel = <?= json_encode((string)($device['label'] ?? ''), JSON_UNESCAPED_SLASHES) ?>;
                    var deviceHost = <?= json_encode(trim((string)($device['mgmt_ip'] ?? $device['primary_ip'] ?? '')), JSON_UNESCAPED_SLASHES) ?>;
                    function openModal() {
                        if (!modal) return;
                        modal.hidden = false;
                        modal.removeAttribute('hidden');
                        modal.style.display = 'flex';
                        document.body.classList.add('modal-open');
                    }
                    function closeModal() {
                        if (!modal) return;
                        modal.hidden = true;
                        modal.setAttribute('hidden', '');
                        modal.style.display = 'none';
                        document.body.classList.remove('modal-open');
                    }
                    function showErr(msg) {
                        if (!errEl) return;
                        errEl.hidden = !msg;
                        errEl.textContent = msg || '';
                    }
                    function setLoading(on) {
                        if (loadingEl) loadingEl.hidden = !on;
                        if (resEl && on) resEl.hidden = true;
                        if (createBtn) createBtn.disabled = true;
                        if (overwriteBtn) overwriteBtn.hidden = true;
                        if (existsWarn) existsWarn.hidden = true;
                    }
                    function esc(s) {
                        var d = document.createElement('div');
                        d.textContent = s == null ? '' : String(s);
                        return d.innerHTML;
                    }
                    function renderDiscover(data) {
                        lastDiscover = data;
                        var hostEl = document.getElementById('snmpDiscHost');
                        if (hostEl) {
                            hostEl.textContent = data.host || '—';
                            if (data.uses_idrac && data.host) {
                                hostEl.textContent = (data.host || '—') + ' (iDRAC)';
                            }
                        }
                        var rsEl = document.getElementById('snmpDiscRuleset');
                        if (rsEl) {
                            var rs = data.ruleset || 'default';
                            var rsLabel = { apc: 'APC PowerNet', liebert: 'Liebert / Vertiv', idrac: 'Dell iDRAC', cisco: 'Cisco NX-OS / IOS', ups: 'APC/Schneider UPS', default: 'Default (generic)' };
                            rsEl.textContent = (rsLabel[rs] || rs) + ' (' + rs + ')';
                        }
                        document.getElementById('snmpDiscTplName').textContent = data.template_name || '—';
                        document.getElementById('snmpDiscWalk').textContent = String(data.walk_count != null ? data.walk_count : '—');
                        document.getElementById('snmpDiscSys').textContent = data.sysDescr || '—';
                        document.getElementById('snmpDiscMessage').textContent = data.message || '';

                        var mapUl = document.getElementById('snmpProposedMap');
                        mapUl.innerHTML = '';
                        var map = data.proposed_map || {};
                        var keys = Object.keys(map);
                        function defaultChart(key) {
                            var k = String(key || '').toLowerCase();
                            return /cpu|mem|pct|watt|amp|volt|temp|humid|load/.test(k)
                                && !/descr|name|serial|uptime/.test(k);
                        }
                        function addMapRow(key, oid, chartOn) {
                            if (!mapUl) return;
                            var exists = mapUl.querySelector('input[data-metric="' + key.replace(/"/g, '') + '"]');
                            if (exists) {
                                exists.value = oid || exists.value;
                                return;
                            }
                            var extraRow = document.getElementById('snmpExtraMapRow');
                            var li = document.createElement('li');
                            li.innerHTML = '<label>' + esc(key) + '</label>';
                            var inp = document.createElement('input');
                            inp.className = 'form-control';
                            inp.dataset.metric = key;
                            inp.value = oid || '';
                            li.appendChild(inp);
                            var lab = document.createElement('label');
                            lab.style.cssText = 'display:flex;align-items:center;gap:.35rem;font-size:.75rem;margin:.35rem 0 0;font-weight:400';
                            var cb = document.createElement('input');
                            cb.type = 'checkbox';
                            cb.className = 'snmp-chart-flag';
                            cb.dataset.metric = key;
                            cb.checked = !!chartOn;
                            lab.appendChild(cb);
                            lab.appendChild(document.createTextNode(' Keep history / graph'));
                            li.appendChild(lab);
                            if (extraRow && extraRow.parentNode) {
                                mapUl.insertBefore(li, extraRow.parentNode);
                            } else {
                                mapUl.appendChild(li);
                            }
                        }
                        if (!keys.length) {
                            mapUl.innerHTML = '<li class="text-muted">No proposed metrics</li>';
                        } else {
                            keys.forEach(function (k) {
                                if (String(k).indexOf('_') === 0) return;
                                addMapRow(k, map[k] || '', defaultChart(k));
                            });
                        }
                        var li2 = document.createElement('li');
                        li2.innerHTML = '<label class="text-muted">+ metric</label>';
                        var extra = document.createElement('input');
                        extra.className = 'form-control';
                        extra.placeholder = 'name=1.3.6… (optional)';
                        extra.id = 'snmpExtraMapRow';
                        li2.appendChild(extra);
                        mapUl.appendChild(li2);

                        if (window.ColdAisle && typeof ColdAisle.renderSnmpCandidates === 'function') {
                            ColdAisle.renderSnmpCandidates(
                                document.getElementById('snmpCandidateBody'),
                                data.candidates || [],
                                {
                                    esc: esc,
                                    cols: 5,
                                    onAdd: function (c) {
                                        var hint = String(c.hint || '').toLowerCase();
                                        var nm = c.name || '';
                                        var suggested = 'field';
                                        if (/cpu/.test(hint)) suggested = 'cpu_pct';
                                        else if (/mem/.test(hint)) suggested = 'mem_pct';
                                        else if (/temp/.test(hint)) suggested = 'temperature';
                                        else if (nm) suggested = String(nm).replace(/[^a-zA-Z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 40);
                                        var key = window.prompt('Field name on the device (e.g. cpu_pct)', suggested);
                                        if (!key) return;
                                        key = String(key).trim().replace(/\s+/g, '_');
                                        if (!key) return;
                                        var numeric = c.numeric != null || /cpu|mem|pct|temp|watt|amp|volt|load/.test(hint);
                                        addMapRow(key, c.oid, numeric);
                                        toast('Added ' + key, 'success');
                                    }
                                }
                            );
                        }

                        if (data.existing_template) {
                            existsWarn.hidden = false;
                            existsWarn.textContent = 'Template "' + data.template_name +
                                '" already exists. Create will ask to overwrite, or use Overwrite template.';
                            overwriteBtn.hidden = false;
                        } else {
                            existsWarn.hidden = true;
                            overwriteBtn.hidden = true;
                        }
                        resEl.hidden = false;
                        createBtn.disabled = false;
                        createBtn.textContent = 'Create template “' + (data.template_name || '') + '”';
                    }
                    function collectMap() {
                        var map = {};
                        var charts = [];
                        document.querySelectorAll('#snmpProposedMap input[data-metric].form-control').forEach(function (inp) {
                            var k = inp.dataset.metric;
                            var v = (inp.value || '').trim();
                            if (k && v) map[k] = v;
                        });
                        document.querySelectorAll('#snmpProposedMap input.snmp-chart-flag').forEach(function (cb) {
                            var k = cb.dataset.metric;
                            if (k && cb.checked && map[k]) charts.push(k);
                        });
                        var extra = document.getElementById('snmpExtraMapRow');
                        if (extra && extra.value) {
                            var parts = extra.value.split('=');
                            if (parts.length >= 2) {
                                var ek = parts[0].trim();
                                var ev = parts.slice(1).join('=').trim();
                                if (ek && ev) map[ek] = ev;
                            }
                        }
                        if (document.querySelectorAll('#snmpProposedMap input.snmp-chart-flag').length) {
                            map._charts = charts;
                        }
                        return map;
                    }
                    function saveTemplate(overwrite) {
                        if (!lastDiscover) return;
                        var map = collectMap();
                        if (!Object.keys(map).length) {
                            showErr('OID map is empty.');
                            return;
                        }
                        createBtn.disabled = true;
                        overwriteBtn.disabled = true;
                        showErr('');
                        api({
                            action: 'save_template',
                            device_id: deviceId,
                            oid_map: map,
                            overwrite: !!overwrite
                        }).then(function (data) {
                            toast(data.message || 'Template saved', 'success');
                            hasTemplate = true;
                            if (btnPoll) btnPoll.disabled = false;
                            if (autoToggle) {
                                autoToggle.disabled = false;
                                // Env devices auto-enable scheduled poll on template save
                                if (data.snmp_auto_poll) {
                                    autoToggle.checked = true;
                                    if (autoLabel) {
                                        autoLabel.textContent = 'Scheduled poll on';
                                    }
                                }
                            }
                            var nameEl = document.getElementById('snmpTplName');
                            if (nameEl && data.template) {
                                var lab = [data.template.vendor, data.template.model].filter(Boolean).join(' / ')
                                    || data.template.name || 'Template';
                                nameEl.innerHTML = '<strong>' + esc(lab) + '</strong>';
                            }
                            closeModal();
                        }).catch(function (err) {
                            if (err.status === 409 && err.data && err.data.exists) {
                                existsWarn.hidden = false;
                                existsWarn.textContent = err.data.message ||
                                    'Template already exists. Cancel or overwrite.';
                                overwriteBtn.hidden = false;
                                createBtn.disabled = false;
                                overwriteBtn.disabled = false;
                                return;
                            }
                            showErr((err && err.message) || 'Save failed');
                            createBtn.disabled = false;
                            overwriteBtn.disabled = false;
                        });
                    }

                    if (btnDiscover) {
                        btnDiscover.addEventListener('click', function () {
                            if (!modal) {
                                toast('Discover UI failed to load. Refresh the page and try again.', 'error');
                                return;
                            }
                            openModal();
                            setLoading(false);
                            showErr('');
                            lastDiscover = null;
                            if (resEl) resEl.hidden = true;
                            if (!discoverReady) {
                                var miss = (discoverMissing && discoverMissing.length)
                                    ? discoverMissing.join(', ')
                                    : 'manufacturer, model, and iDRAC host or management/primary IP';
                                showErr('Cannot discover yet — set ' + miss + ' on this device (Edit), then try again.');
                                toast('Discover needs ' + miss, 'error');
                                return;
                            }
                            setLoading(true);
                            api({ action: 'discover', device_id: deviceId })
                                .then(function (data) {
                                    setLoading(false);
                                    renderDiscover(data);
                                })
                                .catch(function (err) {
                                    setLoading(false);
                                    showErr((err && err.message) || 'Discover failed — no template will be created.');
                                    toast((err && err.message) || 'Discover failed', 'error');
                                });
                        });
                    }
                    if (createBtn) {
                        createBtn.addEventListener('click', function () {
                            if (lastDiscover && lastDiscover.existing_template) {
                                if (!confirm('Template "' + lastDiscover.template_name +
                                    '" already exists. Overwrite it?')) {
                                    return;
                                }
                                saveTemplate(true);
                                return;
                            }
                            saveTemplate(false);
                        });
                    }
                    if (overwriteBtn) {
                        overwriteBtn.addEventListener('click', function () {
                            if (!confirm('Overwrite existing template "' +
                                (lastDiscover && lastDiscover.template_name ? lastDiscover.template_name : '') +
                                '"?')) {
                                return;
                            }
                            saveTemplate(true);
                        });
                    }
                    function closeDiscover() { closeModal(); }
                    var c1 = document.getElementById('snmpDiscoverClose');
                    var c2 = document.getElementById('snmpDiscoverCancel');
                    if (c1) c1.addEventListener('click', closeDiscover);
                    if (c2) c2.addEventListener('click', closeDiscover);
                    if (modal) {
                        modal.addEventListener('click', function (e) {
                            if (e.target === modal) closeDiscover();
                        });
                    }
                    document.addEventListener('keydown', function (e) {
                        if (e.key === 'Escape' && modal && !modal.hidden) closeDiscover();
                    });

                    if (btnPoll) {
                        btnPoll.addEventListener('click', function () {
                            if (btnPoll.disabled) return;
                            btnPoll.disabled = true;
                            function applyPollResult(data) {
                                if (!data) return;
                                toast(data.message || 'Poll complete', 'success');
                                var el = document.getElementById('snmpLastPoll');
                                if (el) {
                                    var txt = data.snmp_last_poll_at || '—';
                                    var bits = [];
                                    if (data.snmp_last_poll_watts != null) {
                                        var w = parseFloat(data.snmp_last_poll_watts);
                                        bits.push(w >= 1000
                                            ? (w / 1000).toFixed(3) + ' kW'
                                            : w.toFixed(2).replace(/\.?0+$/, '') + ' W');
                                    }
                                    if (data.snmp_last_poll_amps != null) {
                                        bits.push(parseFloat(data.snmp_last_poll_amps).toFixed(2)
                                            .replace(/\.?0+$/, '') + ' A');
                                    }
                                    if (bits.length) txt += ' · ' + bits.join(' · ');
                                    el.textContent = txt;
                                }
                            }
                            if (typeof ColdAisle.runSnmpPoll !== 'function') {
                                api({ action: 'poll_now', device_id: deviceId }, 55000)
                                    .then(applyPollResult)
                                    .catch(function (err) {
                                        toast((err && err.message) || 'Poll failed', 'error');
                                    })
                                    .finally(function () {
                                        btnPoll.disabled = !hasTemplate;
                                    });
                                return;
                            }
                            ColdAisle.runSnmpPoll({
                                title: 'SNMP poll — device',
                                name: deviceLabel,
                                host: deviceHost,
                                timeoutMs: 55000,
                                reload: true,
                                reloadDelayMs: 1100,
                                request: function (ctx) {
                                    return api({ action: 'poll_now', device_id: deviceId }, (ctx && ctx.timeoutMs) || 55000);
                                },
                                onSuccess: function (data, ctl) {
                                    applyPollResult(data);
                                    btnPoll.disabled = !hasTemplate;
                                    if (ctl && ctl.close) setTimeout(ctl.close, 1200);
                                },
                                onError: function () {
                                    btnPoll.disabled = !hasTemplate;
                                }
                            });
                        });
                    }
                    if (autoToggle) {
                        autoToggle.addEventListener('change', function () {
                            var enabled = !!autoToggle.checked;
                            autoToggle.disabled = true;
                            api({ action: 'set_auto_poll', device_id: deviceId, enabled: enabled })
                                .then(function (data) {
                                    toast(data.message || 'Updated', 'success');
                                    if (autoLabel) {
                                        autoLabel.textContent = 'Scheduled poll ' + (data.snmp_auto_poll ? 'on' : 'off');
                                    }
                                })
                                .catch(function (err) {
                                    autoToggle.checked = !enabled;
                                    toast((err && err.message) || 'Failed to update auto-poll', 'error');
                                })
                                .finally(function () {
                                    autoToggle.disabled = !hasTemplate;
                                });
                        });
                    }
                })();
                </script>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!empty($canIcmpDev)): ?>
        <script>
        (function () {
            var deviceId = <?= (int)$device['device_id'] ?>;
            var hostOk = <?= $icmpHostDev !== '' ? 'true' : 'false' ?>;
            function toast(msg, type) {
                if (window.ColdAisle && ColdAisle.toast) ColdAisle.toast(msg, type || 'info');
                else alert(msg);
            }
            function icmpApi(body) {
                return ColdAisle.api('api/icmp.php', { method: 'POST', body: body });
            }
            function renderIcmpStatus(st) {
                var el = document.getElementById('devIcmpStatus');
                if (!el || !st) return;
                el.className = 'icmp-status icmp-status-' + (st.status || 'off');
                var t = st.label || '—';
                if (st.rtt) t += ' · ' + st.rtt;
                el.textContent = t;
                el.title = [st.host, st.at, st.error].filter(Boolean).join(' · ');
            }
            var tog = document.getElementById('devIcmpMonitorToggle');
            var lab = document.getElementById('devIcmpMonitorLabel');
            if (tog) {
                tog.addEventListener('change', function () {
                    var enabled = !!tog.checked;
                    tog.disabled = true;
                    icmpApi({ action: 'set_monitor', kind: 'device', id: deviceId, enabled: enabled })
                        .then(function (data) {
                            toast(data.message || 'Updated', 'success');
                            if (lab) lab.textContent = 'Monitor via ICMP ' + (data.icmp_monitor ? 'on' : 'off');
                            if (data.status) renderIcmpStatus(data.status);
                        })
                        .catch(function (err) {
                            tog.checked = !enabled;
                            toast((err && err.message) || 'Failed', 'error');
                        })
                        .finally(function () { tog.disabled = !hostOk; });
                });
            }
            var btn = document.getElementById('btnDevIcmpPing');
            if (btn) {
                btn.addEventListener('click', function () {
                    btn.disabled = true;
                    icmpApi({ action: 'ping_now', kind: 'device', id: deviceId })
                        .then(function (data) {
                            toast(data.message || 'Ping complete', data.result && data.result.ok ? 'success' : 'error');
                            if (data.status) renderIcmpStatus(data.status);
                        })
                        .catch(function (err) {
                            toast((err && err.message) || 'Ping failed', 'error');
                        })
                        .finally(function () { btn.disabled = !hostOk; });
                });
            }
            function wireSim(id, action) {
                var el = document.getElementById(id);
                if (!el) return;
                el.addEventListener('click', function () {
                    if (!confirm(action === 'simulate_outage'
                        ? 'Simulate ICMP outage and fire a [TEST] alert for this device?'
                        : 'Simulate recovery and fire a [TEST] recovery alert?')) {
                        return;
                    }
                    el.disabled = true;
                    icmpApi({ action: action, kind: 'device', id: deviceId })
                        .then(function (data) {
                            toast(data.message || 'Done', action === 'simulate_outage' ? 'warning' : 'success');
                            if (data.status) renderIcmpStatus(data.status);
                            if (tog && data.icmp_monitor) {
                                tog.checked = true;
                                if (lab) lab.textContent = 'Monitor via ICMP on';
                            }
                        })
                        .catch(function (err) {
                            toast((err && err.message) || 'Failed', 'error');
                        })
                        .finally(function () { el.disabled = !hostOk; });
                });
            }
            wireSim('btnDevIcmpSimDown', 'simulate_outage');
            wireSim('btnDevIcmpSimUp', 'simulate_recovery');
        })();
        </script>
        <?php endif; ?>
        <?php
        layout_footer();
        exit;
    }

    // ========== EDIT / NEW FORM ==========
    if ($device && $action === 'edit' && !AuthManager::canEditDevice($user, $device)) {
        App::flash('error', 'You do not have permission to edit this device (department ownership).');
        App::redirect('pages/devices.php?id=' . (int)$device['device_id']);
    }
    if (!$device && $action === 'new' && !AuthManager::canEditDevice($user, null)) {
        App::flash('error', 'You do not have permission to create devices.');
        App::redirect('pages/devices.php');
    }

    layout_header($device ? 'Edit: ' . $device['label'] : 'New Device', $user, 'devices');
    $envMerge = null;
    if (!$device && !empty($_GET['env_merge']) && !empty($_SESSION['env_merge_conflict'])) {
        $envMerge = $_SESSION['env_merge_conflict'];
    }
    ?>
    <div class="flex-between mb-2">
        <p class="text-muted mb-0"><?= $device ? 'Editing device properties. Derived location fields stay read-only.' : 'Create a new device inventory record.' ?></p>
        <div class="flex gap-1">
            <?php if ($device): ?>
                <a class="btn btn-secondary" href="<?= App::e(App::url('pages/devices.php?id=' . (int)$device['device_id'])) ?>">Cancel</a>
            <?php else: ?>
                <a class="btn btn-secondary" href="<?= App::e(App::url('pages/devices.php')) ?>">← Devices</a>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($envMerge): ?>
    <div class="card mb-2" style="border-color:var(--warning,#f59e0b)">
        <div class="card-body">
            <h3 class="mt-0" style="font-size:1rem">Existing device at this cabinet / U</h3>
            <p class="mb-1" style="font-size:.9rem">
                <strong><?= App::e((string)$envMerge['existing_label']) ?></strong>
                already occupies this space
                <?php if (!empty($envMerge['conflict_labels']) && count($envMerge['conflict_labels']) > 1): ?>
                    (also: <?= App::e(implode(', ', array_slice($envMerge['conflict_labels'], 1))) ?>)
                <?php endif; ?>.
                For an APC AP9340 / environmental manager already in inventory, use that device as the SNMP host
                instead of creating a duplicate.
            </p>
            <div class="flex gap-1" style="flex-wrap:wrap">
                <a class="btn btn-primary"
                   href="<?= App::e(App::url('pages/devices.php?id=' . (int)$envMerge['existing_device_id'])) ?>">
                    Open existing device
                </a>
                <a class="btn btn-secondary"
                   href="<?= App::e(App::url(
                       'pages/env_sensors.php?device_id=' . (int)$envMerge['existing_device_id']
                       . '&host_type=device'
                   )) ?>">
                    Add sensors on existing host
                </a>
                <button type="submit" form="deviceForm" name="force_u_overlap" value="1" class="btn btn-ghost btn-sm"
                        onclick="return confirm('Create another device in the same U-space? Prefer linking the existing host.');">
                    Force create anyway
                </button>
            </div>
        </div>
    </div>
    <?php
        // Prefill form from conflict context when still creating
        if (!empty($envMerge['cabinet_id'])) {
            $defaults['cabinet_id'] = (string)(int)$envMerge['cabinet_id'];
        }
        if (!empty($envMerge['position_u'])) {
            $defaults['position_u'] = (string)(int)$envMerge['position_u'];
        }
        if (!empty($envMerge['new_type'])) {
            $defaults['device_type'] = (string)$envMerge['new_type'];
        }
        if (!empty($envMerge['new_label']) && empty($defaults['label'])) {
            $defaults['label'] = (string)$envMerge['new_label'];
        }
    endif; ?>
    <form method="post" id="deviceForm">
        <input type="hidden" name="_csrf" value="<?= App::e(App::csrfToken()) ?>">
        <input type="hidden" name="action" value="save_device">
        <?php if ($device): ?>
            <input type="hidden" name="device_id" value="<?= (int)$device['device_id'] ?>">
        <?php endif; ?>

        <!-- Physical properties (location + size / weight / ports) -->
        <div class="card">
            <div class="card-header"><h2>Physical properties</h2></div>
            <div class="card-body form-grid">
                <div class="form-row"><label>DC Name <span class="view-derived">(from cabinet)</span></label>
                    <input class="form-control" id="loc_dc" readonly value="<?= App::e($loc['dc_name']) ?>" placeholder="(from cabinet)"></div>
                <div class="form-row"><label>Zone <span class="view-derived">(from row)</span></label>
                    <input class="form-control" id="loc_zone" readonly value="<?= App::e($loc['zone_name']) ?>" placeholder="(from row → zone)"></div>
                <div class="form-row"><label>Row <span class="view-derived">(from cabinet)</span></label>
                    <input class="form-control" id="loc_row" readonly value="<?= App::e($loc['row_name']) ?>" placeholder="(from cabinet row)"></div>
                <div class="form-row"><label>Cabinet</label>
                    <select class="form-control" name="cabinet_id" id="cabinet_id">
                        <option value="">— Unassigned —</option>
                        <?php foreach ($cabinets as $c): ?>
                            <option value="<?= (int)$c['cabinet_id'] ?>"
                                <?= (string)$defaults['cabinet_id'] === (string)$c['cabinet_id'] ? 'selected' : '' ?>>
                                <?= App::e(($c['dc_name'] ?? '') . ' / ' . $c['name'] . ' (' . ($c['room_name'] ?? '') . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-row"><label>Position (U base)</label>
                    <input class="form-control" type="number" name="position_u" min="1"
                           value="<?= App::e((string)$defaults['position_u']) ?>"
                           title="Bottom U of device"></div>
                <div class="form-row"><label>Half Depth / Mount</label>
                    <select class="form-control" name="mount_side">
                        <option value="front" <?= $mountSide === 'front' ? 'selected' : '' ?>>Front of cabinet</option>
                        <option value="rear" <?= $mountSide === 'rear' ? 'selected' : '' ?>>Rear of cabinet</option>
                    </select>
                </div>
                <div class="form-row">
                    <label style="display:flex;align-items:center;gap:.4rem;margin-top:1.5rem">
                        <input type="checkbox" name="half_depth" value="1" <?= !empty($device['half_depth']) ? 'checked' : '' ?>>
                        Half-depth device
                    </label>
                </div>
                <div class="form-row"><label>Height (U)</label>
                    <input class="form-control" type="number" name="u_height" min="1" max="60"
                           value="<?= (int)($device['u_height'] ?? 1) ?>"></div>
                <div class="form-row"><label>Weight (kg)</label>
                    <input class="form-control" type="number" step="0.01" name="weight_kg"
                           value="<?= App::e((string)($device['weight_kg'] ?? '')) ?>"></div>
                <div class="form-row"><label>Nominal power (W)</label>
                    <input class="form-control" type="number" step="0.1" name="nominal_watts"
                           value="<?= App::e((string)($device['nominal_watts'] ?? '')) ?>"></div>
                <div class="form-row"><label>Number of data ports</label>
                    <input class="form-control" type="number" min="0" name="num_data_ports"
                           value="<?= App::e((string)($device['num_data_ports'] ?? ($device ? count(array_filter($ports, fn($p) => ($p['port_type'] ?? '') === 'data')) : '0'))) ?>">
                    <p class="text-muted" style="font-size:.75rem;margin:.25rem 0 0">
                        On create, data interface rows are auto-created from this count.
                        Patch panels use jack numbers (01, 02, …) instead of Eth1.
                    </p>
                </div>
            </div>
        </div>

        <!-- Identity -->
        <div class="card">
            <div class="card-header"><h2>Device identity</h2></div>
            <div class="card-body form-grid">
                <div class="form-row"><label>Device Name *</label>
                    <input class="form-control" name="label" required
                           value="<?= App::e((string)($defaults['label'] ?? ($device['label'] ?? ''))) ?>"></div>
                <div class="form-row"><label>Device Type</label>
                    <select class="form-control" name="device_type">
                        <?php foreach ($deviceTypes as $val => $lab): ?>
                            <option value="<?= App::e($val) ?>"
                                <?= ($defaults['device_type'] ?? 'server') === $val ? 'selected' : '' ?>>
                                <?= App::e($lab) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (!$device): ?>
                    <p class="text-muted" style="font-size:.75rem;margin:.25rem 0 0">
                        Use <strong>Patch panel</strong> for copper/fiber panels (they are devices, not a separate plant object).
                        Use <strong>Environmental monitor</strong> for AP9340-class hosts;
                        <strong>Env expansion module</strong> for probe expanders. If the U is already filled, ColdAisle will offer to open the existing device.
                    </p>
                    <?php endif; ?>
                    <p class="text-muted" id="deviceFirewallTypeNote" style="font-size:.75rem;margin:.25rem 0 0" <?= (($device['device_type'] ?? ($defaults['device_type'] ?? '')) === 'firewall') ? '' : 'hidden' ?>>
                        SNMP for a Firewall device is edited on the Firewalls page. Saving keeps any SNMP already stored on this device.
                    </p>
                </div>
                <div class="form-row"><label>Device Template</label>
                    <select class="form-control" name="template_id" id="template_id">
                        <option value="">— None —</option>
                        <?php foreach ($templates as $t):
                            $tplPsuN = count(power_template_psu_defs($t));
                            ?>
                            <option value="<?= (int)$t['template_id'] ?>"
                                data-type="<?= App::e($t['device_type'] ?? '') ?>"
                                data-model="<?= App::e($t['model'] ?? '') ?>"
                                data-mfr="<?= App::e($t['manufacturer_name'] ?? '') ?>"
                                data-u="<?= (int)($t['u_height'] ?? 1) ?>"
                                data-weight="<?= App::e((string)($t['weight_kg'] ?? '')) ?>"
                                data-watts="<?= App::e((string)($t['watts'] ?? '')) ?>"
                                data-dataports="<?= (int)($t['num_data_ports'] ?? 0) ?>"
                                data-psus="<?= $tplPsuN ?>"
                                data-snmp="<?= App::e($t['snmp_template'] ?? '') ?>"
                                <?= (int)($device['template_id'] ?? 0) === (int)$t['template_id'] ? 'selected' : '' ?>>
                                <?= App::e(trim(($t['manufacturer_name'] ?? '') . ' ' . ($t['model'] ?? '') . ' (' . ($t['device_type'] ?? '') . ')')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-muted" style="font-size:.75rem;margin:.25rem 0 0">
                        Selecting a template fills type, model, U height, weight, wattage, data ports, and SNMP.
                        On create, template power supplies are added automatically (map to PDU outlets after the device is in a cabinet).
                        <a href="<?= App::e(App::url('pages/device_templates.php')) ?>">Manage templates</a>
                    </p>
                </div>
                <div class="form-row"><label>Parent Device</label>
                    <select class="form-control" name="parent_device_id">
                        <option value="">— None —</option>
                        <?php foreach ($parentDevices as $p): ?>
                            <?php if ($device && (int)$p['device_id'] === (int)$device['device_id']) {
                                continue;
                            } ?>
                            <option value="<?= (int)$p['device_id'] ?>"
                                <?= (int)($device['parent_device_id'] ?? 0) === (int)$p['device_id'] ? 'selected' : '' ?>>
                                <?= App::e($p['label'] . ' (' . $p['device_type'] . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-muted" style="font-size:.75rem;margin:.25rem 0 0">e.g. blade chassis</p>
                </div>
                <?php
                $editMfr = trim((string)($device['manufacturer'] ?? ''));
                if ($editMfr === '') {
                    $editMfr = trim((string)($device['tpl_manufacturer'] ?? ''));
                }
                $editModel = trim((string)($device['model'] ?? ''));
                if ($editModel === '') {
                    $editModel = trim((string)($device['tpl_model'] ?? ''));
                }
                ?>
                <div class="form-row"><label>Manufacturer</label>
                    <input class="form-control" name="manufacturer"
                           value="<?= App::e($editMfr) ?>"
                           placeholder="<?= trim((string)($device['manufacturer'] ?? '')) === '' && $editMfr !== ''
                               ? 'From template — save to store on device'
                               : '' ?>"></div>
                <div class="form-row"><label>Model</label>
                    <input class="form-control" name="model"
                           value="<?= App::e($editModel) ?>"
                           placeholder="<?= trim((string)($device['model'] ?? '')) === '' && $editModel !== ''
                               ? 'From template — save to store on device'
                               : '' ?>"></div>
                <div class="form-row"><label>Manufacture Date</label>
                    <input class="form-control" type="date" name="manufacture_date"
                           value="<?= App::e($device['manufacture_date'] ?? '') ?>"></div>
                <div class="form-row"><label>Asset Number</label>
                    <input class="form-control" name="asset_tag"
                           value="<?= App::e($device['asset_tag'] ?? '') ?>"></div>
                <div class="form-row"><label>Serial No.</label>
                    <input class="form-control" name="serial_no"
                           value="<?= App::e($device['serial_no'] ?? '') ?>"></div>
                <div class="form-row"><label>Hostname</label>
                    <input class="form-control" name="hostname"
                           value="<?= App::e($device['hostname'] ?? '') ?>"></div>
                <div class="form-row"><label>Primary IP Address</label>
                    <input class="form-control" name="primary_ip"
                           value="<?= App::e($device['primary_ip'] ?? '') ?>"></div>
                <div class="form-row"><label>Mgmt IP</label>
                    <input class="form-control" name="mgmt_ip"
                           value="<?= App::e($device['mgmt_ip'] ?? '') ?>"></div>
                <div class="form-row full idrac-host-fields" id="idracHostRow" hidden>
                    <label>iDRAC IP or Hostname</label>
                    <input class="form-control" name="idrac_host" id="idrac_host"
                           value="<?= App::e($device['idrac_host'] ?? '') ?>"
                           placeholder="e.g. 10.0.0.50 or idrac-server01.example.com"
                           autocomplete="off">
                    <p class="text-muted" style="font-size:.75rem;margin:.3rem 0 0">
                        Shown when manufacturer is Dell. Used for SNMP Discover / Poll and the
                        <strong>Open iDRAC</strong> link on the device page (HTTPS, new tab).
                        Leave blank to use Mgmt / Primary IP for SNMP instead.
                    </p>
                </div>
            </div>
        </div>

        <?php if ($device): ?>
        <!-- Power Supply line items (PSU ↔ PDU mapping) -->
        <div class="card" id="powerSupplyCard">
            <div class="card-header">
                <div class="flex-between" style="width:100%">
                    <h2 style="margin:0">Power Supply</h2>
                    <button type="button" class="btn btn-sm btn-secondary" id="btnAddPsu">+ Add PSU</button>
                </div>
            </div>
            <div class="card-body flush">
                <div class="table-wrap">
                    <table class="data" id="psuTable">
                        <thead>
                        <tr>
                            <th>Name</th>
                            <th>Watts</th>
                            <th>Connector (NEMA)</th>
                            <th>PDU</th>
                            <th>PDU plug #</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody id="psuTableBody">
                        <?php if (!$powerSupplies): ?>
                            <tr class="psu-empty"><td colspan="6" class="text-muted">No power supplies defined. Add PSU-A / PSU-B for dual-corded devices.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($powerSupplies as $ps): ?>
                            <tr data-psu-id="<?= (int)$ps['power_supply_id'] ?>">
                                <td><input class="form-control form-control-sm psu-name" value="<?= App::e($ps['name'] ?? 'PSU') ?>"></td>
                                <td><input class="form-control form-control-sm psu-watts" type="number" step="0.1" style="width:5.5rem" value="<?= App::e((string)($ps['watts'] ?? '')) ?>"></td>
                                <td>
                                    <select class="form-control form-control-sm psu-connector">
                                        <option value="">—</option>
                                        <?php foreach ($nemaTypes as $nt): ?>
                                            <option value="<?= App::e($nt) ?>" <?= ($ps['connector_type'] ?? '') === $nt ? 'selected' : '' ?>><?= App::e($nt) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td>
                                    <select class="form-control form-control-sm psu-pdu">
                                        <option value="">—</option>
                                        <?php foreach ($cabinetPdus as $cp): ?>
                                            <option value="<?= (int)$cp['pdu_id'] ?>" <?= (int)($ps['pdu_id'] ?? 0) === (int)$cp['pdu_id'] ? 'selected' : '' ?>>
                                                <?= App::e($cp['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td>
                                    <select class="form-control form-control-sm psu-outlet">
                                        <option value="">— Available outlets —</option>
                                        <?php
                                        $selPduId = (int)($ps['pdu_id'] ?? 0);
                                        $selOutletId = (int)($ps['pdu_outlet_id'] ?? 0);
                                        $selPsuId = (int)($ps['power_supply_id'] ?? 0);
                                        foreach ($cabinetPdus as $cp) {
                                            if ((int)$cp['pdu_id'] !== $selPduId) {
                                                continue;
                                            }
                                            foreach ($cp['outlets'] as $o) {
                                                $oid = (int)$o['outlet_id'];
                                                $isCurrent = $selOutletId > 0 && $oid === $selOutletId;
                                                $taken = !empty($o['connected_device_id']) || !empty($o['device_power_supply_id']);
                                                // Own mapping still counts as available
                                                if ($taken && !$isCurrent
                                                    && (int)($o['device_power_supply_id'] ?? 0) !== $selPsuId) {
                                                    continue;
                                                }
                                                $lab = '#' . (int)$o['outlet_number'];
                                                if (!empty($o['outlet_type'])) {
                                                    $lab .= ' · ' . $o['outlet_type'];
                                                }
                                                $sel = $isCurrent ? ' selected' : '';
                                                echo '<option value="' . $oid . '"' . $sel . '>' . App::e($lab) . '</option>';
                                            }
                                        }
                                        ?>
                                    </select>
                                </td>
                                <td class="actions" style="white-space:nowrap">
                                    <button type="button" class="btn btn-sm btn-secondary psu-save">Save</button>
                                    <button type="button" class="btn btn-sm btn-danger psu-del">×</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (!$cabinetPdus): ?>
                    <p class="text-muted" style="font-size:.8rem;padding:.65rem 1rem;margin:0">
                        No PDUs on this cabinet yet — add them from the
                        <?php if (!empty($device['cabinet_id'])): ?>
                            <a href="<?= App::e(App::url('pages/cabinets.php?id=' . (int)$device['cabinet_id'])) ?>">cabinet view</a>
                        <?php else: ?>
                            cabinet view
                        <?php endif; ?>
                        or Power page to map outlets.
                    </p>
                <?php else: ?>
                    <p class="text-muted" style="font-size:.78rem;padding:.5rem 1rem;margin:0">
                        Choose a PDU on this cabinet, then an <strong>available (unmapped)</strong> outlet.
                        Saving updates both the power supply and the PDU outlet (with a link back to this device).
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Lifecycle / ownership -->
        <div class="card">
            <div class="card-header"><h2>Lifecycle &amp; ownership</h2></div>
            <div class="card-body form-grid">
                <div class="form-row"><label>Status</label>
                    <select class="form-control" name="status">
                        <?php foreach ($deviceStatuses as $val => $lab): ?>
                            <option value="<?= App::e($val) ?>"
                                <?= ($device['status'] ?? 'production') === $val ? 'selected' : '' ?>>
                                <?= App::e($lab) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-row"><label>Install Date</label>
                    <input class="form-control" type="date" name="install_date"
                           value="<?= App::e($device['install_date'] ?? '') ?>"></div>
                <div class="form-row"><label>Warranty Provider</label>
                    <input class="form-control" name="warranty_provider"
                           value="<?= App::e($device['warranty_provider'] ?? '') ?>"></div>
                <div class="form-row"><label>Warranty End date</label>
                    <input class="form-control" type="date" name="warranty_end"
                           value="<?= App::e($device['warranty_end'] ?? '') ?>"></div>
                <div class="form-row"><label>PO number</label>
                    <input class="form-control" name="po_number"
                           value="<?= App::e($device['po_number'] ?? '') ?>"
                           placeholder="Purchase order #"></div>
                <div class="form-row"><label>Purchase date</label>
                    <input class="form-control" type="date" name="purchase_date"
                           value="<?= App::e($device['purchase_date'] ?? '') ?>"></div>
                <div class="form-row"><label>Purchase vendor</label>
                    <input class="form-control" name="purchase_vendor"
                           value="<?= App::e($device['purchase_vendor'] ?? '') ?>"
                           placeholder="Supplier / VAR"></div>
                <div class="form-row"><label>Purchase cost</label>
                    <input class="form-control" type="number" step="0.01" min="0" name="purchase_cost"
                           value="<?= App::e(isset($device['purchase_cost']) && $device['purchase_cost'] !== null && $device['purchase_cost'] !== '' ? (string)$device['purchase_cost'] : '') ?>"
                           placeholder="0.00"></div>
                <div class="form-row"><label>RMA number</label>
                    <input class="form-control" name="rma_number"
                           value="<?= App::e($device['rma_number'] ?? '') ?>"></div>
                <div class="form-row"><label>RMA status</label>
                    <select class="form-control" name="rma_status">
                        <?php
                        $rmaStatuses = class_exists('AssetLifecycleService')
                            ? AssetLifecycleService::rmaStatuses()
                            : ['' => '—', 'open' => 'Open', 'closed' => 'Closed'];
                        $curRma = (string)($device['rma_status'] ?? '');
                        foreach ($rmaStatuses as $rv => $rl):
                            ?>
                            <option value="<?= App::e($rv) ?>" <?= $curRma === (string)$rv ? 'selected' : '' ?>>
                                <?= App::e($rl) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-row full"><label>RMA notes</label>
                    <textarea class="form-control" name="rma_notes" rows="2"
                              placeholder="Vendor case, ship tracking, return reason…"><?= App::e($device['rma_notes'] ?? '') ?></textarea></div>
                <div class="form-row"><label>Departmental Owner</label>
                    <select class="form-control" name="department_id" id="department_id"
                        <?= (!AuthManager::isAdmin($user) && !empty($user['department_id'])) ? 'data-locked="1"' : '' ?>>
                        <option value="">— Unassigned —</option>
                        <?php
                        $defaultDept = (int)($device['department_id'] ?? ($user['department_id'] ?? 0));
                        foreach ($departments as $dep):
                            // Non-admin department users only see their department
                            if (!AuthManager::isAdmin($user) && !empty($user['department_id'])
                                && (int)$dep['department_id'] !== (int)$user['department_id']) {
                                continue;
                            }
                            ?>
                            <option value="<?= (int)$dep['department_id'] ?>"
                                <?= $defaultDept === (int)$dep['department_id'] ? 'selected' : '' ?>>
                                <?= App::e($dep['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (!$departments): ?>
                        <p class="text-muted" style="font-size:.75rem">No departments yet — add under Users &amp; Departments.</p>
                    <?php elseif (!AuthManager::isAdmin($user) && !empty($user['department_id'])): ?>
                        <p class="text-muted" style="font-size:.75rem">You can only assign devices to your department.</p>
                    <?php endif; ?>
                </div>
                <div class="form-row"><label>Primary contact</label>
                    <select class="form-control" name="owner_contact_id" id="owner_contact_id">
                        <option value="">—</option>
                        <!-- Options rebuilt by JS from contacts + department users -->
                    </select>
                    <p class="text-muted" style="font-size:.75rem" id="contact_hint">
                        Populated from contacts and users in the selected department.
                    </p>
                </div>
                <div class="form-row full"><label>Tags</label>
                    <input class="form-control" name="tags"
                           value="<?= App::e($device['tags'] ?? '') ?>"
                           placeholder="comma,separated,tags"></div>
            </div>
        </div>

        <!-- Firewall link, or device SNMP. Firewall type posts no SNMP fields. -->
        <?php
        $editFirewall = $device && strtolower((string)($device['device_type'] ?? '')) === 'firewall';
        $fwEditMatch = null;
        if ($device) {
            require_once dirname(__DIR__) . '/src/Services/FirewallHistory.php';
            $fwEditMatch = FirewallHistory::matchDevice(
                (int)$device['device_id'],
                isset($device['mgmt_ip']) ? (string)$device['mgmt_ip'] : null,
                isset($device['primary_ip']) ? (string)$device['primary_ip'] : null
            );
        }
        $canViewFwEdit = AuthManager::can($user, 'view_firewalls');
        $canEditFwEdit = AuthManager::can($user, 'edit_firewalls');
        ?>
        <?php if ($device): ?>
        <div class="card" id="deviceFirewallEditCard" <?= $editFirewall ? '' : 'hidden' ?>>
            <div class="card-header"><h2>Firewall</h2></div>
            <div class="card-body">
                <p style="margin-top:0">SNMP for this firewall is on the Firewalls page. This record keeps the rack location. Charts, interface status, and credentials stay with the firewall.</p>
                <?php if ($fwEditMatch && $canViewFwEdit): ?>
                    <a class="btn btn-primary" href="<?= App::e(App::url('pages/firewalls.php?id=' . (int)$fwEditMatch['firewall_id'])) ?>">
                        Open <?= App::e((string)($fwEditMatch['name'] ?? 'firewall')) ?>
                    </a>
                    <?php if (($fwEditMatch['match'] ?? '') === 'ip' && empty($fwEditMatch['device_id'])): ?>
                        <p class="text-muted">This address matches that firewall. Open it and choose this rack device to link them.</p>
                    <?php elseif (($fwEditMatch['match'] ?? '') === 'ip' && (int)($fwEditMatch['device_id'] ?? 0) !== (int)$device['device_id']): ?>
                        <p class="text-muted">This address is already linked to another rack device.</p>
                    <?php endif; ?>
                <?php elseif ($canEditFwEdit): ?>
                    <a class="btn btn-primary" href="<?= App::e(App::url('pages/firewalls.php?action=new&device_id=' . (int)$device['device_id'])) ?>">
                        Add this firewall
                    </a>
                <?php else: ?>
                    <p class="text-muted" style="margin-bottom:0">No firewall is linked yet.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php
        // Normalize SNMP version for the select (aliases / driver type quirks)
        $devSnmpVerRaw = strtolower(trim((string)($device['snmp_version'] ?? '')));
        if (in_array($devSnmpVerRaw, ['v3', '3', '3.0'], true)) {
            $devSnmpVerNorm = '3';
        } elseif (in_array($devSnmpVerRaw, ['v2c', '2c', '2', 'v2'], true)) {
            $devSnmpVerNorm = '2c';
        } elseif (in_array($devSnmpVerRaw, ['v1', '1'], true)) {
            $devSnmpVerNorm = '1';
        } elseif ($devSnmpVerRaw === '') {
            $devSnmpVerNorm = (!empty($device['snmp_v3_profile_id']) || !empty($device['snmp_v3_user']))
                ? '3'
                : '';
        } else {
            $devSnmpVerNorm = $devSnmpVerRaw;
        }
        $devAuthProtoNorm = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', (string)($device['snmp_v3_auth_proto'] ?? '')));
        $devPrivProtoNorm = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', (string)($device['snmp_v3_priv_proto'] ?? '')));
        if ($devAuthProtoNorm === 'SHA1') {
            $devAuthProtoNorm = 'SHA';
        }
        $devSecLvlNorm = trim((string)($device['snmp_v3_sec_level'] ?? ''));
        $devAuthProtoOpts = ['MD5', 'SHA', 'SHA224', 'SHA256', 'SHA384', 'SHA512'];
        $devPrivProtoOpts = ['DES', 'AES', 'AES192', 'AES256'];
        ?>
        <div class="card" id="deviceSnmpEditCard" <?= !empty($editFirewall) ? 'hidden' : '' ?>
             data-snmp-version="<?= App::e($devSnmpVerNorm) ?>"
             data-snmp-profile="<?= (int)($device['snmp_v3_profile_id'] ?? 0) ?>"
             data-snmp-user="<?= App::e((string)($device['snmp_v3_user'] ?? '')) ?>"
             data-snmp-level="<?= App::e($devSecLvlNorm) ?>"
             data-snmp-auth="<?= App::e($devAuthProtoNorm) ?>"
             data-snmp-priv="<?= App::e($devPrivProtoNorm) ?>"
             data-snmp-context="<?= App::e((string)($device['snmp_v3_context'] ?? '')) ?>">
            <div class="card-header"><h2>SNMP</h2></div>
            <fieldset class="card-body form-grid" id="deviceSnmpFields" <?= !empty($editFirewall) ? 'disabled' : '' ?> style="border:0;margin:0;min-width:0">
                <input type="hidden" name="snmp_form" value="1">
                <div class="form-row"><label>SNMP Version</label>
                    <select class="form-control" name="snmp_version" id="snmp_version" autocomplete="off">
                        <option value="" <?= $devSnmpVerNorm === '' ? 'selected' : '' ?>>— Disabled —</option>
                        <?php foreach (['1' => '1', '2c' => '2c', '3' => '3'] as $val => $lab): ?>
                            <option value="<?= $val ?>"
                                <?= $devSnmpVerNorm === $val ? 'selected' : '' ?>>
                                <?= $lab ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($devSnmpVerNorm !== ''): ?>
                    <p class="text-muted" style="font-size:.75rem;margin:.3rem 0 0">
                        Saved version: <strong><?= App::e($devSnmpVerNorm) ?></strong>
                        <?php if (!empty($device['snmp_v3_user'])): ?>
                            · user <code><?= App::e((string)$device['snmp_v3_user']) ?></code>
                        <?php endif; ?>
                        <?php if (!empty($device['snmp_v3_profile_id'])): ?>
                            · profile #<?= (int)$device['snmp_v3_profile_id'] ?>
                        <?php endif; ?>
                    </p>
                    <?php endif; ?>
                </div>
                <div class="form-row"><label>SNMP Read-Only Community</label>
                    <input class="form-control" name="snmp_community" id="snmp_community"
                           value=""
                           placeholder="<?= !empty($device['snmp_community']) ? '•••• saved (leave blank to keep)' : '' ?>"
                           autocomplete="off">
                    <p class="text-muted" style="font-size:.75rem;margin:.3rem 0 0">
                        Used for v1/v2c. <strong>Dell iDRAC:</strong> a community is often still required
                        on the controller to enable SNMP even when you poll with SNMPv3 below.
                    </p>
                </div>
                <div class="form-row"><label>SNMP Consecutive Failures</label>
                    <input class="form-control" type="number" min="0" name="snmp_fail_count"
                           value="<?= (int)($device['snmp_fail_count'] ?? 0) ?>"
                           title="Stop polling after this many consecutive failures"></div>

                <div class="form-row full snmp-v3-fields">
                    <label>SNMPv3 credential profile</label>
                    <select class="form-control" name="snmp_v3_profile_id" id="snmp_v3_profile_id">
                        <option value="">— Manual / none —</option>
                        <?php foreach ($snmpProfiles as $sp): ?>
                            <option value="<?= (int)$sp['profile_id'] ?>"
                                data-user="<?= App::e($sp['security_name'] ?? '') ?>"
                                data-level="<?= App::e($sp['security_level'] ?? '') ?>"
                                data-auth-proto="<?= App::e($sp['auth_protocol'] ?? '') ?>"
                                data-priv-proto="<?= App::e($sp['priv_protocol'] ?? '') ?>"
                                data-context="<?= App::e($sp['context_name'] ?? '') ?>"
                                <?= (int)($device['snmp_v3_profile_id'] ?? 0) === (int)$sp['profile_id'] ? 'selected' : '' ?>>
                                <?= App::e($sp['name']) ?>
                                (<?= App::e($sp['security_level'] ?? '') ?> · <?= App::e($sp['security_name'] ?? '') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-muted" style="font-size:.75rem;margin:.3rem 0 0">
                        Manage profiles under <a href="<?= App::e(App::url('pages/snmp.php#profiles')) ?>">SNMP → Profiles</a>.
                        Selecting a profile fills user/level/protocols below; <strong>passphrases are applied from the profile on Save</strong>
                        (not shown in the browser). Set <strong>SNMP Version = 3</strong> first if the profile fields are hidden.
                    </p>
                </div>
                <div class="form-row snmp-v3-fields"><label>SNMPv3 User (security name)</label>
                    <input class="form-control" name="snmp_v3_user" id="snmp_v3_user"
                           value="<?= App::e((string)($device['snmp_v3_user'] ?? '')) ?>" autocomplete="off"></div>
                <div class="form-row snmp-v3-fields"><label>SNMPv3 Security Level</label>
                    <select class="form-control" name="snmp_v3_sec_level" id="snmp_v3_sec_level">
                        <option value="">—</option>
                        <?php foreach (['noAuthNoPriv', 'authNoPriv', 'authPriv'] as $lvl): ?>
                            <option value="<?= $lvl ?>"
                                <?= strcasecmp($devSecLvlNorm, $lvl) === 0 ? 'selected' : '' ?>>
                                <?= $lvl ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-row snmp-v3-fields"><label>SNMPv3 Auth Protocol</label>
                    <select class="form-control" name="snmp_v3_auth_proto" id="snmp_v3_auth_proto">
                        <option value="">—</option>
                        <?php foreach ($devAuthProtoOpts as $p): ?>
                            <option value="<?= $p ?>"
                                <?= $devAuthProtoNorm === $p ? 'selected' : '' ?>>
                                <?= $p ?>
                            </option>
                        <?php endforeach; ?>
                        <?php if ($devAuthProtoNorm !== '' && !in_array($devAuthProtoNorm, $devAuthProtoOpts, true)): ?>
                            <option value="<?= App::e($devAuthProtoNorm) ?>" selected><?= App::e($devAuthProtoNorm) ?></option>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="form-row snmp-v3-fields"><label>SNMPv3 Auth Passphrase</label>
                    <input class="form-control" type="password" name="snmp_v3_auth_pass" id="snmp_v3_auth_pass"
                           value=""
                           placeholder="<?= !empty($device['snmp_v3_auth_pass']) ? '•••• saved (leave blank to keep)' : '' ?>"
                           autocomplete="new-password"></div>
                <div class="form-row snmp-v3-fields"><label>SNMPv3 Priv Protocol (encryption)</label>
                    <select class="form-control" name="snmp_v3_priv_proto" id="snmp_v3_priv_proto">
                        <option value="">—</option>
                        <?php foreach ($devPrivProtoOpts as $p): ?>
                            <option value="<?= $p ?>"
                                <?= $devPrivProtoNorm === $p ? 'selected' : '' ?>>
                                <?= $p ?>
                            </option>
                        <?php endforeach; ?>
                        <?php if ($devPrivProtoNorm !== '' && !in_array($devPrivProtoNorm, $devPrivProtoOpts, true)): ?>
                            <option value="<?= App::e($devPrivProtoNorm) ?>" selected><?= App::e($devPrivProtoNorm) ?></option>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="form-row snmp-v3-fields"><label>SNMPv3 Priv Passphrase</label>
                    <input class="form-control" type="password" name="snmp_v3_priv_pass" id="snmp_v3_priv_pass"
                           value=""
                           placeholder="<?= !empty($device['snmp_v3_priv_pass']) ? '•••• saved (leave blank to keep)' : '' ?>"
                           autocomplete="new-password"></div>
                <div class="form-row snmp-v3-fields"><label>SNMPv3 Context</label>
                    <input class="form-control" name="snmp_v3_context" id="snmp_v3_context"
                           value="<?= App::e((string)($device['snmp_v3_context'] ?? '')) ?>"></div>
                <div class="form-row full snmp-v3-fields"><label>SNMPv3 Engine ID (this device)</label>
                    <input class="form-control" name="snmp_engine_id" id="snmp_engine_id"
                           value="<?= App::e((string)($device['snmp_engine_id'] ?? '')) ?>"
                           placeholder="80001f8880… or 0x80:00:1f:88:…" autocomplete="off">
                    <p class="text-muted" style="font-size:.75rem;margin:.3rem 0 0">
                        Authoritative engine ID of this agent. USM localizes the profile passphrase with it
                        (same user, different keys per box). Required for GET/GETBULK past sysUpTime on some v3 agents.
                    </p>
                </div>

            </fieldset>
        </div>

        <div class="card">
            <div class="card-body form-actions">
                <button class="btn btn-primary" type="submit">
                    <?= $device ? 'Save Changes' : 'Create Device' ?>
                </button>
            </div>
        </div>
    </form>

    <?php if ($device): ?>
        <!-- Timestamped notes -->
        <div class="card">
            <div class="card-header"><h2>Notes</h2></div>
            <div class="card-body">
                <form method="post" class="form-grid" style="margin-bottom:1rem">
                    <input type="hidden" name="_csrf" value="<?= App::e(App::csrfToken()) ?>">
                    <input type="hidden" name="action" value="add_note">
                    <input type="hidden" name="device_id" value="<?= (int)$device['device_id'] ?>">
                    <div class="form-row full"><label>Add note</label>
                        <textarea class="form-control" name="note_text" rows="2" required
                                  placeholder="Each note is saved with date, time, and your username"></textarea>
                    </div>
                    <div class="form-row">
                        <button class="btn btn-secondary btn-sm" type="submit">Add note</button>
                    </div>
                </form>
                <?php if ($deviceNotes): ?>
                    <div class="table-wrap">
                        <table class="data">
                            <thead>
                            <tr><th style="width:11rem">When</th><th style="width:8rem">Who</th><th>Note</th></tr>
                            </thead>
                            <tbody>
                            <?php foreach ($deviceNotes as $n): ?>
                                <tr>
                                    <td class="text-muted" style="white-space:nowrap;font-size:.8rem">
                                        <?= App::e($n['created_at'] ?? '') ?>
                                    </td>
                                    <td style="font-size:.85rem"><?= App::e($n['username'] ?? '—') ?></td>
                                    <td style="white-space:pre-wrap"><?= App::e($n['note_text'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="text-muted">No notes yet.</p>
                <?php endif; ?>
                <?php if (!empty($device['notes'])): ?>
                    <details style="margin-top:1rem">
                        <summary class="text-muted" style="cursor:pointer">Legacy freeform notes</summary>
                        <pre style="white-space:pre-wrap;font-size:.85rem"><?= App::e($device['notes']) ?></pre>
                    </details>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php
    $dataPortsEdit = $device
        ? array_values(array_filter($ports, static fn($p) => ($p['port_type'] ?? '') === 'data'))
        : [];
    if ($device && $dataPortsEdit): ?>
        <div class="card">
            <div class="card-header"><h2>Data interface labels</h2></div>
            <div class="card-body flush">
                <table class="data">
                    <thead>
                    <tr><th>#</th><th>Label</th><th>Media</th><th>Speed</th><th>Notes</th><th></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($dataPortsEdit as $p): ?>
                        <tr>
                            <form method="post">
                                <input type="hidden" name="_csrf" value="<?= App::e(App::csrfToken()) ?>">
                                <input type="hidden" name="action" value="update_port">
                                <input type="hidden" name="port_id" value="<?= (int)$p['port_id'] ?>">
                                <input type="hidden" name="device_id" value="<?= (int)$device['device_id'] ?>">
                                <td><?= (int)$p['port_number'] ?></td>
                                <td><input class="form-control" name="label" value="<?= App::e($p['label']) ?>" style="min-width:100px"></td>
                                <td><input class="form-control" name="media_type" value="<?= App::e($p['media_type']) ?>" style="min-width:80px"></td>
                                <td><input class="form-control" name="speed" value="<?= App::e($p['speed']) ?>" style="min-width:70px"></td>
                                <td><input class="form-control" name="notes" value="<?= App::e($p['notes']) ?>"></td>
                                <td><button class="btn btn-sm btn-secondary" type="submit">Save</button></td>
                            </form>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <script>
    (function () {
        var map = <?= json_encode($cabLocMap, JSON_UNESCAPED_UNICODE) ?>;
        var cab = document.getElementById('cabinet_id');
        var dc = document.getElementById('loc_dc');
        var zone = document.getElementById('loc_zone');
        var row = document.getElementById('loc_row');
        function refreshLoc() {
            var id = cab && cab.value ? String(cab.value) : '';
            var info = map[id] || { dc: '', zone: '', row: '', name: '' };
            if (dc) dc.value = info.dc || '';
            if (zone) zone.value = info.zone || '';
            if (row) row.value = info.row || '';
        }
        if (cab) cab.addEventListener('change', refreshLoc);

        // Filter contacts by department
        var dept = document.getElementById('department_id');
        var contact = document.getElementById('owner_contact_id');
        var contactCatalog = <?= json_encode(array_values(array_merge(
            array_map(static function ($ct) {
                return [
                    'value' => (string)(int)$ct['contact_id'],
                    'department_id' => $ct['department_id'] !== null && $ct['department_id'] !== ''
                        ? (int)$ct['department_id'] : null,
                    'label' => trim(($ct['last_name'] ?? '') . ', ' . ($ct['first_name'] ?? ''), ' ,')
                        . (!empty($ct['email']) ? ' · ' . $ct['email'] : ''),
                    'email' => strtolower(trim((string)($ct['email'] ?? ''))),
                    'source' => 'contact',
                ];
            }, $contacts),
            array_map(static function ($u) {
                $name = trim((string)($u['display_name'] ?? ''));
                if ($name === '') {
                    $name = (string)($u['username'] ?? 'User');
                }
                return [
                    'value' => 'user:' . (int)$u['user_id'],
                    'department_id' => $u['department_id'] !== null && $u['department_id'] !== ''
                        ? (int)$u['department_id'] : null,
                    'label' => $name
                        . (!empty($u['email']) ? ' · ' . $u['email'] : '')
                        . ' (user)',
                    'email' => strtolower(trim((string)($u['email'] ?? ''))),
                    'source' => 'user',
                    'user_id' => (int)$u['user_id'],
                ];
            }, $usersAsContacts)
        )), JSON_UNESCAPED_UNICODE) ?>;
        var selectedContactId = <?= json_encode(
            !empty($device['owner_contact_id']) ? (string)(int)$device['owner_contact_id'] : ''
        ) ?>;
        var selectedContactEmail = <?= json_encode(
            strtolower(trim((string)($device['contact_email'] ?? '')))
        ) ?>;

        function rebuildContactOptions() {
            if (!contact) return;
            var d = dept && dept.value ? String(dept.value) : '';
            var prev = contact.value || selectedContactId || '';
            // Clear all but keep structure
            contact.innerHTML = '';
            var blank = document.createElement('option');
            blank.value = '';
            blank.textContent = '—';
            contact.appendChild(blank);

            var seenEmail = {};
            var added = 0;
            contactCatalog.forEach(function (item) {
                // Filter: show people in selected dept; if no dept selected show all
                var itemDept = item.department_id != null ? String(item.department_id) : '';
                if (d) {
                    // Only this department (skip unassigned people when filtering)
                    if (itemDept !== d) return;
                }
                // Prefer contact record over user when same email
                if (item.email && seenEmail[item.email]) {
                    if (item.source === 'user') return;
                }
                if (item.email) seenEmail[item.email] = true;

                var opt = document.createElement('option');
                opt.value = item.value;
                opt.textContent = item.label || item.value;
                opt.setAttribute('data-dept', itemDept || '0');
                opt.setAttribute('data-source', item.source || '');
                if (item.email) opt.setAttribute('data-email', item.email);
                contact.appendChild(opt);
                added++;
            });

            // Restore selection: exact value, or contact id, or user with matching email
            var restored = false;
            if (prev) {
                for (var i = 0; i < contact.options.length; i++) {
                    if (contact.options[i].value === prev) {
                        contact.selectedIndex = i;
                        restored = true;
                        break;
                    }
                }
            }
            if (!restored && selectedContactEmail) {
                for (var j = 0; j < contact.options.length; j++) {
                    if ((contact.options[j].getAttribute('data-email') || '') === selectedContactEmail) {
                        contact.selectedIndex = j;
                        restored = true;
                        break;
                    }
                }
            }
            if (!restored) {
                contact.value = '';
            }

            var hint = document.getElementById('contact_hint');
            if (hint) {
                if (!d) {
                    hint.textContent = 'Select a department to list its users and contacts, or leave unassigned to see everyone.';
                } else if (added === 0) {
                    hint.textContent = 'No users or contacts in this department yet. Add users under Users & Depts, or contacts with this department.';
                } else {
                    hint.textContent = added + ' contact' + (added === 1 ? '' : 's') + ' available for this department.';
                }
            }
        }
        if (dept) dept.addEventListener('change', function () {
            // Changing department: clear sticky selected contact if it no longer applies
            selectedContactId = '';
            rebuildContactOptions();
        });
        rebuildContactOptions();

        // Apply device template → related fields
        var tpl = document.getElementById('template_id');
        function setVal(name, value) {
            var el = document.querySelector('[name="' + name + '"]');
            if (!el || value === undefined || value === null) return;
            el.value = value;
        }
        if (tpl) {
            tpl.addEventListener('change', function () {
                var opt = tpl.options[tpl.selectedIndex];
                if (!opt || !opt.value) return;
                var type = opt.getAttribute('data-type') || '';
                var model = opt.getAttribute('data-model') || '';
                var mfr = opt.getAttribute('data-mfr') || '';
                var u = opt.getAttribute('data-u') || '1';
                var weight = opt.getAttribute('data-weight') || '';
                var watts = opt.getAttribute('data-watts') || '';
                var dp = opt.getAttribute('data-dataports') || '0';
                var snmp = opt.getAttribute('data-snmp') || '';
                if (type) setVal('device_type', type);
                if (model) setVal('model', model);
                if (mfr) setVal('manufacturer', mfr);
                setVal('u_height', u);
                setVal('weight_kg', weight);
                setVal('nominal_watts', watts);
                setVal('num_data_ports', dp);
                if (snmp) setVal('snmp_version', snmp);
                toggleIdracFields();
            });
        }

        // Dell iDRAC host field (manufacturer starts with "Dell")
        function isDellManufacturer(val) {
            var m = String(val || '').trim().toLowerCase();
            if (!m) return false;
            return m === 'dell' || m.indexOf('dell ') === 0
                || m.indexOf('dell,') === 0 || m.indexOf('dell.') === 0;
        }
        function toggleIdracFields() {
            var mfrEl = document.querySelector('[name="manufacturer"]');
            var row = document.getElementById('idracHostRow');
            var hostEl = document.getElementById('idrac_host');
            if (!row) return;
            var mfr = mfrEl ? mfrEl.value : '';
            var hasHost = hostEl && String(hostEl.value || '').trim() !== '';
            var show = isDellManufacturer(mfr) || hasHost;
            row.hidden = !show;
        }
        var mfrInput = document.querySelector('[name="manufacturer"]');
        if (mfrInput) {
            mfrInput.addEventListener('input', toggleIdracFields);
            mfrInput.addEventListener('change', toggleIdracFields);
        }
        toggleIdracFields();

        // SNMP version / v3 profile helpers
        var snmpVer = document.getElementById('snmp_version');
        var snmpProf = document.getElementById('snmp_v3_profile_id');
        var deviceForm = document.getElementById('deviceForm');
        var lastSnmpWasV3 = snmpVer && snmpVer.value === '3';
        function normalizeDevSnmpVersion(v) {
            v = String(v == null ? '' : v).trim().toLowerCase();
            if (v === 'v3' || v === '3.0') return '3';
            if (v === 'v2c' || v === '2' || v === 'v2') return '2c';
            if (v === 'v1') return '1';
            if (v === '1' || v === '2c' || v === '3') return v;
            return v;
        }
        function toggleSnmpV3Fields(fromUserChange) {
            if (snmpVer) {
                var nv = normalizeDevSnmpVersion(snmpVer.value);
                // Keep empty string for Disabled; only normalize non-empty aliases
                if (snmpVer.value !== '' && nv && snmpVer.value !== nv) snmpVer.value = nv;
            }
            var v3 = snmpVer && snmpVer.value === '3';
            document.querySelectorAll('.snmp-v3-fields').forEach(function (el) {
                el.style.display = v3 ? '' : 'none';
            });
            // Only clear v3 fields when the user leaves v3 — never on initial page load
            if (fromUserChange && !v3 && lastSnmpWasV3) {
                if (snmpProf) snmpProf.value = '';
                ['snmp_v3_user', 'snmp_v3_sec_level', 'snmp_v3_auth_proto', 'snmp_v3_priv_proto', 'snmp_v3_context'].forEach(function (id) {
                    var el = document.getElementById(id);
                    if (el) el.value = '';
                });
                var ap = document.getElementById('snmp_v3_auth_pass');
                var pp = document.getElementById('snmp_v3_priv_pass');
                if (ap) { ap.value = ''; ap.placeholder = ''; }
                if (pp) { pp.value = ''; pp.placeholder = ''; }
            }
            lastSnmpWasV3 = !!v3;
        }
        function hydrateSnmpFromServer() {
            var card = document.getElementById('deviceSnmpEditCard');
            if (!card || !snmpVer) return;
            var savedVer = normalizeDevSnmpVersion(card.getAttribute('data-snmp-version') || '');
            var savedProf = card.getAttribute('data-snmp-profile') || '';
            var savedUser = card.getAttribute('data-snmp-user') || '';
            if (!savedVer && ((savedProf && savedProf !== '0') || savedUser)) {
                savedVer = '3';
            }
            if (savedVer && snmpVer.value !== savedVer) {
                snmpVer.value = savedVer;
            }
            if (savedVer === '3' && snmpProf && savedProf && savedProf !== '0') {
                snmpProf.value = String(savedProf);
            }
            if (savedVer === '3') {
                if (savedUser) setSnmpField('snmp_v3_user', savedUser);
                setSnmpField('snmp_v3_sec_level', card.getAttribute('data-snmp-level') || '');
                setSnmpField('snmp_v3_auth_proto', card.getAttribute('data-snmp-auth') || '');
                setSnmpField('snmp_v3_priv_proto', card.getAttribute('data-snmp-priv') || '');
                setSnmpField('snmp_v3_context', card.getAttribute('data-snmp-context') || '');
            }
            toggleSnmpV3Fields(false);
        }
        function setSnmpField(id, val) {
            var el = document.getElementById(id);
            if (!el || val == null) return;
            var s = String(val);
            // Selects: match case-insensitively; strip non-alnum so SHA-256 matches SHA256
            if (el.tagName === 'SELECT' && s !== '') {
                var want = s.toUpperCase().replace(/[^A-Z0-9]/g, '');
                var matched = false;
                for (var i = 0; i < el.options.length; i++) {
                    var ov = String(el.options[i].value).toUpperCase().replace(/[^A-Z0-9]/g, '');
                    if (ov === want || String(el.options[i].value).toUpperCase() === s.toUpperCase()) {
                        el.selectedIndex = i;
                        matched = true;
                        break;
                    }
                }
                if (!matched) {
                    // Ensure a matching option exists so the value is submitted
                    var o = document.createElement('option');
                    o.value = s;
                    o.textContent = s;
                    el.appendChild(o);
                    el.value = s;
                }
                return;
            }
            el.value = s;
        }
        function applySnmpProfile() {
            if (!snmpProf) return;
            var opt = snmpProf.options[snmpProf.selectedIndex];
            if (!opt || !opt.value) return;
            // Selecting a profile implies SNMPv3
            if (snmpVer && snmpVer.value !== '3') {
                snmpVer.value = '3';
                toggleSnmpV3Fields(false);
            }
            setSnmpField('snmp_v3_user', opt.getAttribute('data-user') || '');
            setSnmpField('snmp_v3_sec_level', opt.getAttribute('data-level') || '');
            setSnmpField('snmp_v3_auth_proto', opt.getAttribute('data-auth-proto') || '');
            setSnmpField('snmp_v3_priv_proto', opt.getAttribute('data-priv-proto') || '');
            setSnmpField('snmp_v3_context', opt.getAttribute('data-context') || '');
            // Passphrases applied server-side from the profile (not embedded in HTML)
            setSnmpField('snmp_v3_auth_pass', '');
            setSnmpField('snmp_v3_priv_pass', '');
            var authEl = document.getElementById('snmp_v3_auth_pass');
            var privEl = document.getElementById('snmp_v3_priv_pass');
            if (authEl) authEl.placeholder = 'From selected profile (applied on Save)';
            if (privEl) privEl.placeholder = 'From selected profile (applied on Save)';
        }
        if (snmpVer) snmpVer.addEventListener('change', function () { toggleSnmpV3Fields(true); });
        if (snmpProf) snmpProf.addEventListener('change', applySnmpProfile);
        // Restore saved SNMP into the form (fixes selects that rendered as Disabled)
        hydrateSnmpFromServer();
        // If already on v3 with a profile selected, fill non-secret fields from the profile
        // (passphrases stay as server-side placeholders)
        if (snmpVer && snmpVer.value === '3' && snmpProf && snmpProf.value) {
            applySnmpProfile();
        }
        // Second pass after other scripts / browser autofill
        setTimeout(function () {
            hydrateSnmpFromServer();
            if (snmpVer && snmpVer.value === '3' && snmpProf && snmpProf.value) {
                applySnmpProfile();
            }
        }, 50);
        // Before submit: only re-apply profile when staying on SNMPv3
        if (deviceForm) {
            deviceForm.addEventListener('submit', function () {
                if (snmpVer && snmpVer.value === '3' && snmpProf && snmpProf.value) {
                    applySnmpProfile();
                }
                // Ensure profile is not posted when not on v3 (hidden fields still submit)
                if (snmpVer && snmpVer.value !== '3' && snmpProf) {
                    snmpProf.value = '';
                }
            });
        }

        var typeSel = document.querySelector('#deviceForm [name="device_type"]');
        var snmpCard = document.getElementById('deviceSnmpEditCard');
        var snmpFields = document.getElementById('deviceSnmpFields');
        var fwEditCard = document.getElementById('deviceFirewallEditCard');
        var fwTypeNote = document.getElementById('deviceFirewallTypeNote');
        function syncFirewallSnmp() {
            if (!typeSel) return;
            var divert = typeSel.value === 'firewall';
            if (fwTypeNote) fwTypeNote.hidden = !divert;
            if (fwEditCard) fwEditCard.hidden = !divert;
            if (snmpCard) snmpCard.hidden = divert;
            if (snmpFields) snmpFields.disabled = divert;
        }
        if (typeSel) {
            typeSel.addEventListener('change', syncFirewallSnmp);
            syncFirewallSnmp();
        }

        // Power Supply line items (PSU ↔ cabinet PDU outlets)
        <?php if ($device): ?>
        var deviceId = <?= (int)$device['device_id'] ?>;
        var cabinetPdus = <?= json_encode(array_map(static function ($p) {
            return [
                'pdu_id' => (int)$p['pdu_id'],
                'name' => $p['name'],
                'outlets' => array_map(static function ($o) {
                    return [
                        'outlet_id' => (int)$o['outlet_id'],
                        'outlet_number' => (int)$o['outlet_number'],
                        'outlet_type' => $o['outlet_type'],
                        'connected_device_id' => $o['connected_device_id'] !== null ? (int)$o['connected_device_id'] : null,
                        'device_power_supply_id' => $o['device_power_supply_id'] !== null ? (int)$o['device_power_supply_id'] : null,
                    ];
                }, $p['outlets'] ?? []),
            ];
        }, $cabinetPdus), JSON_UNESCAPED_UNICODE) ?>;
        var nemaTypes = <?= json_encode(power_device_connector_types()) ?>;

        /** Free outlets for a PDU, plus the currently selected one (if remapping). */
        function psuOutletOptions(pduId, selectedOutletId, currentPsuId) {
            var html = '<option value="">— Available outlets —</option>';
            var pdu = cabinetPdus.find(function (p) { return String(p.pdu_id) === String(pduId); });
            if (!pdu) return html;
            var freeCount = 0;
            (pdu.outlets || []).forEach(function (o) {
                var isCurrent = selectedOutletId != null && selectedOutletId !== ''
                    && String(selectedOutletId) === String(o.outlet_id);
                var taken = o.connected_device_id != null || o.device_power_supply_id != null;
                var ownPsu = currentPsuId && currentPsuId !== 'new'
                    && String(o.device_power_supply_id) === String(currentPsuId);
                if (taken && !isCurrent && !ownPsu) {
                    return;
                }
                freeCount++;
                var lab = '#' + o.outlet_number;
                if (o.outlet_type) lab += ' · ' + o.outlet_type;
                html += '<option value="' + o.outlet_id + '"' +
                    (isCurrent ? ' selected' : '') +
                    '>' + lab + '</option>';
            });
            if (!freeCount) {
                html += '<option value="" disabled>No free outlets on this PDU</option>';
            }
            return html;
        }

        function psuNemaOptions(selected) {
            var html = '<option value="">—</option>';
            nemaTypes.forEach(function (t) {
                html += '<option value="' + t + '"' + (selected === t ? ' selected' : '') + '>' + t + '</option>';
            });
            return html;
        }

        function psuPduOptions(selected) {
            var html = '<option value="">— Select PDU —</option>';
            cabinetPdus.forEach(function (p) {
                html += '<option value="' + p.pdu_id + '"' +
                    (String(selected || '') === String(p.pdu_id) ? ' selected' : '') +
                    '>' + (p.name || ('PDU ' + p.pdu_id)) + '</option>';
            });
            if (!cabinetPdus.length) {
                html += '<option value="" disabled>No PDUs on this cabinet</option>';
            }
            return html;
        }

        /** Keep in-memory outlet occupancy in sync after save/delete. */
        function psuReleaseOutlet(psuId, outletId) {
            cabinetPdus.forEach(function (p) {
                (p.outlets || []).forEach(function (o) {
                    if (outletId && String(o.outlet_id) === String(outletId)) {
                        o.connected_device_id = null;
                        o.device_power_supply_id = null;
                    }
                    if (psuId && psuId !== 'new' && String(o.device_power_supply_id) === String(psuId)) {
                        o.connected_device_id = null;
                        o.device_power_supply_id = null;
                    }
                });
            });
        }

        function psuClaimOutlet(psuId, outletId) {
            if (!outletId || !psuId) return;
            cabinetPdus.forEach(function (p) {
                (p.outlets || []).forEach(function (o) {
                    if (String(o.outlet_id) === String(outletId)) {
                        o.connected_device_id = deviceId;
                        o.device_power_supply_id = parseInt(psuId, 10);
                    }
                });
            });
        }

        function psuRefreshOtherRows(exceptRow) {
            document.querySelectorAll('#psuTableBody tr[data-psu-id]').forEach(function (row) {
                if (row === exceptRow) return;
                var pduSel = row.querySelector('.psu-pdu');
                var outSel = row.querySelector('.psu-outlet');
                if (!pduSel || !outSel || !pduSel.value) return;
                var keep = outSel.value;
                outSel.innerHTML = psuOutletOptions(
                    pduSel.value,
                    keep,
                    row.getAttribute('data-psu-id')
                );
            });
        }

        function bindPsuRow(row) {
            var pduSel = row.querySelector('.psu-pdu');
            var outSel = row.querySelector('.psu-outlet');
            if (pduSel && outSel) {
                pduSel.addEventListener('change', function () {
                    outSel.innerHTML = psuOutletOptions(
                        pduSel.value,
                        null,
                        row.getAttribute('data-psu-id')
                    );
                });
            }
            var saveBtn = row.querySelector('.psu-save');
            var delBtn = row.querySelector('.psu-del');
            if (saveBtn) {
                saveBtn.addEventListener('click', async function () {
                    var id = row.getAttribute('data-psu-id');
                    var prevOutlet = row.getAttribute('data-prev-outlet') || '';
                    var payload = {
                        name: row.querySelector('.psu-name').value || 'PSU',
                        watts: row.querySelector('.psu-watts').value,
                        connector_type: row.querySelector('.psu-connector').value,
                        pdu_id: pduSel.value || null,
                        pdu_outlet_id: outSel.value || null
                    };
                    saveBtn.disabled = true;
                    try {
                        var res;
                        if (id && id !== 'new') {
                            payload.power_supply_id = parseInt(id, 10);
                            res = await ColdAisle.api('api/device_power.php', {
                                method: 'PUT',
                                forcePostOverride: true,
                                body: payload
                            });
                        } else {
                            payload.device_id = deviceId;
                            res = await ColdAisle.api('api/device_power.php', {
                                method: 'POST',
                                body: payload
                            });
                            if (res.power_supply && res.power_supply.power_supply_id) {
                                id = String(res.power_supply.power_supply_id);
                                row.setAttribute('data-psu-id', id);
                            }
                        }
                        // Update occupancy cache so other rows only see free outlets
                        if (prevOutlet) psuReleaseOutlet(id, prevOutlet);
                        psuReleaseOutlet(id, null); // clear any prior claim by this PSU
                        if (outSel.value) {
                            psuClaimOutlet(id, outSel.value);
                            row.setAttribute('data-prev-outlet', outSel.value);
                        } else {
                            row.removeAttribute('data-prev-outlet');
                        }
                        psuRefreshOtherRows(row);
                        ColdAisle.toast('Power supply saved — PDU outlet updated', 'success');
                    } catch (err) {
                        ColdAisle.toast(err.message || 'Save failed', 'danger');
                    }
                    saveBtn.disabled = false;
                });
            }
            if (delBtn) {
                delBtn.addEventListener('click', async function () {
                    var id = row.getAttribute('data-psu-id');
                    var prevOutlet = row.getAttribute('data-prev-outlet') || (outSel && outSel.value) || '';
                    if (!confirm('Remove this power supply?')) return;
                    if (id && id !== 'new') {
                        try {
                            await ColdAisle.api('api/device_power.php?id=' + id, {
                                method: 'DELETE',
                                forcePostOverride: true
                            });
                        } catch (err) {
                            ColdAisle.toast(err.message || 'Delete failed', 'danger');
                            return;
                        }
                    }
                    if (prevOutlet || id) psuReleaseOutlet(id, prevOutlet);
                    row.remove();
                    psuRefreshOtherRows(null);
                    var tbody = document.getElementById('psuTableBody');
                    if (tbody && !tbody.querySelector('tr[data-psu-id]')) {
                        tbody.innerHTML = '<tr class="psu-empty"><td colspan="6" class="text-muted">No power supplies defined.</td></tr>';
                    }
                    ColdAisle.toast('Power supply removed', 'success');
                });
            }
            // Track currently mapped outlet for occupancy refresh
            if (outSel && outSel.value) {
                row.setAttribute('data-prev-outlet', outSel.value);
            }
        }

        document.querySelectorAll('#psuTableBody tr[data-psu-id]').forEach(bindPsuRow);

        var btnAddPsu = document.getElementById('btnAddPsu');
        if (btnAddPsu) {
            btnAddPsu.addEventListener('click', function () {
                var tbody = document.getElementById('psuTableBody');
                var empty = tbody.querySelector('.psu-empty');
                if (empty) empty.remove();
                var n = tbody.querySelectorAll('tr[data-psu-id]').length + 1;
                var tr = document.createElement('tr');
                tr.setAttribute('data-psu-id', 'new');
                tr.innerHTML =
                    '<td><input class="form-control form-control-sm psu-name" value="PSU-' + n + '"></td>' +
                    '<td><input class="form-control form-control-sm psu-watts" type="number" step="0.1" style="width:5.5rem"></td>' +
                    '<td><select class="form-control form-control-sm psu-connector">' + psuNemaOptions('') + '</select></td>' +
                    '<td><select class="form-control form-control-sm psu-pdu">' + psuPduOptions('') + '</select></td>' +
                    '<td><select class="form-control form-control-sm psu-outlet"><option value="">— Available outlets —</option></select></td>' +
                    '<td class="actions" style="white-space:nowrap">' +
                    '<button type="button" class="btn btn-sm btn-secondary psu-save">Save</button> ' +
                    '<button type="button" class="btn btn-sm btn-danger psu-del">×</button></td>';
                tbody.appendChild(tr);
                bindPsuRow(tr);
            });
        }
        <?php endif; ?>
    })();
    </script>
    <?php
    layout_footer();
    exit;
}

// ---- List ----
if (is_file(dirname(__DIR__) . '/src/Services/IcmpMonitorService.php')) {
    require_once dirname(__DIR__) . '/src/Services/IcmpMonitorService.php';
}
$q = trim($_GET['q'] ?? '');
$sql = 'SELECT d.*, c.name AS cabinet_name, dc.name AS dc_name, cr.name AS row_name, z.name AS zone_name,
               dep.name AS department_name, dep.color_hex AS department_color,
               pd.position_u AS parent_position_u, pd.label AS parent_label
        FROM devices d
        LEFT JOIN cabinets c ON c.cabinet_id = d.cabinet_id
        LEFT JOIN rooms r ON r.room_id = c.room_id
        LEFT JOIN datacenters dc ON dc.datacenter_id = r.datacenter_id
        LEFT JOIN cabinet_rows cr ON cr.row_id = c.row_id
        LEFT JOIN power_zones z ON z.zone_id = cr.zone_id
        LEFT JOIN departments dep ON dep.department_id = d.department_id
        LEFT JOIN devices pd ON pd.device_id = d.parent_device_id
        WHERE d.is_active = 1';
$params = [];
if ($q !== '') {
    $sql .= ' AND (d.label LIKE ? OR d.hostname LIKE ? OR d.serial_no LIKE ? OR d.asset_tag LIKE ? OR d.primary_ip LIKE ? OR d.tags LIKE ? OR dep.name LIKE ?)';
    $like = '%' . $q . '%';
    $params = [$like, $like, $like, $like, $like, $like, $like];
}
$sql .= ' ORDER BY d.label';
$listKeep = class_exists('ListPager') ? ListPager::keepGet(['q']) : [];
if (class_exists('ListPager') && ListPager::wantsCsv()) {
    $exportRows = Database::fetchAll(ListPager::applyLimit($sql, 0, ListPager::CSV_MAX), $params);
    $csv = [];
    foreach ($exportRows as $d) {
        $u = '';
        if (!empty($d['parent_device_id'])) {
            $u = $d['position_u'] !== null ? ('slot ' . (int)$d['position_u']) : '';
        } elseif ($d['position_u'] !== null) {
            $u = (int)$d['position_u'] . '–' . ((int)$d['position_u'] + (int)$d['u_height'] - 1);
        }
        $csv[] = [
            $d['label'] ?? '',
            $deviceTypes[$d['device_type'] ?? ''] ?? ($d['device_type'] ?? ''),
            $d['department_name'] ?? '',
            $d['dc_name'] ?? '',
            $d['cabinet_name'] ?? '',
            $u,
            $d['primary_ip'] ?? '',
            $d['serial_no'] ?? '',
            $d['asset_tag'] ?? '',
            $d['hostname'] ?? '',
            $deviceStatuses[$d['status'] ?? ''] ?? ($d['status'] ?? ''),
        ];
    }
    ListPager::sendCsv('coldaisle-devices-' . date('Ymd-His') . '.csv', [
        'Name', 'Type', 'Department', 'Data center', 'Cabinet', 'U', 'IP', 'Serial', 'Asset tag', 'Hostname', 'Status',
    ], $csv);
}
$devTotal = class_exists('ListPager') ? ListPager::count($sql, $params) : count(Database::fetchAll($sql, $params));
$devPager = class_exists('ListPager') ? ListPager::fromRequest($devTotal) : [
    'page' => 1, 'per_page' => max(1, $devTotal), 'offset' => 0, 'total' => $devTotal,
    'pages' => 1, 'from' => $devTotal ? 1 : 0, 'to' => $devTotal,
];
$devices = Database::fetchAll(
    class_exists('ListPager')
        ? ListPager::applyLimit($sql, $devPager['offset'], $devPager['per_page'])
        : $sql,
    $params
);
$canCreate = AuthManager::canEditDevice($user, null);
$canBatchIcmp = AuthManager::canManageDevices($user) || AuthManager::canEditSnmp($user);
if (is_file(dirname(__DIR__) . '/src/Services/IcmpMonitorService.php')) {
    require_once dirname(__DIR__) . '/src/Services/IcmpMonitorService.php';
}
$testingModeList = class_exists('IcmpMonitorService') && IcmpMonitorService::testingModeEnabled();

layout_header('Devices', $user, 'devices');
?>
<div class="flex-between mb-2">
    <?php layout_search_form('Search name, serial, IP, tags, department…', $q, 'pages/devices.php', $listKeep); ?>
    <div class="flex gap-1">
        <?php if (!empty($devPager['total']) && class_exists('ListPager')): ?>
            <a class="btn btn-secondary" href="<?= App::e(ListPager::href('pages/devices.php', $listKeep, ['export' => 'csv'])) ?>">Export CSV</a>
        <?php endif; ?>
        <a class="btn btn-secondary" href="<?= App::e(App::url('pages/device_templates.php')) ?>">Device templates</a>
        <?php if ($canCreate): ?>
            <a class="btn btn-primary" href="?action=new">+ Add Device</a>
        <?php endif; ?>
    </div>
</div>
<div class="card">
    <div class="card-header flex-between">
        <h2 style="margin:0;font-size:1rem">Devices</h2>
        <?php if ($canBatchIcmp): ?>
        <div class="batch-icmp-bar" style="display:flex;flex-wrap:wrap;gap:.4rem;align-items:center">
            <span class="text-muted" style="font-size:.8rem" id="devSelCount">0 selected</span>
            <button type="button" class="btn btn-sm btn-secondary" id="devIcmpOnBtn" disabled
                    title="Enable ICMP monitor on selected devices (needs mgmt/primary IP)">
                Monitor ICMP
            </button>
            <button type="button" class="btn btn-sm btn-ghost" id="devIcmpOffBtn" disabled
                    title="Disable ICMP monitor on selected devices">
                Stop ICMP
            </button>
            <?php if ($testingModeList): ?>
                <button type="button" class="btn btn-sm btn-warning" id="devSimDownBtn" disabled
                        title="Testing mode: simulate outage + [TEST] alert">
                    Simulate outage
                </button>
                <button type="button" class="btn btn-sm btn-secondary" id="devSimUpBtn" disabled
                        title="Testing mode: simulate recovery">
                    Simulate recovery
                </button>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <div class="card-body flush">
        <div class="table-wrap">
            <table class="data" id="deviceListTable">
                <thead>
                <tr>
                    <?php if ($canBatchIcmp): ?>
                    <th class="col-check" style="width:2.2rem">
                        <input type="checkbox" id="devSelectAll" title="Select all on this list" aria-label="Select all devices">
                    </th>
                    <?php endif; ?>
                    <th>Device Name</th>
                    <th>Type</th>
                    <th>Department</th>
                    <th>DC</th>
                    <th>Cabinet</th>
                    <th>U</th>
                    <th>IP</th>
                    <th>Health</th>
                    <th>Status</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($devices as $d):
                    $dc = trim((string)($d['department_color'] ?? ''));
                    if ($dc !== '' && $dc[0] !== '#') {
                        $dc = '#' . $dc;
                    }
                    if ($dc !== '' && !preg_match('/^#[0-9A-Fa-f]{6}$/', $dc)) {
                        $dc = '';
                    }
                    $icmpList = class_exists('IcmpMonitorService')
                        ? IcmpMonitorService::statusFromRow('device', $d)
                        : ['status' => 'off', 'label' => '—'];
                    $hp = (string)($icmpList['status'] ?? 'off');
                    if ($hp === 'up') {
                        $hp = 'ok';
                    }
                    $rowHealth = in_array($hp, ['down', 'crit', 'warn', 'degraded'], true)
                        ? ($hp === 'degraded' ? 'warn' : $hp)
                        : '';
                    if ($hp === 'degraded') {
                        $hp = 'warn';
                    }
                    $hostDev = class_exists('IcmpMonitorService')
                        ? IcmpMonitorService::hostFromDevice($d)
                        : (trim((string)($d['mgmt_ip'] ?? '')) !== ''
                            ? trim((string)$d['mgmt_ip'])
                            : trim((string)($d['primary_ip'] ?? '')));
                    ?>
                    <tr class="<?= $rowHealth !== '' ? 'health-row-' . App::e($rowHealth) : '' ?>"
                        data-device-id="<?= (int)$d['device_id'] ?>">
                        <?php if ($canBatchIcmp): ?>
                        <td class="col-check">
                            <input type="checkbox" class="dev-row-check" value="<?= (int)$d['device_id'] ?>"
                                   data-has-host="<?= $hostDev !== '' ? '1' : '0' ?>"
                                   aria-label="Select <?= App::e((string)$d['label']) ?>">
                        </td>
                        <?php endif; ?>
                        <td><a href="?id=<?= (int)$d['device_id'] ?>"><?= App::e($d['label']) ?></a></td>
                        <td><?= App::e($deviceTypes[$d['device_type']] ?? $d['device_type']) ?></td>
                        <td>
                            <?php if (!empty($d['department_name'])): ?>
                                <span class="dept-chip">
                                    <?php if ($dc !== ''): ?>
                                        <span class="dept-swatch sm" style="background:<?= App::e($dc) ?>"></span>
                                    <?php endif; ?>
                                    <?= App::e($d['department_name']) ?>
                                </span>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td><?= App::e($d['dc_name'] ?? '—') ?></td>
                        <td><?= App::e($d['cabinet_name'] ?? '—') ?></td>
                        <td><?php
                            if (!empty($d['parent_device_id'])) {
                                $pu = $d['parent_position_u'] !== null && $d['parent_position_u'] !== ''
                                    ? (int)$d['parent_position_u'] : null;
                                $slot = $d['position_u'] !== null ? (int)$d['position_u'] : null;
                                if ($pu !== null && $slot !== null) {
                                    echo App::e('U' . $pu . '-' . $slot);
                                } elseif ($slot !== null) {
                                    echo App::e('slot ' . $slot);
                                } else {
                                    echo '—';
                                }
                            } else {
                                echo $d['position_u'] !== null
                                    ? App::e((int)$d['position_u'] . '–' . ((int)$d['position_u'] + (int)$d['u_height'] - 1))
                                    : '—';
                            }
                        ?></td>
                        <td><?= App::e($d['primary_ip'] ?? '—') ?></td>
                        <td>
                            <span class="health-chip health-chip-<?= App::e($hp) ?>"
                                  title="<?= App::e((string)($icmpList['label'] ?? '')) ?>">
                                <span class="health-pulse health-pulse-<?= App::e($hp) ?>" aria-hidden="true"></span>
                                <span class="health-chip-label"><?= App::e((string)($icmpList['label'] ?? '—')) ?></span>
                            </span>
                        </td>
                        <td><span class="badge badge-info"><?= App::e($deviceStatuses[$d['status']] ?? $d['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$devices): ?>
                    <tr><td colspan="<?= $canBatchIcmp ? 10 : 9 ?>" class="text-muted">
                        <?php if ($q !== ''): ?>
                            No devices match “<?= App::e($q) ?>”.
                            <a href="<?= App::e(App::url('pages/devices.php')) ?>">Clear search</a>
                        <?php else: ?>
                            No devices found.
                        <?php endif; ?>
                    </td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if (class_exists('ListPager')) {
            layout_list_pager($devPager, 'pages/devices.php', $listKeep);
        } ?>
    </div>
</div>
<?php if ($canBatchIcmp): ?>
<script>
(function () {
    var selectAll = document.getElementById('devSelectAll');
    var countEl = document.getElementById('devSelCount');
    var btnOn = document.getElementById('devIcmpOnBtn');
    var btnOff = document.getElementById('devIcmpOffBtn');
    var btnDown = document.getElementById('devSimDownBtn');
    var btnUp = document.getElementById('devSimUpBtn');

    function checks() {
        return Array.prototype.slice.call(document.querySelectorAll('.dev-row-check'));
    }
    function selectedIds() {
        return checks().filter(function (c) { return c.checked; }).map(function (c) {
            return parseInt(c.value, 10);
        }).filter(function (n) { return n > 0; });
    }
    function toast(msg, type) {
        if (window.ColdAisle && ColdAisle.toast) ColdAisle.toast(msg, type || 'info');
        else alert(msg);
    }
    function sync() {
        var ids = selectedIds();
        var n = ids.length;
        if (countEl) countEl.textContent = n + ' selected';
        [btnOn, btnOff, btnDown, btnUp].forEach(function (b) {
            if (b) b.disabled = n < 1;
        });
        if (selectAll) {
            var all = checks();
            selectAll.checked = all.length > 0 && all.every(function (c) { return c.checked; });
            selectAll.indeterminate = n > 0 && n < all.length;
        }
    }
    if (selectAll) {
        selectAll.addEventListener('change', function () {
            checks().forEach(function (c) { c.checked = selectAll.checked; });
            sync();
        });
    }
    checks().forEach(function (c) { c.addEventListener('change', sync); });
    sync();

    function runBatch(action, enabled, confirmMsg) {
        var ids = selectedIds();
        if (!ids.length) return;
        if (confirmMsg && !confirm(confirmMsg.replace('{n}', String(ids.length)))) return;
        var body = { action: action, kind: 'device', ids: ids };
        if (action === 'set_monitor_batch') body.enabled = !!enabled;
        var buttons = [btnOn, btnOff, btnDown, btnUp];
        buttons.forEach(function (b) { if (b) b.disabled = true; });
        ColdAisle.api('api/icmp.php', { method: 'POST', body: body })
            .then(function (data) {
                toast(data.message || 'Done', data.fail_count ? 'warning' : 'success');
                if (!data.fail_count || data.ok_count > 0) {
                    setTimeout(function () { location.reload(); }, 600);
                }
            })
            .catch(function (err) {
                toast((err && err.message) || 'Batch failed', 'error');
            })
            .finally(sync);
    }
    if (btnOn) btnOn.addEventListener('click', function () {
        runBatch('set_monitor_batch', true, 'Enable ICMP monitoring on {n} device(s)? Devices without mgmt/primary IP will be skipped.');
    });
    if (btnOff) btnOff.addEventListener('click', function () {
        runBatch('set_monitor_batch', false, 'Disable ICMP monitoring on {n} device(s)?');
    });
    if (btnDown) btnDown.addEventListener('click', function () {
        runBatch('simulate_outage_batch', null, 'Simulate outage + [TEST] alerts on {n} device(s)?');
    });
    if (btnUp) btnUp.addEventListener('click', function () {
        runBatch('simulate_recovery_batch', null, 'Simulate recovery on {n} device(s)?');
    });
})();
</script>
<?php endif; ?>
<?php layout_footer(); ?>
