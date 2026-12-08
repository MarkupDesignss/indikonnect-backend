<?php

namespace App\Services;

use App\Models\InventoryReservation;
use App\Models\Product;
use App\Models\OrderLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class InventoryReservationService
{
    public function __construct(
        protected StockGuardService $stockGuard
    ) {}

    /**
     * PLACE ORDER
     *
     * products.stock_quantity     : -qty
     * products.reserved_inventory : +qty
     * warehouse_stocks.quantity   : NO CHANGE
     */
    public function reserve(
        int $orderId,
        array $items,
        int $ttlMinutes = 15
    ): array {
        return DB::transaction(function () use (
            $orderId,
            $items,
            $ttlMinutes
        ) {

            $token = (string) Str::uuid();
            $expiresAt = now()->addMinutes($ttlMinutes);
            $created = [];

            foreach ($items as $item) {

                $qty = (int) $item['quantity'];
                $productId = (int) $item['product_id'];

                if ($qty <= 0) {
                    throw new \RuntimeException(
                        "Invalid quantity for product #{$productId}"
                    );
                }

                $product = Product::where('id', $productId)
                    ->lockForUpdate()
                    ->first();

                if (!$product) {
                    throw new \RuntimeException(
                        "Product not found: #{$productId}"
                    );
                }

                if ((int) $product->stock_quantity < $qty) {
                    throw new \RuntimeException(
                        "Insufficient stock for product #{$productId}"
                    );
                }

                // 1. Update ONLY products table
                $affected = DB::table('products')
                    ->where('id', $productId)
                    ->where('stock_quantity', '>=', $qty)
                    ->update([
                        'stock_quantity' => DB::raw(
                            'stock_quantity - ' . $qty
                        ),
                        'reserved_inventory' => DB::raw(
                            'COALESCE(reserved_inventory, 0) + ' . $qty
                        ),
                    ]);

                if ($affected !== 1) {
                    throw new \RuntimeException(
                        "Unable to reserve product #{$productId}"
                    );
                }

                // 2. DO NOT deduct warehouse stock here

                // 3. Create reservation
                $created[] = InventoryReservation::create([
                    'reservation_token' => $token,
                    'order_id' => $orderId,
                    'product_id' => $productId,
                    'item_reference_id' =>
                    $item['item_reference_id'] ?? null,
                    'quantity' => $qty,
                    'status' => 'held',
                    'expires_at' => $expiresAt,
                ]);

                Log::info('[Inventory][Reserve] Success', [
                    'order_id' => $orderId,
                    'product_id' => $productId,
                    'quantity' => $qty,
                    'stock_before' => $product->stock_quantity,
                    'stock_after' =>
                    (int) $product->stock_quantity - $qty,
                    'reserved_before' =>
                    $product->reserved_inventory,
                    'reserved_after' =>
                    (int) $product->reserved_inventory + $qty,
                    'warehouse_deducted' => false,
                ]);
            }

            return [
                'token' => $token,
                'expires_at' => $expiresAt,
                'reservations' => $created,
            ];
        });
    }

    /**
     * CONFIRM ORDER
     *
     * products.stock_quantity     : NO CHANGE
     * products.reserved_inventory : -qty
     * warehouse_stocks.quantity   : -qty
     */
    public function consume(int $orderId): bool
    {
        return DB::transaction(function () use ($orderId) {

            $reservations = InventoryReservation::where(
                'order_id',
                $orderId
            )
                ->whereIn('status', ['held', 'consumed'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($reservations->isEmpty()) {

                Log::warning('[Inventory][Consume] No reservations', [
                    'order_id' => $orderId,
                ]);

                return false;
            }

            $expected = OrderLine::where('order_id', $orderId)->get()
                ->groupBy(fn ($line) => $line->product_id . '|' . $line->item_reference_id)
                ->map(fn ($lines) => (int) $lines->sum('quantity'))->sortKeys()->all();
            $actual = $reservations
                ->groupBy(fn ($res) => $res->product_id . '|' . $res->item_reference_id)
                ->map(fn ($rows) => (int) $rows->sum('quantity'))->sortKeys()->all();
            if ($expected !== $actual) {
                return false;
            }

            // Prevent duplicate consumption
            if ($reservations->every(
                fn($res) => $res->status === 'consumed'
            )) {

                Log::info('[Inventory][Consume] Already consumed', [
                    'order_id' => $orderId,
                ]);

                return true;
            }

            // Only held reservations are allowed
            if (!$reservations->every(
                fn($res) => $res->status === 'held'
            )) {

                Log::warning('[Inventory][Consume] Invalid status', [
                    'order_id' => $orderId,
                    'statuses' => $reservations
                        ->pluck('status')
                        ->all(),
                ]);

                return false;
            }

            foreach ($reservations as $res) {

                $qty = (int) $res->quantity;

                $product = Product::where(
                    'id',
                    $res->product_id
                )
                    ->lockForUpdate()
                    ->firstOrFail();

                // Find exact order line for variant
                $line = OrderLine::where(
                    'order_id',
                    $res->order_id
                )
                    ->where('product_id', $res->product_id)
                    ->where(
                        'item_reference_id',
                        $res->item_reference_id
                    )
                    ->firstOrFail();

                $variantId = $line->variant_id;

                // Find warehouse stock
                $warehouseQuery = DB::table('warehouse_stocks')
                    ->where('product_id', $res->product_id)
                    ->where('warehouse_id', 1);

                if ($variantId !== null) {
                    $warehouseQuery->where(
                        'variant_id',
                        $variantId
                    );
                } else {
                    $warehouseQuery->whereNull('variant_id');
                }

                $warehouseStock = $warehouseQuery
                    ->lockForUpdate()
                    ->first();

                if (!$warehouseStock) {

                    Log::error(
                        '[Inventory][Consume] Warehouse stock missing',
                        [
                            'order_id' => $orderId,
                            'product_id' => $res->product_id,
                            'warehouse_id' => 1,
                            'variant_id' => $variantId,
                        ]
                    );

                    throw new \RuntimeException(
                        "Warehouse stock not found for product "
                            . "#{$res->product_id}"
                    );
                }

                if ((int) $warehouseStock->quantity < $qty) {
                    throw new \RuntimeException(
                        "Insufficient warehouse stock for product "
                            . "#{$res->product_id}"
                    );
                }

                // 1. ONLY decrease reserved_inventory
                // DO NOT deduct stock_quantity again
                $affectedProduct = DB::table('products')
                    ->where('id', $res->product_id)
                    ->where('reserved_inventory', '>=', $qty)
                    ->decrement('reserved_inventory', $qty);

                if ($affectedProduct !== 1) {
                    throw new \RuntimeException(
                        "Reservation mismatch for product "
                            . "#{$res->product_id}"
                    );
                }

                // 2. Deduct warehouse quantity ONLY on confirmation
                $affectedWarehouse = DB::table('warehouse_stocks')
                    ->where('id', $warehouseStock->id)
                    ->where('quantity', '>=', $qty)
                    ->decrement('quantity', $qty);

                if ($affectedWarehouse !== 1) {
                    throw new \RuntimeException(
                        "Unable to deduct warehouse stock for product "
                            . "#{$res->product_id}"
                    );
                }

                // 3. Mark reservation consumed
                $res->update([
                    'status' => 'consumed',
                    'consumed_at' => now(),
                ]);

                Log::info('[Inventory][Consume] Success', [
                    'order_id' => $orderId,
                    'product_id' => $res->product_id,
                    'warehouse_id' => 1,
                    'variant_id' => $variantId,
                    'quantity' => $qty,

                    'stock_before' => $product->stock_quantity,
                    'stock_after' => $product->stock_quantity,

                    'reserved_before' =>
                    $product->reserved_inventory,

                    'reserved_after' =>
                    (int) $product->reserved_inventory - $qty,

                    'warehouse_before' =>
                    $warehouseStock->quantity,

                    'warehouse_after' =>
                    (int) $warehouseStock->quantity - $qty,
                ]);
            }

            return true;
        });
    }

    /**
     * CHECK AVAILABLE STOCK
     */
    public function hasAvailability(
        int $productId,
        int $qty
    ): bool {

        $product = Product::find($productId);

        if (!$product || $qty <= 0) {
            return false;
        }

        if ($this->stockGuard->isUnlimited($product)) {
            return true;
        }

        return (int) $product->stock_quantity >= $qty;
    }

    /**
     * PAYMENT FAILED / RESERVATION EXPIRED
     *
     * products.stock_quantity     : +qty
     * products.reserved_inventory : -qty
     * warehouse_stocks.quantity   : NO CHANGE
     */
    public function release(InventoryReservation $res): void
    {
        DB::transaction(function () use ($res) {

            $res = InventoryReservation::where('id', $res->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Do not release consumed or already released reservations
            if ($res->status !== 'held') {
                return;
            }

            $qty = (int) $res->quantity;

            // Restore ONLY products table
            $affected = DB::table('products')
                ->where('id', $res->product_id)
                ->where('reserved_inventory', '>=', $qty)
                ->update([
                    'stock_quantity' => DB::raw(
                        'stock_quantity + ' . $qty
                    ),
                    'reserved_inventory' => DB::raw(
                        'reserved_inventory - ' . $qty
                    ),
                ]);

            if ($affected !== 1) {
                throw new \RuntimeException(
                    "Unable to release reservation #{$res->id}"
                );
            }

            // DO NOT restore warehouse stock
            // Warehouse was never deducted during reservation

            $res->update([
                'status' => 'released',
                'released_at' => now(),
            ]);

            Log::info('[Inventory][Release] Success', [
                'order_id' => $res->order_id,
                'product_id' => $res->product_id,
                'quantity' => $qty,
                'product_stock_restored' => true,
                'warehouse_stock_restored' => false,
            ]);
        });
    }

    /**
     * RELEASE ALL HELD RESERVATIONS FOR ORDER
     */
    public function releaseForOrder(int $orderId): int
    {
        return DB::transaction(function () use ($orderId) {

            $held = InventoryReservation::where(
                'order_id',
                $orderId
            )
                ->where('status', 'held')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($held as $res) {
                $this->release($res);
            }

            return $held->count();
        });
    }
}
