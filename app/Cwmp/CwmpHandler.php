<?php
/**
 * TR-069 / CWMP ACS request handler.
 *
 * The CPE owns the HTTP connection.  An ACS must therefore acknowledge Inform
 * first and send a queued RPC only in the response to the following empty CPE
 * request (or to the previous RPC response).  Keeping this state in the
 * database makes the flow work across independent PHP requests.
 */
class CwmpHandler {
    private $database;
    private $deviceManager;
    private $configManager;
    private const SESSION_TTL = 900;

    public function __construct($database) {
        $this->database = $database;
    }

    public function setDeviceManager($deviceManager) {
        $this->deviceManager = $deviceManager;
    }

    public function setConfigManager($configManager) {
        $this->configManager = $configManager;
    }

    /** Entry point used by the web route. */
    public function handleInform() {
        if ($this->configManager && !$this->verifyAcsAuthentication()) {
            $this->database->writeLog('auth_failed', 'ACS authentication failed', 'acs');
            header('WWW-Authenticate: Basic realm="XR-ITMS ACS"', false);
            header('WWW-Authenticate: ' . $this->buildDigestChallenge(), false);
            http_response_code(401);
            echo 'Unauthorized';
            return;
        }

        $result = $this->processRequest(
            file_get_contents('php://input'),
            $_SERVER['HTTP_SOAPACTION'] ?? '',
            $_SERVER
        );
        $this->emitResponse($result);
    }

    /**
     * Pure-ish protocol entry point.  It is intentionally public so protocol
     * regression tests can validate complete CPE exchanges without headers or
     * exit() side effects.
     */
    public function processRequest($rawPost, $soapAction = '', array $server = []) {
        $rawPost = (string)$rawPost;
        $method = $this->getSoapMethod($rawPost, $soapAction);
        $requestUri = $server['REQUEST_URI'] ?? '';
        $sessionKey = $this->buildSessionKey($server);

        $this->database->writeLog(
            'request_start',
            'URI: ' . $requestUri . ', SOAPAction: ' . $soapAction . ', Method: ' . ($method ?: 'empty'),
            'acs'
        );

        if ($method === 'Inform') {
            return $this->handleInformRequest($rawPost, $sessionKey, $server);
        }

        if ($method === '') {
            return $this->dispatchNextCommand($sessionKey);
        }

        if (substr($method, -8) === 'Response') {
            return $this->handleCpeResponse($rawPost, $method, $sessionKey);
        }

        if ($method === 'TransferComplete') {
            return $this->handleTransferComplete($rawPost, $sessionKey);
        }

        $this->database->writeLog('unknown_request', 'Unsupported CWMP method: ' . $method, 'acs');
        return $this->emptyHttpResponse();
    }

    private function emitResponse(array $result) {
        http_response_code($result['status'] ?? 200);
        foreach (($result['headers'] ?? []) as $name => $value) {
            header($name . ': ' . $value, true);
        }
        if (!empty($result['body'])) {
            echo $result['body'];
        }
    }

    private function handleInformRequest($rawPost, $sessionKey, array $server) {
        $deviceData = $this->parseInform($rawPost);
        $serialNumber = $deviceData['device_info']['serial_number'] ?? '';
        if ($serialNumber === '') {
            $this->database->writeLog('inform_invalid', 'Inform is missing DeviceId.SerialNumber', 'unknown');
            return $this->soapResponse($this->generateFault('0', '9003', 'Invalid Inform: DeviceId.SerialNumber is required'));
        }

        $deviceData['device_info']['manufacturer'] = $this->normalizeManufacturer(
            $deviceData['device_info']['manufacturer'] ?? ''
        );
        $this->deviceManager->saveDeviceInfo($deviceData);
        $this->database->writeLog('inform', $rawPost, $serialNumber);

        $ispType = $this->detectIsp($deviceData['device_info'], $deviceData['param_list']);
        $dataModel = $this->detectDataModel($deviceData['param_list']);
        $eventCode = $deviceData['event_code'] ?? '';
        $this->database->writeLog(
            'inform_parse',
            "ISP: {$ispType}, DataModel: {$dataModel}, Event: {$eventCode}",
            $serialNumber
        );

        $commands = $this->planCommands($deviceData, $ispType, $server);
        $namespace = $deviceData['cwmp_namespace'] ?: 'urn:dslforum-org:cwmp-1-0';
        if (!empty($commands)) {
            $this->createSession($sessionKey, $serialNumber, $namespace, $commands);
            $this->database->writeLog('session_queued', 'Queued ' . count($commands) . ' ACS command(s)', $serialNumber);
        } elseif ($this->isTransferCompleteEvent($eventCode) && $this->resumePendingDownloadSession($serialNumber, $sessionKey, $namespace)) {
            $this->database->writeLog('download_session_resumed', 'Matched pending Download to transfer-complete Inform', $serialNumber);
        } else {
            $this->deleteSession($sessionKey);
        }

        return $this->soapResponse(
            $this->generateInformResponse($deviceData['cwmp_id'], $namespace, empty($commands)),
            $serialNumber
        );
    }

    private function planCommands(array $deviceData, $ispType, array $server) {
        $commands = [];
        $settings = $this->getSettings();
        $serialNumber = $deviceData['device_info']['serial_number'];
        $eventCode = $deviceData['event_code'] ?? '';
        $isBootstrap = $this->isBootstrapEvent($eventCode);

        if ($isBootstrap && $this->settingEnabled($settings, 'auto_register', true) && !$this->isDeviceRegistered($serialNumber)) {
            $params = $this->generateSetParams(
                array_merge($deviceData['device_info'], ['isp_type' => $ispType]),
                $deviceData['param_list'],
                true,
                $server
            );
            if (!empty($params)) {
                $commands[] = [
                    'method' => 'SetParameterValues',
                    'params' => $params,
                    'source' => 'auto_register',
                    'mark_registered' => true
                ];
            }
        }

        if (empty($commands) && $this->settingEnabled($settings, 'prevent_redirect', true)) {
            $root = $this->detectDataModel($deviceData['param_list']) === 'TR181' ? 'Device.' : 'InternetGatewayDevice.';
            $urlNode = $root . 'ManagementServer.URL';
            $desiredUrl = $this->resolveAcsUrl($settings, $server);
            $reportedUrl = trim((string)($deviceData['param_list'][$urlNode] ?? ''));
            if ($desiredUrl !== '' && $reportedUrl !== '' && rtrim($reportedUrl, '/') !== rtrim($desiredUrl, '/')) {
                $commands[] = [
                    'method' => 'SetParameterValues',
                    'params' => [$urlNode => $desiredUrl],
                    'source' => 'prevent_redirect'
                ];
                $this->database->writeLog('acs_url_repair', "Restoring {$urlNode} from {$reportedUrl} to {$desiredUrl}", $serialNumber);
            }
        }

        $task = $this->getPendingTaskForDevice($serialNumber);
        if ($task) {
            $command = $this->buildTaskCommand($task, $deviceData);
            if ($command) {
                $commands[] = $command;
                $this->markTaskDispatched($task);
            } else {
                $this->markTaskComplete($task, false);
                $this->database->writeLog('task_invalid', 'Task has no valid CWMP payload: ' . ($task['task_type'] ?? ''), $serialNumber);
            }
        }

        return $commands;
    }

