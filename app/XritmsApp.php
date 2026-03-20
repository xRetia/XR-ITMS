<?php
class XritmsApp extends MoeApps {

    private $db;
    private $isSqlite = false;
    
    public function __construct() {
        $this->initDatabase();
    }
    
    private function initDatabase() {
        $dbConfig = include E('MOEFRAME_ROOT') . '/conf/database.php';
        $this->isSqlite = ($dbConfig['driver'] === 'sqlite');
        
        try {
            if ($this->isSqlite) {
                $dsn = "sqlite:" . $dbConfig['database'];
                $this->db = new PDO($dsn);
                $this->db->exec("PRAGMA foreign_keys = ON;");
                $this->initSqliteTables();
            } else {
                $dsn = "mysql:host={$dbConfig['host']};port={$dbConfig['port']};dbname={$dbConfig['database']};charset={$dbConfig['charset']}";
                $this->db = new PDO($dsn, $dbConfig['username'], $dbConfig['password']);
            }
            $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (PDOException $e) {
            $this->writeLog('database_error', $e->getMessage());
        }
    }
    
    private function initSqliteTables() {
        $this->db->exec("CREATE TABLE IF NOT EXISTS cpe_devices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            serial_number TEXT UNIQUE NOT NULL,
            manufacturer TEXT,
            product_class TEXT,
            oui TEXT,
            isp_type TEXT,
            data_model TEXT DEFAULT 'TR098',
            software_version TEXT,
            hardware_version TEXT,
            last_inform_time TEXT,
            ip_address TEXT,
            status INTEGER DEFAULT 0,
            connection_request_url TEXT,
            connection_request_username TEXT,
            connection_request_password TEXT,
            admin_password TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS isp_parameter_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            template_name TEXT NOT NULL,
            isp TEXT NOT NULL,
            data_model TEXT DEFAULT 'ALL',
            manufacturer TEXT DEFAULT '*',
            product_class TEXT DEFAULT '*',
            is_default INTEGER DEFAULT 0,
            register_nodes TEXT NOT NULL,
            super_password_node TEXT,
            description TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS task_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            task_name TEXT NOT NULL,
            task_type TEXT NOT NULL,
            device_ids TEXT NOT NULL,
            task_params TEXT,
            task_status TEXT DEFAULT 'pending',
            success_count INTEGER DEFAULT 0,
            fail_count INTEGER DEFAULT 0,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS cpe_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            serial_number TEXT,
            log_type TEXT,
            content TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS admin_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT UNIQUE NOT NULL,
            password TEXT NOT NULL,
            role TEXT DEFAULT 'operator',
            status INTEGER DEFAULT 1,
            last_login_time TEXT,
            last_login_ip TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");

        // Lightweight schema migrations for existing SQLite databases.
        $this->ensureSqliteColumn('task_queue', 'task_name', "TEXT NOT NULL DEFAULT ''");
        $this->ensureSqliteColumn('task_queue', 'device_ids', "TEXT NOT NULL DEFAULT '[]'");
        $this->ensureSqliteColumn('task_queue', 'task_status', "TEXT DEFAULT 'pending'");
        $this->ensureSqliteColumn('task_queue', 'success_count', "INTEGER DEFAULT 0");
        $this->ensureSqliteColumn('task_queue', 'fail_count', "INTEGER DEFAULT 0");
        $this->ensureSqliteColumn('cpe_logs', 'content', "TEXT");
        $this->ensureSqliteColumn('admin_users', 'role', "TEXT DEFAULT 'operator'");
        $this->ensureSqliteColumn('admin_users', 'status', "INTEGER DEFAULT 1");
        $this->ensureSqliteColumn('admin_users', 'last_login_time', "TEXT");
        $this->ensureSqliteColumn('admin_users', 'last_login_ip', "TEXT");
    }

    private function ensureSqliteColumn($tableName, $columnName, $columnDefinition) {
        if (!$this->isSqlite || !$this->db) {
            return;
        }

        $stmt = $this->db->query("PRAGMA table_info($tableName)");
        $exists = false;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
            if (($column['name'] ?? '') === $columnName) {
                $exists = true;
                break;
            }
        }

        if (!$exists) {
            $this->db->exec("ALTER TABLE $tableName ADD COLUMN $columnName $columnDefinition");
        }
    }

    private function writeLog($type, $content, $serialNumber = 'unknown') {
        $logFile = E('MOEFRAME_STORAGE') . '/xritms/cpe_' . date('Ymd') . '.log';
        $logEntry = date('Y-m-d H:i:s') . ' [' . $type . '] ' . $serialNumber . ': ' . $content . "\n";
        @file_put_contents($logFile, $logEntry, FILE_APPEND);
    }

    public function Inform() {
        $rawPost = file_get_contents('php://input');
        $soapAction = $_SERVER['HTTP_SOAPACTION'] ?? '';
        
        $this->writeLog('inform', $rawPost, 'unknown');
        $this->writeLog('soapaction', 'SOAPAction: ' . $soapAction, 'unknown');
        
        if (strpos($rawPost, '<cwmp:Inform>') !== false) {
            $deviceData = $this->parseInform($rawPost);
            $deviceId = $this->saveDeviceInfo($deviceData);
            
            $responseXml = $this->generateInformResponse($deviceData['cwmp_id']);
            
            header('Content-Type: text/xml; charset=utf-8');
            header('SOAPAction: ' . $soapAction);
            header('Connection: keep-alive', true);
            echo $responseXml;
            exit(0);
        } elseif (trim($soapAction, '"') === 'urn:dslforum-org:cwmp-1-0#SetParameterValuesResponse') {
            $this->writeLog('response', $rawPost, 'unknown');
            $this->emptyResponse();
        } else {
            $this->emptyResponse();
        }
    }
    
    private function handleInform($rawPost) {
        $deviceData = $this->parseInform($rawPost);
        $deviceId = $this->saveDeviceInfo($deviceData);
        
        $responseXml = $this->generateInformResponse(uniqid('acs_'));
        
        header('Content-Type: text/xml; charset=utf-8');
        $this->directshow($responseXml);
    }
    
    private function handleSetParameterValuesResponse($rawPost) {
        $this->writeLog('response', $rawPost, 'unknown');
        return $this->emptyResponse();
    }
    
    private function parseInform($rawPost) {
        $xml = simplexml_load_string($rawPost);
        if ($xml === false) {
            $this->writeLog('parse_error', 'Invalid XML payload', 'unknown');
            return [
                'device_info' => [],
                'param_list' => [],
                'cwmp_id' => ''
            ];
        }
        $xml->registerXPathNamespace('cwmp', 'urn:dslforum-org:cwmp-1-0');
        
        $deviceInfo = [];
        $paramList = [];
        $cwmpId = '';
        
        $cwmpIdNodes = $xml->xpath('//cwmp:ID');
        if ($cwmpIdNodes) {
            $cwmpId = (string)$cwmpIdNodes[0];
        }
        
        $params = $xml->xpath('//cwmp:ParameterList/cwmp:ParameterValueStruct');
        if ($params) {
            foreach ($params as $param) {
                $name = (string)$param->Name;
                $value = (string)$param->Value;
                $paramList[$name] = $value;
            }
        }
        
        $deviceId = $xml->xpath('//cwmp:DeviceId');
        if (!$deviceId) {
            $deviceId = $xml->xpath('//DeviceId');
        }
        
        if ($deviceId) {
            $deviceInfo['serial_number'] = (string)$deviceId[0]->SerialNumber;
            $deviceInfo['manufacturer'] = (string)$deviceId[0]->Manufacturer;
            $deviceInfo['product_class'] = (string)$deviceId[0]->ProductClass;
            $deviceInfo['oui'] = (string)$deviceId[0]->OUI;
        } else {
            $this->writeLog('parse_error', 'DeviceId not found in XML', 'unknown');
        }
        
        $this->writeLog('parse_result', 'DeviceInfo: ' . json_encode($deviceInfo) . ', CWMP ID: ' . $cwmpId, $deviceInfo['serial_number'] ?? 'unknown');
        
        return [
            'device_info' => $deviceInfo,
            'param_list' => $paramList,
            'cwmp_id' => $cwmpId
        ];
    }
    
    private function saveDeviceInfo($deviceData) {
        if (!$this->db || empty($deviceData['device_info']['serial_number'])) {
            $this->writeLog('save_error', 'DB or SN empty: db=' . ($this->db ? 'ok' : 'null') . ', sn=' . ($deviceData['device_info']['serial_number'] ?? 'empty'), 'unknown');
            return 0;
        }
        
        $this->writeLog('save_device', 'Starting save for: ' . json_encode($deviceData['device_info']), $deviceData['device_info']['serial_number']);
        
        $ispType = $this->detectIsp($deviceData['device_info'], $deviceData['param_list']);
        $dataModel = $this->detectDataModel($deviceData['param_list']);
        
        $timeExpr = $this->isSqlite ? "datetime('now')" : "NOW()";
        
        $checkSql = "SELECT id FROM cpe_devices WHERE serial_number = :serial_number";
        $stmt = $this->db->prepare($checkSql);
        $stmt->execute([':serial_number' => $deviceData['device_info']['serial_number']]);
        $exists = $stmt->fetch();
        
        if ($exists) {
            $sql = "UPDATE cpe_devices SET 
                    manufacturer = :manufacturer, 
                    product_class = :product_class, 
                    oui = :oui,
                    isp_type = :isp_type,
                    data_model = :data_model,
                    last_inform_time = $timeExpr,
                    ip_address = :ip_address,
                    status = 1
                    WHERE serial_number = :serial_number";
        } else {
            $sql = "INSERT INTO cpe_devices (serial_number, manufacturer, product_class, oui, isp_type, data_model, last_inform_time, ip_address, status) 
                    VALUES (:serial_number, :manufacturer, :product_class, :oui, :isp_type, :data_model, $timeExpr, :ip_address, 1)";
        }
        
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':serial_number' => $deviceData['device_info']['serial_number'] ?? '',
            ':manufacturer' => $deviceData['device_info']['manufacturer'] ?? '',
            ':product_class' => $deviceData['device_info']['product_class'] ?? '',
            ':oui' => $deviceData['device_info']['oui'] ?? '',
            ':isp_type' => $ispType,
            ':data_model' => $dataModel,
            ':ip_address' => $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
        
        return $this->db->lastInsertId();
    }
    
    private function detectIsp($deviceInfo, $paramList) {
        foreach ($paramList as $key => $value) {
            if (strpos($key, 'X_CT-COM') !== false) return 'CTC';
            if (strpos($key, 'X_CU-COM') !== false) return 'CU';
            if (strpos($key, 'X_CMCC') !== false) return 'CMCC';
        }
        return 'CTC';
    }
    
    private function detectDataModel($paramList) {
        foreach ($paramList as $key => $value) {
            if (strpos($key, 'Device.') === 0) return 'TR181';
        }
        return 'TR098';
    }
    
    private function generateSetParams($deviceInfo, $paramList) {
        $isp = $deviceInfo['isp_type'] ?? $this->detectIsp($deviceInfo, $paramList);
        $manufacturer = $deviceInfo['manufacturer'] ?? '';
        
        $template = $this->matchParameterTemplate($isp, $manufacturer, $paramList);
        if (empty($template)) {
            return [];
        }
        
        $params = $template['register_nodes'];
        
        $acsUrl = 'http://' . ($_SERVER['SERVER_NAME'] ?? 'localhost') . ':' . ($_SERVER['SERVER_PORT'] ?? 80) . '/index.php';
        $firstKey = array_key_first($params);
        if ($firstKey && strpos($firstKey, 'Device.') === 0) {
            $params['Device.ManagementServer.URL'] = $acsUrl;
        } else {
            $params['InternetGatewayDevice.ManagementServer.URL'] = $acsUrl;
        }
        
        return $params;
    }
    
    private function matchParameterTemplate($isp, $manufacturer, $paramList) {
        global $fullParameterMap;
        
        $dataModel = 'TR098';
        foreach ($paramList as $key => $value) {
            if (strpos($key, 'Device.') === 0) {
                $dataModel = 'TR181';
                break;
            }
        }
        
        if (!isset($fullParameterMap[$isp][$dataModel])) {
            return [];
        }
        
        $templateGroup = $fullParameterMap[$isp][$dataModel];
        
        $manufacturerKey = ucfirst(strtolower(trim($manufacturer)));
        if (isset($templateGroup[$manufacturerKey])) {
            return $templateGroup[$manufacturerKey];
        }
        
        return $templateGroup['*'] ?? [];
    }
    
    private function generateInformResponse($requestId) {
        $xml = '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:SOAP-ENC="http://schemas.xmlsoap.org/soap/encoding/" xmlns:cwmp="urn:dslforum-org:cwmp-1-0" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
  <SOAP-ENV:Header>
    <cwmp:ID SOAP-ENV:mustUnderstand="1">' . $requestId . '</cwmp:ID>
    <cwmp:NoMoreRequests>1</cwmp:NoMoreRequests>
  </SOAP-ENV:Header>
  <SOAP-ENV:Body>
    <cwmp:InformResponse>
      <MaxEnvelopes>1</MaxEnvelopes>
    </cwmp:InformResponse>
  </SOAP-ENV:Body>
</SOAP-ENV:Envelope>';
        
        return $xml;
    }
    
    private function generateSetParameterValuesRequest($params, $requestId) {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header/>
  <soap-env:Body>
    <cwmp:SetParameterValues xmlns:cwmp="urn:dslforum-org:cwmp-1-0">
      <cwmp:ParameterList>
';
        
        foreach ($params as $name => $value) {
            $xml .= '        <cwmp:ParameterValueStruct>
';
            $xml .= '          <cwmp:Name>' . htmlspecialchars($name) . '</cwmp:Name>
';
            $xml .= '          <cwmp:Value>' . htmlspecialchars($value) . '</cwmp:Value>
';
            $xml .= '        </cwmp:ParameterValueStruct>
';
        }
        
        $xml .= '      </cwmp:ParameterList>
';
        $xml .= '      <cwmp:ParameterKey></cwmp:ParameterKey>
';
        $xml .= '    </cwmp:SetParameterValues>
';
        $xml .= '  </soap-env:Body>
';
        $xml .= '</soap-env:Envelope>';
        
        return $xml;
    }
    
    private function emptyResponse() {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header/>
  <soap-env:Body/>
</soap-env:Envelope>';
        
        header('Content-Type: text/xml; charset=utf-8');
        $this->directshow($xml);
    }

    public function Admin() {
        if (!isset($_SESSION['admin_user'])) {
            header('Location: /admin/login');
            exit;
        }
        
        $this->viewrender('admin/dashboard', [
            'title' => 'XR-ITMS 管理后台'
        ]);
    }

    public function AdminApi() {
        if (!isset($_SESSION['admin_user'])) {
            $this->json(['code' => 401, 'msg' => '未登录']);
            return;
        }
        
        $action = $_GET['action'] ?? '';
        
        switch ($action) {
            case 'stats':
                $this->json(['code' => 0, 'data' => $this->getStats()]);
                break;
            case 'devices':
                $this->json(['code' => 0, 'data' => $this->getDevices()]);
                break;
            case 'device_detail':
                $this->json(['code' => 0, 'data' => $this->getDeviceDetail()]);
                break;
            case 'device_params':
                $this->json(['code' => 0, 'data' => $this->getDeviceParams()]);
                break;
            case 'devices_by_filter':
                $this->json(['code' => 0, 'data' => $this->getDevicesByFilter()]);
                break;
            case 'templates':
                $this->json(['code' => 0, 'data' => $this->getTemplates()]);
                break;
            case 'template_detail':
                $this->json(['code' => 0, 'data' => $this->getTemplateDetail()]);
                break;
            case 'template_save':
                $this->json($this->saveTemplate());
                break;
            case 'template_delete':
                $this->json($this->deleteTemplate());
                break;
            case 'tasks':
                $this->json(['code' => 0, 'data' => $this->getTasks()]);
                break;
            case 'task_create':
                $this->json($this->createTask());
                break;
            case 'task_detail':
                $this->json(['code' => 0, 'data' => $this->getTaskDetail()]);
                break;
            case 'logs':
                $this->json(['code' => 0, 'data' => $this->getLogs()]);
                break;
            case 'settings':
                $this->json(['code' => 0, 'data' => $this->getSettings()]);
                break;
            case 'settings_save':
                $this->json($this->saveSettings());
                break;
            case 'change_password':
                $this->json($this->changePassword());
                break;
            default:
                $this->json(['code' => 404, 'msg' => '未找到操作']);
        }
    }
    
    public function AdminLogin() {
        if (isset($_POST['login'])) {
            $username = $_POST['username'];
            $password = $_POST['password'];
            
            if (!$this->db) {
                $error_html = '<div class="alert alert-danger" role="alert">数据库连接失败</div>';
            } else {
                $stmt = $this->db->prepare("SELECT * FROM admin_users WHERE username = ? AND status = 1");
                $stmt->execute([$username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
                if ($user && password_verify($password, $user['password'])) {
                    $_SESSION['admin_user'] = $username;
                    $_SESSION['admin_role'] = $user['role'];
                    if ($this->isSqlite) {
                        $updateStmt = $this->db->prepare("UPDATE admin_users SET last_login_time = datetime('now'), last_login_ip = ? WHERE id = ?");
                    } else {
                        $updateStmt = $this->db->prepare("UPDATE admin_users SET last_login_time = NOW(), last_login_ip = ? WHERE id = ?");
                    }
                    $updateStmt->execute([$_SERVER['REMOTE_ADDR'] ?? '', $user['id']]);
                    header('Location: /admin');
                    exit;
                } else {
                    $error_html = '<div class="alert alert-danger" role="alert">用户名或密码错误</div>';
                }
            }
        } else {
            $error_html = '';
        }
        
        $this->viewrender('admin/login', [
            'title' => 'XR-ITMS 登录',
            'error_html' => $error_html ?? ''
        ]);
    }
    
    public function AdminLogout() {
        session_destroy();
        header('Location: /admin/login');
        exit;
    }
    
    public function AdminDevices() {
        if (!isset($_SESSION['admin_user'])) {
            header('Location: /admin/login');
            exit;
        }
        
        $devices = $this->getDevices();
        
        $device_rows = '';
        if (count($devices) > 0) {
            foreach ($devices as $device) {
                $status_badge = '';
                if ($device['status'] == 0) {
                    $status_badge = '<span class="badge bg-secondary">离线</span>';
                } elseif ($device['status'] == 1) {
                    $status_badge = '<span class="badge bg-success">在线</span>';
                } else {
                    $status_badge = '<span class="badge bg-primary">已启用</span>';
                }
                
                $device_rows .= '<tr>';
                $device_rows .= '<td>' . htmlspecialchars($device['serial_number']) . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($device['manufacturer'] ?? '') . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($device['product_class'] ?? '') . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($device['isp_type'] ?? '') . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($device['data_model'] ?? '') . '</td>';
                $device_rows .= '<td>' . $status_badge . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($device['last_inform_time'] ?? '') . '</td>';
                $device_rows .= '</tr>';
            }
        } else {
            $device_rows = '<tr><td colspan="7" class="text-center">暂无设备数据</td></tr>';
        }
        
        $this->viewrender('admin/devices', [
            'title' => '设备管理 - XR-ITMS',
            'device_rows' => $device_rows
        ]);
    }
    
    public function AdminTemplates() {
        if (!isset($_SESSION['admin_user'])) {
            header('Location: /admin/login');
            exit;
        }
        
        $templates = $this->getTemplates();
        
        $template_rows = '';
        if (count($templates) > 0) {
            foreach ($templates as $template) {
                $is_default_badge = $template['is_default'] == 1 ? '<span class="badge bg-primary">默认</span>' : '';
                
                $template_rows .= '<tr>';
                $template_rows .= '<td>' . htmlspecialchars($template['template_name']) . '</td>';
                $template_rows .= '<td>' . htmlspecialchars($template['isp']) . '</td>';
                $template_rows .= '<td>' . htmlspecialchars($template['data_model']) . '</td>';
                $template_rows .= '<td>' . htmlspecialchars($template['manufacturer']) . '</td>';
                $template_rows .= '<td>' . $is_default_badge . '</td>';
                $template_rows .= '<td>' . htmlspecialchars($template['description'] ?? '') . '</td>';
                $template_rows .= '</tr>';
            }
        } else {
            $template_rows = '<tr><td colspan="6" class="text-center">暂无模板数据</td></tr>';
        }
        
        $this->viewrender('admin/templates', [
            'title' => '参数模板管理 - XR-ITMS',
            'template_rows' => $template_rows
        ]);
    }
    
    public function AdminTasks() {
        if (!isset($_SESSION['admin_user'])) {
            header('Location: /admin/login');
            exit;
        }
        
        $tasks = $this->getTasks();
        
        $task_rows = '';
        if (count($tasks) > 0) {
            foreach ($tasks as $task) {
                $task_type_badge = '';
                if ($task['task_type'] == 'reboot') {
                    $task_type_badge = '<span class="badge bg-warning">重启</span>';
                } elseif ($task['task_type'] == 'set_password') {
                    $task_type_badge = '<span class="badge bg-info">修改密码</span>';
                } elseif ($task['task_type'] == 'set_params') {
                    $task_type_badge = '<span class="badge bg-primary">设置参数</span>';
                } else {
                    $task_type_badge = '<span class="badge bg-secondary">固件升级</span>';
                }
                
                $task_status_badge = '';
                if ($task['task_status'] == 'pending') {
                    $task_status_badge = '<span class="badge bg-secondary">待执行</span>';
                } elseif ($task['task_status'] == 'processing') {
                    $task_status_badge = '<span class="badge bg-primary">执行中</span>';
                } elseif ($task['task_status'] == 'done') {
                    $task_status_badge = '<span class="badge bg-success">已完成</span>';
                } else {
                    $task_status_badge = '<span class="badge bg-danger">失败</span>';
                }
                
                $task_rows .= '<tr>';
                $task_rows .= '<td>' . htmlspecialchars($task['task_name']) . '</td>';
                $task_rows .= '<td>' . $task_type_badge . '</td>';
                $task_rows .= '<td>' . $task_status_badge . '</td>';
                $task_rows .= '<td>' . htmlspecialchars($task['success_count']) . '</td>';
                $task_rows .= '<td>' . htmlspecialchars($task['fail_count']) . '</td>';
                $task_rows .= '<td>' . htmlspecialchars($task['created_at']) . '</td>';
                $task_rows .= '</tr>';
            }
        } else {
            $task_rows = '<tr><td colspan="6" class="text-center">暂无任务数据</td></tr>';
        }
        
        $this->viewrender('admin/tasks', [
            'title' => '批量任务管理 - XR-ITMS',
            'task_rows' => $task_rows
        ]);
    }
    
    public function AdminLogs() {
        if (!isset($_SESSION['admin_user'])) {
            header('Location: /admin/login');
            exit;
        }
        
        $logs = $this->getLogs();
        
        $log_rows = '';
        if (count($logs) > 0) {
            foreach ($logs as $log) {
                $log_type_badge = '';
                if ($log['log_type'] == 'inform') {
                    $log_type_badge = '<span class="badge bg-primary">Inform</span>';
                } elseif ($log['log_type'] == 'request') {
                    $log_type_badge = '<span class="badge bg-info">请求</span>';
                } elseif ($log['log_type'] == 'response') {
                    $log_type_badge = '<span class="badge bg-success">响应</span>';
                } else {
                    $log_type_badge = '<span class="badge bg-danger">错误</span>';
                }
                
                $content_preview = strlen($log['content']) > 100 ? substr($log['content'], 0, 100) . '...' : $log['content'];
                
                $log_rows .= '<tr>';
                $log_rows .= '<td>' . htmlspecialchars($log['serial_number'] ?? '') . '</td>';
                $log_rows .= '<td>' . $log_type_badge . '</td>';
                $log_rows .= '<td><small>' . htmlspecialchars($content_preview) . '</small></td>';
                $log_rows .= '<td>' . htmlspecialchars($log['created_at']) . '</td>';
                $log_rows .= '</tr>';
            }
        } else {
            $log_rows = '<tr><td colspan="4" class="text-center">暂无日志数据</td></tr>';
        }
        
        $this->viewrender('admin/logs', [
            'title' => '日志统计 - XR-ITMS',
            'log_rows' => $log_rows
        ]);
    }
    
    private function getStats() {
        if (!$this->db) {
            return ['total' => 0, 'online' => 0, 'registered' => 0];
        }
        
        $stmt = $this->db->query("SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) as online,
            SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END) as registered
            FROM cpe_devices");
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return [
            'total' => (int)($result['total'] ?? 0),
            'online' => (int)($result['online'] ?? 0),
            'registered' => (int)($result['registered'] ?? 0)
        ];
    }
    
    private function getDevices() {
        if (!$this->db) {
            return [];
        }
        
        $stmt = $this->db->query("SELECT * FROM cpe_devices ORDER BY last_inform_time DESC LIMIT 100");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    private function getTemplates() {
        if (!$this->db) {
            return [];
        }
        
        $stmt = $this->db->query("SELECT * FROM isp_parameter_templates ORDER BY isp, manufacturer");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    private function getTasks() {
        if (!$this->db) {
            return [];
        }
        
        $stmt = $this->db->query("SELECT * FROM task_queue ORDER BY created_at DESC LIMIT 50");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    private function getLogs() {
        if (!$this->db) {
            return [];
        }
        
        $stmt = $this->db->query("SELECT * FROM cpe_logs ORDER BY created_at DESC LIMIT 100");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    private function getDeviceDetail() {
        if (!$this->db) {
            return null;
        }
        
        $id = intval($_GET['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        
        $stmt = $this->db->prepare("SELECT * FROM cpe_devices WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    private function getDeviceParams() {
        if (!$this->db) {
            return [];
        }
        
        $serialNumber = $_GET['serial_number'] ?? '';
        if (empty($serialNumber)) {
            return [];
        }
        
        $stmt = $this->db->prepare("SELECT content FROM cpe_logs WHERE serial_number = ? AND log_type = 'inform' ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$serialNumber]);
        $log = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$log) {
            return [];
        }
        
        $xml = simplexml_load_string($log['content']);
        if (!$xml) {
            return [];
        }
        
        $xml->registerXPathNamespace('cwmp', 'urn:dslforum-org:cwmp-1-0');
        $params = [];
        
        $paramList = $xml->xpath('//cwmp:ParameterList/cwmp:ParameterValueStruct');
        if ($paramList) {
            foreach ($paramList as $param) {
                $name = (string)$param->Name;
                $value = (string)$param->Value;
                $params[$name] = $value;
            }
        }
        
        return $params;
    }
    
    private function getDevicesByFilter() {
        if (!$this->db) {
            return [];
        }
        
        $ispType = $_GET['isp_type'] ?? '';
        $manufacturer = $_GET['manufacturer'] ?? '';
        $status = $_GET['status'] ?? '';
        $serialNumber = $_GET['serial_number'] ?? '';
        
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
        
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    private function getTemplateDetail() {
        if (!$this->db) {
            return null;
        }
        
        $id = intval($_GET['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        
        $stmt = $this->db->prepare("SELECT * FROM isp_parameter_templates WHERE id = ?");
        $stmt->execute([$id]);
        $template = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($template && !empty($template['register_nodes'])) {
            $template['register_nodes_array'] = json_decode($template['register_nodes'], true);
        }
        
        return $template;
    }
    
    private function saveTemplate() {
        if (!$this->db) {
            return ['code' => 500, 'msg' => '数据库未连接'];
        }
        
        $id = intval($_POST['id'] ?? 0);
        $templateName = trim($_POST['template_name'] ?? '');
        $isp = trim($_POST['isp'] ?? '');
        $dataModel = trim($_POST['data_model'] ?? 'ALL');
        $manufacturer = trim($_POST['manufacturer'] ?? '*');
        $productClass = trim($_POST['product_class'] ?? '*');
        $isDefault = isset($_POST['is_default']) ? 1 : 0;
        $registerNodesJson = trim($_POST['register_nodes'] ?? '{}');
        $superPasswordNode = trim($_POST['super_password_node'] ?? '');
        $description = trim($_POST['description'] ?? '');
        
        if (empty($templateName) || empty($isp)) {
            return ['code' => 400, 'msg' => '模板名称和制造商不能为空'];
        }
        
        $registerNodes = json_decode($registerNodesJson, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['code' => 400, 'msg' => '注册点JSON格式错误'];
        }
        
        if ($isDefault) {
            $stmt = $this->db->prepare("UPDATE isp_parameter_templates SET is_default = 0 WHERE isp = ?");
            $stmt->execute([$isp]);
        }
        
        if ($id > 0) {
            $sql = "UPDATE isp_parameter_templates SET 
                    template_name = ?, isp = ?, data_model = ?, manufacturer = ?, 
                    product_class = ?, is_default = ?, register_nodes = ?, 
                    super_password_node = ?, description = ? 
                    WHERE id = ?";
            $stmt = $this->db->prepare($sql);
            $result = $stmt->execute([$templateName, $isp, $dataModel, $manufacturer, 
                $productClass, $isDefault, $registerNodesJson, $superPasswordNode, 
                $description, $id]);
        } else {
            $sql = "INSERT INTO isp_parameter_templates 
                    (template_name, isp, data_model, manufacturer, product_class, 
                    is_default, register_nodes, super_password_node, description) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $this->db->prepare($sql);
            $result = $stmt->execute([$templateName, $isp, $dataModel, $manufacturer, 
                $productClass, $isDefault, $registerNodesJson, $superPasswordNode, 
                $description]);
        }
        
        if ($result) {
            return ['code' => 0, 'msg' => '保存成功'];
        }
        return ['code' => 500, 'msg' => '保存失败'];
    }
    
    private function deleteTemplate() {
        if (!$this->db) {
            return ['code' => 500, 'msg' => '数据库未连接'];
        }
        
        $id = intval($_POST['id'] ?? 0);
        if ($id <= 0) {
            return ['code' => 400, 'msg' => '无效的模板ID'];
        }
        
        $stmt = $this->db->prepare("DELETE FROM isp_parameter_templates WHERE id = ?");
        $result = $stmt->execute([$id]);
        
        if ($result) {
            return ['code' => 0, 'msg' => '删除成功'];
        }
        return ['code' => 500, 'msg' => '删除失败'];
    }
    
    private function getTaskDetail() {
        if (!$this->db) {
            return null;
        }
        
        $id = intval($_GET['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        
        $stmt = $this->db->prepare("SELECT * FROM task_queue WHERE id = ?");
        $stmt->execute([$id]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($task && !empty($task['device_ids'])) {
            $deviceIds = json_decode($task['device_ids'], true);
            if (is_array($deviceIds) && count($deviceIds) > 0) {
                $placeholders = implode(',', array_fill(0, count($deviceIds), '?'));
                $sql = "SELECT id, serial_number, manufacturer, product_class, ip_address FROM cpe_devices WHERE id IN ($placeholders)";
                $stmt = $this->db->prepare($sql);
                $stmt->execute($deviceIds);
                $task['devices'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }
        
        return $task;
    }
    
    private function createTask() {
        if (!$this->db) {
            return ['code' => 500, 'msg' => '数据库未连接'];
        }
        
        $taskName = trim($_POST['task_name'] ?? '');
        $taskType = trim($_POST['task_type'] ?? '');
        $deviceIdsJson = trim($_POST['device_ids'] ?? '[]');
        $taskParamsJson = trim($_POST['task_params'] ?? '{}');
        
        if (empty($taskName) || empty($taskType)) {
            return ['code' => 400, 'msg' => '任务名称和类型不能为空'];
        }
        
        $deviceIds = json_decode($deviceIdsJson, true);
        if (!is_array($deviceIds) || count($deviceIds) == 0) {
            return ['code' => 400, 'msg' => '请选择至少一个设置'];
        }
        
        $validTypes = ['reboot', 'set_password', 'set_params', 'firmware_upgrade'];
        if (!in_array($taskType, $validTypes)) {
            return ['code' => 400, 'msg' => '无效的操作类型'];
        }
        
        $sql = "INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) 
                VALUES (?, ?, ?, ?, 'pending')";
        $stmt = $this->db->prepare($sql);
        $result = $stmt->execute([$taskName, $taskType, $deviceIdsJson, $taskParamsJson]);
        
        if ($result) {
            $taskId = $this->db->lastInsertId();
            $this->executeTaskAsync($taskId);
            return ['code' => 0, 'msg' => '任务创建成功', 'data' => ['task_id' => $taskId]];
        }
        return ['code' => 500, 'msg' => '任务创建失败'];
    }
    
    private function executeTaskAsync($taskId) {
        if (!$this->db) {
            return;
        }
        
        $stmt = $this->db->prepare("SELECT * FROM task_queue WHERE id = ?");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$task) {
            return;
        }
        
        $this->db->exec("UPDATE task_queue SET task_status = 'processing' WHERE id = $taskId");
        
        $deviceIds = json_decode($task['device_ids'], true);
        $taskParams = json_decode($task['task_params'] ?? '{}', true);
        
        $successCount = 0;
        $failCount = 0;
        
        foreach ($deviceIds as $deviceId) {
            $result = $this->executeTaskOnDevice($task['task_type'], $deviceId, $taskParams);
            if ($result) {
                $successCount++;
            } else {
                $failCount++;
            }
        }
        
        $this->db->exec("UPDATE task_queue SET task_status = 'done', success_count = $successCount, fail_count = $failCount WHERE id = $taskId");
    }
    
    private function executeTaskOnDevice($taskType, $deviceId, $taskParams) {
        $stmt = $this->db->prepare("SELECT * FROM cpe_devices WHERE id = ?");
        $stmt->execute([$deviceId]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$device) {
            return false;
        }
        
        if ($taskType === 'reboot') {
            return $this->sendRebootRequest($device);
        } elseif ($taskType === 'set_password') {
            $newPassword = $taskParams['new_password'] ?? 'nE7jA%5m';
            return $this->sendSetPasswordRequest($device, $newPassword);
        } elseif ($taskType === 'set_params') {
            $params = $taskParams['params'] ?? [];
            return $this->sendSetParamsRequest($device, $params);
        }
        
        return false;
    }
    
    private function sendRebootRequest($device) {
        if (empty($device['connection_request_url'])) {
            return false;
        }
        
        $url = $device['connection_request_url'];
        $username = $device['connection_request_username'] ?? 'admin';
        $password = $device['connection_request_password'] ?? 'admin';
        
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header/>
  <soap-env:Body>
    <cwmp:Reboot xmlns:cwmp="urn:dslforum-org:cwmp-1-0">
      <cwmp:CommandKey>reboot_' . time() . '</cwmp:CommandKey>
    </cwmp:Reboot>
  </soap-env:Body>
</soap-env:Envelope>';
        
        return $this->sendCwmpRequest($url, $xml, $username, $password);
    }
    
    private function sendSetPasswordRequest($device, $newPassword) {
        if (empty($device['connection_request_url'])) {
            return false;
        }
        
        $template = $this->matchParameterTemplate($device['isp_type'], $device['manufacturer'], []);
        if (empty($template) || empty($template['super_password_node'])) {
            return false;
        }
        
        $url = $device['connection_request_url'];
        $username = $device['connection_request_username'] ?? 'admin';
        $password = $device['connection_request_password'] ?? 'admin';
        
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header/>
  <soap-env:Body>
    <cwmp:SetParameterValues xmlns:cwmp="urn:dslforum-org:cwmp-1-0">
      <cwmp:ParameterList>
        <cwmp:ParameterValueStruct>
          <cwmp:Name>' . htmlspecialchars($template['super_password_node']) . '</cwmp:Name>
          <cwmp:Value>' . htmlspecialchars($newPassword) . '</cwmp:Value>
        </cwmp:ParameterValueStruct>
      </cwmp:ParameterList>
      <cwmp:ParameterKey>password_' . time() . '</cwmp:ParameterKey>
    </cwmp:SetParameterValues>
  </soap-env:Body>
</soap-env:Envelope>';
        
        return $this->sendCwmpRequest($url, $xml, $username, $password);
    }
    
    private function sendSetParamsRequest($device, $params) {
        if (empty($device['connection_request_url']) || empty($params)) {
            return false;
        }
        
        $url = $device['connection_request_url'];
        $username = $device['connection_request_username'] ?? 'admin';
        $password = $device['connection_request_password'] ?? 'admin';
        
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header/>
  <soap-env:Body>
    <cwmp:SetParameterValues xmlns:cwmp="urn:dslforum-org:cwmp-1-0">
      <cwmp:ParameterList>
';
        
        foreach ($params as $name => $value) {
            $xml .= '        <cwmp:ParameterValueStruct>
';
            $xml .= '          <cwmp:Name>' . htmlspecialchars($name) . '</cwmp:Name>
';
            $xml .= '          <cwmp:Value>' . htmlspecialchars($value) . '</cwmp:Value>\n';
            $xml .= '        </cwmp:ParameterValueStruct>\n';
        }
        
        $xml .= '      </cwmp:ParameterList>
';
        $xml .= '      <cwmp:ParameterKey>params_' . time() . '</cwmp:ParameterKey>
';
        $xml .= '    </cwmp:SetParameterValues>\n';
        $xml .= '  </soap-env:Body>\n';
        $xml .= '</soap-env:Envelope>';
        
        return $this->sendCwmpRequest($url, $xml, $username, $password);
    }
    
    private function sendCwmpRequest($url, $xml, $username, $password) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $xml);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: text/xml; charset=utf-8',
            'SOAPAction: ""'
        ]);
        curl_setopt($ch, CURLOPT_USERPWD, $username . ':' . $password);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        return $httpCode >= 200 && $httpCode < 300;
    }
    
    private function getSettings() {
        $settingsFile = E('MOEFRAME_STORAGE') . '/xritms/settings.json';
        if (file_exists($settingsFile)) {
            return json_decode(file_get_contents($settingsFile), true) ?: [];
        }
        return [
            'acs_url' => '',
            'acs_username' => 'admin',
            'acs_password' => 'admin',
            'connection_request_username' => 'admin',
            'connection_request_password' => 'admin',
            'default_password_ctc' => 'nE7jA%5m',
            'default_password_cu' => 'CUAdmin',
            'default_password_cmcc' => 'aDm8H%MdA',
            'auto_register' => '1',
            'prevent_redirect' => '1'
        ];
    }
    
    private function saveSettings() {
        $settingsFile = E('MOEFRAME_STORAGE') . '/xritms/settings.json';
        
        $settings = [
            'acs_url' => trim($_POST['acs_url'] ?? ''),
            'acs_username' => trim($_POST['acs_username'] ?? 'admin'),
            'acs_password' => trim($_POST['acs_password'] ?? ''),
            'connection_request_username' => trim($_POST['connection_request_username'] ?? 'admin'),
            'connection_request_password' => trim($_POST['connection_request_password'] ?? ''),
            'default_password_ctc' => trim($_POST['default_password_ctc'] ?? 'nE7jA%5m'),
            'default_password_cu' => trim($_POST['default_password_cu'] ?? 'CUAdmin'),
            'default_password_cmcc' => trim($_POST['default_password_cmcc'] ?? 'aDm8H%MdA'),
            'auto_register' => isset($_POST['auto_register']) ? '1' : '0',
            'prevent_redirect' => isset($_POST['prevent_redirect']) ? '1' : '0'
        ];
        
        $dir = dirname($settingsFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        
        if (file_put_contents($settingsFile, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))) {
            return ['code' => 0, 'msg' => '设置保存成功'];
        }
        return ['code' => 500, 'msg' => '设置保存失败'];
    }
    
    private function changePassword() {
        $oldPassword = $_POST['old_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        
        if (empty($oldPassword) || empty($newPassword) || empty($confirmPassword)) {
            return ['code' => 400, 'msg' => '所有字段都不能为空'];
        }
        
        if ($newPassword !== $confirmPassword) {
            return ['code' => 400, 'msg' => '新密码与确认密码不一致'];
        }
        
        if (strlen($newPassword) < 6) {
            return ['code' => 400, 'msg' => '密码长度不能少于6位'];
        }
        
        $username = $_SESSION['admin_user'];
        
        $stmt = $this->db->prepare("SELECT password FROM admin_users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user || !password_verify($oldPassword, $user['password'])) {
            return ['code' => 400, 'msg' => '原密码错误'];
        }
        
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        
        $updateStmt = $this->db->prepare("UPDATE admin_users SET password = ? WHERE username = ?");
        if ($updateStmt->execute([$hashedPassword, $username])) {
            return ['code' => 0, 'msg' => '密码修改成功'];
        }
        return ['code' => 500, 'msg' => '密码修改失败'];
    }
}


$fullParameterMap = [
    'CTC' => [
        'TR098' => [
            '*' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
                    'InternetGatewayDevice.X_CT-COM_UserInfo.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.DeviceInfo.X_CT-COM_TeleComAccount.Password'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
                    'InternetGatewayDevice.X_HW_UserInfo.Status' => '0',
                    'InternetGatewayDevice.X_HW_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_HW_DeviceInfo.SuperPassword'
            ],
            'ZTE' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
                    'InternetGatewayDevice.X_CT-COM_PDTCTUSERINFO.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_PDTCTUSERINFO.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_ZTE_UserAccount.SuperAdminPassword'
            ]
        ],
        'TR181' => [
            '*' => [
                'register_nodes' => [
                    'Device.X_CT-COM_ITMS.Status' => '0',
                    'Device.X_CT-COM_ITMS.RegisterResult' => '1'
                ],
                'super_password_node' => 'Device.DeviceInfo.X_CT-COM_TeleComAccount.Password'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'Device.X_CT-COM_ITMS.Status' => '0',
                    'Device.X_CT-COM_ITMS.RegisterResult' => '1',
                    'Device.X_HW_UserInfo.Status' => '0',
                    'Device.X_HW_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'Device.X_HW_DeviceInfo.SuperPassword'
            ]
        ]
    ],
    'CU' => [
        'TR098' => [
            '*' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Status' => '1',
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Result' => '1',
                    'InternetGatewayDevice.X_CU-COM_RegisterStatus' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.DeviceInfo.X_CU-COM_SuperUser.Password'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Status' => '1',
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Result' => '1',
                    'InternetGatewayDevice.X_HW_CU_UserInfo.RegisterResult' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_HW_UserInfo.AdminPassword'
            ]
        ],
        'TR181' => [
            '*' => [
                'register_nodes' => [
                    'Device.X_CU-COM_UserInfo.Status' => '1',
                    'Device.X_CU-COM_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'Device.DeviceInfo.X_CU-COM_SuperUser.Password'
            ]
        ]
    ],
    'CMCC' => [
        'TR098' => [
            '*' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CMCC_Manager.ITMS_Register' => '1',
                    'InternetGatewayDevice.X_CMCC_UserInfo.RegisterResult' => '1',
                    'InternetGatewayDevice.X_CMCC_RegisterStatus' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.DeviceInfo.X_CMCC_SuperUser.Password'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CMCC_Manager.ITMS_Register' => '1',
                    'InternetGatewayDevice.X_CMCC_UserInfo.RegisterResult' => '1',
                    'InternetGatewayDevice.X_HW_CMCC_Register.Status' => '0',
                    'InternetGatewayDevice.X_HW_CMCC_Register.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_HW_CMCC_Admin.SuperPassword'
            ]
        ],
        'TR181' => [
            '*' => [
                'register_nodes' => [
                    'Device.X_CMCC_Manager.ITMS_RegisterStatus' => '1',
                    'Device.X_CMCC_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'Device.DeviceInfo.X_CMCC_SuperUser.Password'
            ]
        ]
    ]
];







