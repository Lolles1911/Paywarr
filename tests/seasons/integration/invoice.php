<?php

// Makes a renewal invoice for subscription IT_SERVICE as Paymenter's daily run does: due the
// day it runs out, the line made inside a transaction. IT_AT: start at that moment.
// IT_HOLD: seconds to keep the transaction open. IT_END: commit (default) or rollback.
// IT_PLAIN: no transaction at all. Prints the line's price, or "error:...".
use App\Models\Invoice;
use App\Models\Service;
use Illuminate\Support\Facades\DB;

$service = Service::findOrFail((int) getenv('IT_SERVICE'));
if ((float) getenv('IT_AT') > 0) {
    time_sleep_until((float) getenv('IT_AT'));
}
$plain = (bool) getenv('IT_PLAIN');
try {
    $plain || DB::beginTransaction();
    $invoice = Invoice::create(['user_id' => $service->user_id, 'currency_code' => 'USD', 'status' => 'pending', 'due_at' => $service->expires_at]);
    $item = $invoice->items()->create(['reference_type' => Service::class, 'reference_id' => $service->id,
        'price' => $service->price, 'quantity' => $service->quantity, 'description' => 'Monthly']);
    usleep((int) (1e6 * (float) getenv('IT_HOLD')));
    if (!$plain) {
        getenv('IT_END') === 'rollback' ? DB::rollBack() : DB::commit();
    }
    echo (float) $item->price, "\n";
} catch (Throwable $e) {
    $plain || DB::rollBack();
    echo 'error:' . class_basename($e) . "\n";
}