    private function dispatchNextCommand($sessionKey) {
        $session = $this->getSession($sessionKey);
        if (!$session) {
            return $this->emptyHttpResponse();
        }

        $commands = json_decode($session['commands_json'] ?? '[]', true);
        if (!is_array($commands)) {
            $this->deleteSession($sessionKey);
            return $this->emptyHttpResponse();
        }

        $nextIndex = (int)($session['next_command_index'] ?? 0);
        // Download is acknowledged first and completed by a later TransferComplete.
        // Retain its active session even though there is no further immediate RPC.
        if ((int)($session['active_command_index'] ?? -1) >= 0 && !isset($commands[$nextIndex])) {
            return $this->emptyHttpResponse();
        }
        if (!isset($commands[$nextIndex])) {
            $this->deleteSession($sessionKey);
            return $this->emptyHttpResponse();
        }

        $command = $commands[$nextIndex];
        $requestId = 'acs-' . bin2hex(random_bytes(8));
        $commands[$nextIndex]['request_id'] = $requestId;
        $commands[$nextIndex]['status'] = 'sent';
        $this->updateSession($sessionKey, $commands, $nextIndex + 1, $nextIndex);

        $body = $this->generateCommandRequest($command, $requestId, $session['cwmp_namespace']);
        if ($body === '') {
            $this->completeActiveCommand($sessionKey, false, 'Unable to generate CWMP request');
            return $this->dispatchNextCommand($sessionKey);
        }

        $this->database->writeLog('acs_command', $command['method'] . ' sent', $session['serial_number']);
        return $this->soapResponse($body, $session['serial_number']);
    }

    private function handleCpeResponse($rawPost, $method, $sessionKey) {
        $success = !$this->containsSoapFault($rawPost) && $this->responseStatusIsSuccessful($rawPost);
        $session = $this->getSession($sessionKey);
        $serialNumber = $session['serial_number'] ?? 'acs';
        $this->database->writeLog(strtolower($method), $rawPost, $serialNumber);
        if ($success && $session && $this->deviceManager) {
            if ($method === 'GetRPCMethodsResponse') {
                $methods = $this->parseRpcMethods($rawPost);
                if (!empty($methods)) {
                    $this->deviceManager->cacheRpcMethods($serialNumber, $methods);
                }
            } else {
                $records = $this->parseParameterRecords($rawPost, $method);
                if (!empty($records)) {
                    $this->deviceManager->cacheRpcResponse($serialNumber, $records);
                }
            }
        }
        $activeCommand = $this->getActiveCommand($session);
        if (in_array($activeCommand['method'] ?? '', ['Download', 'Upload'], true)
            && in_array($method, ['DownloadResponse', 'UploadResponse'], true) && $success) {
            // File transfers are asynchronous; wait for TransferComplete.
            return $this->emptyHttpResponse();
        }
        $this->completeActiveCommand($sessionKey, $success, $this->responseDetail($rawPost, $method));
        return $this->dispatchNextCommand($sessionKey);
    }

    private function handleTransferComplete($rawPost, $sessionKey) {
        $session = $this->getSession($sessionKey);
        $serialNumber = $session['serial_number'] ?? 'acs';
        $success = !$this->containsSoapFault($rawPost) && $this->transferCompleteIsSuccessful($rawPost);
        $this->database->writeLog('transfer_complete', $rawPost, $serialNumber);
        $this->completeActiveCommand($sessionKey, $success, 'TransferComplete');

        $requestId = $this->extractCwmpId($rawPost);
        $namespace = $this->extractCwmpNamespace($rawPost) ?: 'urn:dslforum-org:cwmp-1-0';
        return $this->soapResponse($this->generateSimpleResponse('TransferCompleteResponse', $requestId, $namespace), $serialNumber);
    }

    private function getActiveCommand($session) {
        if (!$session) {
            return [];
        }
        $commands = json_decode($session['commands_json'] ?? '[]', true);
        $activeIndex = (int)($session['active_command_index'] ?? -1);
        return is_array($commands) && isset($commands[$activeIndex]) ? $commands[$activeIndex] : [];
    }

    private function completeActiveCommand($sessionKey, $success, $detail) {
        $session = $this->getSession($sessionKey);
        if (!$session) {
            return;
        }
        $commands = json_decode($session['commands_json'] ?? '[]', true);
        $activeIndex = (int)($session['active_command_index'] ?? -1);
        if (!is_array($commands) || !isset($commands[$activeIndex])) {
            return;
        }

        $command = $commands[$activeIndex];
        $commands[$activeIndex]['status'] = $success ? 'completed' : 'failed';
        $commands[$activeIndex]['result'] = $detail;
        $this->updateSession(
            $sessionKey,
            $commands,
            (int)($session['next_command_index'] ?? 0),
            -1
        );

        if ($success && !empty($command['mark_registered']) && $this->deviceManager) {
            $this->deviceManager->markDeviceRegistered($session['serial_number']);
        }
        if ($success && !empty($command['parameter_attributes']) && $this->deviceManager) {
            $this->deviceManager->cacheRpcResponse($session['serial_number'], $command['parameter_attributes']);
        }
        if (!empty($command['task_id'])) {
            $this->markTaskComplete($command, $success, $detail);
        }
    }

