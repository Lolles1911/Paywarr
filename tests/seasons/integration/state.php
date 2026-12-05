<?php

// What is stored for customer IT_USER: renewal dates, opened doors, the discount, codes and invoice lines.
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Models\User;
use Paymenter\Extensions\Others\PaywarrSeasons\ChristmasCalendar;

$user = User::findOrFail((int) getenv('IT_USER'));
$services = Service::where('user_id', $user->id)->orderBy('id')->get();
echo json_encode([
    'expires' => $services->map(fn ($s) => $s->expires_at?->format('Y-m-d H:i:s'))->all(),
    'doors' => array_keys(ChristmasCalendar::opened($user, (int) date('Y'))),
    'door_services' => array_map(fn ($d) => $d['service_id'] ?? null, ChristmasCalendar::opened($user, (int) date('Y'))),
    'discount' => method_exists(ChristmasCalendar::class, 'discountStatus') ? ChristmasCalendar::discountStatus($user)
        : json_decode((string) $user->properties()->where('key', ChristmasCalendar::DISCOUNT_KEY)->value('value'), true),
    'pending_lines' => InvoiceItem::whereIn('reference_id', $services->pluck('id'))->where('reference_type', Service::class)
        ->whereHas('invoice', fn ($q) => $q->where('status', 'pending'))->get()
        ->map(fn ($i) => ['service' => (int) $i->reference_id, 'invoice' => (int) $i->invoice_id, 'price' => (float) $i->price, 'text' => $i->description])->values()->all(),
]), "\n";
