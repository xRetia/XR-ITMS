<?php
// CWMP endpoints accepted by common ONT provisioning profiles.
$MoeRouter->R('/ACS', 'XritmsApp@Inform');
$MoeRouter->R('/acs', 'XritmsApp@Inform');
$MoeRouter->R('/ACS-server/ACS', 'XritmsApp@Inform');

// Administration endpoints.
$MoeRouter->R('/admin/api', 'XritmsApp@AdminApi');
$MoeRouter->R('/admin', 'XritmsApp@Admin');
$MoeRouter->R('/admin/login', 'XritmsApp@AdminLogin');
$MoeRouter->R('/admin/logout', 'XritmsApp@AdminLogout');
$MoeRouter->R('/admin/devices', 'XritmsApp@AdminDevices');
$MoeRouter->R('/admin/templates', 'XritmsApp@AdminTemplates');
$MoeRouter->R('/admin/tasks', 'XritmsApp@AdminTasks');
$MoeRouter->R('/admin/logs', 'XritmsApp@AdminLogs');

// A production ACS should not expose framework demonstration routes.
$MoeRouter->R('/', 'XritmsApp@Admin');
?>