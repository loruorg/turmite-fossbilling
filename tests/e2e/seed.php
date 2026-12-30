<?php

declare(strict_types=1);

// Demo data for the end-to-end tests: a client and two products.

chdir('/var/www/html');
require 'load.php';
$di = include 'di.php';
$di['translate']();
$admin = $di['api_system'];

// FOSSBilling refuses a domain without a mail server.
$admin->client_create([
    'email' => 'ada@turmite.com', 'first_name' => 'Ada', 'last_name' => 'Miller', 'password' => 'Turmite-testbed-only-1', 'currency' => 'USD',
    'country' => 'US', 'state' => 'WY', 'city' => 'Sheridan', 'address_1' => '1 Main Street', 'postcode' => '82801', 'phone' => '5550100', 'phone_cc' => '1',
    'send_welcome_email' => false,
]);
$category = $admin->product_category_create(['title' => 'Servers']);
foreach (['vps-s' => ['VPS S', '6.50'], 'vps-l' => ['VPS L', '24.00']] as $slug => [$title, $price]) {
    $id = $admin->product_prepare(['title' => $title, 'type' => 'custom', 'product_category_id' => $category]);
    $admin->product_update([
        'id' => $id, 'slug' => $slug, 'status' => 'enabled', 'setup' => 'after_payment', 'hidden' => 0,
        // Each period is on by default, with the price 0.
        'pricing' => ['type' => 'recurrent', 'recurrent' => ['1M' => ['price' => $price, 'enabled' => true]] + array_fill_keys(['1W', '3M', '6M', '1Y', '2Y', '3Y'], ['enabled' => false])],
    ]);
}
echo "seeded\n";
