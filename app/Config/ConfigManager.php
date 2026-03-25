<?php
class ConfigManager {
    public function getSettings() {
        $settingsFile = E('MOEFRAME_STORAGE') . '/xritms/settings.json';
        if (file_exists($settingsFile)) {
            return json_decode(file_get_contents($settingsFile), true) ?: [];
        }
        return [
            'acs_url' => '',
            'acs_username' => 'admin',
            'acs_password' => 'admin',
            'connection_request_username' => 'admin',
            'connection_request_password' => 'admin',
            'default_password_ctc' => 'nE7jA%5m',
            'default_password_cu' => 'CUAdmin',
            'default_password_cmcc' => 'aDm8H%MdA',
            'auto_register' => '1',
            'prevent_redirect' => '1',
            'offline_timeout' => 600
        ];
    }
    
    public function saveSettings($data) {
        $settingsFile = E('MOEFRAME_STORAGE') . '/xritms/settings.json';
        
        $settings = [
            'acs_url' => trim($data['acs_url'] ?? ''),
            'acs_username' => trim($data['acs_username'] ?? 'admin'),
            'acs_password' => trim($data['acs_password'] ?? ''),
            'connection_request_username' => trim($data['connection_request_username'] ?? 'admin'),
            'connection_request_password' => trim($data['connection_request_password'] ?? ''),
            'default_password_ctc' => trim($data['default_password_ctc'] ?? 'nE7jA%5m'),
            'default_password_cu' => trim($data['default_password_cu'] ?? 'CUAdmin'),
            'default_password_cmcc' => trim($data['default_password_cmcc'] ?? 'aDm8H%MdA'),
            'auto_register' => !empty($data['auto_register']) && $data['auto_register'] !== '0' ? '1' : '0',
            'prevent_redirect' => !empty($data['prevent_redirect']) && $data['prevent_redirect'] !== '0' ? '1' : '0',
            'offline_timeout' => isset($data['offline_timeout']) ? max(60, intval($data['offline_timeout'])) : 600
        ];
        
        $dir = dirname($settingsFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        
        if (file_put_contents($settingsFile, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))) {
            return ['code' => 0, 'msg' => '设置保存成功'];
        }
        return ['code' => 500, 'msg' => '设置保存失败'];
    }
}