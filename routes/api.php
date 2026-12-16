<?php

declare(strict_types=1);

use App\Domain\Actor;
use App\Domain\Market;
use App\Domain\Purchase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

$marketActor = function (Request $request): Actor
{
    $token = $request->bearerToken();
    if ($token === null || $token === '') {
        abort(401);
    }
    $actor = DB::table('actors')->where('token_hash', hash('sha256', $token))->first();
    if ($actor === null) {
        abort(401);
    }
    return new Actor($actor->id, $actor->arbiter);
};

Route::post('orders', function (Request $request, Market $market) use ($marketActor) {
    $actor = $marketActor($request);
    abort_if($actor->arbiter, 403);
    $data = $request->validate([
        'listing' => ['bail', 'required', function ($attribute, $value, $fail) {
            if (!is_int($value) || $value < 1) {
                $fail('Listing must be a positive JSON integer.');
            }
        }],
        'quantity' => ['bail', 'required', function ($attribute, $value, $fail) {
            if (!is_int($value) || $value < 1 || $value > 10000) {
                $fail('Quantity must be a JSON integer between 1 and 10000.');
            }
        }],
        'key' => 'required|string|uuid',
    ]);
    return response()->json($market->buy(new Purchase($actor->id, $data['listing'], $data['quantity'], $data['key'])));
});

Route::post('orders/{id}/{event}', function (Request $request, Market $market, string $id, string $event) use ($marketActor) {
    $actor = $marketActor($request);
    $orderId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($orderId === false) {
        abort(404);
    }
    $key = $request->header('Idempotency-Key');
    if ($key !== null && !Str::isUuid($key)) {
        abort(422, 'Idempotency-Key must be a UUID.');
    }
    return response()->json($market->transition($actor, $orderId, $event, $key));
})->whereNumber('id')->whereIn('event', ['deliver','cancel','dispute','complete','refund','release']);
