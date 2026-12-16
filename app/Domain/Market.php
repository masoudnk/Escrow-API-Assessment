<?php

declare(strict_types=1);

namespace App\Domain;

use Illuminate\Support\Facades\DB;

final readonly class Market
{
    public function __construct(private Ledger $ledger) {}

    public function buy(Purchase $p): object
    {
        return TransactionRetry::run(function () use ($p) {
            // Serialize spending even when two requests target different listings.
            DB::table('actors')->where('id', $p->buyer)->lockForUpdate()->first();
            $existing = DB::table('orders')->where(['buyer' => $p->buyer, 'request_key' => $p->key])->first();
            if ($existing) {
                abort_if($existing->listing !== $p->listing || $existing->quantity !== $p->quantity, 409, 'Key reused');
                return $existing;
            }

            $item = DB::table('listings')->where('id', $p->listing)->lockForUpdate()->first();
            if ($item === null) {
                abort(404);
            }
            abort_if($item->seller === $p->buyer, 403);
            abort_if($item->stock < $p->quantity, 409, 'Sold out');
            $amount = $item->price * $p->quantity;
            $wallet = "available:$p->buyer";

            $id = DB::table('orders')->insertGetId([
                'listing' => $item->id, 'buyer' => $p->buyer, 'quantity' => $p->quantity,
                'unit_price' => $item->price, 'amount' => $amount, 'fee' => Fee::forAmount($amount),
                'state' => 'Pending', 'request_key' => $p->key,
            ]);
            $this->ledger->post($id, 'hold', $wallet, "escrow:$id", $amount);
            return $this->save($id, Flow::next('Pending', 'lock'));
        });
    }

    public function transition(Actor $actor, int $id, string $event, ?string $key = null): object
    {
        return TransactionRetry::run(function () use ($actor, $id, $event, $key) {
            // Serialize receipt keys for this actor, including reuse across orders.
            if ($key !== null) {
                DB::table('actors')->where('id', $actor->id)->lockForUpdate()->first();
            }
            $order = DB::table('orders')->where('id', $id)->lockForUpdate()->first();
            if ($order === null) {
                abort(404);
            }
            $item = DB::table('listings')->where('id', $order->listing)->first();
            if ($item === null) {
                throw new \LogicException('Order listing missing');
            }
            $allowed = match ($event) {
                'deliver' => $actor->id === $item->seller,
                'cancel', 'complete', 'dispute' => $actor->id === $order->buyer,
                'refund', 'release' => $actor->arbiter,
                default => false,
            };
            abort_unless($allowed, 403);
            if ($key !== null) {
                $receipt = DB::table('transition_receipts')->where(['actor' => $actor->id, 'request_key' => $key])->first();
                if ($receipt !== null) {
                    abort_if($receipt->order_id !== $id || $receipt->event !== $event, 409, 'Key reused');
                    $order->state = $receipt->result_state;
                    return $order;
                }
            }
            $next = Flow::next($order->state, $event);
            $escrow = "escrow:$id";
            if ($next === 'Completed') {
                $this->ledger->post($id, 'sale', $escrow, "available:$item->seller", $order->amount - $order->fee);
                if ($order->fee > 0) {
                    $this->ledger->post($id, 'fee', $escrow, 'platform', $order->fee);
                }
            } elseif (in_array($next, ['Cancelled', 'Refunded'], true)) {
                $this->ledger->post($id, 'return', $escrow, "available:$order->buyer", $order->amount);
            }
            $result = $this->save($id, $next);
            if ($key !== null) {
                DB::table('transition_receipts')->insert([
                    'actor' => $actor->id, 'request_key' => $key,
                    'order_id' => $id, 'event' => $event, 'result_state' => $next,
                ]);
            }
            return $result;
        });
    }

    private function save(int $id, string $state): object
    {
        DB::table('orders')->where('id', $id)->update(compact('state'));
        $order = DB::table('orders')->where('id', $id)->first();
        if ($order === null) {
            throw new \LogicException('Updated order missing');
        }
        return $order;
    }
}
