<?php
require_once E('MOEFRAME_ROOT') . '/app/Core/Database.php';
require_once E('MOEFRAME_ROOT') . '/app/Cwmp/CwmpHandler.php';
require_once E('MOEFRAME_ROOT') . '/app/Device/DeviceManager.php';
require_once E('MOEFRAME_ROOT') . '/app/Template/TemplateManager.php';
require_once E('MOEFRAME_ROOT') . '/app/Task/TaskManager.php';
require_once E('MOEFRAME_ROOT') . '/app/Config/ConfigManager.php';
require_once E('MOEFRAME_ROOT') . '/app/Config/ParameterMap.php';
require_once E('MOEFRAME_ROOT') . '/app/Admin/AdminController.php';

class XritmsApp extends MoeApps {
    private $database;
    private $cwmpHandler;
    private $deviceManager;
    private $templateManager;
    private $taskManager;
    private $configManager;
    private $adminController;
    
    public function __construct() {
        $this->initModules();
    }
    
    private function initModules() {
        $this->database = new Database();
        $this->configManager = new ConfigManager();
        $this->cwmpHandler = new CwmpHandler($this->database);
        $this->cwmpHandler->setConfigManager($this->configManager);
        $this->templateManager = new TemplateManager($this->database);
        $this->taskManager = new TaskManager($this->database, $this->cwmpHandler);
        $this->deviceManager = new DeviceManager($this->database, $this->configManager);
        $this->cwmpHandler->setDeviceManager($this->deviceManager);
        $this->deviceManager->setCwmpHandler($this->cwmpHandler);
        $this->adminController = new AdminController(
            $this->database,
            $this->deviceManager,
            $this->templateManager,
            $this->taskManager,
            $this->configManager,
            $this
        );
    }
    
    public function Inform() {
        $this->cwmpHandler->handleInform();
    }
    
    public function Admin() {
        $this->adminController->dashboard();
    }
    
    public function AdminApi() {
        $this->adminController->api();
    }
    
    public function AdminLogin() {
        $this->adminController->login();
    }
    
    public function AdminLogout() {
        $this->adminController->logout();
    }
    
    public function AdminDevices() {
        $this->adminController->devices();
    }
    
    public function AdminTemplates() {
        $this->adminController->templates();
    }
    
    public function AdminTasks() {
        $this->adminController->tasks();
    }
    
    public function AdminLogs() {
        $this->adminController->logs();
    }
}