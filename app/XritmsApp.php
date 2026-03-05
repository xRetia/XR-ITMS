<?php
class XritmsApp extends MoeApps {

    private $db;
    
    public function __construct() {
        $this->initDatabase();
    }
    
    private function initDatabase() {
        $dbConfig = include E('MOEFRAME_ROOT') . '/conf/database.php';
        try {
            $dsn = "mysql:host={$dbConfig['host']};port={$dbConfig['port']};dbname={$dbConfig['database']};charset={$dbConfig['charset']}";
            $this->db = new PDO($dsn, $dbConfig['username'], $dbConfig['password']);
            $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (PDOException $e) {
            $this->writeLog('database_error', $e->getMessage());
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
        
        switch (trim($soapAction, '"')) {
            case 'urn:dslforum-org:cwmp-1-0#Inform':
                return $this->handleInform($rawPost);
            case 'urn:dslforum-org:cwmp-1-0#SetParameterValuesResponse':
                return $this->handleSetParameterValuesResponse($rawPost);
            default:
                return $this->emptyResponse();
        }
    }
    
    private function handleInform($rawPost) {
        $deviceData = $this->parseInform($rawPost);
        $deviceId = $this->saveDeviceInfo($deviceData);
        
        $setParams = $this->generateSetParams($deviceData['device_info'], $deviceData['param_list']);
        $responseXml = $this->generateSetParameterValuesRequest($setParams, uniqid('acs_'));
        
        header('Content-Type: text/xml; charset=utf-8');
        $this->directshow($responseXml);
    }
    
    private function handleSetParameterValuesResponse($rawPost) {
        $this->writeLog('response', $rawPost, 'unknown');
        return $this->emptyResponse();
    }
    
    private function parseInform($rawPost) {
        $xml = simplexml_load_string($rawPost);
        $xml->registerXPathNamespace('cwmp', 'urn:dslforum-org:cwmp-1-0');
        
        $deviceInfo = [];
        $paramList = [];
        
        $params = $xml->xpath('//cwmp:ParameterList/cwmp:ParameterValueStruct');
        if ($params) {
            foreach ($params as $param) {
                $name = (string)$param->cwmp->Name;
                $value = (string)$param->cwmp->Value;
                $paramList[$name] = $value;
            }
        }
        
        $deviceId = $xml->xpath('//cwmp:DeviceId');
        if ($deviceId) {
            $deviceInfo['serial_number'] = (string)$deviceId[0]->cwmp->SerialNumber;
            $deviceInfo['manufacturer'] = (string)$deviceId[0]->cwmp->Manufacturer;
            $deviceInfo['product_class'] = (string)$deviceId[0]->cwmp->ProductClass;
            $deviceInfo['oui'] = (string)$deviceId[0]->cwmp->OUI;
        }
        
        return [
            'device_info' => $deviceInfo,
            'param_list' => $paramList
        ];
    }
    
    private function saveDeviceInfo($deviceData) {
        if (!$this->db || empty($deviceData['device_info']['serial_number'])) {
            return 0;
        }
        
        $ispType = $this->detectIsp($deviceData['device_info'], $deviceData['param_list']);
        $dataModel = $this->detectDataModel($deviceData['param_list']);
        
        $sql = "INSERT INTO cpe_devices (serial_number, manufacturer, product_class, oui, isp_type, data_model, last_inform_time, ip_address, status) 
                VALUES (:serial_number, :manufacturer, :product_class, :oui, :isp_type, :data_model, NOW(), :ip_address, 1)
                ON DUPLICATE KEY UPDATE 
                manufacturer = VALUES(manufacturer), 
                product_class = VALUES(product_class), 
                oui = VALUES(oui),
                isp_type = VALUES(isp_type),
                data_model = VALUES(data_model),
                last_inform_time = NOW(),
                ip_address = VALUES(ip_address),
                status = 1";
        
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
            if (str_starts_with($key, 'Device.')) return 'TR181';
        }
        return 'TR098';
    }
    
    private function generateSetParams($deviceInfo, $paramList) {
        $isp = $deviceInfo['isp_type'] ?? 'CTC';
        $manufacturer = $deviceInfo['manufacturer'] ?? '';
        
        $template = $this->matchParameterTemplate($isp, $manufacturer, $paramList);
        if (empty($template)) {
            return [];
        }
        
        $params = $template['register_nodes'];
        
        $acsUrl = 'http://' . ($_SERVER['SERVER_NAME'] ?? 'localhost') . ':' . ($_SERVER['SERVER_PORT'] ?? 80) . '/index.php';
        $firstKey = array_key_first($params);
        if ($firstKey && str_starts_with($firstKey, 'Device.')) {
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
            if (str_starts_with($key, 'Device.')) {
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
            case 'templates':
                $this->json(['code' => 0, 'data' => $this->getTemplates()]);
                break;
            case 'tasks':
                $this->json(['code' => 0, 'data' => $this->getTasks()]);
                break;
            case 'logs':
                $this->json(['code' => 0, 'data' => $this->getLogs()]);
                break;
            default:
                $this->json(['code' => 404, 'msg' => '未知操作']);
        }
    }
    
    public function AdminLogin() {
        if (isset($_POST['login'])) {
            $username = $_POST['username'];
            $password = $_POST['password'];
            
            if ($username === 'admin' && $password === 'admin123') {
                $_SESSION['admin_user'] = $username;
                header('Location: /admin');
                exit;
            } else {
                $error_html = '<div class="alert alert-danger" role="alert">用户名或密码错误</div>';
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
                    $status_badge = '<span class="badge bg-primary">已注册</span>';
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
            'title' => '日志审计 - XR-ITMS',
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
        
        return $result ?: ['total' => 0, 'online' => 0, 'registered' => 0];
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
