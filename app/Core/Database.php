<?php
class Database {
    private $db;
    private $isSqlite = false;
    private $debug = false;
    
    public function __construct() {
        $this->initDatabase();
    }
    
    private function initDatabase() {
        $dbConfig = include E('MOEFRAME_ROOT') . '/conf/database.php';
        $this->isSqlite = ($dbConfig['driver'] === 'sqlite');
        $this->debug = $dbConfig['debug'] ?? false;
        
        try {
            if ($this->isSqlite) {
                $dbPath = $dbConfig['database'];
                $this->ensureSqliteDirectory($dbPath);
                $dsn = "sqlite:" . $dbPath;
                $this->db = new PDO($dsn);
                $this->db->exec("PRAGMA foreign_keys = ON;");
                $this->initSqliteTables();
            } else {
                $dsn = "mysql:host={$dbConfig['host']};port={$dbConfig['port']};dbname={$dbConfig['database']};charset={$dbConfig['charset']}";
                $this->db = new PDO($dsn, $dbConfig['username'], $dbConfig['password']);
            }
            $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->initRuntimeTables();
        } catch (PDOException $e) {
            $this->writeLog('database_error', $e->getMessage());
        }
    }

    private function ensureSqliteDirectory($dbPath) {
        $dir = dirname($dbPath);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true)) {
                $this->writeLog('database_error', "无法创建数据库目录: {$dir}");
                return false;
            }
        }
        if (!is_writable($dir)) {
            $this->writeLog('database_error', "数据库目录不可写: {$dir}");
            return false;
        }
        return true;
    }
    
    private function initSqliteTables() {
        $this->db->exec("CREATE TABLE IF NOT EXISTS cpe_devices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            serial_number TEXT UNIQUE NOT NULL,
            manufacturer TEXT,
            product_class TEXT,
            oui TEXT,
            isp_type TEXT,
            data_model TEXT DEFAULT 'TR098',
            software_version TEXT,
            hardware_version TEXT,
            last_inform_time TEXT,
            ip_address TEXT,
            status INTEGER DEFAULT 0,
            connection_request_url TEXT,
            connection_request_username TEXT,
            connection_request_password TEXT,
            admin_password TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS isp_parameter_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            template_name TEXT NOT NULL,
            isp TEXT NOT NULL,
            data_model TEXT DEFAULT 'ALL',
            manufacturer TEXT DEFAULT '*',
            product_class TEXT DEFAULT '*',
            is_default INTEGER DEFAULT 0,
            register_nodes TEXT NOT NULL,
            super_password_node TEXT,
            connection_request_username TEXT DEFAULT 'RMS',
            connection_request_password TEXT DEFAULT 'RMS',
            description TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS task_queue (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            task_name TEXT NOT NULL,
            task_type TEXT NOT NULL,
            device_ids TEXT NOT NULL,
            task_params TEXT,
            task_status TEXT DEFAULT 'pending',
            success_count INTEGER DEFAULT 0,
            fail_count INTEGER DEFAULT 0,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS cpe_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            serial_number TEXT,
            log_type TEXT,
            content TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS acs_sessions (
            session_key TEXT PRIMARY KEY,
            serial_number TEXT NOT NULL,
            cwmp_namespace TEXT NOT NULL,
            commands_json TEXT NOT NULL,
            next_command_index INTEGER NOT NULL DEFAULT 0,
            active_command_index INTEGER NOT NULL DEFAULT -1,
            expires_at TEXT NOT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");

        $this->db->exec("CREATE TABLE IF NOT EXISTS cpe_parameters (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_id INTEGER NOT NULL,
            parameter_name TEXT NOT NULL,
            parameter_value TEXT,
            parameter_type TEXT,
            writable INTEGER DEFAULT 0,
            is_object INTEGER DEFAULT 0,
            notification INTEGER,
            access_list TEXT,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(device_id, parameter_name)
        )");
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_cpe_parameters_device_name ON cpe_parameters(device_id, parameter_name)");

        $this->db->exec("CREATE TABLE IF NOT EXISTS cpe_rpc_methods (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            device_id INTEGER NOT NULL,
            method_name TEXT NOT NULL,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(device_id, method_name)
        )");
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_cpe_rpc_methods_device ON cpe_rpc_methods(device_id)");

        $this->db->exec("CREATE TABLE IF NOT EXISTS task_executions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            task_id INTEGER NOT NULL,
            device_id INTEGER NOT NULL,
            execution_status TEXT NOT NULL DEFAULT 'pending',
            result_message TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(task_id, device_id)
        )");
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_task_executions_status ON task_executions(task_id, execution_status)");

        $this->db->exec("CREATE TABLE IF NOT EXISTS admin_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT UNIQUE NOT NULL,
            password TEXT NOT NULL,
            role TEXT DEFAULT 'operator',
            status INTEGER DEFAULT 1,
            last_login_time TEXT,
            last_login_ip TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        $adminCount = (int)$this->db->query("SELECT COUNT(*) FROM admin_users WHERE username = 'admin'")->fetchColumn();
        if ($adminCount === 0) {
            $this->db->prepare("INSERT INTO admin_users (username, password, role, status) VALUES (?, ?, 'admin', 1)")
                ->execute(['admin', password_hash('admin123', PASSWORD_DEFAULT)]);
        }

        $this->ensureSqliteColumn('task_queue', 'task_name', "TEXT NOT NULL DEFAULT ''");
        $this->ensureSqliteColumn('task_queue', 'device_ids', "TEXT NOT NULL DEFAULT '[]'");
        $this->ensureSqliteColumn('task_queue', 'task_status', "TEXT DEFAULT 'pending'");
        $this->ensureSqliteColumn('task_queue', 'success_count', "INTEGER DEFAULT 0");
        $this->ensureSqliteColumn('task_queue', 'fail_count', "INTEGER DEFAULT 0");
        $this->ensureSqliteColumn('cpe_logs', 'content', "TEXT");
        $this->ensureSqliteColumn('admin_users', 'role', "TEXT DEFAULT 'operator'");
        $this->ensureSqliteColumn('admin_users', 'status', "INTEGER DEFAULT 1");
        $this->ensureSqliteColumn('admin_users', 'last_login_time', "TEXT");
        $this->ensureSqliteColumn('admin_users', 'last_login_ip', "TEXT");
        $this->ensureSqliteColumn('isp_parameter_templates', 'connection_request_username', "TEXT DEFAULT 'RMS'");
        $this->ensureSqliteColumn('isp_parameter_templates', 'connection_request_password', "TEXT DEFAULT 'RMS'");
        $this->ensureSqliteColumn('cpe_devices', 'registered', "INTEGER DEFAULT 0");
    }

    /**
     * Tables needed by the ACS runtime on both supported database engines.
     * SQLite is initialized above; MySQL deployments may originate from older
     * SQL files, so only additive and compatible migrations are applied here.
     */
    private function initRuntimeTables() {
        if (!$this->db || $this->isSqlite) {
            return;
        }

        $this->db->exec("CREATE TABLE IF NOT EXISTS acs_sessions (
            session_key VARCHAR(128) NOT NULL,
            serial_number VARCHAR(64) NOT NULL,
            cwmp_namespace VARCHAR(128) NOT NULL,
            commands_json LONGTEXT NOT NULL,
            next_command_index INT NOT NULL DEFAULT 0,
            active_command_index INT NOT NULL DEFAULT -1,
            expires_at DATETIME NOT NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (session_key),
            KEY idx_acs_sessions_expiry (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->exec("CREATE TABLE IF NOT EXISTS cpe_parameters (
            id INT NOT NULL AUTO_INCREMENT,
            device_id INT NOT NULL,
            parameter_name VARCHAR(512) NOT NULL,
            parameter_value LONGTEXT DEFAULT NULL,
            parameter_type VARCHAR(64) DEFAULT NULL,
            writable TINYINT(1) NOT NULL DEFAULT 0,
            is_object TINYINT(1) NOT NULL DEFAULT 0,
            notification TINYINT DEFAULT NULL,
            access_list TEXT DEFAULT NULL,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_cpe_parameter (device_id, parameter_name),
            KEY idx_cpe_parameters_device_name (device_id, parameter_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->exec("CREATE TABLE IF NOT EXISTS cpe_rpc_methods (
            id INT NOT NULL AUTO_INCREMENT,
            device_id INT NOT NULL,
            method_name VARCHAR(128) NOT NULL,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_cpe_rpc_method (device_id, method_name),
            KEY idx_cpe_rpc_methods_device (device_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->exec("CREATE TABLE IF NOT EXISTS task_executions (
            id INT NOT NULL AUTO_INCREMENT,
            task_id INT NOT NULL,
            device_id INT NOT NULL,
            execution_status VARCHAR(16) NOT NULL DEFAULT 'pending',
            result_message VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_task_device (task_id, device_id),
            KEY idx_task_execution_status (task_id, execution_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        try {
            $this->db->exec("ALTER TABLE cpe_devices ADD COLUMN status TINYINT(1) NOT NULL DEFAULT 0");
        } catch (PDOException $e) {
            // Column already exists on current installations.
        }
        try {
            $this->db->exec("ALTER TABLE task_queue MODIFY task_type VARCHAR(32) NOT NULL");
        } catch (PDOException $e) {
            // A missing legacy table is handled by the documented schema file.
        }
    }

    private function ensureSqliteColumn($tableName, $columnName, $columnDefinition) {
        if (!$this->isSqlite || !$this->db) {
            return;
        }

        $stmt = $this->db->query("PRAGMA table_info($tableName)");
        $exists = false;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $column) {
            if (($column['name'] ?? '') === $columnName) {
                $exists = true;
                break;
            }
        }

        if (!$exists) {
            $this->db->exec("ALTER TABLE $tableName ADD COLUMN $columnName $columnDefinition");
        }
    }

    public function writeLog($type, $content, $serialNumber = 'unknown') {
        $logFile = E('MOEFRAME_STORAGE') . '/xritms/cpe_' . date('Ymd') . '.log';
        $logEntry = date('Y-m-d H:i:s') . ' [' . $type . '] ' . $serialNumber . ': ' . $content . "\n";
        @file_put_contents($logFile, $logEntry, FILE_APPEND);

        if ($this->db) {
            try {
                $stmt = $this->db->prepare("INSERT INTO cpe_logs (serial_number, log_type, content) VALUES (?, ?, ?)");
                $stmt->execute([$serialNumber, $type, $content]);
            } catch (PDOException $e) {
            }
        }
    }

    public function getDb() {
        return $this->db;
    }

    public function isSqlite() {
        return $this->isSqlite;
    }

    public function isDebug() {
        return $this->debug;
    }
    
    public function formatTimeToGMT8($timeStr) {
        if (empty($timeStr)) {
            return $timeStr;
        }

        try {
            $utcTimezone = new DateTimeZone('UTC');
            $shanghaiTimezone = new DateTimeZone('Asia/Shanghai');
            $datetime = new DateTime($timeStr, $utcTimezone);
            $datetime->setTimezone($shanghaiTimezone);
            return $datetime->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return $timeStr;
        }
    }
}