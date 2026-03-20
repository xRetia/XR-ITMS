<?php
class TaskManager {
    private $database;
    private $cwmpHandler;
    
    public function __construct($database, $cwmpHandler) {
        $this->database = $database;
        $this->cwmpHandler = $cwmpHandler;
    }
    
    public function getTasks() {
        $db = $this->database->getDb();
        if (!$db) {
            return [];
        }
        
        $stmt = $db->query("SELECT * FROM task_queue ORDER BY created_at DESC LIMIT 50");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getTaskDetail($id) {
        $db = $this->database->getDb();
        if (!$db) {
            return null;
        }
        
        $id = intval($id);
        if ($id <= 0) {
            return null;
        }
        
        $stmt = $db->prepare("SELECT * FROM task_queue WHERE id = ?");
        $stmt->execute([$id]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($task && !empty($task['device_ids'])) {
            $deviceIds = json_decode($task['device_ids'], true);
            if (is_array($deviceIds) && count($deviceIds) > 0) {
                $placeholders = implode(',', array_fill(0, count($deviceIds), '?'));
                $sql = "SELECT id, serial_number, manufacturer, product_class, ip_address FROM cpe_devices WHERE id IN ($placeholders)";
                $stmt = $db->prepare($sql);
                $stmt->execute($deviceIds);
                $task['devices'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        }
        
        return $task;
    }
    
    public function createTask($data) {
        $db = $this->database->getDb();
        if (!$db) {
            return ['code' => 500, 'msg' => '数据库未连接'];
        }
        
        $taskName = trim($data['task_name'] ?? '');
        $taskType = trim($data['task_type'] ?? '');
        $deviceIdsJson = trim($data['device_ids'] ?? '[]');
        $taskParamsJson = trim($data['task_params'] ?? '{}');
        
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
        $stmt = $db->prepare($sql);
        $result = $stmt->execute([$taskName, $taskType, $deviceIdsJson, $taskParamsJson]);
        
        if ($result) {
            $taskId = $db->lastInsertId();
            $this->executeTaskAsync($taskId);
            return ['code' => 0, 'msg' => '任务创建成功', 'data' => ['task_id' => $taskId]];
        }
        return ['code' => 500, 'msg' => '任务创建失败'];
    }
    
    private function executeTaskAsync($taskId) {
        $db = $this->database->getDb();
        if (!$db) {
            return;
        }
        
        $stmt = $db->prepare("SELECT * FROM task_queue WHERE id = ?");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$task) {
            return;
        }
        
        $db->exec("UPDATE task_queue SET task_status = 'processing' WHERE id = $taskId");
        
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
        
        $db->exec("UPDATE task_queue SET task_status = 'done', success_count = $successCount, fail_count = $failCount WHERE id = $taskId");
    }
    
    private function executeTaskOnDevice($taskType, $deviceId, $taskParams) {
        $db = $this->database->getDb();
        $stmt = $db->prepare("SELECT * FROM cpe_devices WHERE id = ?");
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
        
        return $this->cwmpHandler->sendCwmpRequest($url, $xml, $username, $password);
    }
    
    private function sendSetPasswordRequest($device, $newPassword) {
        if (empty($device['connection_request_url'])) {
            return false;
        }
        
        $template = $this->cwmpHandler->matchParameterTemplate($device['isp_type'], $device['manufacturer'], []);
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
        
        return $this->cwmpHandler->sendCwmpRequest($url, $xml, $username, $password);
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
      <cwmp:ParameterList>';
        
        foreach ($params as $name => $value) {
            $xml .= '        <cwmp:ParameterValueStruct>';
            $xml .= '          <cwmp:Name>' . htmlspecialchars($name) . '</cwmp:Name>';
            $xml .= '          <cwmp:Value>' . htmlspecialchars($value) . '</cwmp:Value>';
            $xml .= '        </cwmp:ParameterValueStruct>';
        }
        
        $xml .= '      </cwmp:ParameterList>';
        $xml .= '      <cwmp:ParameterKey>params_' . time() . '</cwmp:ParameterKey>';
        $xml .= '    </cwmp:SetParameterValues>';
        $xml .= '  </soap-env:Body>';
        $xml .= '</soap-env:Envelope>';
        
        return $this->cwmpHandler->sendCwmpRequest($url, $xml, $username, $password);
    }
}