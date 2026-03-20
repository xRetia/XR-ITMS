<?php
class CwmpHandler {
    private $database;
    private $deviceManager;
    
    public function __construct($database) {
        $this->database = $database;
    }
    
    public function setDeviceManager($deviceManager) {
        $this->deviceManager = $deviceManager;
    }
    
    public function handleInform() {
        $rawPost = file_get_contents('php://input');
        $soapAction = $_SERVER['HTTP_SOAPACTION'] ?? '';
        
        $this->database->writeLog('inform', $rawPost, 'unknown');
        $this->database->writeLog('soapaction', 'SOAPAction: ' . $soapAction, 'unknown');
        
        if (strpos($rawPost, '<cwmp:Inform>') !== false) {
            $deviceData = $this->parseInform($rawPost);
            $deviceId = $this->deviceManager->saveDeviceInfo($deviceData);
            
            $responseXml = $this->generateInformResponse($deviceData['cwmp_id']);
            
            header('Content-Type: text/xml; charset=utf-8');
            header('SOAPAction: ' . $soapAction);
            header('Connection: keep-alive', true);
            echo $responseXml;
            exit(0);
        } elseif (trim($soapAction, '"') === 'urn:dslforum-org:cwmp-1-0#SetParameterValuesResponse') {
            $this->database->writeLog('response', $rawPost, 'unknown');
            $this->emptyResponse();
        } else {
            $this->emptyResponse();
        }
    }
    
    private function parseInform($rawPost) {
        $xml = simplexml_load_string($rawPost);
        if ($xml === false) {
            $this->database->writeLog('parse_error', 'Invalid XML payload', 'unknown');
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
            $this->database->writeLog('parse_error', 'DeviceId not found in XML', 'unknown');
        }
        
        $this->database->writeLog('parse_result', 'DeviceInfo: ' . json_encode($deviceInfo) . ', CWMP ID: ' . $cwmpId, $deviceInfo['serial_number'] ?? 'unknown');
        
        return [
            'device_info' => $deviceInfo,
            'param_list' => $paramList,
            'cwmp_id' => $cwmpId
        ];
    }
    
    public function generateSetParams($deviceInfo, $paramList) {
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
    
    public function detectIsp($deviceInfo, $paramList) {
        foreach ($paramList as $key => $value) {
            if (strpos($key, 'X_CT-COM') !== false) return 'CTC';
            if (strpos($key, 'X_CU-COM') !== false) return 'CU';
            if (strpos($key, 'X_CMCC') !== false) return 'CMCC';
        }
        return 'CTC';
    }
    
    public function detectDataModel($paramList) {
        foreach ($paramList as $key => $value) {
            if (strpos($key, 'Device.') === 0) return 'TR181';
        }
        return 'TR098';
    }
    
    public function matchParameterTemplate($isp, $manufacturer, $paramList) {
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