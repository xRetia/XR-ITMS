<?php
class CwmpHandler {
    private $database;
    private $deviceManager;
    private $configManager;
    
    public function __construct($database) {
        $this->database = $database;
    }
    
    public function setDeviceManager($deviceManager) {
        $this->deviceManager = $deviceManager;
    }
    
    public function setConfigManager($configManager) {
        $this->configManager = $configManager;
    }
    
    public function handleInform() {
        if ($this->configManager && !$this->verifyAcsAuthentication()) {
            $this->database->writeLog('auth_failed', 'ACS authentication failed', 'acs');
            header('WWW-Authenticate: Basic realm="XR-ITMS ACS"');
            header('HTTP/1.0 401 Unauthorized');
            echo 'Unauthorized';
            exit(0);
        }
        
        $rawPost = file_get_contents('php://input');
        $soapAction = $_SERVER['HTTP_SOAPACTION'] ?? '';
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';

        $this->database->writeLog('request_start', "URI: $requestUri, SOAPAction: $soapAction", 'acs');

        if (strpos($rawPost, '<cwmp:Inform ') !== false || strpos($rawPost, '<cwmp:Inform>') !== false) {
            $deviceData = $this->parseInform($rawPost);
            $deviceId = $this->deviceManager->saveDeviceInfo($deviceData);
            $serialNumber = $deviceData['device_info']['serial_number'] ?? 'unknown';
            
            $this->database->writeLog('inform', "Received Inform from device", $serialNumber);

            $ispType = $this->detectIsp($deviceData['device_info'], $deviceData['param_list']);
            $dataModel = $this->detectDataModel($deviceData['param_list']);
            $eventCode = $deviceData['event_code'] ?? '';

            $this->database->writeLog('inform_parse', "ISP: $ispType, DataModel: $dataModel, Event: $eventCode", $serialNumber);

            $setParams = [];
            $isRebootTask = false;
            $isBootstrapOrConnectionRequest = (
                strpos($eventCode, 'BOOTSTRAP') !== false ||
                strpos($eventCode, '6 CONNECTION REQUEST') !== false ||
                strpos($eventCode, 'CONNECTION REQUEST') !== false
            );

            if ($isBootstrapOrConnectionRequest) {
                $this->database->writeLog('template_push', "Event triggers template push: $eventCode", $serialNumber);
                
                $setParams = $this->generateSetParams(
                    array_merge($deviceData['device_info'], ['isp_type' => $ispType]),
                    $deviceData['param_list']
                );

                $this->database->writeLog('setparam_debug', "Generated params count: " . count($setParams) . ", params: " . json_encode($setParams), $serialNumber);
            }

            $pendingTask = $this->getPendingTaskForDevice($serialNumber);
            if ($pendingTask && empty($setParams)) {
                if ($pendingTask['task_type'] === 'reboot') {
                    $isRebootTask = true;
                    $this->markTaskComplete($pendingTask['id'], true);
                    $this->database->writeLog('pending_task', "Found pending reboot task", $serialNumber);
                } else {
                    $setParams = $this->getTaskParams($pendingTask, $deviceData);
                    $this->database->writeLog('pending_task', "Found pending task: {$pendingTask['task_type']}, params: " . json_encode($setParams), $serialNumber);
                }
            }

            if ($isRebootTask) {
                $requestId = $deviceData['cwmp_id'] ?? uniqid('acs_');
                $responseXml = $this->generateRebootResponse($requestId);
                
                $this->database->writeLog('reboot_request', "Sending Reboot command", $serialNumber);
                
                header('Content-Type: text/xml; charset=utf-8');
                header('Connection: keep-alive', true);
                echo $responseXml;
                exit(0);
            }

            if (!empty($setParams)) {
                $requestId = $deviceData['cwmp_id'] ?? uniqid('acs_');
                $responseXml = $this->generateMultiEnvelopeResponse($requestId, $setParams);
                
                $this->database->writeLog('setparam_request', "Sending SetParameterValues with " . count($setParams) . " parameters (multi-envelope)", $serialNumber);
                
                $this->deviceManager->markDeviceRegistered($serialNumber);
                
                header('Content-Type: text/xml; charset=utf-8');
                header('Connection: keep-alive', true);
                echo $responseXml;
                exit(0);
            }

            $this->database->writeLog('heartbeat', "No params to set, sending InformResponse only. Event: $eventCode", $serialNumber);
            $responseXml = $this->generateInformResponse($deviceData['cwmp_id']);

            header('Content-Type: text/xml; charset=utf-8');
            header('SOAPAction: ' . $soapAction);
            header('Connection: keep-alive', true);
            echo $responseXml;
            exit(0);
        } elseif (trim($soapAction, '"') === 'urn:dslforum-org:cwmp-1-0#SetParameterValuesResponse') {
            $this->database->writeLog('setparam_response', "Received SetParameterValuesResponse", 'acs');
            
            $statusMatch = [];
            if (preg_match('/<Status[^>]*>(\d+)<\/Status>/i', $rawPost, $statusMatch)) {
                $status = $statusMatch[1];
                $this->database->writeLog('setparam_status', "SetParameterValues status: $status", 'acs');
            }
            
            $this->database->writeLog('response', $rawPost, 'acs');
            $this->emptyResponse();
        } else {
            $this->database->writeLog('unknown_request', "Unknown SOAPAction: $soapAction", 'acs');
            $this->emptyResponse();
        }
    }
    
