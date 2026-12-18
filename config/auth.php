<?php

use App\Models\CentralAdmin;
use App\Models\ShopCustomer;
use App\Models\Staff;

return [
    'defaults' => ['guard' => 'staff'],
    'guards' => [
        'staff' => ['driver' => 'session', 'provider' => 'staff'],
        'central' => ['driver' => 'session', 'provider' => 'central_admins'],
        'customer' => ['driver' => 'session', 'provider' => 'shop_customers'],
    ],
    'providers' => [
        'staff' => ['driver' => 'eloquent', 'model' => Staff::class],
        'central_admins' => ['driver' => 'eloquent', 'model' => CentralAdmin::class],
        'shop_customers' => ['driver' => 'eloquent', 'model' => ShopCustomer::class],
    ],
];
