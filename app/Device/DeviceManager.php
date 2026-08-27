<?php
class DeviceManager {
    private $database;
    private $cwmpHandler;
    private $configManager;
    
    public function __construct($database, $configManager = null) {
        $this->database = $database;
        $this->configManager = $configManager;
    }
    
    public function setCwmpHandler($cwmpHandler) {
        $this->cwmpHandler = $cwmpHandler;
    }
    
    public function setConfigManager($configManager) {
        $this->configManager = $configManager;
    }
    
    public function saveDeviceInfo($deviceData) {
        $db = $this->database->getDb();
        if (!$db || empty($deviceData['device_info']['serial_number'])) {
            $this->database->writeLog('save_error', 'DB or SN empty: db=' . ($db ? 'ok' : 'null') . ', sn=' . ($deviceData['device_info']['serial_number'] ?? 'empty'), 'unknown');
            return 0;
        }
        
        $this->database->writeLog('save_device', 'Starting save for: ' . json_encode($deviceData['device_info']), $deviceData['device_info']['serial_number']);
        
        $ispType = $this->cwmpHandler->detectIsp($deviceData['device_info'], $deviceData['param_list']);
        $dataModel = $this->cwmpHandler->detectDataModel($deviceData['param_list']);
        
        $softwareVersion = $this->extractParamValue($deviceData['param_list'], [
            'InternetGatewayDevice.DeviceInfo.SoftwareVersion',
            'Device.DeviceInfo.SoftwareVersion'
        ]);
        
        $hardwareVersion = $this->extractParamValue($deviceData['param_list'], [
            'InternetGatewayDevice.DeviceInfo.HardwareVersion',
            'Device.DeviceInfo.HardwareVersion'
        ]);
        
        $connectionRequestUrl = $this->extractParamValue($deviceData['param_list'], [
            'InternetGatewayDevice.ManagementServer.ConnectionRequestURL',
            'Device.ManagementServer.ConnectionRequestURL'
        ]);
        
        $template = $this->cwmpHandler ? $this->cwmpHandler->matchParameterTemplate($ispType, $deviceData['device_info']['manufacturer'] ?? '', $deviceData['param_list']) : [];
        $settings = $this->configManager ? $this->configManager->getSettings() : [];
        $crUsername = $template['connection_request_username'] ?? $settings['connection_request_username'] ?? 'RMS';
        $crPassword = $template['connection_request_password'] ?? $settings['connection_request_password'] ?? 'RMS';
        
        $timeExpr = $this->database->isSqlite() ? "datetime('now')" : "NOW()";
        
        $checkSql = "SELECT id FROM cpe_devices WHERE serial_number = :serial_number";
        $stmt = $db->prepare($checkSql);
        $stmt->execute([':serial_number' => $deviceData['device_info']['serial_number']]);
        $exists = $stmt->fetch();
        
        if ($exists) {
            $sql = "UPDATE cpe_devices SET 
                    manufacturer = :manufacturer, 
                    product_class = :product_class, 
                    oui = :oui,
                    isp_type = :isp_type,
                    data_model = :data_model,
                    software_version = :software_version,
                    hardware_version = :hardware_version,
                    connection_request_url = COALESCE(NULLIF(:connection_request_url, ''), connection_request_url),
                    connection_request_username = COALESCE(NULLIF(:connection_request_username, ''), connection_request_username),
                    connection_request_password = COALESCE(NULLIF(:connection_request_password, ''), connection_request_password),
                    last_inform_time = $timeExpr,
                    ip_address = :ip_address,
                    status = 1
                    WHERE serial_number = :serial_number";
        } else {
            $sql = "INSERT INTO cpe_devices (serial_number, manufacturer, product_class, oui, isp_type, data_model, software_version, hardware_version, connection_request_url, connection_request_username, connection_request_password, last_inform_time, ip_address, status) 
                    VALUES (:serial_number, :manufacturer, :product_class, :oui, :isp_type, :data_model, :software_version, :hardware_version, :connection_request_url, :connection_request_username, :connection_request_password, $timeExpr, :ip_address, 1)";
        }
        
        $stmt = $db->prepare($sql);
        $stmt->execute([
            ':serial_number' => $deviceData['device_info']['serial_number'] ?? '',
            ':manufacturer' => $deviceData['device_info']['manufacturer'] ?? '',
            ':product_class' => $deviceData['device_info']['product_class'] ?? '',
            ':oui' => $deviceData['device_info']['oui'] ?? '',
            ':isp_type' => $ispType,
            ':data_model' => $dataModel,
            ':software_version' => $softwareVersion,
            ':hardware_version' => $hardwareVersion,
            ':connection_request_url' => $connectionRequestUrl,
            ':connection_request_username' => $crUsername,
            ':connection_request_password' => $crPassword,
            ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
        
        $deviceId = $exists ? (int)$exists['id'] : (int)$db->lastInsertId();
        $this->cacheParameters($deviceId, $deviceData['param_list'] ?? []);
        return $deviceId;
    }

    /** Cache the latest Inform values as leaves in the RPC parameter tree. */
    public function cacheParameters($deviceId, array $parameters) {
        if ($deviceId <= 0 || empty($parameters)) {
            return;
        }
        $records = [];
        foreach ($parameters as $name => $value) {
            if (!is_string($name) || $name === '') {
                continue;
            }
            $records[] = [
                'name' => $name,
                'value' => is_scalar($value) ? (string)$value : '',
                'type' => $this->inferParameterType($value),
                'is_object' => 0
            ];
        }
        $this->upsertParameterRecords($deviceId, $records);
    }

    /**
     * Save GetParameterNames/Values/Attributes responses into the cached tree.
     * Existing writable and value metadata are preserved when a response omits it.
     */
    public function cacheRpcResponse($serialNumber, array $records) {
        $db = $this->database->getDb();
        if (!$db || $serialNumber === '' || empty($records)) {
            return;
        }
        $stmt = $db->prepare('SELECT id FROM cpe_devices WHERE serial_number = ?');
        $stmt->execute([$serialNumber]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($device) {
            foreach ($records as &$record) {
                if (isset($record['access_list']) && is_array($record['access_list'])) {
                    $record['access_list'] = implode(',', array_filter(array_map('strval', $record['access_list'])));
                }
            }
            unset($record);
            $this->upsertParameterRecords((int)$device['id'], $records);
        }
    }

    public function getRpcTree($deviceId, $prefix = '') {
        $db = $this->database->getDb();
        $deviceId = (int)$deviceId;
        if (!$db || $deviceId <= 0) {
            return [];
        }
        $prefix = trim((string)$prefix);
        $sql = 'SELECT parameter_name, parameter_value, parameter_type, writable, is_object, notification, access_list, updated_at FROM cpe_parameters WHERE device_id = ?';
        $params = [$deviceId];
        if ($prefix !== '') {
            $sql .= ' AND parameter_name LIKE ?';
            $params[] = $prefix . '%';
        }
        $sql .= ' ORDER BY parameter_name';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $leaves = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($leaves)) {
            $serialStmt = $db->prepare('SELECT serial_number FROM cpe_devices WHERE id = ?');
            $serialStmt->execute([$deviceId]);
            $serialNumber = (string)$serialStmt->fetchColumn();
            $legacyParams = $this->getDeviceParams($serialNumber);
            if (!empty($legacyParams)) {
                $this->cacheParameters($deviceId, $legacyParams);
                $stmt->execute($params);
                $leaves = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        $nodes = [];
        foreach ($leaves as $leaf) {
            $name = $leaf['parameter_name'];
            $parts = explode('.', rtrim($name, '.'));
            $parent = '';
            foreach ($parts as $index => $part) {
                $parent .= $part . '.';
                if ($index < count($parts) - 1 && !isset($nodes[$parent])) {
                    $nodes[$parent] = [
                        'parameter_name' => $parent,
                        'parameter_value' => '',
                        'parameter_type' => 'object',
                        'writable' => 0,
                        'is_object' => 1,
                        'notification' => null,
                        'access_list' => '',
                        'updated_at' => $leaf['updated_at']
                    ];
                }
            }
            $nodes[$name] = $leaf;
        }
        ksort($nodes, SORT_NATURAL | SORT_FLAG_CASE);
        $result = [];
        foreach ($nodes as $node) {
            $path = $node['parameter_name'];
            $node['level'] = max(0, substr_count(rtrim($path, '.'), '.') - 1);
            $node['display_name'] = rtrim(strrchr(rtrim($path, '.'), '.') ?: $path, '.');
            $node['has_children'] = !empty($node['is_object']);
            $node['writable'] = !empty($node['writable']);
            $result[] = $node;
        }
        return $result;
    }

    /** Replace the cached GetRPCMethods capability list for a CPE. */
    public function cacheRpcMethods($serialNumber, array $methods) {
        $db = $this->database->getDb();
        if (!$db || $serialNumber === '') {
            return;
        }
        $stmt = $db->prepare('SELECT id FROM cpe_devices WHERE serial_number = ?');
        $stmt->execute([$serialNumber]);
        $deviceId = (int)$stmt->fetchColumn();
        if ($deviceId <= 0) {
            return;
        }
        $unique = [];
        foreach ($methods as $method) {
            $method = trim((string)$method);
            if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $method)) {
                $unique[$method] = true;
            }
        }
        if (empty($unique)) {
            return;
        }
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM cpe_rpc_methods WHERE device_id = ?')->execute([$deviceId]);
            $insert = $db->prepare('INSERT INTO cpe_rpc_methods (device_id, method_name, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)');
            foreach (array_keys($unique) as $method) {
                $insert->execute([$deviceId, $method]);
            }
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $this->database->writeLog('rpc_method_cache_error', $e->getMessage(), $serialNumber);
        }
    }

    public function getRpcMethods($deviceId) {
        $db = $this->database->getDb();
        $deviceId = (int)$deviceId;
        if (!$db || $deviceId <= 0) {
            return [];
        }
        $stmt = $db->prepare('SELECT method_name, updated_at FROM cpe_rpc_methods WHERE device_id = ? ORDER BY method_name');
        $stmt->execute([$deviceId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function isWritableParameter($serialNumber, $parameterName) {
        $db = $this->database->getDb();
        if (!$db || $serialNumber === '' || $parameterName === '') {
            return false;
        }
        $stmt = $db->prepare('SELECT cp.writable FROM cpe_parameters cp INNER JOIN cpe_devices cd ON cd.id = cp.device_id WHERE cd.serial_number = ? AND cp.parameter_name = ?');
        $stmt->execute([$serialNumber, $parameterName]);
        return (bool)$stmt->fetchColumn();
    }

    private function upsertParameterRecords($deviceId, array $records) {
        $db = $this->database->getDb();
        if (!$db || empty($records)) {
            return;
        }
        if ($this->database->isSqlite()) {
            $sql = "INSERT INTO cpe_parameters (device_id, parameter_name, parameter_value, parameter_type, writable, is_object, notification, access_list, updated_at)
                VALUES (:device_id, :parameter_name, :parameter_value, :parameter_type, :writable, :is_object, :notification, :access_list, CURRENT_TIMESTAMP)
                ON CONFLICT(device_id, parameter_name) DO UPDATE SET
                    parameter_value = CASE WHEN excluded.parameter_value IS NULL THEN cpe_parameters.parameter_value ELSE excluded.parameter_value END,
                    parameter_type = CASE WHEN excluded.parameter_type IS NULL OR excluded.parameter_type = '' THEN cpe_parameters.parameter_type ELSE excluded.parameter_type END,
                    writable = CASE WHEN excluded.writable IS NULL THEN cpe_parameters.writable ELSE excluded.writable END,
                    is_object = CASE WHEN excluded.is_object IS NULL THEN cpe_parameters.is_object ELSE excluded.is_object END,
                    notification = CASE WHEN excluded.notification IS NULL THEN cpe_parameters.notification ELSE excluded.notification END,
                    access_list = CASE WHEN excluded.access_list IS NULL THEN cpe_parameters.access_list ELSE excluded.access_list END,
                    updated_at = CURRENT_TIMESTAMP";
        } else {
            $sql = "INSERT INTO cpe_parameters (device_id, parameter_name, parameter_value, parameter_type, writable, is_object, notification, access_list, updated_at)
                VALUES (:device_id, :parameter_name, :parameter_value, :parameter_type, :writable, :is_object, :notification, :access_list, CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE
                    parameter_value = IF(VALUES(parameter_value) IS NULL, parameter_value, VALUES(parameter_value)),
                    parameter_type = IF(VALUES(parameter_type) IS NULL OR VALUES(parameter_type) = '', parameter_type, VALUES(parameter_type)),
                    writable = IF(VALUES(writable) IS NULL, writable, VALUES(writable)),
                    is_object = IF(VALUES(is_object) IS NULL, is_object, VALUES(is_object)),
                    notification = IF(VALUES(notification) IS NULL, notification, VALUES(notification)),
                    access_list = IF(VALUES(access_list) IS NULL, access_list, VALUES(access_list)),
                    updated_at = CURRENT_TIMESTAMP";
        }
        $stmt = $db->prepare($sql);
        $existingStmt = $db->prepare('SELECT parameter_value, parameter_type, writable, is_object, notification, access_list FROM cpe_parameters WHERE device_id = ? AND parameter_name = ?');
        foreach ($records as $record) {
            $name = trim((string)($record['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $existingStmt->execute([$deviceId, $name]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $stmt->execute([
                ':device_id' => $deviceId,
                ':parameter_name' => $name,
                ':parameter_value' => array_key_exists('value', $record) ? $record['value'] : ($existing['parameter_value'] ?? null),
                ':parameter_type' => $record['type'] ?? ($existing['parameter_type'] ?? null),
                ':writable' => $record['writable'] ?? ($existing['writable'] ?? 0),
                ':is_object' => $record['is_object'] ?? ($existing['is_object'] ?? 0),
                ':notification' => array_key_exists('notification', $record) ? $record['notification'] : ($existing['notification'] ?? null),
                ':access_list' => array_key_exists('access_list', $record) ? $record['access_list'] : ($existing['access_list'] ?? null)
            ]);
        }
    }

    private function inferParameterType($value) {
        if (is_bool($value)) {
            return 'boolean';
        }
        if (is_int($value)) {
            return 'int';
        }
        return 'string';
    }
    
    private function extractParamValue($paramList, $keys) {
        foreach ($keys as $key) {
            if (isset($paramList[$key]) && !empty($paramList[$key])) {
                return $paramList[$key];
            }
        }
        return '';
    }
    
    public function getStats() {
        $db = $this->database->getDb();
        if (!$db) {
            return ['total' => 0, 'online' => 0, 'registered' => 0, 'offline' => 0];
        }

        $timeout = 600;
        if ($this->configManager) {
            $settings = $this->configManager->getSettings();
            $timeout = isset($settings['offline_timeout']) ? (int)$settings['offline_timeout'] : 600;
        }

        $stmt = $db->query("SELECT last_inform_time, registered FROM cpe_devices");
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $total = count($devices);
        $online = 0;
        $offline = 0;
        $registered = 0;
        $now = time();

        foreach ($devices as $device) {
            $lastInformTime = strtotime($device['last_inform_time'] ?? '');
            if ($lastInformTime === false) {
                $lastInformTime = 0;
            }

            $elapsed = $now - $lastInformTime;

            if ($elapsed <= $timeout) {
                $online++;
            } else {
                $offline++;
            }

            if (!empty($device['registered'])) {
                $registered++;
            }
        }

        return [
            'total' => $total,
            'online' => $online,
            'offline' => $offline,
            'registered' => $registered
        ];
    }

    public function markDeviceRegistered($serialNumber) {
        $db = $this->database->getDb();
        if (!$db || empty($serialNumber)) {
            return false;
        }

        $stmt = $db->prepare("UPDATE cpe_devices SET registered = 1 WHERE serial_number = ?");
        return $stmt->execute([$serialNumber]);
    }
    
    public function getDevices() {
        $db = $this->database->getDb();
        if (!$db) {
            return [];
        }
        
        $stmt = $db->query("SELECT * FROM cpe_devices ORDER BY last_inform_time DESC LIMIT 100");
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($devices as &$device) {
            $device['last_inform_time'] = $this->database->formatTimeToGMT8($device['last_inform_time'] ?? '');
        }
        
        $devices = $this->calculateOnlineStatus($devices);
        
        return $devices;
    }
    
    private function calculateOnlineStatus($devices) {
        $timeout = 600;
        if ($this->configManager) {
            $settings = $this->configManager->getSettings();
            $timeout = isset($settings['offline_timeout']) ? (int)$settings['offline_timeout'] : 600;
        }
        
        $now = time();
        
        foreach ($devices as &$device) {
            $lastInformTime = strtotime($device['last_inform_time'] ?? '');
            if ($lastInformTime === false) {
                $lastInformTime = $now;
            }
            
            $elapsed = $now - $lastInformTime;
            
            if (!empty($device['registered'])) {
                $device['status'] = 2;
                $device['online_text'] = '已注册';
                $device['online_class'] = 'primary';
            } elseif ($elapsed > $timeout) {
                $device['status'] = 0;
                $device['online_text'] = '离线';
                $device['online_class'] = 'secondary';
            } else {
                $device['status'] = 1;
                $device['online_text'] = '在线';
                $device['online_class'] = 'success';
            }
        }
        
        return $devices;
    }
    
    public function getDeviceDetail($id) {
        $db = $this->database->getDb();
        if (!$db) {
            return null;
        }
        
        $id = intval($id);
        if ($id <= 0) {
            return null;
        }
        
        $stmt = $db->prepare("SELECT * FROM cpe_devices WHERE id = ?");
        $stmt->execute([$id]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($device) {
            $device['last_inform_time'] = $this->database->formatTimeToGMT8($device['last_inform_time'] ?? '');
        }
        return $device;
    }
    
    public function getDeviceParams($serialNumber) {
        $db = $this->database->getDb();
        if (!$db) {
            return [];
        }

        if (empty($serialNumber)) {
            return [];
        }

        $stmt = $db->prepare("SELECT content FROM cpe_logs WHERE serial_number = ? AND log_type = 'inform' ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$serialNumber]);
        $log = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$log) {
            return [];
        }

        $rawContent = $log['content'] ?? '';

        $params = [];
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loadResult = $dom->loadXML($rawContent, LIBXML_NOCDATA);
        if (!$loadResult) {
            libxml_clear_errors();
            libxml_use_internal_errors(false);
            return [];
        }

        $paramNodes = $dom->getElementsByTagName('ParameterValueStruct');
        foreach ($paramNodes as $param) {
            $nameNode = $param->getElementsByTagName('Name')->item(0);
            $valueNode = $param->getElementsByTagName('Value')->item(0);
            if ($nameNode && $valueNode) {
                $params[$nameNode->textContent] = $valueNode->textContent;
            }
        }
        libxml_use_internal_errors(false);

        return $params;
    }
    
    public function getDevicesByFilter($ispType = '', $manufacturer = '', $status = '', $serialNumber = '') {
        $db = $this->database->getDb();
        if (!$db) {
            return [];
        }
        
        $sql = "SELECT * FROM cpe_devices WHERE 1=1";
        $params = [];
        
        if (!empty($ispType)) {
            $sql .= " AND isp_type = ?";
            $params[] = $ispType;
        }
        
        if (!empty($manufacturer)) {
            $sql .= " AND manufacturer = ?";
            $params[] = $manufacturer;
        }
        
        if ($status !== '') {
            $sql .= " AND status = ?";
            $params[] = intval($status);
        }
        
        if (!empty($serialNumber)) {
            $sql .= " AND serial_number LIKE ?";
            $params[] = '%' . $serialNumber . '%';
        }
        
        $sql .= " ORDER BY last_inform_time DESC LIMIT 100";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($devices as &$device) {
            $device['last_inform_time'] = $this->database->formatTimeToGMT8($device['last_inform_time'] ?? '');
        }

        return $devices;
    }
    
    public function deleteDevices($ids) {
        $db = $this->database->getDb();
        if (!$db || empty($ids)) {
            return ['code' => 400, 'msg' => '参数错误'];
        }
        
        if (is_string($ids)) {
            $ids = json_decode($ids, true);
        }
        
        if (!is_array($ids) || empty($ids)) {
            return ['code' => 400, 'msg' => '无效的设备ID'];
        }
        
        $ids = array_map('intval', $ids);
        $ids = array_filter($ids, function($id) { return $id > 0; });
        
        if (empty($ids)) {
            return ['code' => 400, 'msg' => '无效的设备ID'];
        }
        
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "DELETE FROM cpe_devices WHERE id IN ($placeholders)";
        $stmt = $db->prepare($sql);
        
        if ($stmt->execute($ids)) {
            return ['code' => 0, 'msg' => '删除成功', 'deleted' => $stmt->rowCount()];
        }
        return ['code' => 500, 'msg' => '删除失败'];
    }
}