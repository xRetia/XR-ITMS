<?php
class AdminController {
    private $database;
    private $deviceManager;
    private $templateManager;
    private $taskManager;
    private $configManager;
    private $app;
    
    public function __construct($database, $deviceManager, $templateManager, $taskManager, $configManager, $app) {
        $this->database = $database;
        $this->deviceManager = $deviceManager;
        $this->templateManager = $templateManager;
        $this->taskManager = $taskManager;
        $this->configManager = $configManager;
        $this->app = $app;
    }
    
    public function dashboard() {
        if (!isset($_SESSION['admin_user'])) {
            header('Location: /admin/login');
            exit;
        }
        
        $this->viewrender('admin/dashboard', [
            'title' => 'XR-ITMS 管理后台'
        ]);
    }
    
    public function api() {
        if (!isset($_SESSION['admin_user'])) {
            $this->json(['code' => 401, 'msg' => '未登录']);
            return;
        }
        
        $action = $_GET['action'] ?? '';
        
        switch ($action) {
            case 'stats':
                $this->json(['code' => 0, 'data' => $this->deviceManager->getStats()]);
                break;
            case 'devices':
                $this->json(['code' => 0, 'data' => $this->deviceManager->getDevices()]);
                break;
            case 'device_detail':
                $this->json(['code' => 0, 'data' => $this->deviceManager->getDeviceDetail($_GET['id'] ?? 0)]);
                break;
            case 'device_params':
                $this->json(['code' => 0, 'data' => $this->deviceManager->getDeviceParams($_GET['serial_number'] ?? '')]);
                break;
            case 'rpc_tree':
                $this->json(['code' => 0, 'data' => $this->deviceManager->getRpcTree($_GET['device_id'] ?? 0, $_GET['prefix'] ?? '')]);
                break;
            case 'rpc_methods':
                $this->json(['code' => 0, 'data' => $this->deviceManager->getRpcMethods($_GET['device_id'] ?? 0)]);
                break;
            case 'devices_by_filter':
                $this->json(['code' => 0, 'data' => $this->deviceManager->getDevicesByFilter(
                    $_GET['isp_type'] ?? '',
                    $_GET['manufacturer'] ?? '',
                    $_GET['status'] ?? '',
                    $_GET['serial_number'] ?? ''
                )]);
                break;
            case 'templates':
                $this->json(['code' => 0, 'data' => $this->templateManager->getTemplates()]);
                break;
            case 'template_detail':
                $this->json(['code' => 0, 'data' => $this->templateManager->getTemplateDetail($_GET['id'] ?? 0)]);
                break;
            case 'template_save':
                $this->json($this->templateManager->saveTemplate($_POST));
                break;
            case 'template_delete':
                $this->json($this->templateManager->deleteTemplate($_POST['id'] ?? 0));
                break;
            case 'tasks':
                $this->json(['code' => 0, 'data' => $this->taskManager->getTasks()]);
                break;
            case 'task_create':
                $this->json($this->taskManager->createTask($_POST));
                break;
            case 'task_detail':
                $this->json(['code' => 0, 'data' => $this->taskManager->getTaskDetail($_GET['id'] ?? 0)]);
                break;
            case 'device_delete':
                $this->json($this->deviceManager->deleteDevices($_POST['ids'] ?? []));
                break;
            case 'logs':
                $this->json(['code' => 0, 'data' => $this->getLogs()]);
                break;
            case 'settings':
                $this->json(['code' => 0, 'data' => $this->configManager->getSettings()]);
                break;
            case 'settings_save':
                $this->json($this->configManager->saveSettings($_POST));
                break;
            case 'change_password':
                $this->json($this->changePassword());
                break;
            default:
                $this->json(['code' => 404, 'msg' => '未找到操作']);
        }
    }
    
    public function login() {
        if (isset($_POST['login'])) {
            $username = $_POST['username'];
            $password = $_POST['password'];
            
            if (!$this->database->getDb()) {
                $error_html = '<div class="alert alert-danger" role="alert">数据库连接失败</div>';
            } else {
                $stmt = $this->database->getDb()->prepare("SELECT * FROM admin_users WHERE username = ? AND status = 1");
                $stmt->execute([$username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
                if ($user && password_verify($password, $user['password'])) {
                    $_SESSION['admin_user'] = $username;
                    $_SESSION['admin_role'] = $user['role'];
                    if ($this->database->isSqlite()) {
                        $updateStmt = $this->database->getDb()->prepare("UPDATE admin_users SET last_login_time = datetime('now'), last_login_ip = ? WHERE id = ?");
                    } else {
                        $updateStmt = $this->database->getDb()->prepare("UPDATE admin_users SET last_login_time = NOW(), last_login_ip = ? WHERE id = ?");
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
    
    public function logout() {
        session_destroy();
        header('Location: /admin/login');
        exit;
    }
    
    public function devices() {
        if (!isset($_SESSION['admin_user'])) {
            header('Location: /admin/login');
            exit;
        }
        
        $devices = $this->deviceManager->getDevices();
        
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
                
                $lastInformTime = $this->database->formatTimeToGMT8($device['last_inform_time'] ?? '');
                
                $device_rows .= '<tr>';
                $device_rows .= '<td>' . htmlspecialchars($device['serial_number']) . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($device['manufacturer'] ?? '') . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($device['product_class'] ?? '') . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($device['isp_type'] ?? '') . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($device['data_model'] ?? '') . '</td>';
                $device_rows .= '<td>' . $status_badge . '</td>';
                $device_rows .= '<td>' . htmlspecialchars($lastInformTime) . '</td>';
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
    
    public function templates() {
        if (!isset($_SESSION['admin_user'])) {
            header('Location: /admin/login');
            exit;
        }
        
        $templates = $this->templateManager->getTemplates();
        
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
    
    public function tasks() {
        if (!isset($_SESSION['admin_user'])) {
            header('Location: /admin/login');
            exit;
        }
        
        $tasks = $this->taskManager->getTasks();
        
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
                $task_rows .= '<td>' . htmlspecialchars($this->database->formatTimeToGMT8($task['created_at'])) . '</td>';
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
    
    public function logs() {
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
                $log_rows .= '<td>' . htmlspecialchars($this->database->formatTimeToGMT8($log['created_at'])) . '</td>';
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
    
    private function getLogs() {
        $db = $this->database->getDb();
        if (!$db) {
            return [];
        }
        
        $stmt = $db->query("SELECT * FROM cpe_logs ORDER BY created_at DESC LIMIT 100");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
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
        
        $stmt = $this->database->getDb()->prepare("SELECT password FROM admin_users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user || !password_verify($oldPassword, $user['password'])) {
            return ['code' => 400, 'msg' => '原密码错误'];
        }
        
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        
        $updateStmt = $this->database->getDb()->prepare("UPDATE admin_users SET password = ? WHERE username = ?");
        if ($updateStmt->execute([$hashedPassword, $username])) {
            return ['code' => 0, 'msg' => '密码修改成功'];
        }
        return ['code' => 500, 'msg' => '密码修改失败'];
    }
    
    private function viewrender($template, $data = []) {
        $this->app->viewrender($template, $data);
    }
    
    private function json($data) {
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }
    
    private function directshow($content) {
        echo $content;
        exit;
    }
}