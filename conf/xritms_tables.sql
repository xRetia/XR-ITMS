-- 创建数据库
CREATE DATABASE IF NOT EXISTS `xr_itms` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE `xr_itms`;

-- 设备信息表（cpe_devices）
CREATE TABLE IF NOT EXISTS `cpe_devices` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `serial_number` varchar(64) NOT NULL COMMENT '设备序列号SN',
  `manufacturer` varchar(32) DEFAULT NULL COMMENT '制造商（华为/中兴/烽火/友华）',
  `product_class` varchar(64) DEFAULT NULL COMMENT '产品型号',
  `oui` varchar(8) DEFAULT NULL COMMENT 'OUI组织唯一标识符',
  `isp_type` enum('CTC','CU','CMCC') DEFAULT NULL COMMENT '运营商类型',
  `data_model` enum('TR098','TR181') DEFAULT 'TR098' COMMENT '数据模型',
  `software_version` varchar(64) DEFAULT NULL COMMENT '软件固件版本',
  `hardware_version` varchar(64) DEFAULT NULL COMMENT '硬件版本',
  `last_inform_time` datetime DEFAULT NULL COMMENT '最后一次Inform上报时间',
  `ip_address` varchar(45) DEFAULT NULL COMMENT '设备WAN口IP',
  `registered` tinyint(1) DEFAULT '0' COMMENT '是否已注册成功',
  `status` tinyint(1) DEFAULT '0' COMMENT '最近一次 Inform 在线状态',
  `connection_request_url` varchar(255) DEFAULT NULL COMMENT 'Connection Request URL',
  `connection_request_username` varchar(64) DEFAULT NULL COMMENT 'CR认证用户名',
  `connection_request_password` varchar(64) DEFAULT NULL COMMENT 'CR认证密码',
  `admin_password` varchar(128) DEFAULT NULL COMMENT '当前设置的超级管理员密码',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `serial_number` (`serial_number`),
  KEY `isp_type` (`isp_type`),
  KEY `status` (`status`),
  KEY `manufacturer` (`manufacturer`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='光猫设备信息表';

-- 参数模板表（isp_parameter_templates）
CREATE TABLE IF NOT EXISTS `isp_parameter_templates` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `template_name` varchar(64) NOT NULL COMMENT '模板名称',
  `isp` varchar(10) NOT NULL COMMENT '运营商 CTC/CU/CMCC',
  `data_model` enum('TR098','TR181','ALL') DEFAULT 'ALL' COMMENT '数据模型',
  `manufacturer` varchar(32) DEFAULT '*' COMMENT '制造商，*表示通用',
  `product_class` varchar(64) DEFAULT '*' COMMENT '产品型号，*表示通用',
  `is_default` tinyint(1) DEFAULT '0' COMMENT '是否为该运营商默认模板',
  `register_nodes` text NOT NULL COMMENT '注册成功节点JSON，键为节点路径，值为成功值',
  `super_password_node` varchar(255) DEFAULT NULL COMMENT '超级密码节点路径',
  `connection_request_username` varchar(64) DEFAULT 'RMS' COMMENT 'ConnectionRequest认证用户名',
  `connection_request_password` varchar(64) DEFAULT 'RMS' COMMENT 'ConnectionRequest认证密码',
  `description` varchar(255) DEFAULT NULL COMMENT '模板描述',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `isp` (`isp`),
  KEY `manufacturer` (`manufacturer`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='运营商参数模板表';

-- 插入默认模板示例
INSERT INTO `isp_parameter_templates` (`template_name`, `isp`, `data_model`, `manufacturer`, `is_default`, `register_nodes`, `super_password_node`, `connection_request_username`, `connection_request_password`, `description`) VALUES
-- TR098 模板
('电信TR098模板', 'CTC', 'TR098', '*', 1, '{"InternetGatewayDevice.X_CT-COM_ITMS.Status":"0","InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult":"1","InternetGatewayDevice.X_CT-COM_UserInfo.Status":"0","InternetGatewayDevice.X_CT-COM_UserInfo.Result":"1"}', 'InternetGatewayDevice.DeviceInfo.X_CT-COM_TeleComAccount.Password', 'RMS', 'RMS', '电信TR098通用注册模板'),
('电信TR098华为模板', 'CTC', 'TR098', 'Huawei', 0, '{"InternetGatewayDevice.X_CT-COM_ITMS.Status":"0","InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult":"1","InternetGatewayDevice.X_HW_UserInfo.Status":"0","InternetGatewayDevice.X_HW_UserInfo.Result":"1"}', 'InternetGatewayDevice.X_HW_DeviceInfo.SuperPassword', 'RMS', 'RMS', '华为电信TR098专属模板'),
('联通TR098模板', 'CU', 'TR098', '*', 1, '{"InternetGatewayDevice.X_CU-COM_UserInfo.Status":"1","InternetGatewayDevice.X_CU-COM_UserInfo.Result":"1","InternetGatewayDevice.X_CU-COM_RegisterStatus":"1"}', 'InternetGatewayDevice.DeviceInfo.X_CU-COM_SuperUser.Password', 'RMS', 'RMS', '联通TR098通用注册模板'),
('移动TR098模板', 'CMCC', 'TR098', '*', 1, '{"InternetGatewayDevice.X_CMCC_Manager.ITMS_Register":"1","InternetGatewayDevice.X_CMCC_UserInfo.RegisterResult":"1","InternetGatewayDevice.X_CMCC_RegisterStatus":"1"}', 'InternetGatewayDevice.DeviceInfo.X_CMCC_SuperUser.Password', 'RMS', 'RMS', '移动TR098通用注册模板'),
-- TR181 模板
('电信TR181模板', 'CTC', 'TR181', '*', 1, '{"Device.X_CT-COM_ITMS.Status":"0","Device.X_CT-COM_ITMS.RegisterResult":"1"}', 'Device.DeviceInfo.X_CT-COM_TeleComAccount.Password', 'RMS', 'RMS', '电信TR181通用注册模板'),
('电信TR181华为模板', 'CTC', 'TR181', 'Huawei', 0, '{"Device.X_CT-COM_ITMS.Status":"0","Device.X_CT-COM_ITMS.RegisterResult":"1","Device.X_HW_UserInfo.Status":"0","Device.X_HW_UserInfo.Result":"1"}', 'Device.X_HW_DeviceInfo.SuperPassword', 'RMS', 'RMS', '华为电信TR181专属模板'),
('联通TR181模板', 'CU', 'TR181', '*', 1, '{"Device.X_CU-COM_UserInfo.Status":"1","Device.X_CU-COM_UserInfo.Result":"1"}', 'Device.DeviceInfo.X_CU-COM_SuperUser.Password', 'RMS', 'RMS', '联通TR181通用注册模板'),
('移动TR181模板', 'CMCC', 'TR181', '*', 1, '{"Device.X_CMCC_Manager.ITMS_RegisterStatus":"1","Device.X_CMCC_UserInfo.Result":"1"}', 'Device.DeviceInfo.X_CMCC_SuperUser.Password', 'RMS', 'RMS', '移动TR181通用注册模板'),
('电信TR098中兴模板', 'CTC', 'TR098', 'ZTE', 0, '{"InternetGatewayDevice.X_CT-COM_ITMS.Status":"0","InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult":"1","InternetGatewayDevice.X_CT-COM_PDTCTUSERINFO.Status":"0","InternetGatewayDevice.X_CT-COM_PDTCTUSERINFO.Result":"1"}', 'InternetGatewayDevice.X_ZTE_UserAccount.SuperAdminPassword', 'RMS', 'RMS', '中兴电信TR098模板'),
('电信TR098烽火模板', 'CTC', 'TR098', 'FiberHome', 0, '{"InternetGatewayDevice.X_CT-COM_ITMS.Status":"0","InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult":"1"}', NULL, 'RMS', 'RMS', '烽火设备按上报节点安全下发通用电信注册参数'),
('电信TR098友华模板', 'CTC', 'TR098', 'YouHua', 0, '{"InternetGatewayDevice.X_CT-COM_ITMS.Status":"0","InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult":"1"}', NULL, 'RMS', 'RMS', '友华设备按上报节点安全下发通用电信注册参数');

-- RPC 参数树缓存表：保存 Inform 和参数 RPC 返回的叶节点、类型、可写标志与通知属性
CREATE TABLE IF NOT EXISTS `cpe_parameters` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `device_id` int(11) NOT NULL,
  `parameter_name` varchar(512) NOT NULL,
  `parameter_value` longtext DEFAULT NULL,
  `parameter_type` varchar(64) DEFAULT NULL,
  `writable` tinyint(1) NOT NULL DEFAULT '0',
  `is_object` tinyint(1) NOT NULL DEFAULT '0',
  `notification` tinyint(4) DEFAULT NULL,
  `access_list` text DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cpe_parameter` (`device_id`,`parameter_name`),
  KEY `idx_cpe_parameters_device_name` (`device_id`,`parameter_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='CPE RPC参数树缓存';

-- CPE 支持的 CWMP RPC 方法缓存：由 GetRPCMethodsResponse 回写
CREATE TABLE IF NOT EXISTS `cpe_rpc_methods` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `device_id` int(11) NOT NULL,
  `method_name` varchar(128) NOT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cpe_rpc_method` (`device_id`,`method_name`),
  KEY `idx_cpe_rpc_methods_device` (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='CPE支持的CWMP RPC方法缓存';

-- 批量任务表（task_queue）
CREATE TABLE IF NOT EXISTS `task_queue` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `task_name` varchar(64) NOT NULL COMMENT '任务名称',
  `task_type` varchar(32) NOT NULL COMMENT '任务类型：get_rpc_methods/reboot/factory_reset/set_password/set_params/get_params/get_parameter_names/get_parameter_attributes/set_parameter_attributes/add_object/delete_object/schedule_inform/firmware_upgrade/upload/push_template',
  `device_ids` text NOT NULL COMMENT '目标设备ID列表JSON',
  `task_params` text COMMENT '任务参数JSON（如新密码、配置参数）',
  `task_status` enum('pending','processing','done','failed') DEFAULT 'pending' COMMENT '任务状态',
  `success_count` int(11) DEFAULT '0' COMMENT '执行成功设备数',
  `fail_count` int(11) DEFAULT '0' COMMENT '执行失败设备数',
  `created_user` int(11) DEFAULT NULL COMMENT '创建人ID',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `task_status` (`task_status`),
  KEY `task_type` (`task_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='批量任务队列表';

-- CWMP 会话表：保存 Inform 后等待空请求的 ACS 命令队列
CREATE TABLE IF NOT EXISTS `acs_sessions` (
  `session_key` varchar(128) NOT NULL,
  `serial_number` varchar(64) NOT NULL,
  `cwmp_namespace` varchar(128) NOT NULL,
  `commands_json` longtext NOT NULL,
  `next_command_index` int(11) NOT NULL DEFAULT '0',
  `active_command_index` int(11) NOT NULL DEFAULT '-1',
  `expires_at` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`session_key`),
  KEY `idx_acs_sessions_expiry` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='CWMP ACS会话状态';

-- 任务逐设备执行表：ConnectionRequest 只代表触发成功，CWMP 响应才代表任务成功
CREATE TABLE IF NOT EXISTS `task_executions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `task_id` int(11) NOT NULL,
  `device_id` int(11) NOT NULL,
  `execution_status` varchar(16) NOT NULL DEFAULT 'pending',
  `result_message` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_task_device` (`task_id`,`device_id`),
  KEY `idx_task_execution_status` (`task_id`,`execution_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='CWMP任务设备执行状态';

-- 设备交互日志表（cpe_logs）
CREATE TABLE IF NOT EXISTS `cpe_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `device_id` int(11) DEFAULT NULL COMMENT '设备ID',
  `serial_number` varchar(64) DEFAULT NULL COMMENT '设备序列号',
  `log_type` varchar(32) NOT NULL COMMENT '日志类型 inform/request/response/error',
  `content` longtext NOT NULL COMMENT '日志内容',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `device_id` (`device_id`),
  KEY `serial_number` (`serial_number`),
  KEY `log_type` (`log_type`),
  KEY `created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='设备交互日志表';

-- 管理员用户表（admin_users）
CREATE TABLE IF NOT EXISTS `admin_users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(32) NOT NULL COMMENT '登录用户名',
  `password` varchar(255) NOT NULL COMMENT '密码（password_hash加密）',
  `realname` varchar(32) DEFAULT NULL COMMENT '真实姓名',
  `role` enum('admin','operator','viewer') DEFAULT 'operator' COMMENT '角色',
  `status` tinyint(1) DEFAULT '1' COMMENT '0禁用 1启用',
  `last_login_time` datetime DEFAULT NULL COMMENT '最后登录时间',
  `last_login_ip` varchar(45) DEFAULT NULL COMMENT '最后登录IP',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='管理员用户表';

-- 插入默认管理员账号 账号：admin 密码：admin123
INSERT INTO `admin_users` (`username`, `password`, `realname`, `role`) VALUES
('admin', '$2y$10$3UWBAYPPZ4V1iaPaShhywuBfVNEvWEfObm4EhcmnCnkzrc7DEFWAO', '系统管理员', 'admin');
