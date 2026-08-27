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
