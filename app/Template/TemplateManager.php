<?php
class TemplateManager {
    private $database;
    
    public function __construct($database) {
        $this->database = $database;
    }
    
    public function getTemplates() {
        $db = $this->database->getDb();
        if (!$db) {
            return [];
        }
        
        $stmt = $db->query("SELECT * FROM isp_parameter_templates ORDER BY isp, manufacturer");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getTemplateDetail($id) {
        $db = $this->database->getDb();
        if (!$db) {
            return null;
        }
        
        $id = intval($id);
        if ($id <= 0) {
            return null;
        }
        
        $stmt = $db->prepare("SELECT * FROM isp_parameter_templates WHERE id = ?");
        $stmt->execute([$id]);
        $template = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($template && !empty($template['register_nodes'])) {
            $template['register_nodes_array'] = json_decode($template['register_nodes'], true);
        }
        
        return $template;
    }
    
    public function saveTemplate($data) {
        $db = $this->database->getDb();
        if (!$db) {
            return ['code' => 500, 'msg' => '数据库未连接'];
        }
        
        $id = intval($data['id'] ?? 0);
        $templateName = trim($data['template_name'] ?? '');
        $isp = trim($data['isp'] ?? '');
        $dataModel = trim($data['data_model'] ?? 'ALL');
        $manufacturer = trim($data['manufacturer'] ?? '*');
        $productClass = trim($data['product_class'] ?? '*');
        $isDefault = !empty($data['is_default']) && $data['is_default'] !== '0' ? 1 : 0;
        $registerNodesJson = trim($data['register_nodes'] ?? '{}');
        $superPasswordNode = trim($data['super_password_node'] ?? '');
        $crUsername = trim($data['connection_request_username'] ?? 'RMS');
        $crPassword = trim($data['connection_request_password'] ?? 'RMS');
        $description = trim($data['description'] ?? '');
        
        if (empty($templateName) || empty($isp)) {
            return ['code' => 400, 'msg' => '模板名称和制造商不能为空'];
        }
        
        $registerNodes = json_decode($registerNodesJson, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['code' => 400, 'msg' => '注册点JSON格式错误'];
        }
        
        if ($isDefault) {
            $stmt = $db->prepare("UPDATE isp_parameter_templates SET is_default = 0 WHERE isp = ?");
            $stmt->execute([$isp]);
        }
        
        if ($id > 0) {
            $sql = "UPDATE isp_parameter_templates SET 
                    template_name = ?, isp = ?, data_model = ?, manufacturer = ?, 
                    product_class = ?, is_default = ?, register_nodes = ?, 
                    super_password_node = ?, connection_request_username = ?, 
                    connection_request_password = ?, description = ? 
                    WHERE id = ?";
            $stmt = $db->prepare($sql);
            $result = $stmt->execute([$templateName, $isp, $dataModel, $manufacturer, 
                $productClass, $isDefault, $registerNodesJson, $superPasswordNode, 
                $crUsername, $crPassword, $description, $id]);
        } else {
            $sql = "INSERT INTO isp_parameter_templates 
                    (template_name, isp, data_model, manufacturer, product_class, 
                    is_default, register_nodes, super_password_node, 
                    connection_request_username, connection_request_password, description) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $db->prepare($sql);
            $result = $stmt->execute([$templateName, $isp, $dataModel, $manufacturer, 
                $productClass, $isDefault, $registerNodesJson, $superPasswordNode, 
                $crUsername, $crPassword, $description]);
        }
        
        if ($result) {
            return ['code' => 0, 'msg' => '保存成功'];
        }
        return ['code' => 500, 'msg' => '保存失败'];
    }
    
    public function deleteTemplate($id) {
        $db = $this->database->getDb();
        if (!$db) {
            return ['code' => 500, 'msg' => '数据库未连接'];
        }
        
        $id = intval($id);
        if ($id <= 0) {
            return ['code' => 400, 'msg' => '无效的模板ID'];
        }
        
        $stmt = $db->prepare("DELETE FROM isp_parameter_templates WHERE id = ?");
        $result = $stmt->execute([$id]);
        
        if ($result) {
            return ['code' => 0, 'msg' => '删除成功'];
        }
        return ['code' => 500, 'msg' => '删除失败'];
    }
}