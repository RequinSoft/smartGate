<?php

return [
    'hikcentral' => [
        'url' => env('HIKCENTRAL_URL'),
        'key' => env('HIKCENTRAL_KEY'),
        'secret' => env('HIKCENTRAL_SECRET'),
        'user_id' => env('HIKCENTRAL_USER_ID'),
        'ca_bundle' => env('HIKCENTRAL_CA_BUNDLE'),
        'tls_pin' => env('HIKCENTRAL_TLS_PIN'),
        'people_path' => '/api/resource/v1/person/personList',
        'person_add_path' => '/api/resource/v1/person/single/add',
        'groups_path' => '/api/resource/v1/org/orgList',
        'person_info_path' => '/api/resource/v1/person/personCode/personInfo',
        'photo_path' => '/api/resource/v1/person/picture_data',
        'devices_path' => '/api/resource/v1/acsDevice/acsDeviceList',
        'doors_path' => '/api/resource/v1/acsDoor/acsDoorList',
        'events_path' => '/api/acs/v1/door/events',
        'event_subscribe_path' => '/api/eventService/v1/eventSubscriptionByEventTypes',
    ],
    'device_ca_bundle' => env('HIKVISION_CA_BUNDLE'),
    'events_path' => '/ISAPI/AccessControl/AcsEvent?format=json',
    'user_search_path' => '/ISAPI/AccessControl/UserInfo/Search?format=json',
    'card_path' => '/ISAPI/AccessControl/CardInfo/SetUp?format=json',
    'card_search_path' => '/ISAPI/AccessControl/CardInfo/Search?format=json',
    'delete_card_path' => '/ISAPI/AccessControl/CardInfo/Delete?format=json',
];