    private function getPendingTaskForDevice($serialNumber) {
        $db = $this->database->getDb();
        if (!$db || $serialNumber === '') {
            return null;
        }

        try {
            $stmt = $db->prepare("SELECT tq.*, te.id AS execution_id, te.device_id
                FROM task_executions te
                INNER JOIN task_queue tq ON tq.id = te.task_id
                INNER JOIN cpe_devices cd ON cd.id = te.device_id
                WHERE cd.serial_number = ?
                  AND tq.task_status IN ('pending', 'processing')
                  AND te.execution_status IN ('pending', 'triggered')
                ORDER BY tq.id ASC LIMIT 1");
            $stmt->execute([$serialNumber]);
            $task = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($task) {
                return $task;
            }
        } catch (PDOException $e) {
            // Databases created by older releases do not have task_executions.
        }

        $stmt = $db->prepare('SELECT id FROM cpe_devices WHERE serial_number = ?');
        $stmt->execute([$serialNumber]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$device) {
            return null;
        }
        $stmt = $db->prepare("SELECT * FROM task_queue WHERE task_status IN ('pending', 'processing') AND device_ids LIKE ? ORDER BY id ASC LIMIT 1");
        $stmt->execute(['%"' . $device['id'] . '"%']);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function buildTaskCommand(array $task, array $deviceData) {
        $taskType = $task['task_type'] ?? '';
        $taskParams = json_decode($task['task_params'] ?? '{}', true);
        $taskParams = is_array($taskParams) ? $taskParams : [];
        $base = [
            'source' => 'task',
            'task_id' => (int)($task['id'] ?? 0),
            'execution_id' => (int)($task['execution_id'] ?? 0)
        ];

        if ($taskType === 'get_rpc_methods') {
            return array_merge($base, ['method' => 'GetRPCMethods']);
        }
        if ($taskType === 'add_object') {
            $objectName = $this->normalizeObjectPath($taskParams['object_name'] ?? '');
            if ($objectName === '') {
                return null;
            }
            return array_merge($base, [
                'method' => 'AddObject',
                'object_name' => $objectName,
                'parameter_key' => (string)($taskParams['parameter_key'] ?? ('task-' . ($task['id'] ?? time())))
            ]);
        }
        if ($taskType === 'delete_object') {
            $objectName = $this->normalizeObjectPath($taskParams['object_name'] ?? '');
            if ($objectName === '') {
                return null;
            }
            return array_merge($base, [
                'method' => 'DeleteObject',
                'object_name' => $objectName,
                'parameter_key' => (string)($taskParams['parameter_key'] ?? ('task-' . ($task['id'] ?? time())))
            ]);
        }
        if ($taskType === 'schedule_inform') {
            $delay = $taskParams['delay_seconds'] ?? null;
            if ($delay === null || filter_var($delay, FILTER_VALIDATE_INT) === false || (int)$delay < 0) {
                return null;
            }
            return array_merge($base, ['method' => 'ScheduleInform', 'delay_seconds' => (int)$delay]);
        }
        if ($taskType === 'reboot') {
            return array_merge($base, [
                'method' => 'Reboot',
                'command_key' => 'task-' . ($task['id'] ?? time())
            ]);
        }
        if ($taskType === 'factory_reset') {
            return array_merge($base, ['method' => 'FactoryReset']);
        }
        if ($taskType === 'set_params') {
            $params = $taskParams['params'] ?? [];
            if (!is_array($params) || empty($params)) {
                return null;
            }
            $params = $this->filterWritableTaskParams($deviceData, $params);
            if (empty($params)) {
                return null;
            }
            return array_merge($base, [
                'method' => 'SetParameterValues',
                'params' => $params
            ]);
        }
        if ($taskType === 'set_password') {
            $template = $this->matchParameterTemplate(
                $this->detectIsp($deviceData['device_info'], $deviceData['param_list']),
                $deviceData['device_info']['manufacturer'] ?? '',
                $deviceData['param_list']
            );
            $passwordNode = $this->resolveSuperPasswordNode($template, $deviceData['param_list']);
            $newPassword = $taskParams['new_password'] ?? $this->defaultPasswordForIsp(
                $this->detectIsp($deviceData['device_info'], $deviceData['param_list'])
            );
            if ($passwordNode === '' || $newPassword === '') {
                return null;
            }
            return array_merge($base, [
                'method' => 'SetParameterValues',
                'params' => [$passwordNode => (string)$newPassword]
            ]);
        }
        if ($taskType === 'push_template') {
            $template = $this->matchParameterTemplate(
                $this->detectIsp($deviceData['device_info'], $deviceData['param_list']),
                $deviceData['device_info']['manufacturer'] ?? '',
                $deviceData['param_list']
            );
            $params = $this->filterSupportedParams($template['register_nodes'] ?? [], $deviceData['param_list']);
            if (empty($params)) {
                return null;
            }
            return array_merge($base, [
                'method' => 'SetParameterValues',
                'params' => $params,
                'mark_registered' => true
            ]);
        }
        if ($taskType === 'get_params') {
            $names = $taskParams['parameter_names'] ?? [];
            if (is_string($names)) {
                $names = preg_split('/[\r\n,]+/', $names, -1, PREG_SPLIT_NO_EMPTY);
            }
            if (!is_array($names) || empty($names)) {
                return null;
            }
            return array_merge($base, [
                'method' => 'GetParameterValues',
                'parameter_names' => array_values(array_unique(array_map('trim', $names)))
            ]);
        }
        if ($taskType === 'get_parameter_names') {
            $path = trim((string)($taskParams['parameter_path'] ?? ''));
            $root = $this->detectDataModel($deviceData['param_list']) === 'TR181' ? 'Device.' : 'InternetGatewayDevice.';
            if ($path === '') {
                $path = $root;
            }
            if (!preg_match('/^(Device|InternetGatewayDevice)\./', $path)) {
                return null;
            }
            if (substr($path, -1) !== '.') {
                $path .= '.';
            }
            return array_merge($base, [
                'method' => 'GetParameterNames',
                'parameter_path' => $path,
                'next_level' => !empty($taskParams['next_level'])
            ]);
        }
        if ($taskType === 'get_parameter_attributes') {
            $names = $this->normalizeParameterNames($taskParams['parameter_names'] ?? []);
            if (empty($names)) {
                return null;
            }
            return array_merge($base, [
                'method' => 'GetParameterAttributes',
                'parameter_names' => $names
            ]);
        }
        if ($taskType === 'set_parameter_attributes') {
            $attributes = $this->normalizeParameterAttributes($taskParams['attributes'] ?? []);
            if (empty($attributes)) {
                return null;
            }
            return array_merge($base, [
                'method' => 'SetParameterAttributes',
                'attributes' => $attributes,
                'parameter_attributes' => $attributes
            ]);
        }
        if ($taskType === 'firmware_upgrade') {
            $url = trim((string)($taskParams['url'] ?? ''));
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                return null;
            }
            return array_merge($base, [
                'method' => 'Download',
                'file_type' => $taskParams['file_type'] ?? '1 Firmware Upgrade Image',
                'url' => $url,
                'username' => (string)($taskParams['username'] ?? ''),
                'password' => (string)($taskParams['password'] ?? ''),
                'file_size' => max(0, (int)($taskParams['file_size'] ?? 0)),
                'target_file_name' => (string)($taskParams['target_file_name'] ?? ''),
                'delay_seconds' => max(0, (int)($taskParams['delay_seconds'] ?? 0)),
                'command_key' => 'task-' . ($task['id'] ?? time())
            ]);
        }
        if ($taskType === 'upload') {
            $url = trim((string)($taskParams['url'] ?? ''));
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                return null;
            }
            return array_merge($base, [
                'method' => 'Upload',
                'file_type' => (string)($taskParams['file_type'] ?? '3 Vendor Configuration File'),
                'url' => $url,
                'username' => (string)($taskParams['username'] ?? ''),
                'password' => (string)($taskParams['password'] ?? ''),
                'delay_seconds' => max(0, (int)($taskParams['delay_seconds'] ?? 0)),
                'command_key' => 'task-' . ($task['id'] ?? time())
            ]);
        }

        return null;
    }

