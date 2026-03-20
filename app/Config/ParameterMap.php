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
                'super_password_node' => 'InternetGatewayDevice.DeviceInfo.X_CT-COM_TeleComAccount.Password'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
                    'InternetGatewayDevice.X_HW_UserInfo.Status' => '0',
                    'InternetGatewayDevice.X_HW_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_HW_DeviceInfo.SuperPassword'
            ],
            'ZTE' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CT-COM_ITMS.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_ITMS.RegisterResult' => '1',
                    'InternetGatewayDevice.X_CT-COM_PDTCTUSERINFO.Status' => '0',
                    'InternetGatewayDevice.X_CT-COM_PDTCTUSERINFO.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_ZTE_UserAccount.SuperAdminPassword'
            ]
        ],
        'TR181' => [
            '*' => [
                'register_nodes' => [
                    'Device.X_CT-COM_ITMS.Status' => '0',
                    'Device.X_CT-COM_ITMS.RegisterResult' => '1'
                ],
                'super_password_node' => 'Device.DeviceInfo.X_CT-COM_TeleComAccount.Password'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'Device.X_CT-COM_ITMS.Status' => '0',
                    'Device.X_CT-COM_ITMS.RegisterResult' => '1',
                    'Device.X_HW_UserInfo.Status' => '0',
                    'Device.X_HW_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'Device.X_HW_DeviceInfo.SuperPassword'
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
                'super_password_node' => 'InternetGatewayDevice.DeviceInfo.X_CU-COM_SuperUser.Password'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Status' => '1',
                    'InternetGatewayDevice.X_CU-COM_UserInfo.Result' => '1',
                    'InternetGatewayDevice.X_HW_CU_UserInfo.RegisterResult' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_HW_UserInfo.AdminPassword'
            ]
        ],
        'TR181' => [
            '*' => [
                'register_nodes' => [
                    'Device.X_CU-COM_UserInfo.Status' => '1',
                    'Device.X_CU-COM_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'Device.DeviceInfo.X_CU-COM_SuperUser.Password'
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
                'super_password_node' => 'InternetGatewayDevice.DeviceInfo.X_CMCC_SuperUser.Password'
            ],
            'Huawei' => [
                'register_nodes' => [
                    'InternetGatewayDevice.X_CMCC_Manager.ITMS_Register' => '1',
                    'InternetGatewayDevice.X_CMCC_UserInfo.RegisterResult' => '1',
                    'InternetGatewayDevice.X_HW_CMCC_Register.Status' => '0',
                    'InternetGatewayDevice.X_HW_CMCC_Register.Result' => '1'
                ],
                'super_password_node' => 'InternetGatewayDevice.X_HW_CMCC_Admin.SuperPassword'
            ]
        ],
        'TR181' => [
            '*' => [
                'register_nodes' => [
                    'Device.X_CMCC_Manager.ITMS_RegisterStatus' => '1',
                    'Device.X_CMCC_UserInfo.Result' => '1'
                ],
                'super_password_node' => 'Device.DeviceInfo.X_CMCC_SuperUser.Password'
            ]
        ]
    ]
];