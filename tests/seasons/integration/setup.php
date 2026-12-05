<?php

// A customer with two paid Paywarr subscriptions (renewing in 3 and in 20 days), the Christmas calendar on.
use App\Models\Category;
use App\Models\Extension;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;

$seasons = Extension::updateOrCreate(['extension' => 'PaywarrSeasons', 'type' => 'other'], ['enabled' => true, 'name' => 'PaywarrSeasons']);
$seasons->settings()->updateOrCreate(['key' => 'calendar'], ['value' => '1']);
$server = Server::create(['name' => 'Media', 'extension' => 'Wizarr', 'type' => 'server', 'enabled' => true]);
$category = Category::create(['name' => 'Streaming', 'slug' => 'streaming']);
$product = Product::create(['name' => 'Monthly', 'slug' => 'monthly', 'category_id' => $category->id, 'server_id' => $server->id]);
$plan = $product->plans()->create(['name' => 'Monthly', 'type' => 'recurring', 'billing_period' => 1, 'billing_unit' => 'month']);
$user = User::create(['first_name' => 'Calendar', 'last_name' => 'Test', 'email' => 'calendar@example.com',
    'password' => bcrypt('Calendar-pass-12345'), 'email_verified_at' => now()]);
$services = [];
foreach ([3, 20] as $days) {
    $service = Service::create(['user_id' => $user->id, 'product_id' => $product->id, 'plan_id' => $plan->id, 'status' => 'active',
        'price' => 100, 'quantity' => 1, 'currency_code' => 'USD', 'expires_at' => now()->addDays($days)]);
    $paid = Invoice::create(['user_id' => $user->id, 'currency_code' => 'USD', 'status' => 'paid', 'due_at' => now()->subMonth()]);
    $paid->items()->create(['reference_type' => Service::class, 'reference_id' => $service->id, 'price' => 100, 'quantity' => 1, 'description' => 'Monthly']);
    $services[] = $service->id;
}
echo json_encode(['user' => $user->id, 'services' => $services]), "\n";
