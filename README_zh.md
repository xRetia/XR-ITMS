# XR-ITMS

```
 ██████╗ ██╗  ██╗██╗   ██╗██████╗ ████████╗ ██████╗ 
██╔═══██╗██║  ██║╚██╗ ██╔╝██╔══██╗╚══██╔══╝██╔═══██╗
██║   ██║███████║ ╚████╔╝ ██████╔╝   ██║   ██║   ██║
██║   ██║██╔══██║  ╚██╔╝  ██╔══██╗   ██║   ██║   ██║
╚██████╔╝██║  ██║   ██║   ██████╔╝   ██║   ╚██████╔╝
 ╚═════╝ ╚═╝  ╚═╝   ╚═╝   ╚═════╝    ╚═╝    ╚═════╝ 
```
![PHP](https://img.shields.io/badge/PHP-^8.0-blue.svg) ![License](https://img.shields.io/badge/License-MIT-green.svg)

[English Version](README.md)

一个轻量级、开源的 TR-069 ACS 服务器，用于管理电信、联通、移动等多运营商光猫。专为中小型宽带运维场景设计，可替代运营商 ITMS/RMS 平台。

## 目录

- [简介](#简介)
- [特性](#特性)
- [要求](#要求)
- [安装](#安装)
- [配置](#配置)
- [使用](#使用)
- [核心概念](#核心概念)
- [支持设备](#支持设备)
- [参数模板](#参数模板)
- [Nginx配置](#nginx配置)
- [API接口](#api接口)

## 简介

XR-ITMS (XREITA's TR-069 ITMS Server) 是一个基于 TR-069 协议的轻量级 ACS（自动配置服务器）。它使运营商无需依赖运营商提供的 ITMS/RMS 平台，即可管理来自中国电信（CTC）、中国联通（CU）和中国移动（CMCC）的光猫设备。

## 特性

- **标准 TR-069 会话**：遵循 Inform → InformResponse → CPE 空 POST → ACS RPC 的单 SOAP Envelope 流程，支持 CWMP 1.0–1.2 命名空间
- **认证兼容**：ACS 入站支持 HTTP Basic 与 Digest；ConnectionRequest 使用标准的已认证 HTTP GET
- **多运营商支持**：内置电信、联通、移动参数模板
- **多厂商支持**：规范化识别华为、中兴、烽火、友华等常见上报名称，并兼容其 TR-098/TR-181 数据模型
- **双数据模型**：支持 TR-098 (InternetGatewayDevice.) 和 TR-181 (Device.) 两种模型
- **运营商注册完成**：按 CTC、CU、CMCC 模板下发设备实际 Inform 中出现的注册完成节点，并仅在 CPE 成功响应后标记本地已注册
- **超级密码下发**：按运营商默认密码及厂商候选节点下发；只有设备明确上报的私有密码节点才会写入
- **RPC 参数树**：缓存 Inform/参数 RPC 返回值；支持树枚举、参数读取、可写节点编辑下发及通知属性读取/设置
- **批量操作**：支持 RPC 能力发现、重启、恢复出厂、参数读取/下发、密码重置、模板下发、对象实例创建/删除、计划上报、固件下载及配置/日志回传；逐设备记录触发与 CWMP 完成状态
- **能力与实例管理**：缓存每台 CPE 的 `GetRPCMethods` 返回值；支持 `AddObject`、`DeleteObject`、`ScheduleInform` 与 `Upload`，并在 CPE 响应后保存实例号和任务结果
- **可靠任务交付**：ConnectionRequest 不可达时任务保持等待状态，设备下一次 Periodic Inform 仍可执行；Download/Upload 可跨后续 TransferComplete Inform 会话完成
- **Web 管理后台**：基于 Bootstrap 的设备管理界面，含可筛选、可编辑的 RPC 参数树

## 要求

- PHP 8.0 或更高版本
- 必需扩展：curl, dom, json, mbstring, pdo, openssl
- 数据库：SQLite（默认）或 MySQL 5.7+
- Web 服务器：Nginx 1.18+ 或 Apache 2.4+

## 安装

1. 克隆仓库：

```bash
git clone https://github.com/xreita/xr-itms.git
cd xr-itms
```

2. 配置环境变量（可选）：

在项目根目录创建或编辑 `env.json` 文件：

```json
{
    "ACS_URL": "http://your-server:7547",
    "UPLOAD_PATH": "E('XRITMS_STORAGE')/uploads"
}
```

3. 安装依赖（可选）：

```bash
composer install
```

4. 初始化数据库：

系统首次运行时会自动创建 SQLite 数据库文件。对于 MySQL，请运行 SQL 脚本：

```bash
mysql -u root -p xr_itms < conf/xritms_tables.sql
```

## 配置

### 数据库配置

编辑 `conf/database.php`：

**SQLite（默认）：**

```php
return [
    'driver' => 'sqlite',
    'database' => '../storage/xritms/xr_itms.db',
    'prefix' => '',
    'debug' => false
];
```

**MySQL：**

```php
return [
    'driver' => 'mysql',
    'host' => 'localhost',
    'port' => 3306,
    'database' => 'xr_itms',
    'username' => 'root',
    'password' => 'your_password',
    'charset' => 'utf8mb4',
    'prefix' => '',
    'debug' => false
];
```

### 默认管理员账号

- 用户名：`admin`
- 密码：`admin123`

**首次登录后请立即修改密码！**

## 使用

### 启动服务

使用 PHP 内置服务器：

```bash
php maidchan run -p 7547
```

使用 Nginx，请参考 Nginx 配置章节。

### 访问管理后台

- 管理面板：`http://your-server:7547/admin`
- TR-069 端点：`http://your-server:7547/ACS`（兼容 `/acs` 与 `/ACS-server/ACS`）

### 设备管理

1. 登录管理面板
2. 进入设备管理页面
3. 查看已连接设备及其状态
4. 执行操作：重启、重置密码、配置参数

## 测试

在具备 PHP CLI 和 curl 的环境中，可运行以下测试：

```bash
php tests/acs_regression.php
./tests/acs_http_smoke.sh
# 在 Nginx/PHP-FPM 部署的临时端点上验证同一 TCP 连接
php tests/acs_keepalive_client.php <host> <port>
```

回归套件覆盖华为、中兴、烽火、友华的厂商归一化、CTC/CU/CMCC 注册完成状态、超级密码候选节点、TR-098/TR-181 会话、RPC 树枚举/读取/下发/属性、RPC 能力发现、对象创建/删除、计划 Inform、任务状态及 Download/Upload 的跨会话 `TransferComplete`。HTTP 冒烟测试覆盖路由、Basic/Digest 认证及排队命令下发；keep-alive 客户端验证单个 TCP 连接内的 Inform、空 POST、RPC 响应及 HTTP 204 收尾。

## 核心概念

### TR-069 协议

TR-069（CPE WAN 管理协议）是一种用于远程管理 CPE（客户 premises 设备）的技术规范，如光猫、路由器和网关。

### 数据模型

- **TR-098**：老款 GPON 光猫，根节点：`InternetGatewayDevice.`
- **TR-181**：新款 10G EPON/XG-PON 光猫，根节点：`Device.`

### 运营商私有参数

| 运营商 | 前缀 | 说明 |
|--------|------|------|
| 电信（CTC） | X_CT-COM | 电信私有参数 |
| 联通（CU） | X_CU-COM | 联通私有参数 |
| 移动（CMCC） | X_CMCC | 移动私有参数 |

### 厂商私有参数

| 厂商 | 前缀 | 示例 |
|------|------|------|
| 华为 | X_HW_ | X_HW_UserInfo |
| 中兴 | X_ZTE_ | X_ZTE_UserAccount |
| 烽火 | X_FH_ | X_FH_CU_Admin |
| CIOT | - | X_CMCC_UserInfo |

## 支持设备

XR-ITMS 对以下型号系列提供参数映射与协议兼容目标。当前自动化回归使用代表性 Inform/CWMP 报文验证厂商识别和 TR-098/TR-181 互操作；生产部署前仍应对目标固件版本进行实体设备联调：

### 中国电信（CTC）

- 华为 HG8245、HG8245H、HG8245F
- 中兴 F660、F460、F680
- 烽火 HG220、HG220G
- 天邑 E8-C

### 中国联通（CU）

- 华为 HG8346、HG8347
- 中兴 F660、F677
- 烽火 HG220
- 贝尔 GPON

### 中国移动（CMCC）

- 华为 HG8121、HG8125
- 中兴 G-120、G-120W
- CIOT GM228-S
- 天邑 TYT-1600D

## 参数模板

系统内置自动注册参数模板：

### 电信注册节点（TR-098）

```php
'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
'InternetGatewayDevice.X_CT-COM_UserInfo.Status' => '0',
'InternetGatewayDevice.X_CT-COM_UserInfo.Result' => '1'
```

### 电信注册节点（TR-181）

```php
'Device.X_CT-COM_ITMS.Status' => '0',
'Device.X_CT-COM_ITMS.RegisterResult' => '1'
```

参数模板可通过管理面板管理或直接编辑数据库。

## Nginx 配置

```nginx
server {
    listen 80;
    listen 443 ssl http2;
    server_name itms.example.com;
    root /path/to/xr-itms/public;
    index index.php;

    ssl_certificate /etc/nginx/ssl/itms.example.com.crt;
    ssl_certificate_key /etc/nginx/ssl/itms.example.com.key;
    ssl_protocols TLSv1.2 TLSv1.3;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.1-fpm.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_read_timeout 600;
        fastcgi_send_timeout 600;
        client_body_timeout 600;
        client_max_body_size 10m;
    }

    location /admin {
        try_files $uri $uri/ /admin/index.php?$query_string;
        allow 192.168.0.0/16;
        deny all;
    }

    location ~ /(config|logs|src|scripts)/ {
        deny all;
        return 403;
    }
}
```

## API 接口

| 接口 | 方法 | 说明 |
|------|------|------|
| `/index.php` | POST | TR-069 ACS 端点 |
| `/admin` | GET | 管理后台 |
| `/api/devices` | GET | 设备列表 |
| `/api/device/:id` | GET | 设备详情 |
| `/api/task/create` | POST | 创建批量任务 |

## 开发者

- **开发者**：XREITA
- **网站**：[https://xreita.com](https://xreita.com)
- **GitHub**：[github.com/xreita](https://github.com/xreita)

---

**免责声明**：本软件仅用于合法的宽带运维场景。管理设备时请遵守当地法律法规。
