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
            return ['code' => 400, 'msg' => '请选择至少一个设备'];
        }
        
        $validTypes = ['reboot', 'set_password', 'set_params', 'firmware_upgrade', 'push_template'];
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
        
        $deviceIds = json_decode($task['device_ids'], true);
        $taskParams = json_decode($task['task_params'] ?? '{}', true);
        
        $triggeredCount = 0;
        $failedCount = 0;
        
        foreach ($deviceIds as $deviceId) {
            $result = $this->triggerDeviceForTask($task['task_type'], $deviceId, $taskParams);
            if ($result) {
                $triggeredCount++;
            } else {
                $failedCount++;
            }
        }
        
        if ($triggeredCount > 0) {
            $db->exec("UPDATE task_queue SET task_status = 'processing' WHERE id = $taskId");
        } else {
            $db->exec("UPDATE task_queue SET task_status = 'failed', fail_count = $failedCount WHERE id = $taskId");
        }
        
        $this->database->writeLog('task_triggered', "Task $taskId triggered for $triggeredCount devices, $failedCount failed", 'task');
    }
    
    private function triggerDeviceForTask($taskType, $deviceId, $taskParams) {
        $db = $this->database->getDb();
        $stmt = $db->prepare("SELECT * FROM cpe_devices WHERE id = ?");
        $stmt->execute([$deviceId]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$device) {
            $this->database->writeLog('task_error', "Device not found: $deviceId", 'task');
            return false;
        }
        
        $serialNumber = $device['serial_number'] ?? 'unknown';
        
        if (empty($device['connection_request_url'])) {
            $this->database->writeLog('task_error', "No connection_request_url for device", $serialNumber);
            return false;
        }
        
        $url = $device['connection_request_url'];
        $username = $device['connection_request_username'] ?? 'admin';
        $password = $device['connection_request_password'] ?? 'admin';
        
        $this->database->writeLog('connection_request', "Triggering device for task: $taskType", $serialNumber);
        
        $result = $this->cwmpHandler->sendConnectionRequest($url, $username, $password);
        
        if ($result) {
            $this->database->writeLog('connection_success', "Device triggered for task: $taskType", $serialNumber);
        } else {
            $this->database->writeLog('connection_failed', "Failed to trigger device for task: $taskType", $serialNumber);
        }
        
        return $result;
    }
}