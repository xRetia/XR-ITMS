<?php
/**
 * XR-ITMS ACS protocol regression suite.
 * Run: php tests/acs_regression.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
chdir($root . '/public');
require_once $root . '/lib/functions.php';
require_once $root . '/app/Core/Database.php';
require_once $root . '/app/Config/ParameterMap.php';
require_once $root . '/app/Cwmp/CwmpHandler.php';
require_once $root . '/app/Device/DeviceManager.php';
require_once $root . '/app/Task/TaskManager.php';

final class RegressionConfig {
    public function getSettings(): array {
        return [
            'acs_url' => 'https://acs.example.test/ACS',
            'acs_auth_enabled' => false,
            'acs_username' => 'acs-user',
            'acs_password' => 'acs-pass',
            'connection_request_username' => 'RMS',
            'connection_request_password' => 'RMS',
            'periodic_inform_interval' => 300,
            'default_password_ctc' => 'test-ctc-password',
            'default_password_cu' => 'test-cu-password',
            'default_password_cmcc' => 'test-cmcc-password',
            'auto_register' => '1',
            'offline_timeout' => 600
        ];
    }

    public function verifyAcsAuth($username, $password): bool {
        return $username === 'acs-user' && $password === 'acs-pass';
    }
}

function assertTrue(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function scalar(PDO $db, string $sql, array $params = []) {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function responseXml(string $method, string $body = '', string $namespace = 'urn:dslforum-org:cwmp-1-2'): string {
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/" xmlns:cwmp="' . $namespace . '">'
        . '<soap-env:Header><cwmp:ID soap-env:mustUnderstand="1">cpe-response</cwmp:ID></soap-env:Header>'
        . '<soap-env:Body><cwmp:' . $method . '>' . $body . '</cwmp:' . $method . '></soap-env:Body>'
        . '</soap-env:Envelope>';
}

function informXml(string $manufacturer, string $serial, string $root, string $vendorNode, string $namespace = 'urn:dslforum-org:cwmp-1-2'): string {
    $prefix = $root === 'Device.' ? 'Device.' : 'InternetGatewayDevice.';
    $parameters = [
        $prefix . 'ManagementServer.URL' => 'https://old.example.test/ACS',
        $prefix . 'ManagementServer.Username' => 'old-user',
        $prefix . 'ManagementServer.Password' => '',
        $prefix . 'ManagementServer.ConnectionRequestUsername' => 'RMS',
        $prefix . 'ManagementServer.ConnectionRequestPassword' => '',
        $prefix . 'ManagementServer.ConnectionRequestURL' => 'http://192.0.2.10:7547/',
        $prefix . 'ManagementServer.PeriodicInformEnable' => '1',
        $prefix . 'ManagementServer.PeriodicInformInterval' => '600',
        $prefix . 'DeviceInfo.SoftwareVersion' => 'V1.0.0',
        $vendorNode => '1'
    ];
    $list = '';
    foreach ($parameters as $name => $value) {
        $list .= '<ParameterValueStruct><Name>' . htmlspecialchars($name, ENT_XML1) . '</Name><Value xsi:type="xsd:string">' . htmlspecialchars($value, ENT_XML1) . '</Value></ParameterValueStruct>';
    }
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/" xmlns:cwmp="' . $namespace . '" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">'
        . '<soap-env:Header><cwmp:ID soap-env:mustUnderstand="1">inform-' . htmlspecialchars($serial, ENT_XML1) . '</cwmp:ID></soap-env:Header>'
        . '<soap-env:Body><cwmp:Inform><DeviceId><Manufacturer>' . htmlspecialchars($manufacturer, ENT_XML1) . '</Manufacturer><OUI>001122</OUI><ProductClass>ONT-Test</ProductClass><SerialNumber>' . htmlspecialchars($serial, ENT_XML1) . '</SerialNumber></DeviceId>'
        . '<Event SOAP-ENC:arrayType="cwmp:EventStruct[1]" xmlns:SOAP-ENC="http://schemas.xmlsoap.org/soap/encoding/"><EventStruct><EventCode>0 BOOTSTRAP</EventCode><CommandKey></CommandKey></EventStruct></Event>'
        . '<MaxEnvelopes>1</MaxEnvelopes><CurrentTime>2026-08-28T00:00:00Z</CurrentTime><RetryCount>0</RetryCount>'
        . '<ParameterList SOAP-ENC:arrayType="cwmp:ParameterValueStruct[' . count($parameters) . ']" xmlns:SOAP-ENC="http://schemas.xmlsoap.org/soap/encoding/">' . $list . '</ParameterList>'
        . '</cwmp:Inform></soap-env:Body></soap-env:Envelope>';
}

function runVendorRegistration(CwmpHandler $handler, PDO $db, string $manufacturer, string $serial, string $root, string $vendorNode, int $port): void {
    $server = [
        'REMOTE_ADDR' => '198.51.100.10',
        'REMOTE_PORT' => (string)$port,
        'HTTP_USER_AGENT' => 'XR-ITMS-regression-ont',
        'HTTP_HOST' => 'acs.example.test',
        'REQUEST_URI' => '/ACS',
        'SCRIPT_NAME' => '/ACS'
    ];
    $first = $handler->processRequest(informXml($manufacturer, $serial, $root, $vendorNode), '', $server);
    assertTrue($first['status'] === 200, $manufacturer . ': Inform must receive HTTP 200');
    assertTrue(substr_count($first['body'], '<SOAP-ENV:Envelope') === 1, $manufacturer . ': Inform response must contain exactly one SOAP envelope');
    assertTrue(strpos($first['body'], 'InformResponse') !== false, $manufacturer . ': InformResponse is missing');
    assertTrue(strpos($first['body'], 'NoMoreRequests') === false, $manufacturer . ': queued command must suppress NoMoreRequests');

    $command = $handler->processRequest('', '', $server);
    assertTrue($command['status'] === 200, $manufacturer . ': empty CPE request must receive queued command');
    assertTrue(strpos($command['body'], 'SetParameterValues') !== false, $manufacturer . ': registration must use SetParameterValues');
    assertTrue(strpos($command['body'], 'xsd:boolean') !== false, $manufacturer . ': boolean parameter must be type annotated');
    assertTrue(strpos($command['body'], 'xsd:unsignedInt') !== false, $manufacturer . ': interval must be numeric type annotated');

    $finish = $handler->processRequest(responseXml('SetParameterValuesResponse', '<Status>0</Status>'), '', $server);
    assertTrue($finish['status'] === 204, $manufacturer . ': final SetParameterValuesResponse must close with HTTP 204');
    assertTrue((int)scalar($db, 'SELECT registered FROM cpe_devices WHERE serial_number = ?', [$serial]) === 1, $manufacturer . ': device must be marked registered only after successful response');
}

$dbPath = $root . '/storage/xritms/xr_itms.db';
@unlink($dbPath);
$database = new Database();
$db = $database->getDb();
assertTrue($db instanceof PDO, 'SQLite database initialization failed');
$defaultAdmin = $db->query("SELECT password FROM admin_users WHERE username = 'admin' AND status = 1")->fetchColumn();
assertTrue(is_string($defaultAdmin) && password_verify('admin123', $defaultAdmin), 'SQLite default admin credentials must match the documented account');
foreach (['cpe_devices', 'cpe_parameters', 'cpe_rpc_methods', 'acs_sessions', 'task_executions', 'task_queue'] as $table) {
    assertTrue((int)scalar($db, "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]) === 1, "Required table {$table} was not created");
}

$config = new RegressionConfig();
$handler = new CwmpHandler($database);
$handler->setConfigManager($config);
$devices = new DeviceManager($database, $config);
$devices->setCwmpHandler($handler);
$handler->setDeviceManager($devices);
$taskManager = new TaskManager($database, $handler);

$db->prepare("INSERT INTO cpe_devices (serial_number, manufacturer, product_class, isp_type, data_model, status) VALUES (?, ?, ?, ?, ?, 1)")
    ->execute(['DEFERRED-TASK-001', 'Huawei', 'ONT-Test', 'CTC', 'TR181']);
$deferredDeviceId = (int)$db->lastInsertId();
$deferredTask = $taskManager->createTask([
    'task_name' => '等待周期上报的读取任务',
    'task_type' => 'get_params',
    'device_ids' => json_encode([$deferredDeviceId]),
    'task_params' => json_encode(['parameter_names' => ['Device.DeviceInfo.SoftwareVersion']])
]);
assertTrue(($deferredTask['code'] ?? 500) === 0, 'A task for a device without ConnectionRequest URL must be created');
$deferredTaskId = (int)$deferredTask['data']['task_id'];
assertTrue(scalar($db, 'SELECT task_status FROM task_queue WHERE id = ?', [$deferredTaskId]) === 'processing', 'A task without ConnectionRequest URL must wait in processing state');
assertTrue(scalar($db, 'SELECT execution_status FROM task_executions WHERE task_id = ?', [$deferredTaskId]) === 'pending', 'A task without ConnectionRequest URL must remain eligible for the next Inform');

assertTrue($handler->normalizeManufacturer('Huawei Technologies Co., Ltd.') === 'Huawei', 'Huawei normalization failed');
assertTrue($handler->normalizeManufacturer('ZTE Corporation') === 'ZTE', 'ZTE normalization failed');
assertTrue($handler->normalizeManufacturer('FiberHome Telecommunication Technologies') === 'FiberHome', 'FiberHome normalization failed');
assertTrue($handler->normalizeManufacturer('友华通信') === 'YouHua', 'YouHua normalization failed');

runVendorRegistration($handler, $db, 'Huawei Technologies Co., Ltd.', 'HW-REG-001', 'Device.', 'Device.X_CT-COM_ITMS.Status', 31001);
runVendorRegistration($handler, $db, 'ZTE Corporation', 'ZTE-REG-001', 'InternetGatewayDevice.', 'InternetGatewayDevice.X_CT-COM_ITMS.Status', 31002);
runVendorRegistration($handler, $db, 'FiberHome Telecommunication Technologies', 'FH-REG-001', 'InternetGatewayDevice.', 'InternetGatewayDevice.X_CT-COM_ITMS.Status', 31003);
runVendorRegistration($handler, $db, '友华通信', 'YH-REG-001', 'InternetGatewayDevice.', 'InternetGatewayDevice.X_CT-COM_ITMS.Status', 31004);

$operatorCases = [
    ['CTC', 'Device.', 'Huawei', 'Device.X_HW_DeviceInfo.SuperPassword'],
    ['CU', 'InternetGatewayDevice.', 'ZTE', 'InternetGatewayDevice.X_ZTE_UserAccount.SuperAdminPassword'],
    ['CMCC', 'Device.', 'Huawei', 'Device.X_HW_CMCC_Admin.SuperPassword']
];
foreach ($operatorCases as [$isp, $rootNode, $manufacturer, $passwordNode]) {
    $baseParams = [$rootNode . 'ManagementServer.URL' => 'https://old.example.test/ACS', $passwordNode => 'old-password'];
    $template = $handler->matchParameterTemplate($isp, $manufacturer, $baseParams);
    foreach ($template['registration_complete_nodes'] as $node => $_value) {
        $baseParams[$node] = '0';
    }
    $params = $handler->generateSetParams(['isp_type' => $isp, 'manufacturer' => $manufacturer], $baseParams, true, ['HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS']);
    foreach ($template['registration_complete_nodes'] as $node => $expected) {
        assertTrue(array_key_exists($node, $params) && (string)$params[$node] === (string)$expected, $isp . ': all reported registration-complete nodes must be dispatched');
    }
    assertTrue(($params[$passwordNode] ?? '') === 'test-' . strtolower($isp) . '-password', $isp . ': reported super-password candidate must receive the carrier password');
}

$huaweiId = (int)scalar($db, 'SELECT id FROM cpe_devices WHERE serial_number = ?', ['HW-REG-001']);
$redirectServer = ['REMOTE_ADDR' => '198.51.100.20', 'REMOTE_PORT' => '31120', 'HTTP_USER_AGENT' => 'XR-ITMS-redirect-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
$repairFirst = $handler->processRequest(informXml('Huawei Technologies Co., Ltd.', 'HW-REG-001', 'Device.', 'Device.X_CT-COM_ITMS.Status'), '', $redirectServer);
assertTrue($repairFirst['status'] === 200 && strpos($repairFirst['body'], 'NoMoreRequests') === false, 'Redirect protection must queue a repair command');
$repairCommand = $handler->processRequest('', '', $redirectServer);
assertTrue(strpos($repairCommand['body'], 'Device.ManagementServer.URL') !== false && strpos($repairCommand['body'], 'https://acs.example.test/ACS') !== false, 'Redirect protection must restore the configured ACS URL');
assertTrue($handler->processRequest(responseXml('SetParameterValuesResponse', '<Status>0</Status>'), '', $redirectServer)['status'] === 204, 'ACS URL repair response must close the CWMP session');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['读取华为版本', 'get_params', json_encode([$huaweiId]), json_encode(['parameter_names' => ['Device.DeviceInfo.SoftwareVersion']])]);
$getTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")
    ->execute([$getTaskId, $huaweiId]);
$getServer = ['REMOTE_ADDR' => '198.51.100.11', 'REMOTE_PORT' => '31101', 'HTTP_USER_AGENT' => 'XR-ITMS-regression-ont', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
$getInform = str_replace('https://old.example.test/ACS', 'https://acs.example.test/ACS', informXml('Huawei Technologies Co., Ltd.', 'HW-REG-001', 'Device.', 'Device.X_CT-COM_ITMS.Status'));
assertTrue($handler->processRequest($getInform, '', $getServer)['status'] === 200, 'Task session Inform must succeed');
$getCommand = $handler->processRequest('', '', $getServer);
assertTrue(strpos($getCommand['body'], 'GetParameterValues') !== false, 'Parameter read task must generate GetParameterValues');
assertTrue(strpos($getCommand['body'], 'Device.DeviceInfo.SoftwareVersion') !== false, 'Requested parameter is missing from GetParameterValues');
assertTrue($handler->processRequest(responseXml('GetParameterValuesResponse'), '', $getServer)['status'] === 204, 'GetParameterValues response must end session');
assertTrue(scalar($db, 'SELECT task_status FROM task_queue WHERE id = ?', [$getTaskId]) === 'done', 'Parameter read task must complete after CPE response');
assertTrue((int)scalar($db, 'SELECT success_count FROM task_queue WHERE id = ?', [$getTaskId]) === 1, 'Successful task execution must be counted');

$treeServer = ['REMOTE_ADDR' => '198.51.100.13', 'REMOTE_PORT' => '31103', 'HTTP_USER_AGENT' => 'XR-ITMS-rpc-tree-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['枚举 RPC 树', 'get_parameter_names', json_encode([$huaweiId]), json_encode(['parameter_path' => 'Device.', 'next_level' => false])]);
$treeTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")->execute([$treeTaskId, $huaweiId]);
assertTrue($handler->processRequest($getInform, '', $treeServer)['status'] === 200, 'RPC tree Inform must succeed');
$treeCommand = $handler->processRequest('', '', $treeServer);
assertTrue(strpos($treeCommand['body'], '<cwmp:GetParameterNames>') !== false && strpos($treeCommand['body'], '<ParameterPath>Device.</ParameterPath>') !== false, 'RPC tree task must generate GetParameterNames');
$treeResponse = responseXml('GetParameterNamesResponse', '<ParameterList><ParameterInfoStruct><Name>Device.WiFi.SSID.1.SSID</Name><Writable>1</Writable></ParameterInfoStruct><ParameterInfoStruct><Name>Device.WiFi.SSID.1.Enable</Name><Writable>true</Writable></ParameterInfoStruct></ParameterList>');
assertTrue($handler->processRequest($treeResponse, '', $treeServer)['status'] === 204, 'GetParameterNamesResponse must close the session');
assertTrue($devices->isWritableParameter('HW-REG-001', 'Device.WiFi.SSID.1.SSID'), 'Discovered writable RPC leaf must be cached as writable');
$treeRows = $devices->getRpcTree($huaweiId);
assertTrue((bool)array_filter($treeRows, fn($row) => $row['parameter_name'] === 'Device.WiFi.SSID.1.SSID'), 'Discovered RPC leaf must be visible in the cached tree');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['下发 RPC 节点', 'set_params', json_encode([$huaweiId]), json_encode(['params' => ['Device.WiFi.SSID.1.SSID' => 'XR-ITMS-Test']])]);
$treeSetTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")->execute([$treeSetTaskId, $huaweiId]);
$treeSetServer = ['REMOTE_ADDR' => '198.51.100.14', 'REMOTE_PORT' => '31104', 'HTTP_USER_AGENT' => 'XR-ITMS-rpc-set-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
assertTrue($handler->processRequest($getInform, '', $treeSetServer)['status'] === 200, 'RPC set Inform must succeed');
$treeSetCommand = $handler->processRequest('', '', $treeSetServer);
assertTrue(strpos($treeSetCommand['body'], 'Device.WiFi.SSID.1.SSID') !== false && strpos($treeSetCommand['body'], 'XR-ITMS-Test') !== false, 'Writable cached RPC leaf must be included in SetParameterValues');
assertTrue($handler->processRequest(responseXml('SetParameterValuesResponse', '<Status>0</Status>'), '', $treeSetServer)['status'] === 204, 'RPC SetParameterValuesResponse must close the session');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['读取 RPC 属性', 'get_parameter_attributes', json_encode([$huaweiId]), json_encode(['parameter_names' => ['Device.WiFi.SSID.1.SSID']])]);
$attributeTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")->execute([$attributeTaskId, $huaweiId]);
$attributeServer = ['REMOTE_ADDR' => '198.51.100.15', 'REMOTE_PORT' => '31105', 'HTTP_USER_AGENT' => 'XR-ITMS-rpc-attribute-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
assertTrue($handler->processRequest($getInform, '', $attributeServer)['status'] === 200, 'RPC attribute Inform must succeed');
$attributeCommand = $handler->processRequest('', '', $attributeServer);
assertTrue(strpos($attributeCommand['body'], '<cwmp:GetParameterAttributes>') !== false, 'Attribute task must generate GetParameterAttributes');
$attributeResponse = responseXml('GetParameterAttributesResponse', '<ParameterList><ParameterAttributeStruct><Name>Device.WiFi.SSID.1.SSID</Name><Notification>2</Notification><AccessList><string>Subscriber</string></AccessList></ParameterAttributeStruct></ParameterList>');
assertTrue($handler->processRequest($attributeResponse, '', $attributeServer)['status'] === 204, 'GetParameterAttributesResponse must close the session');
assertTrue((int)scalar($db, 'SELECT notification FROM cpe_parameters WHERE device_id = ? AND parameter_name = ?', [$huaweiId, 'Device.WiFi.SSID.1.SSID']) === 2, 'RPC notification attribute must be cached');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['设置 RPC 通知', 'set_parameter_attributes', json_encode([$huaweiId]), json_encode(['attributes' => [['name' => 'Device.WiFi.SSID.1.SSID', 'notification_change' => true, 'notification' => 0]]])]);
$setAttributeTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")->execute([$setAttributeTaskId, $huaweiId]);
$setAttributeServer = ['REMOTE_ADDR' => '198.51.100.16', 'REMOTE_PORT' => '31106', 'HTTP_USER_AGENT' => 'XR-ITMS-rpc-attribute-set-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
assertTrue($handler->processRequest($getInform, '', $setAttributeServer)['status'] === 200, 'Set RPC attribute Inform must succeed');
$setAttributeCommand = $handler->processRequest('', '', $setAttributeServer);
assertTrue(strpos($setAttributeCommand['body'], '<cwmp:SetParameterAttributes>') !== false && strpos($setAttributeCommand['body'], '<Notification>0</Notification>') !== false, 'Set RPC attribute task must generate SetParameterAttributes');
assertTrue($handler->processRequest(responseXml('SetParameterAttributesResponse'), '', $setAttributeServer)['status'] === 204, 'SetParameterAttributesResponse must close the session');
assertTrue((int)scalar($db, 'SELECT notification FROM cpe_parameters WHERE device_id = ? AND parameter_name = ?', [$huaweiId, 'Device.WiFi.SSID.1.SSID']) === 0, 'Successful SetParameterAttributes must refresh the cached notification');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['发现 CPE RPC 能力', 'get_rpc_methods', json_encode([$huaweiId]), '{}']);
$methodsTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")->execute([$methodsTaskId, $huaweiId]);
$methodsServer = ['REMOTE_ADDR' => '198.51.100.17', 'REMOTE_PORT' => '31107', 'HTTP_USER_AGENT' => 'XR-ITMS-rpc-methods-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
assertTrue($handler->processRequest($getInform, '', $methodsServer)['status'] === 200, 'RPC methods Inform must succeed');
$methodsCommand = $handler->processRequest('', '', $methodsServer);
assertTrue(strpos($methodsCommand['body'], '<cwmp:GetRPCMethods/>') !== false, 'Capability task must generate GetRPCMethods');
$methodsResponse = responseXml('GetRPCMethodsResponse', '<MethodList><string>Inform</string><string>GetParameterValues</string><string>SetParameterValues</string><string>AddObject</string><string>DeleteObject</string><string>ScheduleInform</string></MethodList>');
assertTrue($handler->processRequest($methodsResponse, '', $methodsServer)['status'] === 204, 'GetRPCMethodsResponse must close the session');
$cachedMethods = array_column($devices->getRpcMethods($huaweiId), 'method_name');
assertTrue(in_array('AddObject', $cachedMethods, true) && in_array('ScheduleInform', $cachedMethods, true), 'CPE RPC capability list must be cached');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['创建端口映射实例', 'add_object', json_encode([$huaweiId]), json_encode(['object_name' => 'Device.NAT.PortMapping.'])]);
$addTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")->execute([$addTaskId, $huaweiId]);
$addServer = ['REMOTE_ADDR' => '198.51.100.18', 'REMOTE_PORT' => '31108', 'HTTP_USER_AGENT' => 'XR-ITMS-add-object-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
assertTrue($handler->processRequest($getInform, '', $addServer)['status'] === 200, 'AddObject Inform must succeed');
$addCommand = $handler->processRequest('', '', $addServer);
assertTrue(strpos($addCommand['body'], '<cwmp:AddObject>') !== false && strpos($addCommand['body'], '<ObjectName>Device.NAT.PortMapping.</ObjectName>') !== false, 'AddObject task must generate a normalized object path');
assertTrue($handler->processRequest(responseXml('AddObjectResponse', '<InstanceNumber>7</InstanceNumber><Status>0</Status>'), '', $addServer)['status'] === 204, 'AddObjectResponse must close the session');
assertTrue(scalar($db, 'SELECT task_status FROM task_queue WHERE id = ?', [$addTaskId]) === 'done', 'AddObject task must complete after CPE acceptance');
assertTrue(strpos((string)scalar($db, 'SELECT result_message FROM task_executions WHERE task_id = ?', [$addTaskId]), 'instance 7') !== false, 'AddObject instance number must be retained in task result');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['删除端口映射实例', 'delete_object', json_encode([$huaweiId]), json_encode(['object_name' => 'Device.NAT.PortMapping.7.'])]);
$deleteTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")->execute([$deleteTaskId, $huaweiId]);
$deleteServer = ['REMOTE_ADDR' => '198.51.100.19', 'REMOTE_PORT' => '31109', 'HTTP_USER_AGENT' => 'XR-ITMS-delete-object-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
assertTrue($handler->processRequest($getInform, '', $deleteServer)['status'] === 200, 'DeleteObject Inform must succeed');
$deleteCommand = $handler->processRequest('', '', $deleteServer);
assertTrue(strpos($deleteCommand['body'], '<cwmp:DeleteObject>') !== false && strpos($deleteCommand['body'], 'Device.NAT.PortMapping.7.') !== false, 'DeleteObject task must generate an instance object path');
assertTrue($handler->processRequest(responseXml('DeleteObjectResponse', '<Status>0</Status>'), '', $deleteServer)['status'] === 204, 'DeleteObjectResponse must close the session');
assertTrue(scalar($db, 'SELECT task_status FROM task_queue WHERE id = ?', [$deleteTaskId]) === 'done', 'DeleteObject task must complete after CPE acceptance');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['计划 CPE 上报', 'schedule_inform', json_encode([$huaweiId]), json_encode(['delay_seconds' => 120])]);
$scheduleTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")->execute([$scheduleTaskId, $huaweiId]);
$scheduleServer = ['REMOTE_ADDR' => '198.51.100.21', 'REMOTE_PORT' => '31110', 'HTTP_USER_AGENT' => 'XR-ITMS-schedule-inform-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
assertTrue($handler->processRequest($getInform, '', $scheduleServer)['status'] === 200, 'ScheduleInform Inform must succeed');
$scheduleCommand = $handler->processRequest('', '', $scheduleServer);
assertTrue(strpos($scheduleCommand['body'], '<cwmp:ScheduleInform>') !== false && strpos($scheduleCommand['body'], '<DelaySeconds>120</DelaySeconds>') !== false, 'ScheduleInform task must generate the requested delay');
assertTrue($handler->processRequest(responseXml('ScheduleInformResponse'), '', $scheduleServer)['status'] === 204, 'ScheduleInformResponse must close the session');
assertTrue(scalar($db, 'SELECT task_status FROM task_queue WHERE id = ?', [$scheduleTaskId]) === 'done', 'ScheduleInform task must complete after CPE acceptance');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['固件升级', 'firmware_upgrade', json_encode([$huaweiId]), json_encode(['url' => 'https://firmware.example.test/ont.bin'])]);
$downloadTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")
    ->execute([$downloadTaskId, $huaweiId]);
$downloadServer = ['REMOTE_ADDR' => '198.51.100.12', 'REMOTE_PORT' => '31102', 'HTTP_USER_AGENT' => 'XR-ITMS-regression-ont', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
assertTrue($handler->processRequest($getInform, '', $downloadServer)['status'] === 200, 'Firmware task Inform must succeed');
$downloadCommand = $handler->processRequest('', '', $downloadServer);
assertTrue(strpos($downloadCommand['body'], '<cwmp:Download>') !== false, 'Firmware task must generate Download');
assertTrue($handler->processRequest(responseXml('DownloadResponse', '<Status>1</Status>'), '', $downloadServer)['status'] === 204, 'DownloadResponse must not mark transfer complete');
assertTrue(scalar($db, 'SELECT task_status FROM task_queue WHERE id = ?', [$downloadTaskId]) === 'processing', 'Firmware task must wait for TransferComplete');
$transferServer = ['REMOTE_ADDR' => '198.51.100.220', 'REMOTE_PORT' => '32220', 'HTTP_USER_AGENT' => 'XR-ITMS-transfer-after-ip-change', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
$transferInform = str_replace('0 BOOTSTRAP', '7 TRANSFER COMPLETE', $getInform);
$transferInformResponse = $handler->processRequest($transferInform, '', $transferServer);
assertTrue($transferInformResponse['status'] === 200 && strpos($transferInformResponse['body'], 'InformResponse') !== false, 'A later transfer-complete Inform must resume the pending Download session');
$transfer = $handler->processRequest(responseXml('TransferComplete', '<CommandKey>task</CommandKey><FaultStruct><FaultCode>0</FaultCode><FaultString>Success</FaultString></FaultStruct>'), '', $transferServer);
assertTrue($transfer['status'] === 200 && strpos($transfer['body'], 'TransferCompleteResponse') !== false, 'TransferComplete must be acknowledged');
assertTrue(scalar($db, 'SELECT task_status FROM task_queue WHERE id = ?', [$downloadTaskId]) === 'done', 'Firmware task must complete only after TransferComplete');

$db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'processing')")
    ->execute(['回传设备配置', 'upload', json_encode([$huaweiId]), json_encode(['url' => 'https://collector.example.test/cwmp/upload'])]);
$uploadTaskId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'triggered')")->execute([$uploadTaskId, $huaweiId]);
$uploadServer = ['REMOTE_ADDR' => '198.51.100.22', 'REMOTE_PORT' => '31111', 'HTTP_USER_AGENT' => 'XR-ITMS-upload-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
assertTrue($handler->processRequest($getInform, '', $uploadServer)['status'] === 200, 'Upload task Inform must succeed');
$uploadCommand = $handler->processRequest('', '', $uploadServer);
assertTrue(strpos($uploadCommand['body'], '<cwmp:Upload>') !== false && strpos($uploadCommand['body'], 'https://collector.example.test/cwmp/upload') !== false, 'Upload task must generate an Upload RPC');
assertTrue($handler->processRequest(responseXml('UploadResponse', '<Status>1</Status>'), '', $uploadServer)['status'] === 204, 'UploadResponse must defer completion until TransferComplete');
assertTrue(scalar($db, 'SELECT task_status FROM task_queue WHERE id = ?', [$uploadTaskId]) === 'processing', 'Upload task must remain processing before TransferComplete');
$uploadTransferServer = ['REMOTE_ADDR' => '198.51.100.221', 'REMOTE_PORT' => '32221', 'HTTP_USER_AGENT' => 'XR-ITMS-upload-transfer-test', 'HTTP_HOST' => 'acs.example.test', 'REQUEST_URI' => '/ACS', 'SCRIPT_NAME' => '/ACS'];
$uploadTransferInform = str_replace('0 BOOTSTRAP', '7 TRANSFER COMPLETE', $getInform);
assertTrue($handler->processRequest($uploadTransferInform, '', $uploadTransferServer)['status'] === 200, 'Upload transfer-complete Inform must resume the active Upload session');
$uploadTransfer = $handler->processRequest(responseXml('TransferComplete', '<CommandKey>task</CommandKey><FaultStruct><FaultCode>0</FaultCode><FaultString>Success</FaultString></FaultStruct>'), '', $uploadTransferServer);
assertTrue($uploadTransfer['status'] === 200 && strpos($uploadTransfer['body'], 'TransferCompleteResponse') !== false, 'Upload TransferComplete must be acknowledged');
assertTrue(scalar($db, 'SELECT task_status FROM task_queue WHERE id = ?', [$uploadTaskId]) === 'done', 'Upload task must complete only after TransferComplete');

assertTrue($handler->processRequest('', '', ['REMOTE_ADDR' => '203.0.113.1', 'REMOTE_PORT' => '1'])['status'] === 204, 'Unmatched empty CPE request must return HTTP 204');

echo "ACS regression suite passed: sessions, registration, vendor normalization, RPC tree, capability discovery, object lifecycle, scheduled Inform, task lifecycle, and file transfer completion.\n";