    private function markTaskDispatched(array $task) {
        $db = $this->database->getDb();
        if (!$db || empty($task['execution_id'])) {
            return;
        }
        $stmt = $db->prepare("UPDATE task_executions SET execution_status = 'dispatched', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $stmt->execute([$task['execution_id']]);
    }

    private function markTaskComplete(array $command, $success, $detail = '') {
        $db = $this->database->getDb();
        if (!$db || empty($command['task_id'])) {
            return;
        }
        $taskId = (int)$command['task_id'];
        $executionId = (int)($command['execution_id'] ?? 0);

        if ($executionId > 0) {
            $resultMessage = trim((string)$detail);
            if ($resultMessage === '') {
                $resultMessage = $success ? 'CWMP response accepted' : 'CWMP RPC fault or failure';
            }
            $resultMessage = substr($resultMessage, 0, 255);
            $stmt = $db->prepare("UPDATE task_executions SET execution_status = ?, result_message = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
            $stmt->execute([$success ? 'success' : 'failed', $resultMessage, $executionId]);
            $counts = $db->prepare("SELECT
                SUM(CASE WHEN execution_status = 'success' THEN 1 ELSE 0 END) AS success_count,
                SUM(CASE WHEN execution_status = 'failed' THEN 1 ELSE 0 END) AS fail_count,
                SUM(CASE WHEN execution_status IN ('pending', 'triggered', 'dispatched') THEN 1 ELSE 0 END) AS remaining
                FROM task_executions WHERE task_id = ?");
            $counts->execute([$taskId]);
            $row = $counts->fetch(PDO::FETCH_ASSOC) ?: [];
            $remaining = (int)($row['remaining'] ?? 0);
            $status = $remaining > 0 ? 'processing' : ((int)($row['fail_count'] ?? 0) > 0 ? 'failed' : 'done');
            $stmt = $db->prepare('UPDATE task_queue SET task_status = ?, success_count = ?, fail_count = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
            $stmt->execute([$status, (int)($row['success_count'] ?? 0), (int)($row['fail_count'] ?? 0), $taskId]);
            return;
        }

        $stmt = $db->prepare('UPDATE task_queue SET task_status = ?, success_count = success_count + ?, fail_count = fail_count + ? WHERE id = ?');
        $stmt->execute([$success ? 'done' : 'failed', $success ? 1 : 0, $success ? 0 : 1, $taskId]);
    }

    public function generateSetParams($deviceInfo, $paramList, $setPassword = true, array $server = []) {
        $isp = $deviceInfo['isp_type'] ?? $this->detectIsp($deviceInfo, $paramList);
        $template = $this->matchParameterTemplate($isp, $deviceInfo['manufacturer'] ?? '', $paramList);
        $params = is_array($template['registration_complete_nodes'] ?? null)
            ? $template['registration_complete_nodes']
            : (is_array($template['register_nodes'] ?? null) ? $template['register_nodes'] : []);
        $settings = $this->getSettings();
        $root = $this->detectDataModel($paramList) === 'TR181' ? 'Device.' : 'InternetGatewayDevice.';

        $acsUrl = $this->resolveAcsUrl($settings, $server);
        if ($acsUrl !== '') {
            $params[$root . 'ManagementServer.URL'] = $acsUrl;
        }
        if (!empty($settings['acs_username'])) {
            $params[$root . 'ManagementServer.Username'] = (string)$settings['acs_username'];
        }
        if (array_key_exists('acs_password', $settings) && $settings['acs_password'] !== '') {
            $params[$root . 'ManagementServer.Password'] = (string)$settings['acs_password'];
        }
        if (!empty($settings['connection_request_username'])) {
            $params[$root . 'ManagementServer.ConnectionRequestUsername'] = (string)$settings['connection_request_username'];
        }
        if (array_key_exists('connection_request_password', $settings) && $settings['connection_request_password'] !== '') {
            $params[$root . 'ManagementServer.ConnectionRequestPassword'] = (string)$settings['connection_request_password'];
        }
        $params[$root . 'ManagementServer.PeriodicInformEnable'] = true;
        $params[$root . 'ManagementServer.PeriodicInformInterval'] = max(60, (int)($settings['periodic_inform_interval'] ?? 300));

        if ($setPassword) {
            $passwordNode = $this->resolveSuperPasswordNode($template, $paramList);
            $password = $this->defaultPasswordForIsp($isp);
            if ($passwordNode !== '' && $password !== '') {
                $params[$passwordNode] = $password;
            }
        }

        return $this->filterSupportedParams($params, $paramList, true);
    }

    private function filterSupportedParams($params, $paramList, $allowManagementServer = false) {
        if (!is_array($params)) {
            return [];
        }
        $result = [];
        $reported = is_array($paramList) ? $paramList : [];
        foreach ($params as $name => $value) {
            if (!is_string($name) || $name === '') {
                continue;
            }
            if (array_key_exists($name, $reported)) {
                $result[$name] = $value;
                continue;
            }
            if ($allowManagementServer && preg_match('/^(Device|InternetGatewayDevice)\.ManagementServer\./', $name)) {
                $result[$name] = $value;
            }
        }
        return $result;
    }

    /**
     * Keep legacy custom writes working, while limiting RPC-tree writes to
     * parameters present in the latest Inform or discovery response. A tree
     * node marked writable is preferred; unknown metadata is allowed because
     * many ONTs do not expose GetParameterNames on bootstrap.
     */
    private function filterWritableTaskParams(array $deviceData, array $params) {
        $reported = is_array($deviceData['param_list'] ?? null) ? $deviceData['param_list'] : [];
        if (!$this->deviceManager) {
            return $this->filterSupportedParams($params, $reported);
        }
        $serialNumber = $deviceData['device_info']['serial_number'] ?? '';
        $result = [];
        foreach ($params as $name => $value) {
            if (!is_string($name) || $name === '') {
                continue;
            }
            if (array_key_exists($name, $reported) || $this->deviceManager->isWritableParameter($serialNumber, $name)) {
                $result[$name] = $value;
            }
        }
        return $result;
    }

    private function normalizeObjectPath($objectName) {
        $objectName = trim((string)$objectName);
        if (!preg_match('/^(Device|InternetGatewayDevice)(?:\.[A-Za-z0-9_-]+)+\.?$/', $objectName)) {
            return '';
        }
        return substr($objectName, -1) === '.' ? $objectName : $objectName . '.';
    }

    private function normalizeParameterNames($names) {
        if (is_string($names)) {
            $names = preg_split('/[\\r\\n,]+/', $names, -1, PREG_SPLIT_NO_EMPTY);
        }
        if (!is_array($names)) {
            return [];
        }
        $result = [];
        foreach ($names as $name) {
            $name = trim((string)$name);
            if (preg_match('/^(Device|InternetGatewayDevice)(?:\\.[A-Za-z0-9_-]+)+\\.?$/', $name)) {
                $result[$name] = true;
            }
        }
        return array_keys($result);
    }

    private function normalizeParameterAttributes($attributes) {
        if (!is_array($attributes)) {
            return [];
        }
        $result = [];
        foreach ($attributes as $key => $attribute) {
            if (!is_array($attribute)) {
                $attribute = ['name' => is_string($key) ? $key : '', 'notification' => $attribute];
            }
            $name = trim((string)($attribute['name'] ?? (is_string($key) ? $key : '')));
            if (empty($this->normalizeParameterNames([$name]))) {
                continue;
            }
            $notification = isset($attribute['notification']) ? (int)$attribute['notification'] : 0;
            if ($notification < 0 || $notification > 6) {
                continue;
            }
            $accessList = $attribute['access_list'] ?? [];
            if (is_string($accessList)) {
                $accessList = preg_split('/[\\r\\n,]+/', $accessList, -1, PREG_SPLIT_NO_EMPTY);
            }
            $accessList = is_array($accessList) ? array_values(array_unique(array_filter(array_map('trim', $accessList)))) : [];
            $result[] = [
                'name' => $name,
                'notification_change' => array_key_exists('notification_change', $attribute) ? !empty($attribute['notification_change']) : true,
                'notification' => $notification,
                'access_list_change' => !empty($attribute['access_list_change']),
                'access_list' => $accessList,
                'is_object' => substr($name, -1) === '.' ? 1 : 0
            ];
        }
        return $result;
    }

    private function parseRpcMethods($xml) {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA)) {
            libxml_clear_errors();
            libxml_use_internal_errors(false);
            return [];
        }
        $xpath = new DOMXPath($dom);
        $methods = [];
        foreach ($xpath->query('//*[local-name()="MethodList"]/*') as $node) {
            $method = trim($node->textContent);
            if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $method)) {
                $methods[$method] = true;
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        return array_keys($methods);
    }

    private function responseDetail($xml, $method) {
        if ($method === 'AddObjectResponse') {
            libxml_use_internal_errors(true);
            $dom = new DOMDocument();
            if (@$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA)) {
                $xpath = new DOMXPath($dom);
                $instance = $xpath->query('//*[local-name()="InstanceNumber"]')->item(0);
                if ($instance && trim($instance->textContent) !== '') {
                    libxml_clear_errors();
                    libxml_use_internal_errors(false);
                    return 'AddObjectResponse: instance ' . trim($instance->textContent);
                }
            }
            libxml_clear_errors();
            libxml_use_internal_errors(false);
        }
        return $method;
    }

    private function parseParameterRecords($xml, $method) {
        if (!in_array($method, ['GetParameterNamesResponse', 'GetParameterValuesResponse', 'GetParameterAttributesResponse'], true)) {
            return [];
        }
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA)) {
            libxml_clear_errors();
            libxml_use_internal_errors(false);
            return [];
        }
        $xpath = new DOMXPath($dom);
        $records = [];
        if ($method === 'GetParameterNamesResponse') {
            foreach ($xpath->query('//*[local-name()="ParameterInfoStruct"]') as $node) {
                $name = $xpath->query('./*[local-name()="Name"]', $node)->item(0);
                $writable = $xpath->query('./*[local-name()="Writable"]', $node)->item(0);
                if ($name && trim($name->textContent) !== '') {
                    $path = trim($name->textContent);
                    $records[] = [
                        'name' => $path,
                        'writable' => $writable && in_array(strtolower(trim($writable->textContent)), ['1', 'true'], true) ? 1 : 0,
                        'is_object' => substr($path, -1) === '.' ? 1 : 0
                    ];
                }
            }
        } elseif ($method === 'GetParameterValuesResponse') {
            foreach ($xpath->query('//*[local-name()="ParameterValueStruct"]') as $node) {
                $name = $xpath->query('./*[local-name()="Name"]', $node)->item(0);
                $value = $xpath->query('./*[local-name()="Value"]', $node)->item(0);
                if ($name && trim($name->textContent) !== '') {
                    $records[] = [
                        'name' => trim($name->textContent),
                        'value' => $value ? $value->textContent : '',
                        'type' => $value ? ($value->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'type') ?: 'string') : 'string',
                        'is_object' => 0
                    ];
                }
            }
        } else {
            foreach ($xpath->query('//*[local-name()="ParameterAttributeStruct"]') as $node) {
                $name = $xpath->query('./*[local-name()="Name"]', $node)->item(0);
                $notification = $xpath->query('./*[local-name()="Notification"]', $node)->item(0);
                if ($name && trim($name->textContent) !== '') {
                    $accessList = [];
                    foreach ($xpath->query('./*[local-name()="AccessList"]/*', $node) as $entry) {
                        $accessList[] = trim($entry->textContent);
                    }
                    $records[] = [
                        'name' => trim($name->textContent),
                        'notification' => $notification ? (int)trim($notification->textContent) : 0,
                        'access_list' => implode(',', array_filter($accessList)),
                        'is_object' => 0
                    ];
                }
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        return $records;
    }

    public function detectIsp($deviceInfo, $paramList) {
        $haystack = strtoupper(implode("\n", array_merge(array_keys((array)$paramList), array_values((array)$paramList))));
        if (strpos($haystack, 'X_CT-COM') !== false || strpos($haystack, 'TELECOM') !== false) {
            return 'CTC';
        }
        if (strpos($haystack, 'X_CU-COM') !== false || strpos($haystack, 'UNICOM') !== false) {
            return 'CU';
        }
        if (strpos($haystack, 'X_CMCC') !== false || strpos($haystack, 'CHINAMOBILE') !== false || strpos($haystack, 'MOBILE') !== false) {
            return 'CMCC';
        }
        return 'CMCC'; // Preserve the existing mobile-default behavior for unbranded retail ONTs.
    }

    public function detectDataModel($paramList) {
        foreach ((array)$paramList as $key => $value) {
            if (strpos($key, 'Device.') === 0) {
                return 'TR181';
            }
        }
        return 'TR098';
    }

    public function normalizeManufacturer($manufacturer) {
        $manufacturer = trim((string)$manufacturer);
        $normalized = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $manufacturer));
        if (strpos($normalized, 'HUAWEI') !== false || $normalized === 'HW') {
            return 'Huawei';
        }
        if (strpos($normalized, 'ZTE') !== false || strpos($normalized, 'ZHONGXING') !== false) {
            return 'ZTE';
        }
        if (strpos($normalized, 'FIBERHOME') !== false || strpos($normalized, 'FIBERHOM') !== false || strpos($normalized, 'FIBREHOME') !== false || strpos($manufacturer, '烽火') !== false) {
            return 'FiberHome';
        }
        if (strpos($normalized, 'YOUHUA') !== false || strpos($normalized, 'YH') === 0 || strpos($manufacturer, '友华') !== false) {
            return 'YouHua';
        }
        return $manufacturer === '' ? 'Unknown' : $manufacturer;
    }

    public function matchParameterTemplate($isp, $manufacturer, $paramList) {
        global $fullParameterMap;
        $dataModel = $this->detectDataModel($paramList);
        $manufacturer = $this->normalizeManufacturer($manufacturer);
        $group = $fullParameterMap[$isp][$dataModel] ?? [];
        $builtInTemplate = $group[$manufacturer] ?? ($group['*'] ?? []);
        $db = $this->database->getDb();

        if ($db) {
            $stmt = $db->prepare("SELECT * FROM isp_parameter_templates
                WHERE isp = ? AND (data_model = ? OR data_model = 'ALL') AND manufacturer = ?
                ORDER BY is_default DESC, id ASC LIMIT 1");
            $stmt->execute([$isp, $dataModel, $manufacturer]);
            $template = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($template) {
                return $this->mergeTemplateWithBuiltIn($this->normalizeTemplate($template), $builtInTemplate);
            }
        }

        if (isset($group[$manufacturer])) {
            return $this->normalizeTemplate($group[$manufacturer]);
        }

        if ($db) {
            $stmt = $db->prepare("SELECT * FROM isp_parameter_templates
                WHERE isp = ? AND (data_model = ? OR data_model = 'ALL') AND manufacturer = '*'
                ORDER BY is_default DESC, id ASC LIMIT 1");
            $stmt->execute([$isp, $dataModel]);
            $template = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($template) {
                return $this->mergeTemplateWithBuiltIn($this->normalizeTemplate($template), $builtInTemplate);
            }
        }

        return isset($group['*']) ? $this->normalizeTemplate($group['*']) : [];
    }

    private function mergeTemplateWithBuiltIn(array $template, array $builtInTemplate) {
        $builtInTemplate = $this->normalizeTemplate($builtInTemplate);
        $template['super_password_nodes'] = array_values(array_unique(array_filter(array_merge(
            $template['super_password_nodes'] ?? [],
            !empty($template['super_password_node']) ? [$template['super_password_node']] : [],
            $builtInTemplate['super_password_nodes'] ?? [],
            !empty($builtInTemplate['super_password_node']) ? [$builtInTemplate['super_password_node']] : []
        ), 'is_string')));
        return $template;
    }

    private function normalizeTemplate(array $template) {
        if (isset($template['register_nodes']) && is_string($template['register_nodes'])) {
            $template['register_nodes'] = json_decode($template['register_nodes'], true) ?: [];
        }
        $template['register_nodes'] = is_array($template['register_nodes'] ?? null) ? $template['register_nodes'] : [];
        if (isset($template['registration_complete_nodes']) && is_string($template['registration_complete_nodes'])) {
            $template['registration_complete_nodes'] = json_decode($template['registration_complete_nodes'], true) ?: [];
        }
        $template['registration_complete_nodes'] = is_array($template['registration_complete_nodes'] ?? null)
            ? $template['registration_complete_nodes']
            : $template['register_nodes'];
        if (isset($template['super_password_nodes']) && is_string($template['super_password_nodes'])) {
            $template['super_password_nodes'] = json_decode($template['super_password_nodes'], true) ?: [];
        }
        $template['super_password_nodes'] = is_array($template['super_password_nodes'] ?? null) ? $template['super_password_nodes'] : [];
        return $template;
    }

    private function resolveSuperPasswordNode(array $template, array $paramList) {
        $candidates = [];
        if (!empty($template['super_password_node'])) {
            $candidates[] = $template['super_password_node'];
        }
        if (!empty($template['super_password_nodes']) && is_array($template['super_password_nodes'])) {
            $candidates = array_merge($candidates, $template['super_password_nodes']);
        }
        foreach (array_values(array_unique(array_filter($candidates, 'is_string'))) as $candidate) {
            if (array_key_exists($candidate, $paramList)) {
                return $candidate;
            }
        }
        return '';
    }

    public function generateInformResponse($requestId, $namespace = 'urn:dslforum-org:cwmp-1-0', $noMoreRequests = true) {
        $header = $this->generateHeader($requestId, $namespace);
        if ($noMoreRequests) {
            $header .= '<cwmp:NoMoreRequests>1</cwmp:NoMoreRequests>';
        }
        return '<?xml version="1.0" encoding="UTF-8"?>' .
            '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:cwmp="' . $this->xml($namespace) . '">' .
            '<SOAP-ENV:Header>' . $header . '</SOAP-ENV:Header>' .
            '<SOAP-ENV:Body><cwmp:InformResponse><MaxEnvelopes>1</MaxEnvelopes></cwmp:InformResponse></SOAP-ENV:Body>' .
            '</SOAP-ENV:Envelope>';
    }

    public function generateSetParameterValuesRequest($params, $requestId, $namespace = 'urn:dslforum-org:cwmp-1-0') {
        $body = '<cwmp:SetParameterValues><cwmp:ParameterList SOAP-ENV:arrayType="cwmp:ParameterValueStruct[' . count($params) . ']">';
        foreach ($params as $name => $value) {
            $type = $this->inferValueType($name, $value);
            $serializedValue = $type === 'boolean' ? ($this->normalizeBoolean($value) ? '1' : '0') : (string)$value;
            $body .= '<cwmp:ParameterValueStruct><cwmp:Name>' . $this->xml($name) . '</cwmp:Name>' .
                '<cwmp:Value xsi:type="xsd:' . $type . '">' . $this->xml($serializedValue) . '</cwmp:Value></cwmp:ParameterValueStruct>';
        }
        $body .= '</cwmp:ParameterList><cwmp:ParameterKey>' . $this->xml('acs-' . time()) . '</cwmp:ParameterKey></cwmp:SetParameterValues>';
        return $this->generateEnvelope($body, $requestId, $namespace);
    }

    private function generateCommandRequest(array $command, $requestId, $namespace) {
        $method = $command['method'] ?? '';
        if ($method === 'GetRPCMethods') {
            return $this->generateEnvelope('<cwmp:GetRPCMethods/>', $requestId, $namespace);
        }
        if ($method === 'AddObject') {
            $body = '<cwmp:AddObject><ObjectName>' . $this->xml($command['object_name'] ?? '') . '</ObjectName>' .
                '<ParameterKey>' . $this->xml($command['parameter_key'] ?? '') . '</ParameterKey></cwmp:AddObject>';
            return $this->generateEnvelope($body, $requestId, $namespace);
        }
        if ($method === 'DeleteObject') {
            $body = '<cwmp:DeleteObject><ObjectName>' . $this->xml($command['object_name'] ?? '') . '</ObjectName>' .
                '<ParameterKey>' . $this->xml($command['parameter_key'] ?? '') . '</ParameterKey></cwmp:DeleteObject>';
            return $this->generateEnvelope($body, $requestId, $namespace);
        }
        if ($method === 'ScheduleInform') {
            return $this->generateEnvelope('<cwmp:ScheduleInform><DelaySeconds>' . (int)($command['delay_seconds'] ?? 0) . '</DelaySeconds></cwmp:ScheduleInform>', $requestId, $namespace);
        }
        if ($method === 'SetParameterValues') {
            return $this->generateSetParameterValuesRequest($command['params'] ?? [], $requestId, $namespace);
        }
        if ($method === 'Reboot') {
            return $this->generateEnvelope('<cwmp:Reboot><CommandKey>' . $this->xml($command['command_key'] ?? '') . '</CommandKey></cwmp:Reboot>', $requestId, $namespace);
        }
        if ($method === 'FactoryReset') {
            return $this->generateEnvelope('<cwmp:FactoryReset/>', $requestId, $namespace);
        }
        if ($method === 'GetParameterValues') {
            $names = $command['parameter_names'] ?? [];
            $body = '<cwmp:GetParameterValues><ParameterNames SOAP-ENV:arrayType="xsd:string[' . count($names) . ']">';
            foreach ($names as $name) {
                $body .= '<string>' . $this->xml($name) . '</string>';
            }
            $body .= '</ParameterNames></cwmp:GetParameterValues>';
            return $this->generateEnvelope($body, $requestId, $namespace);
        }
        if ($method === 'GetParameterNames') {
            $body = '<cwmp:GetParameterNames><ParameterPath>' . $this->xml($command['parameter_path'] ?? '') . '</ParameterPath>' .
                '<NextLevel>' . (!empty($command['next_level']) ? '1' : '0') . '</NextLevel></cwmp:GetParameterNames>';
            return $this->generateEnvelope($body, $requestId, $namespace);
        }
        if ($method === 'GetParameterAttributes') {
            $names = $command['parameter_names'] ?? [];
            $body = '<cwmp:GetParameterAttributes><ParameterNames SOAP-ENV:arrayType="xsd:string[' . count($names) . ']">';
            foreach ($names as $name) {
                $body .= '<string>' . $this->xml($name) . '</string>';
            }
            $body .= '</ParameterNames></cwmp:GetParameterAttributes>';
            return $this->generateEnvelope($body, $requestId, $namespace);
        }
        if ($method === 'SetParameterAttributes') {
            $attributes = $command['attributes'] ?? [];
            $body = '<cwmp:SetParameterAttributes><cwmp:ParameterList SOAP-ENV:arrayType="cwmp:SetParameterAttributesStruct[' . count($attributes) . ']">';
            foreach ($attributes as $attribute) {
                $accessList = $attribute['access_list'] ?? [];
                $body .= '<cwmp:SetParameterAttributesStruct><Name>' . $this->xml($attribute['name']) . '</Name>' .
                    '<NotificationChange>' . (!empty($attribute['notification_change']) ? '1' : '0') . '</NotificationChange>' .
                    '<Notification>' . (int)($attribute['notification'] ?? 0) . '</Notification>' .
                    '<AccessListChange>' . (!empty($attribute['access_list_change']) ? '1' : '0') . '</AccessListChange>' .
                    '<AccessList SOAP-ENV:arrayType="xsd:string[' . count($accessList) . ']">';
                foreach ($accessList as $entry) {
                    $body .= '<string>' . $this->xml($entry) . '</string>';
                }
                $body .= '</AccessList></cwmp:SetParameterAttributesStruct>';
            }
            $body .= '</cwmp:ParameterList></cwmp:SetParameterAttributes>';
            return $this->generateEnvelope($body, $requestId, $namespace);
        }
        if ($method === 'Upload') {
            $body = '<cwmp:Upload>' .
                '<CommandKey>' . $this->xml($command['command_key'] ?? '') . '</CommandKey>' .
                '<FileType>' . $this->xml($command['file_type'] ?? '3 Vendor Configuration File') . '</FileType>' .
                '<URL>' . $this->xml($command['url'] ?? '') . '</URL>' .
                '<Username>' . $this->xml($command['username'] ?? '') . '</Username>' .
                '<Password>' . $this->xml($command['password'] ?? '') . '</Password>' .
                '<DelaySeconds>' . (int)($command['delay_seconds'] ?? 0) . '</DelaySeconds>' .
                '</cwmp:Upload>';
            return $this->generateEnvelope($body, $requestId, $namespace);
        }
        if ($method === 'Download') {
            $body = '<cwmp:Download>' .
                '<CommandKey>' . $this->xml($command['command_key'] ?? '') . '</CommandKey>' .
                '<FileType>' . $this->xml($command['file_type'] ?? '1 Firmware Upgrade Image') . '</FileType>' .
                '<URL>' . $this->xml($command['url'] ?? '') . '</URL>' .
                '<Username>' . $this->xml($command['username'] ?? '') . '</Username>' .
                '<Password>' . $this->xml($command['password'] ?? '') . '</Password>' .
                '<FileSize>' . (int)($command['file_size'] ?? 0) . '</FileSize>' .
                '<TargetFileName>' . $this->xml($command['target_file_name'] ?? '') . '</TargetFileName>' .
                '<DelaySeconds>' . (int)($command['delay_seconds'] ?? 0) . '</DelaySeconds>' .
                '<SuccessURL></SuccessURL><FailureURL></FailureURL></cwmp:Download>';
            return $this->generateEnvelope($body, $requestId, $namespace);
        }
        return '';
    }

    private function generateEnvelope($body, $requestId, $namespace) {
        return '<?xml version="1.0" encoding="UTF-8"?>' .
            '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:SOAP-ENC="http://schemas.xmlsoap.org/soap/encoding/" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:cwmp="' . $this->xml($namespace) . '">' .
            '<SOAP-ENV:Header>' . $this->generateHeader($requestId, $namespace) . '</SOAP-ENV:Header>' .
            '<SOAP-ENV:Body>' . $body . '</SOAP-ENV:Body></SOAP-ENV:Envelope>';
    }

    private function generateHeader($requestId, $namespace) {
        return '<cwmp:ID SOAP-ENV:mustUnderstand="1">' . $this->xml($requestId) . '</cwmp:ID>';
    }

    private function generateSimpleResponse($method, $requestId, $namespace) {
        return $this->generateEnvelope('<cwmp:' . $method . '/>', $requestId, $namespace);
    }

    private function generateFault($requestId, $code, $message) {
        return $this->generateEnvelope(
            '<SOAP-ENV:Fault><faultcode>Client</faultcode><faultstring>CWMP fault</faultstring><detail><cwmp:Fault><FaultCode>' . $this->xml($code) . '</FaultCode><FaultString>' . $this->xml($message) . '</FaultString></cwmp:Fault></detail></SOAP-ENV:Fault>',
            $requestId,
            'urn:dslforum-org:cwmp-1-0'
        );
    }

    private function parseInform($rawPost) {
        $result = [
            'device_info' => [],
            'param_list' => [],
            'cwmp_id' => '',
            'event_code' => '',
            'cwmp_namespace' => ''
        ];
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        if (!@$dom->loadXML($rawPost, LIBXML_NONET | LIBXML_NOCDATA)) {
            libxml_clear_errors();
            libxml_use_internal_errors(false);
            return $result;
        }
        $xpath = new DOMXPath($dom);
        $id = $xpath->query('//*[local-name()="ID"]')->item(0);
        $result['cwmp_id'] = $id ? trim($id->textContent) : '';
        $inform = $xpath->query('//*[local-name()="Inform"]')->item(0);
        $result['cwmp_namespace'] = $inform ? ($inform->namespaceURI ?: '') : '';

        $deviceId = $xpath->query('//*[local-name()="DeviceId"]')->item(0);
        if ($deviceId) {
            foreach (['SerialNumber' => 'serial_number', 'Manufacturer' => 'manufacturer', 'ProductClass' => 'product_class', 'OUI' => 'oui'] as $nodeName => $key) {
                $node = $xpath->query('./*[local-name()="' . $nodeName . '"]', $deviceId)->item(0);
                $result['device_info'][$key] = $node ? trim($node->textContent) : '';
            }
        }

        foreach ($xpath->query('//*[local-name()="EventStruct"]/*[local-name()="EventCode"]') as $eventNode) {
            $event = trim($eventNode->textContent);
            if ($event !== '') {
                $result['event_code'] .= ($result['event_code'] === '' ? '' : '|') . $event;
            }
        }
        foreach ($xpath->query('//*[local-name()="ParameterList"]/*[local-name()="ParameterValueStruct"]') as $parameter) {
            $nameNode = $xpath->query('./*[local-name()="Name"]', $parameter)->item(0);
            $valueNode = $xpath->query('./*[local-name()="Value"]', $parameter)->item(0);
            if ($nameNode) {
                $result['param_list'][trim($nameNode->textContent)] = $valueNode ? trim($valueNode->textContent) : '';
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        return $result;
    }

    private function getSoapMethod($rawPost, $soapAction) {
        if (trim($rawPost) === '') {
            return '';
        }
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        if (@$dom->loadXML($rawPost, LIBXML_NONET | LIBXML_NOCDATA)) {
            $xpath = new DOMXPath($dom);
            $body = $xpath->query('//*[local-name()="Body"]')->item(0);
            if ($body) {
                foreach ($body->childNodes as $child) {
                    if ($child instanceof DOMElement) {
                        libxml_clear_errors();
                        libxml_use_internal_errors(false);
                        return $child->localName;
                    }
                }
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        $soapAction = trim((string)$soapAction, " \t\r\n\0\x0B\"");
        $hash = strrpos($soapAction, '#');
        return $hash === false ? '' : substr($soapAction, $hash + 1);
    }

    private function extractCwmpId($rawPost) {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        if (@$dom->loadXML($rawPost, LIBXML_NONET | LIBXML_NOCDATA)) {
            $xpath = new DOMXPath($dom);
            $node = $xpath->query('//*[local-name()="ID"]')->item(0);
            libxml_clear_errors();
            libxml_use_internal_errors(false);
            return $node ? trim($node->textContent) : '';
        }
        libxml_clear_errors();
        libxml_use_internal_errors(false);
        return '';
    }

    private function extractCwmpNamespace($rawPost) {
        if (preg_match('/urn:dslforum-org:cwmp-1-[0-9]+/', $rawPost, $matches)) {
            return $matches[0];
        }
        return '';
    }

    private function containsSoapFault($xml) {
        return (bool)preg_match('/<(?:[A-Za-z0-9_-]+:)?Fault\\b/i', (string)$xml);
    }

    private function responseStatusIsSuccessful($xml) {
        if (preg_match('/<Status[^>]*>\s*([0-9]+)\s*<\/Status>/i', $xml, $matches)) {
            return (int)$matches[1] === 0 || (int)$matches[1] === 1;
        }
        return true;
    }

    private function transferCompleteIsSuccessful($xml) {
        if (preg_match('/<FaultCode[^>]*>\s*([0-9]+)\s*<\/FaultCode>/i', $xml, $matches)) {
            return (int)$matches[1] === 0;
        }
        return true;
    }

    private function createSession($sessionKey, $serialNumber, $namespace, array $commands) {
        $db = $this->database->getDb();
        if (!$db) {
            return;
        }
        $this->deleteSession($sessionKey);
        $expiresAt = date('Y-m-d H:i:s', time() + self::SESSION_TTL);
        $stmt = $db->prepare('INSERT INTO acs_sessions (session_key, serial_number, cwmp_namespace, commands_json, next_command_index, active_command_index, expires_at, updated_at) VALUES (?, ?, ?, ?, 0, -1, ?, CURRENT_TIMESTAMP)');
        $stmt->execute([$sessionKey, $serialNumber, $namespace, json_encode($commands, JSON_UNESCAPED_UNICODE), $expiresAt]);
    }

    private function getSession($sessionKey) {
        $db = $this->database->getDb();
        if (!$db) {
            return null;
        }
        try {
            $stmt = $db->prepare('SELECT * FROM acs_sessions WHERE session_key = ? LIMIT 1');
            $stmt->execute([$sessionKey]);
            $session = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$session) {
                return null;
            }
            if (!empty($session['expires_at']) && strtotime($session['expires_at']) < time()) {
                $this->deleteSession($sessionKey);
                return null;
            }
            return $session;
        } catch (PDOException $e) {
            $this->database->writeLog('session_error', $e->getMessage(), 'acs');
            return null;
        }
    }

    private function updateSession($sessionKey, array $commands, $nextIndex, $activeIndex) {
        $db = $this->database->getDb();
        if (!$db) {
            return;
        }
        $expiresAt = date('Y-m-d H:i:s', time() + self::SESSION_TTL);
        $stmt = $db->prepare('UPDATE acs_sessions SET commands_json = ?, next_command_index = ?, active_command_index = ?, expires_at = ?, updated_at = CURRENT_TIMESTAMP WHERE session_key = ?');
        $stmt->execute([json_encode($commands, JSON_UNESCAPED_UNICODE), $nextIndex, $activeIndex, $expiresAt, $sessionKey]);
    }

    private function deleteSession($sessionKey) {
        $db = $this->database->getDb();
        if (!$db) {
            return;
        }
        try {
            $stmt = $db->prepare('DELETE FROM acs_sessions WHERE session_key = ?');
            $stmt->execute([$sessionKey]);
        } catch (PDOException $e) {
            // The next request will return an empty response on a legacy database.
        }
    }

    private function buildSessionKey(array $server) {
        // Many ONTs open a new TCP connection for the empty CWMP POST.  IP and
        // User-Agent remain stable during the protocol exchange, unlike the
        // ephemeral remote port. A 15 minute expiry limits stale NAT mappings.
        $ip = $server['REMOTE_ADDR'] ?? 'unknown';
        $agent = $server['HTTP_USER_AGENT'] ?? 'unknown';
        return hash('sha256', $ip . '|' . $agent);
    }

    private function isDeviceRegistered($serialNumber) {
        $db = $this->database->getDb();
        if (!$db) {
            return false;
        }
        $stmt = $db->prepare('SELECT registered FROM cpe_devices WHERE serial_number = ?');
        $stmt->execute([$serialNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return !empty($row['registered']);
    }

    private function isBootstrapEvent($eventCode) {
        return strpos($eventCode, '0 BOOTSTRAP') !== false || strpos($eventCode, 'BOOTSTRAP') !== false || strpos($eventCode, '6 CONNECTION REQUEST') !== false;
    }

    private function isTransferCompleteEvent($eventCode) {
        return strpos($eventCode, '7 TRANSFER COMPLETE') !== false || strpos($eventCode, 'M DOWNLOAD') !== false;
    }

    /**
     * A Download or Upload response and its TransferComplete may be delivered in different
     * CWMP sessions. Re-associate an active transfer by serial number instead of
     * relying only on the source IP/User-Agent session key.
     */
    private function resumePendingDownloadSession($serialNumber, $newSessionKey, $namespace) {
        $db = $this->database->getDb();
        if (!$db || $serialNumber === '') {
            return false;
        }
        $stmt = $db->prepare('SELECT * FROM acs_sessions WHERE serial_number = ? AND expires_at >= ? ORDER BY updated_at DESC');
        $stmt->execute([$serialNumber, date('Y-m-d H:i:s')]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $session) {
            $commands = json_decode($session['commands_json'] ?? '[]', true);
            $activeIndex = (int)($session['active_command_index'] ?? -1);
            $active = is_array($commands) && isset($commands[$activeIndex]) ? $commands[$activeIndex] : [];
            if (!in_array($active['method'] ?? '', ['Download', 'Upload'], true) || ($active['status'] ?? '') !== 'sent') {
                continue;
            }
            $oldSessionKey = $session['session_key'];
            if ($oldSessionKey !== $newSessionKey) {
                $this->deleteSession($newSessionKey);
                $move = $db->prepare('UPDATE acs_sessions SET session_key = ?, cwmp_namespace = ?, expires_at = ?, updated_at = CURRENT_TIMESTAMP WHERE session_key = ?');
                $move->execute([$newSessionKey, $namespace, date('Y-m-d H:i:s', time() + self::SESSION_TTL), $oldSessionKey]);
            } else {
                $this->updateSession($oldSessionKey, $commands, (int)$session['next_command_index'], $activeIndex);
            }
            return true;
        }
        return false;
    }

    private function settingEnabled(array $settings, $key, $default) {
        if (!array_key_exists($key, $settings)) {
            return $default;
        }
        return !in_array($settings[$key], [false, 0, '0', 'false', 'off', ''], true);
    }

    private function getSettings() {
        return $this->configManager ? ($this->configManager->getSettings() ?: []) : [];
    }

    private function defaultPasswordForIsp($isp) {
        $settings = $this->getSettings();
        $keys = ['CTC' => 'default_password_ctc', 'CU' => 'default_password_cu', 'CMCC' => 'default_password_cmcc'];
        return (string)($settings[$keys[$isp] ?? 'default_password_cmcc'] ?? '');
    }

    private function resolveAcsUrl(array $settings, array $server) {
        $configured = trim((string)($settings['acs_url'] ?? ''));
        return $configured !== '' ? $configured : $this->buildAcsUrl($server);
    }

    private function buildAcsUrl(array $server) {
        $forwardedProto = strtolower(trim(explode(',', $server['HTTP_X_FORWARDED_PROTO'] ?? '')[0] ?? ''));
        $scheme = $forwardedProto === 'https' || (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim(explode(',', $server['HTTP_X_FORWARDED_HOST'] ?? '')[0] ?? '');
        if ($host === '') {
            $host = $server['HTTP_HOST'] ?? ($server['SERVER_NAME'] ?? 'localhost');
            if (!strpos($host, ':') && !in_array((string)($server['SERVER_PORT'] ?? ''), ['', '80', '443'], true)) {
                $host .= ':' . $server['SERVER_PORT'];
            }
        }
        $path = $server['SCRIPT_NAME'] ?? '/ACS';
        if ($path === '' || $path === '/index.php') {
            $path = '/ACS';
        }
        return $host === '' ? '' : $scheme . '://' . $host . $path;
    }

    private function inferValueType($name, $value) {
        if (is_bool($value) || preg_match('/(Enable|Enabled)$/', $name)) {
            return 'boolean';
        }
        if (is_int($value) || preg_match('/(Interval|DelaySeconds|FileSize|MaxEnvelopes)$/', $name)) {
            return 'unsignedInt';
        }
        return 'string';
    }

    private function normalizeBoolean($value) {
        return in_array($value, [true, 1, '1', 'true', 'TRUE', 'on', 'yes'], true);
    }

    private function xml($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function soapResponse($body, $serialNumber = 'acs') {
        return [
            'status' => 200,
            'headers' => [
                'Content-Type' => 'text/xml; charset=utf-8',
                'Content-Length' => (string)strlen($body),
                'Connection' => 'keep-alive'
            ],
            'body' => $body,
            'serial_number' => $serialNumber
        ];
    }

    private function emptyHttpResponse() {
        return ['status' => 204, 'headers' => ['Content-Length' => '0', 'Connection' => 'keep-alive'], 'body' => ''];
    }

    private function verifyAcsAuthentication() {
        $settings = $this->getSettings();
        if (empty($settings['acs_auth_enabled'])) {
            return true;
        }
        if (isset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'])
            && $this->configManager->verifyAcsAuth($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'])) {
            return true;
        }
        $digest = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ($digest === '') {
            $digest = $_SERVER['PHP_AUTH_DIGEST'] ?? '';
        }
        // PHP-FPM commonly exposes PHP_AUTH_DIGEST without the scheme token.
        if ($digest !== '' && stripos($digest, 'Digest ') !== 0) {
            $digest = 'Digest ' . $digest;
        }
        return $this->verifyDigestAuthentication($digest, $settings);
    }

    private function buildDigestChallenge() {
        $settings = $this->getSettings();
        $timestamp = time();
        $signature = hash_hmac('sha256', (string)$timestamp, (string)($settings['acs_password'] ?? ''));
        $nonce = base64_encode($timestamp . ':' . $signature);
        return 'Digest realm="XR-ITMS ACS", qop="auth", nonce="' . $nonce . '", algorithm=MD5';
    }

    private function verifyDigestAuthentication($header, array $settings) {
        if (!is_string($header) || stripos($header, 'Digest ') !== 0) {
            return false;
        }
        $values = [];
        preg_match_all('/(\\w+)=((?:"[^"]*")|[^,\\s]+)/', substr($header, 7), $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $values[$match[1]] = trim($match[2], '"');
        }
        $username = $values['username'] ?? '';
        $realm = $values['realm'] ?? '';
        $nonce = $values['nonce'] ?? '';
        $uri = $values['uri'] ?? '';
        $response = $values['response'] ?? '';
        if ($username !== ($settings['acs_username'] ?? '') || $realm !== 'XR-ITMS ACS' || $uri === '' || $response === '') {
            return false;
        }
        $decoded = base64_decode($nonce, true);
        if ($decoded === false || !str_contains($decoded, ':')) {
            return false;
        }
        [$timestamp, $signature] = explode(':', $decoded, 2);
        if (!ctype_digit($timestamp) || abs(time() - (int)$timestamp) > 300) {
            return false;
        }
        $expectedSignature = hash_hmac('sha256', $timestamp, (string)($settings['acs_password'] ?? ''));
        if (!hash_equals($expectedSignature, $signature)) {
            return false;
        }
        $ha1 = md5($username . ':' . $realm . ':' . ($settings['acs_password'] ?? ''));
        $ha2 = md5(($_SERVER['REQUEST_METHOD'] ?? 'POST') . ':' . $uri);
        if (!empty($values['qop'])) {
            $expected = md5($ha1 . ':' . $nonce . ':' . ($values['nc'] ?? '') . ':' . ($values['cnonce'] ?? '') . ':' . $values['qop'] . ':' . $ha2);
        } else {
            $expected = md5($ha1 . ':' . $nonce . ':' . $ha2);
        }
        return hash_equals($expected, $response);
    }

    /** Standards-compatible ConnectionRequest: authenticated HTTP GET without SOAP content. */
    public function sendConnectionRequest($url, $username, $password) {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            $this->database->writeLog('connection_request', 'Invalid ConnectionRequest URL', 'acs');
            return false;
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERPWD => (string)$username . ':' . (string)$password,
            CURLOPT_HTTPAUTH => CURLAUTH_ANY,
            CURLOPT_HTTPHEADER => ['Connection: close']
        ]);
        curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        $this->database->writeLog('connection_request', "Sent GET to {$url}, HTTP {$httpCode}, Error: {$error}", 'acs');
        return $httpCode >= 200 && $httpCode < 300;
    }

    public function sendCwmpRequest($url, $xml, $username, $password) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $xml,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: ""'],
            CURLOPT_USERPWD => $username . ':' . $password,
            CURLOPT_HTTPAUTH => CURLAUTH_ANY
        ]);
        curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $httpCode >= 200 && $httpCode < 300;
    }
}
