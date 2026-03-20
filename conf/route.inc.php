<?php
 
$MoeRouter->R('/ACS', 'XritmsApp@Inform');
$MoeRouter->R('/acs', 'XritmsApp@Inform');
$MoeRouter->R('/admin/api', 'XritmsApp@AdminApi');

$MoeRouter->R('/admin', 'XritmsApp@Admin');
$MoeRouter->R('/admin/login', 'XritmsApp@AdminLogin');
$MoeRouter->R('/admin/logout', 'XritmsApp@AdminLogout');
$MoeRouter->R('/admin/devices', 'XritmsApp@Admin');
$MoeRouter->R('/admin/templates', 'XritmsApp@Admin');
$MoeRouter->R('/admin/tasks', 'XritmsApp@Admin');
$MoeRouter->R('/admin/logs', 'XritmsApp@Admin');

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