    private function getPendingTaskForDevice($serialNumber) {
        $db = $this->database->getDb();
        if (!$db || empty($serialNumber)) {
            return null;
        }
        
        $stmt = $db->prepare("SELECT id FROM cpe_devices WHERE serial_number = ?");
        $stmt->execute([$serialNumber]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$device) {
            return null;
        }
        
        $deviceId = $device['id'];
        
        $stmt = $db->prepare("SELECT * FROM task_queue WHERE task_status = 'pending' AND device_ids LIKE ?");
        $stmt->execute(['%"' . $deviceId . '"%']);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        
        return $task;
    }
    
    private function getTaskParams($task, $deviceData) {
        $taskType = $task['task_type'] ?? '';
        $taskParams = json_decode($task['task_params'] ?? '{}', true);
        $serialNumber = $deviceData['device_info']['serial_number'] ?? 'unknown';
        
        $db = $this->database->getDb();
        $stmt = $db->prepare("SELECT * FROM cpe_devices WHERE serial_number = ?");
        $stmt->execute([$serialNumber]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($taskType === 'set_password') {
            if ($device) {
                $template = $this->matchParameterTemplate($device['isp_type'], $device['manufacturer'], $deviceData['param_list']);
                if (!empty($template['super_password_node'])) {
                    $newPassword = $taskParams['new_password'] ?? 'nE7jA%5m';
                    $this->markTaskComplete($task['id'], true);
                    return [$template['super_password_node'] => $newPassword];
                }
            }
        } elseif ($taskType === 'set_params') {
            $params = $taskParams['params'] ?? [];
            if (!empty($params)) {
                $this->markTaskComplete($task['id'], true);
            }
            return $params;
        } elseif ($taskType === 'push_template') {
            if ($device) {
                $template = $this->matchParameterTemplate($device['isp_type'], $device['manufacturer'], $deviceData['param_list']);
                if (!empty($template['register_nodes'])) {
                    $this->markTaskComplete($task['id'], true);
                    return $template['register_nodes'];
                }
            }
        }
        
        return [];
    }
    
    private function markTaskComplete($taskId, $success = true) {
        $db = $this->database->getDb();
        if (!$db) {
            return;
        }
        
        $status = $success ? 'done' : 'failed';
        $stmt = $db->prepare("UPDATE task_queue SET task_status = ? WHERE id = ?");
        $stmt->execute([$status, $taskId]);
    }
    
    public function generateMultiEnvelopeResponse($requestId, $setParams) {
        $informResponse = '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:SOAP-ENC="http://schemas.xmlsoap.org/soap/encoding/" xmlns:cwmp="urn:dslforum-org:cwmp-1-0" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
  <SOAP-ENV:Header>
    <cwmp:ID SOAP-ENV:mustUnderstand="1">' . $requestId . '</cwmp:ID>
  </SOAP-ENV:Header>
  <SOAP-ENV:Body>
    <cwmp:InformResponse>
      <MaxEnvelopes>2</MaxEnvelopes>
    </cwmp:InformResponse>
  </SOAP-ENV:Body>
</SOAP-ENV:Envelope>';

        $setParameterValues = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header>
    <cwmp:ID soap-env:mustUnderstand="1" xmlns:cwmp="urn:dslforum-org:cwmp-1-0">acs_set_' . time() . '</cwmp:ID>
  </soap-env:Header>
  <soap-env:Body>
    <cwmp:SetParameterValues xmlns:cwmp="urn:dslforum-org:cwmp-1-0">
      <cwmp:ParameterList soap-env:encodingStyle="http://schemas.xmlsoap.org/soap/encoding/">';
        
        foreach ($setParams as $name => $value) {
            $setParameterValues .= '
        <cwmp:ParameterValueStruct>
          <cwmp:Name>' . htmlspecialchars($name) . '</cwmp:Name>
          <cwmp:Value xsi:type="xsd:string" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' . htmlspecialchars($value) . '</cwmp:Value>
        </cwmp:ParameterValueStruct>';
        }
        
        $setParameterValues .= '
      </cwmp:ParameterList>
      <cwmp:ParameterKey></cwmp:ParameterKey>
    </cwmp:SetParameterValues>
  </soap-env:Body>
</soap-env:Envelope>';

        return $informResponse . $setParameterValues;
    }
    
    public function generateRebootResponse($requestId) {
        $informResponse = '<SOAP-ENV:Envelope xmlns:SOAP-ENV="http://schemas.xmlsoap.org/soap/envelope/" xmlns:SOAP-ENC="http://schemas.xmlsoap.org/soap/encoding/" xmlns:cwmp="urn:dslforum-org:cwmp-1-0" xmlns:xsd="http://www.w3.org/2001/XMLSchema" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
  <SOAP-ENV:Header>
    <cwmp:ID SOAP-ENV:mustUnderstand="1">' . $requestId . '</cwmp:ID>
  </SOAP-ENV:Header>
  <SOAP-ENV:Body>
    <cwmp:InformResponse>
      <MaxEnvelopes>2</MaxEnvelopes>
    </cwmp:InformResponse>
  </SOAP-ENV:Body>
</SOAP-ENV:Envelope>';

        $reboot = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header>
    <cwmp:ID soap-env:mustUnderstand="1" xmlns:cwmp="urn:dslforum-org:cwmp-1-0">acs_reboot_' . time() . '</cwmp:ID>
  </soap-env:Header>
  <soap-env:Body>
    <cwmp:Reboot xmlns:cwmp="urn:dslforum-org:cwmp-1-0">
      <cwmp:CommandKey>reboot_' . time() . '</cwmp:CommandKey>
    </cwmp:Reboot>
  </soap-env:Body>
</soap-env:Envelope>';

        return $informResponse . $reboot;
    }
    
    private function parseInform($rawPost) {
        if ($this->database->isDebug()) {
            $this->database->writeLog('parse_start', 'Starting parseInform', 'unknown');
        }

        $xml = simplexml_load_string($rawPost);
        if ($xml === false) {
            if ($this->database->isDebug()) {
                $this->database->writeLog('parse_error', 'Invalid XML payload', 'unknown');
            }
            return [
                'device_info' => [],
                'param_list' => [],
                'cwmp_id' => '',
                'event_code' => ''
            ];
        }
        if ($this->database->isDebug()) {
            $this->database->writeLog('parse_xml', 'XML parsed successfully', 'unknown');
        }

        $deviceInfo = [];
        $paramList = [];
        $cwmpId = '';
        $eventCode = '';

        $cwmpIdNodes = $xml->xpath('//*[local-name()="ID"]');
        if ($cwmpIdNodes) {
            $cwmpId = (string)$cwmpIdNodes[0];
        }

        if (preg_match('/<EventCode>([^<]+)<\/EventCode>/i', $rawPost, $matches)) {
            $eventCode = $matches[1];
        }
        if ($this->database->isDebug()) {
            $this->database->writeLog('parse_event', 'EventCode: ' . $eventCode, 'unknown');
        }

        $params = $xml->xpath('//*[local-name()="ParameterList"]/*[local-name()="ParameterValueStruct"]');
        if ($params) {
            foreach ($params as $param) {
                $name = (string)$param->Name;
                $value = (string)$param->Value;
                $paramList[$name] = $value;
            }
        }
        
        $deviceId = $xml->xpath('//*[local-name()="DeviceId"]');

        if ($deviceId) {
            $deviceInfo['serial_number'] = (string)$deviceId[0]->SerialNumber;
            $deviceInfo['manufacturer'] = (string)$deviceId[0]->Manufacturer;
            $deviceInfo['product_class'] = (string)$deviceId[0]->ProductClass;
            $deviceInfo['oui'] = (string)$deviceId[0]->OUI;
        } else {
            if ($this->database->isDebug()) {
                $this->database->writeLog('parse_error', 'DeviceId not found in XML', 'unknown');
            }
        }

        if ($this->database->isDebug()) {
            $this->database->writeLog('parse_params', 'param_count=' . count($paramList) . ', keys=' . json_encode(array_keys($paramList)), $deviceInfo['serial_number'] ?? 'unknown');
            $this->database->writeLog('parse_result', 'DeviceInfo: ' . json_encode($deviceInfo) . ', CWMP ID: ' . $cwmpId . ', Event: ' . $eventCode, $deviceInfo['serial_number'] ?? 'unknown');
        }

        return [
            'device_info' => $deviceInfo,
            'param_list' => $paramList,
            'cwmp_id' => $cwmpId,
            'event_code' => $eventCode
        ];
    }
    
    public function generateSetParams($deviceInfo, $paramList, $setPassword = true) {
        $isp = $deviceInfo['isp_type'] ?? $this->detectIsp($deviceInfo, $paramList);
        $manufacturer = $deviceInfo['manufacturer'] ?? '';
        
        $template = $this->matchParameterTemplate($isp, $manufacturer, $paramList);
        if (empty($template)) {
            return [];
        }
        
        $params = $template['register_nodes'];
        
        $acsUrl = 'http://' . ($_SERVER['SERVER_NAME'] ?? 'localhost') . ':' . ($_SERVER['SERVER_PORT'] ?? 80) . '/ACS';
        $isTR181 = false;
        $firstKey = array_key_first($params);
        if ($firstKey && strpos($firstKey, 'Device.') === 0) {
            $isTR181 = true;
            $params['Device.ManagementServer.URL'] = $acsUrl;
        } else {
            $params['InternetGatewayDevice.ManagementServer.URL'] = $acsUrl;
        }
        
        $settings = $this->configManager ? $this->configManager->getSettings() : [];
        $crUsername = $template['connection_request_username'] ?? $settings['connection_request_username'] ?? 'RMS';
        $crPassword = $template['connection_request_password'] ?? $settings['connection_request_password'] ?? 'RMS';
        
        if ($isTR181) {
            $params['Device.ManagementServer.Username'] = $crUsername;
            $params['Device.ManagementServer.Password'] = $crPassword;
            $params['Device.ManagementServer.PeriodicInformInterval'] = 300;
            $params['Device.ManagementServer.PeriodicInformEnable'] = true;
        } else {
            $params['InternetGatewayDevice.ManagementServer.Username'] = $crUsername;
            $params['InternetGatewayDevice.ManagementServer.Password'] = $crPassword;
            $params['InternetGatewayDevice.ManagementServer.PeriodicInformInterval'] = 300;
            $params['InternetGatewayDevice.ManagementServer.PeriodicInformEnable'] = '1';
        }
        
        if ($setPassword && !empty($template['super_password_node'])) {
            $defaultPassword = '';
            switch ($isp) {
                case 'CTC':
                    $defaultPassword = $settings['default_password_ctc'] ?? 'nE7jA%5m';
                    break;
                case 'CU':
                    $defaultPassword = $settings['default_password_cu'] ?? 'CUAdmin';
                    break;
                case 'CMCC':
                    $defaultPassword = $settings['default_password_cmcc'] ?? 'aDm8H%MdA';
                    break;
            }
            if (!empty($defaultPassword)) {
                $params[$template['super_password_node']] = $defaultPassword;
            }
        }
        
        return $params;
    }
    
    public function detectIsp($deviceInfo, $paramList) {
        foreach ($paramList as $key => $value) {
            if (strpos($key, 'X_CT-COM') !== false) return 'CTC';
            if (strpos($key, 'X_CU-COM') !== false) return 'CU';
            if (strpos($key, 'X_CMCC') !== false) return 'CMCC';
        }
        return 'CMCC';
    }
    
    public function detectDataModel($paramList) {
        foreach ($paramList as $key => $value) {
            if (strpos($key, 'Device.') === 0) return 'TR181';
        }
        return 'TR098';
    }
    
    public function matchParameterTemplate($isp, $manufacturer, $paramList) {
        $dataModel = 'TR098';
        foreach ($paramList as $key => $value) {
            if (strpos($key, 'Device.') === 0) {
                $dataModel = 'TR181';
                break;
            }
        }
        
        $db = $this->database->getDb();
        if ($db) {
            $manufacturerTrimmed = trim($manufacturer);
            
            $stmt = $db->prepare("SELECT * FROM isp_parameter_templates 
                WHERE isp = ? AND (data_model = ? OR data_model = 'ALL') 
                AND manufacturer = ? 
                ORDER BY is_default DESC, id ASC LIMIT 1");
            $stmt->execute([$isp, $dataModel, $manufacturerTrimmed]);
            $template = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($template) {
                $this->database->writeLog('template_match', "Matched DB template: {$template['template_name']} (manufacturer={$manufacturerTrimmed})", 'template');
                return [
                    'register_nodes' => json_decode($template['register_nodes'], true) ?: [],
                    'super_password_node' => $template['super_password_node'] ?? '',
                    'connection_request_username' => $template['connection_request_username'] ?? 'RMS',
                    'connection_request_password' => $template['connection_request_password'] ?? 'RMS'
                ];
            }
            
            $stmt = $db->prepare("SELECT * FROM isp_parameter_templates 
                WHERE isp = ? AND (data_model = ? OR data_model = 'ALL') 
                AND manufacturer = '*' 
                ORDER BY is_default DESC, id ASC LIMIT 1");
            $stmt->execute([$isp, $dataModel]);
            $template = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($template) {
                $this->database->writeLog('template_match', "Matched DB default template: {$template['template_name']}", 'template');
                return [
                    'register_nodes' => json_decode($template['register_nodes'], true) ?: [],
                    'super_password_node' => $template['super_password_node'] ?? '',
                    'connection_request_username' => $template['connection_request_username'] ?? 'RMS',
                    'connection_request_password' => $template['connection_request_password'] ?? 'RMS'
                ];
            }
        }
        
        global $fullParameterMap;
        
        if (!isset($fullParameterMap[$isp][$dataModel])) {
            $this->database->writeLog('template_miss', "No template found for ISP=$isp, DataModel=$dataModel", 'template');
            return [];
        }
        
        $templateGroup = $fullParameterMap[$isp][$dataModel];
        
        $manufacturerKey = ucfirst(strtolower(trim($manufacturer)));
        if (isset($templateGroup[$manufacturerKey])) {
            $this->database->writeLog('template_match', "Matched hardcoded template for manufacturer=$manufacturerKey", 'template');
            return $templateGroup[$manufacturerKey];
        }
        
        $this->database->writeLog('template_fallback', "Using fallback template for ISP=$isp", 'template');
        return $templateGroup['*'] ?? [];
    }
    
    public function generateInformResponse($requestId) {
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

    public function generateSetParameterValuesRequest($params, $requestId) {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header/>
  <soap-env:Body>
    <cwmp:SetParameterValues xmlns:cwmp="urn:dslforum-org:cwmp-1-0">
      <cwmp:ParameterList>';
        
        foreach ($params as $name => $value) {
            $xml .= '        <cwmp:ParameterValueStruct>';
            $xml .= '          <cwmp:Name>' . htmlspecialchars($name) . '</cwmp:Name>';
            $xml .= '          <cwmp:Value>' . htmlspecialchars($value) . '</cwmp:Value>';
            $xml .= '        </cwmp:ParameterValueStruct>';
        }
        
        $xml .= '      </cwmp:ParameterList>';
        $xml .= '      <cwmp:ParameterKey></cwmp:ParameterKey>';
        $xml .= '    </cwmp:SetParameterValues>';
        $xml .= '  </soap-env:Body>';
        $xml .= '</soap-env:Envelope>';
        
        return $xml;
    }
    
    public function emptyResponse() {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header/>
  <soap-env:Body/>
</soap-env:Envelope>';
        
        header('Content-Type: text/xml; charset=utf-8');
        echo $xml;
        exit(0);
    }
    
    public function sendConnectionRequest($url, $username, $password) {
        $postData = '<?xml version="1.0" encoding="UTF-8"?>
<soap-env:Envelope xmlns:soap-env="http://schemas.xmlsoap.org/soap/envelope/">
  <soap-env:Header/>
  <soap-env:Body/>
</soap-env:Envelope>';
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: text/xml; charset=utf-8',
            'SOAPAction: ""'
        ]);
        curl_setopt($ch, CURLOPT_USERPWD, $username . ':' . $password);
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_ANY);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        
        $this->database->writeLog('connection_request', "Sent to $url, HTTP $httpCode, Error: $error", 'acs');
        
        return $httpCode >= 200 && $httpCode < 300;
    }
    
    private function verifyAcsAuthentication() {
        $settings = $this->configManager->getSettings();
        
        if (empty($settings['acs_auth_enabled'])) {
            return true;
        }
        
        if (!isset($_SERVER['PHP_AUTH_USER']) || !isset($_SERVER['PHP_AUTH_PW'])) {
            return false;
        }
        
        $username = $_SERVER['PHP_AUTH_USER'];
        $password = $_SERVER['PHP_AUTH_PW'];
        
        return $this->configManager->verifyAcsAuth($username, $password);
    }
    
    public function sendCwmpRequest($url, $xml, $username, $password) {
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
}