<?php
$dbPath = "D:/Library/Desktop/xritms/moe-frame/storage/xritms/xr_itms.db";

if (!file_exists($dbPath)) {
    echo "Database file not found!\n";
    exit;
}

try {
    $pdo = new PDO("sqlite:" . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    echo "Connected to database successfully!\n\n";
    
    // Check tables
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    echo "Tables in database:\n";
    foreach ($tables as $table) {
        echo "- $table\n";
    }
    
    // Check cpe_devices table
    if (in_array('cpe_devices', $tables)) {
        $count = $pdo->query("SELECT COUNT(*) FROM cpe_devices")->fetchColumn();
        echo "\nCPE devices count: $count\n";
        
        // Test the stats query
        $stmt = $pdo->query("SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) as online,
            SUM(CASE WHEN status = 2 THEN 1 ELSE 0 END) as registered
            FROM cpe_devices");
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        echo "Stats result:\n";
        print_r($result);
    } else {
        echo "\ncpe_devices table not found!\n";
    }
    
} catch (PDOException $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
