<?php
$fullParameterMap = [
    'CTC' => [
        'TR098' => [
            '*' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
                    'InternetGatewayDevice.X_CT-COM_UserInfo.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.DeviceInfo.X_CT-COM_TeleComAccount.Password',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
                    'InternetGatewayDevice.X_HW_UserInfo.Status' => '0',
                    'InternetGatewayDevice.X_HW_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_HW_DeviceInfo.SuperPassword',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ],
            'ZTE' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
                    'InternetGatewayDevice.X_CT-COM_PDTCTUSERINFO.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_PDTCTUSERINFO.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_ZTE_UserAccount.SuperAdminPassword',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ]
        ],
        'TR181' => [
            '*' => [
                'register_nodes' => [
                    'Device.X_CT-COM_ITMS.Status' => '0',
                    'Device.X_CT-COM_ITMS.RegisterResult' => '1'
                ],
                'super_password_node' => 'Device.DeviceInfo.X_CT-COM_TeleComAccount.Password',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'Device.X_CT-COM_ITMS.Status' => '0',
                    'Device.X_CT-COM_ITMS.RegisterResult' => '1',
                    'Device.X_HW_UserInfo.Status' => '0',
                    'Device.X_HW_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'Device.X_HW_DeviceInfo.SuperPassword',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ]
        ]
    ],
    'CU' => [
        'TR098' => [
            '*' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Status' => '1',
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Result' => '1',
                    'InternetGatewayDevice.X_CU-COM_RegisterStatus' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.DeviceInfo.X_CU-COM_SuperUser.Password',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Status' => '1',
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Result' => '1',
                    'InternetGatewayDevice.X_HW_CU_UserInfo.RegisterResult' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_HW_UserInfo.AdminPassword',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ]
        ],
        'TR181' => [
            '*' => [
                'register_nodes' => [
                    'Device.X_CU-COM_UserInfo.Status' => '1',
                    'Device.X_CU-COM_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'Device.DeviceInfo.X_CU-COM_SuperUser.Password',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ]
        ]
    ],
    'CMCC' => [
        'TR098' => [
            '*' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CMCC_Manager.ITMS_Register' => '1',
                    'InternetGatewayDevice.X_CMCC_UserInfo.RegisterResult' => '1',
                    'InternetGatewayDevice.X_CMCC_RegisterStatus' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.DeviceInfo.X_CMCC_SuperUser.Password',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CMCC_Manager.ITMS_Register' => '1',
                    'InternetGatewayDevice.X_CMCC_UserInfo.RegisterResult' => '1',
                    'InternetGatewayDevice.X_HW_CMCC_Register.Status' => '0',
                    'InternetGatewayDevice.X_HW_CMCC_Register.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_HW_CMCC_Admin.SuperPassword',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ]
        ],
        'TR181' => [
            '*' => [
                'register_nodes' => [
                    'Device.X_CMCC_Manager.ITMS_RegisterStatus' => '1',
                    'Device.X_CMCC_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'Device.DeviceInfo.X_CMCC_SuperUser.Password',
                'connection_request_username' => 'RMS',
                'connection_request_password' => 'RMS'
            ]
        ]
    ]
];


/*
 * Vendor strings reported by ONTs are inconsistent (for example, company
 * suffixes and different capitalization). CwmpHandler normalizes these names.
 * Explicit vendor entries ensure every supported family has a deterministic
 * template even before an operator imports database templates. The generic
 * template is deliberately copied: only parameters present in the CPE Inform
 * are eventually written, preventing vendor-private parameter faults.
 */
foreach ($fullParameterMap as &$ispTemplates) {
    foreach ($ispTemplates as &$dataModelTemplates) {
        foreach (['Huawei', 'ZTE', 'FiberHome', 'YouHua'] as $vendor) {
            if (!isset($dataModelTemplates[$vendor]) && isset($dataModelTemplates['*'])) {
                $dataModelTemplates[$vendor] = $dataModelTemplates['*'];
            }
        }
    }
}
unset($ispTemplates, $dataModelTemplates);


/*
 * Registration completion is distinct from the transport/session settings. All
 * operator status nodes are held explicitly so an imported template can extend
 * them without replacing the standard ManagementServer configuration.
 *
 * Password candidates are intentionally limited to paths already used by the
 * built-in carrier/vendor templates. CwmpHandler selects a candidate only when
 * the exact leaf has been reported by the CPE, preventing blind writes to a
 * model-specific or unsupported private node.
 */
$knownPasswordCandidates = [
    'Huawei' => [
        'TR098' => [
            'InternetGatewayDevice.X_HW_DeviceInfo.SuperPassword',
            'InternetGatewayDevice.X_HW_UserInfo.AdminPassword',
            'InternetGatewayDevice.X_HW_CMCC_Admin.SuperPassword'
        ],
        'TR181' => [
            'Device.X_HW_DeviceInfo.SuperPassword',
            'Device.X_HW_UserInfo.AdminPassword',
            'Device.X_HW_CMCC_Admin.SuperPassword'
        ]
    ],
    'ZTE' => [
        'TR098' => ['InternetGatewayDevice.X_ZTE_UserAccount.SuperAdminPassword'],
        'TR181' => ['Device.X_ZTE_UserAccount.SuperAdminPassword']
    ]
];
foreach ($fullParameterMap as $carrier => &$carrierTemplates) {
    foreach ($carrierTemplates as $model => &$modelTemplates) {
        foreach ($modelTemplates as $vendor => &$template) {
            $template['registration_complete_nodes'] = $template['register_nodes'] ?? [];
            $template['super_password_nodes'] = array_values(array_unique(array_filter(array_merge(
                !empty($template['super_password_node']) ? [$template['super_password_node']] : [],
                $knownPasswordCandidates[$vendor][$model] ?? []
            ))));
        }
        unset($template);
    }
    unset($modelTemplates);
}
unset($carrierTemplates);
