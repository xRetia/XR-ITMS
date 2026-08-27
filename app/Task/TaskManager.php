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
        $stmt = $db->query('SELECT * FROM task_queue ORDER BY created_at DESC LIMIT 50');
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getTaskDetail($id) {
        $db = $this->database->getDb();
        $id = (int)$id;
        if (!$db || $id <= 0) {
            return null;
        }
        $stmt = $db->prepare('SELECT * FROM task_queue WHERE id = ?');
        $stmt->execute([$id]);
        $task = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$task) {
            return null;
        }

        try {
            $stmt = $db->prepare("SELECT te.*, cd.serial_number, cd.manufacturer, cd.product_class, cd.ip_address
                FROM task_executions te INNER JOIN cpe_devices cd ON cd.id = te.device_id
                WHERE te.task_id = ? ORDER BY te.id");
            $stmt->execute([$id]);
            $task['devices'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $deviceIds = json_decode($task['device_ids'] ?? '[]', true);
            if (is_array($deviceIds) && !empty($deviceIds)) {
                $placeholders = implode(',', array_fill(0, count($deviceIds), '?'));
                $stmt = $db->prepare("SELECT id, serial_number, manufacturer, product_class, ip_address FROM cpe_devices WHERE id IN ({$placeholders})");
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
        $deviceIds = json_decode(trim($data['device_ids'] ?? '[]'), true);
        $taskParams = json_decode(trim($data['task_params'] ?? '{}'), true);
        $validTypes = ['reboot', 'factory_reset', 'set_password', 'set_params', 'get_params', 'get_parameter_names', 'get_parameter_attributes', 'set_parameter_attributes', 'firmware_upgrade', 'push_template'];

        if ($taskName === '' || !in_array($taskType, $validTypes, true)) {
            return ['code' => 400, 'msg' => '任务名称或任务类型无效'];
        }
        if (!is_array($deviceIds) || empty($deviceIds)) {
            return ['code' => 400, 'msg' => '请选择至少一个设备'];
        }
        if ($taskParams === null && json_last_error() !== JSON_ERROR_NONE) {
            return ['code' => 400, 'msg' => '任务参数 JSON 格式错误'];
        }
        $deviceIds = array_values(array_unique(array_filter(array_map('intval', $deviceIds), function ($id) {
            return $id > 0;
        })));
        if (empty($deviceIds)) {
            return ['code' => 400, 'msg' => '设备 ID 无效'];
        }
        if ($taskType === 'set_params' && (!is_array($taskParams['params'] ?? null) || empty($taskParams['params']))) {
            return ['code' => 400, 'msg' => '自定义参数不能为空'];
        }
        if (in_array($taskType, ['get_params', 'get_parameter_attributes'], true) && empty($taskParams['parameter_names'])) {
            return ['code' => 400, 'msg' => '请指定需要读取的参数'];
        }
        if ($taskType === 'get_parameter_names' && isset($taskParams['parameter_path']) && !is_string($taskParams['parameter_path'])) {
            return ['code' => 400, 'msg' => '参数树路径无效'];
        }
        if ($taskType === 'set_parameter_attributes' && (!is_array($taskParams['attributes'] ?? null) || empty($taskParams['attributes']))) {
            return ['code' => 400, 'msg' => '请至少配置一个参数属性'];
        }
        if ($taskType === 'firmware_upgrade' && !filter_var($taskParams['url'] ?? '', FILTER_VALIDATE_URL)) {
            return ['code' => 400, 'msg' => '固件下载地址必须是有效 URL'];
        }

        $deviceIdsJson = json_encode($deviceIds);
        $taskParamsJson = json_encode(is_array($taskParams) ? $taskParams : [], JSON_UNESCAPED_UNICODE);
        try {
            $db->beginTransaction();
            $stmt = $db->prepare("INSERT INTO task_queue (task_name, task_type, device_ids, task_params, task_status) VALUES (?, ?, ?, ?, 'pending')");
            $stmt->execute([$taskName, $taskType, $deviceIdsJson, $taskParamsJson]);
            $taskId = (int)$db->lastInsertId();
            $execution = $db->prepare("INSERT INTO task_executions (task_id, device_id, execution_status) VALUES (?, ?, 'pending')");
            foreach ($deviceIds as $deviceId) {
                $execution->execute([$taskId, $deviceId]);
            }
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $this->database->writeLog('task_error', 'Unable to create task: ' . $e->getMessage(), 'task');
            return ['code' => 500, 'msg' => '任务创建失败'];
        }

        $this->triggerTaskDevices($taskId);
        return ['code' => 0, 'msg' => '任务创建成功，等待设备 CWMP 会话确认', 'data' => ['task_id' => $taskId]];
    }

    /** Send ConnectionRequest where possible; command success is recorded only after CWMP response. */
    public function triggerTaskDevices($taskId) {
        $db = $this->database->getDb();
        if (!$db) {
            return;
        }
        $stmt = $db->prepare("SELECT te.id AS execution_id, te.device_id, tq.task_type
            FROM task_executions te INNER JOIN task_queue tq ON tq.id = te.task_id
            WHERE te.task_id = ? AND te.execution_status = 'pending'");
        $stmt->execute([(int)$taskId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $triggered = 0;
        $failed = 0;
        foreach ($rows as $row) {
            if ($this->triggerDeviceForTask($row['task_type'], (int)$row['device_id'])) {
                $update = $db->prepare("UPDATE task_executions SET execution_status = 'triggered', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                $update->execute([$row['execution_id']]);
                $triggered++;
            } else {
                $update = $db->prepare("UPDATE task_executions SET execution_status = 'failed', result_message = 'ConnectionRequest failed or unavailable', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                $update->execute([$row['execution_id']]);
                $failed++;
            }
        }
        $status = $triggered > 0 ? 'processing' : 'failed';
        $stmt = $db->prepare('UPDATE task_queue SET task_status = ?, success_count = 0, fail_count = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $stmt->execute([$status, $failed, (int)$taskId]);
        $this->database->writeLog('task_triggered', "Task {$taskId}: {$triggered} connection requests accepted, {$failed} failed", 'task');
    }

    private function triggerDeviceForTask($taskType, $deviceId) {
        $db = $this->database->getDb();
        $stmt = $db->prepare('SELECT * FROM cpe_devices WHERE id = ?');
        $stmt->execute([$deviceId]);
        $device = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$device || empty($device['connection_request_url'])) {
            $this->database->writeLog('task_error', 'Device or ConnectionRequest URL unavailable', $device['serial_number'] ?? 'task');
            return false;
        }
        $serialNumber = $device['serial_number'];
        $result = $this->cwmpHandler->sendConnectionRequest(
            $device['connection_request_url'],
            $device['connection_request_username'] ?? 'RMS',
            $device['connection_request_password'] ?? 'RMS'
        );
        $this->database->writeLog(
            $result ? 'connection_success' : 'connection_failed',
            "ConnectionRequest for task {$taskType}",
            $serialNumber
        );
        return $result;
    }
}
