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

[中文版本 (Chinese Version)](README_zh.md)

A lightweight, open-source TR-069 ACS server for managing optical modems from multiple carriers (CTC, CU, CMCC). Designed to replace carrier ITMS/RMS platforms for small to medium broadband operations.

## Table of Contents

- [Introduction](#introduction)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Usage](#usage)
- [Core Concepts](#core-concepts)
- [Supported Devices](#supported-devices)
- [Parameter Templates](#parameter-templates)
- [Nginx Configuration](#nginx-configuration)
- [API Endpoints](#api-endpoints)

## Introduction

XR-ITMS (XREITA's TR-069 ITMS Server) is a lightweight ACS (Auto Configuration Server) based on the TR-069 protocol. It enables operators to manage optical modems from China Telecom (CTC), China Unicom (CU), and China Mobile (CMCC) without relying on carrier-provided ITMS/RMS platforms.

## Features

- **Standards-Compliant TR-069 Session**: Uses the Inform → InformResponse → empty CPE POST → ACS RPC single-SOAP-envelope sequence and supports CWMP 1.0–1.2 namespaces
- **Authentication Compatibility**: ACS ingress supports HTTP Basic and Digest; ConnectionRequest uses authenticated HTTP GET
- **Multi-Carrier Support**: Built-in parameter templates for CTC, CU, and CMCC
- **Multi-Vendor Support**: Normalizes common Huawei, ZTE, FiberHome, and YouHua identity strings across TR-098/TR-181 models
- **Dual Data Model**: Supports both TR-098 (InternetGatewayDevice.) and TR-181 (Device.) models
- **Carrier Registration Completion**: Sends the reported CTC, CU, or CMCC registration-complete leaves and marks local registration only after a successful CPE response
- **Super-Admin Password Delivery**: Selects carrier passwords through vendor candidate paths and writes only private password leaves explicitly reported by the CPE
- **RPC Parameter Tree**: Caches Inform and parameter-RPC data; supports tree discovery, value reads, writable-node edits, and notification attribute read/write
- **Batch Operations**: Supports RPC capability discovery, reboot, factory reset, parameter read/write, password reset, template push, object creation/deletion, scheduled Inform, firmware download, and configuration/log upload with per-device trigger and CWMP completion tracking
- **Capability and Instance Management**: Caches each CPE's `GetRPCMethods` result; supports `AddObject`, `DeleteObject`, `ScheduleInform`, and `Upload`, retaining instance numbers and CPE response details
- **Reliable Task Delivery**: A ConnectionRequest is treated as an optimization; unreachable devices remain eligible on their next Periodic Inform, while Download/Upload transfers can resume across a later TransferComplete Inform session
- **Web Dashboard**: Bootstrap-based device interface with a filterable, editable RPC parameter tree

## Requirements

- PHP 8.0 or higher
- Required Extensions: curl, dom, json, mbstring, pdo, openssl
- Database: SQLite (default) or MySQL 5.7+
- Web Server: Nginx 1.18+ or Apache 2.4+

## Installation

1. Clone repository:

```bash
git clone https://github.com/xreita/xr-itms.git
cd xr-itms
```

2. Configure environment variables (optional):

Create or edit `env.json` file at project root:

```json
{
    "ACS_URL": "http://your-server:7547",
    "UPLOAD_PATH": "E('XRITMS_STORAGE')/uploads"
}
```

3. Install dependencies (optional):

```bash
composer install
```

4. Initialize database:

The system will automatically create the SQLite database file on first run. For MySQL, please run the SQL script:

```bash
mysql -u root -p xr_itms < conf/xritms_tables.sql
```

## Configuration

### Database Configuration

Edit `conf/database.php`:

**SQLite (Default):**

```php
return [
    'driver' => 'sqlite',
    'database' => '../storage/xritms/xr_itms.db',
    'prefix' => '',
    'debug' => false
];
```

**MySQL:**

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

### Default Admin Account

- Username: `admin`
- Password: `admin123`

**Please change the default password after first login!**

## Usage

### Starting the Server

Using PHP built-in server:

```bash
php maidchan run -p 7547
```

Using Nginx, please refer to the Nginx Configuration section.

### Accessing the Dashboard

- Admin Panel: `http://your-server:7547/admin`
- TR-069 Endpoint: `http://your-server:7547/ACS` (also accepts `/acs` and `/ACS-server/ACS`)

### Managing Devices

1. Log in to the admin panel
2. Navigate to Device Management
3. View connected devices and their status
4. Perform operations: reboot, reset password, configure

## Tests

Run the following commands where PHP CLI and curl are available:

```bash
php tests/acs_regression.php
./tests/acs_http_smoke.sh
# Validate a single TCP connection against a temporary Nginx/PHP-FPM endpoint
php tests/acs_keepalive_client.php <host> <port>
```

The regression suite covers Huawei, ZTE, FiberHome, and YouHua normalization; CTC/CU/CMCC registration-complete leaves; super-admin password candidates; TR-098/TR-181 sessions; RPC-tree discovery/read/write/attributes; RPC capability discovery; object create/delete; scheduled Inform; task lifecycle; and cross-session Download/Upload `TransferComplete`. The HTTP smoke suite covers routing, Basic/Digest authentication, and queued command dispatch; the keep-alive client validates Inform, empty POST, RPC response, and final HTTP 204 on one TCP connection.

## Core Concepts

### TR-069 Protocol

TR-069 (CPE WAN Management Protocol) is a technical specification for remote management of CPE (Customer Premises Equipment) such as optical modems, routers, and gateways.

### Data Models

- **TR-098**: Legacy GPON modems, root node: `InternetGatewayDevice.`
- **TR-181**: New 10G EPON/XG-PON modems, root node: `Device.`

### Carrier-Specific Parameters

| Carrier | Prefix | Description |
|---------|--------|-------------|
| CTC (China Telecom) | X_CT-COM | China Telecom private parameters |
| CU (China Unicom) | X_CU-COM | China Unicom private parameters |
| CMCC (China Mobile) | X_CMCC | China Mobile private parameters |

### Vendor-Specific Parameters

| Vendor | Prefix | Example |
|--------|--------|---------|
| Huawei | X_HW_ | X_HW_UserInfo |
| ZTE | X_ZTE_ | X_ZTE_UserAccount |
| FiberHome | X_FH_ | X_FH_CU_Admin |
| CIOT | - | X_CMCC_UserInfo |

## Supported Devices

XR-ITMS has been tested with the following optical modems:

### China Telecom (CTC)

- Huawei HG8245, HG8245H, HG8245F
- ZTE F660, F460, F680
- FiberHome HG220, HG220G
- Tianyi E8-C, e8-c

### China Unicom (CU)

- Huawei HG8346, HG8347
- ZTE F660, F677
- FiberHome HG220
-贝尔 GPON

### China Mobile (CMCC)

- Huawei HG8121, HG8125
- ZTE G-120, G-120W
- CIOT GM228-S
- 天邑 TYT-1600D

## Parameter Templates

The system includes built-in parameter templates for automatic registration:

### CTC Registration Nodes (TR-098)

```php
'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
'InternetGatewayDevice.X_CT-COM_UserInfo.Status' => '0',
'InternetGatewayDevice.X_CT-COM_UserInfo.Result' => '1'
```

### CTC Registration Nodes (TR-181)

```php
'Device.X_CT-COM_ITMS.Status' => '0',
'Device.X_CT-COM_ITMS.RegisterResult' => '1'
```

Parameter templates can be managed through the admin panel or by editing the database directly.

## Nginx Configuration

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

## API Endpoints

| Endpoint | Method | Description |
|----------|--------|-------------|
| `/index.php` | POST | TR-069 ACS endpoint |
| `/admin` | GET | Admin dashboard |
| `/api/devices` | GET | List devices |
| `/api/device/:id` | GET | Get device details |
| `/api/task/create` | POST | Create batch task |

## Developers

- **Developer**: XREITA
- **Website**: [https://xreita.com](https://xreita.com)
- **GitHub**: [github.com/xreita](https://github.com/xreita)

---

**Disclaimer**: This software is intended for legitimate broadband operation scenarios. Please comply with local laws and regulations when managing devices.
