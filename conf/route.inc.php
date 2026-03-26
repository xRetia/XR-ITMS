<?php
 
$MoeRouter->R('/ACS', 'XritmsApp@Inform');
$MoeRouter->R('/acs', 'XritmsApp@Inform');
$MoeRouter->R('/ACS-server/ACS', 'XritmsApp@Inform');
$MoeRouter->R('/admin/api', 'XritmsApp@AdminApi');

$MoeRouter->R('/admin', 'XritmsApp@Admin');
$MoeRouter->R('/admin/login', 'XritmsApp@AdminLogin');
$MoeRouter->R('/admin/logout', 'XritmsApp@AdminLogout');
$MoeRouter->R('/admin/devices', 'XritmsApp@AdminDevices');
$MoeRouter->R('/admin/templates', 'XritmsApp@AdminTemplates');
$MoeRouter->R('/admin/tasks', 'XritmsApp@AdminTasks');
$MoeRouter->R('/admin/logs', 'XritmsApp@AdminLogs');

$MoeRouter->H([
    "hostname-a.example.com",
    "hostname-b.example.net:8038",
    "192.168.0.1:8081"
], function($MoeRouter) 
{
    $middleware = [
        "cidr_whitelist" => [
            "192.168.1.0/24",
            "10.0.0.0/8"
        ]
    ];
    $MoeRouter->R('/', 'ExampleApp@Hello');
    $MoeRouter->R('/hostname/group', 'ExampleApp@Hello', $middleware);
});

$MoeRouter->R('/regex/?[acg,draw]', 'ExampleApp@Hello');

$MoeRouter->R('/middleware/cidr', 'ExampleApp@Hello', [
    "cidr_whitelist" => [
        "192.168.1.0/24",
        "10.0.0.0/8"
    ],
    "hosts_whitelist" => [
        "www.example.com"
    ]
]);

$MoeRouter->R('/', 'ExampleApp@Hello');
$MoeRouter->R('/hello', 'ExampleApp@Hello');


?>