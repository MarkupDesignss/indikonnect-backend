<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OrderReturn;
use App\Models\Refund;
use App\Models\AdminNotification;
use App\Models\CommissionApiEvent;
use App\Services\PaymentGateway\RazorpayService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Schema;
use Exception;
use Carbon\Carbon;
use Illuminate\Support\Str;
use App\Mail\ReturnInitiatedMail;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use App\Services\Commission\CommissionServiceInterface;
use App\Services\PaymentGateway\AxisPgService;


class ReturnService
{
    protected RazorpayService $razorpayService;
    protected CommissionServiceInterface $commissionService;
    protected NotificationService $notificationService;
    protected AxisPgService $axisPgService;


    public function __construct(
        RazorpayService $razorpayService,
        CommissionServiceInterface $commissionService,
        NotificationService $notificationService,
        AxisPgService $axisPgService
    ) {
        $this->razorpayService = $razorpayService;
        $this->commissionService = $commissionService;
        $this->notificationService = $notificationService;
        $this->axisPgService = $axisPgService;
    }
    /**
     * Get order return eligibility
     */
    public function getReturnEligibility(int $userId, string $orderReference): array
    {
        $order = Order::where('order_reference', $orderReference)
            ->where('user_id', $userId)
            ->with(['lines.product'])
            ->firstOrFail();

        // Check if order is delivered
        if (!$order->delivered_at) {
            return [
                'eligible' => false,
                'message' => 'Order has not been delivered yet. Returns can only be initiated after delivery.',
                'items' => [],
            ];
        }

        // Check 30-day window
        if (!$order->isReturnable()) {
            $daysPassed = $order->delivered_at->diffInDays(now());
            $returnWindow = setting('return_window_days', 30);
            return [
                'eligible' => false,
                'message' => "Return window has expired. Returns must be initiated within {$returnWindow} days of delivery. ({$daysPassed} days passed)",
                'items' => [],
            ];
        }

        // Check if return already exists
        if ($order->hasPendingReturn()) {
            return [
                'eligible' => false,
                'message' => 'A return request is already pending for this order. Please wait for admin review.',
                'items' => [],
            ];
        }

        if ($order->hasApprovedReturn()) {
            return [
                'eligible' => false,
                'message' => 'This order has already been returned.',
                'items' => [],
            ];
        }

        // Get returnable items
        $returnableItems = [];
        foreach ($order->lines as $line) {
            $available = $line->available_for_return;
            if ($available > 0) {
                $returnableItems[] = [
                    'order_line_id' => $line->id,
                    'product_id' => $line->product_id,
                    'product_name' => $line->product->name,
                    'product_code' => $line->product->product_code,
                    'unit_price' => (float) $line->unit_price,
                    'quantity' => (int) $line->quantity,
                    'already_returned' => (int) $line->returned_quantity,
                    'available_for_return' => (int) $available,
                    'line_total' => (float) $line->line_total,
                    'gst_rate' => (float) $line->gst_rate,
                    'gst_amount' => (float) $line->gst_amount,
                    'return_reasons' => $this->getReturnReasons(),
                ];
            }
        }

        if (empty($returnableItems)) {
            return [
                'eligible' => false,
                'message' => 'All items in this order have already been returned.',
                'items' => [],
            ];
        }

        return [
            'eligible' => true,
            'order_reference' => $order->order_reference,
            'delivered_at' => $order->delivered_at->toDateTimeString(),
            'days_since_delivery' => $order->delivered_at->diffInDays(now()),
            'items' => $returnableItems,
        ];
    }

    /**
     * Initiate return request
     */


    public function initiateReturn(
        int $userId,
        string $orderReference,
        ?string $trackingId,
        ?string $courier,
        ?string $returnReason,
        array $payload
    ): array {

        return DB::transaction(function () use (
            $userId,
            $orderReference,
            $trackingId,
            $courier,
            $returnReason,
            $payload
        ) {

            // 1. Lock order and load lines
            $order = Order::where('order_reference', $orderReference)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if (!$order) {
                throw new Exception('Order not found or does not belong to this user.');
            }

            $order->load(['lines.product', 'lines.variant', 'user']);

            // 2. Resolve return window anchor
            $anchorOrder = $this->getReturnWindowAnchor($order);

            if ($anchorOrder->id !== $order->id) {
                $anchorOrder->loadMissing('lines');
            }

            // 3. Delivered items check
            if ($order->lines->isEmpty()) {
                throw new Exception('No items found in this order.');
            }

            $notDeliveredLines = $order->lines->filter(
                fn($line) => $line->delivery_status !== 'delivered'
            );

            if ($notDeliveredLines->isNotEmpty()) {
                $remainingItems = $notDeliveredLines->map(function ($line) {
                    $name = $line->product?->name ?? "Line #{$line->id}";

                    return "{$name} (Status: {$line->delivery_status})";
                })->implode(', ');

                throw new Exception(
                    "Return is allowed only when all items in the order are delivered. "
                        . "Remaining items: {$remainingItems}"
                );
            }

            $deliveredLines = $order->lines;

            // 4. Return window check
            $firstDispatchedAt = $anchorOrder->lines
                ->whereNotNull('dispatched_at')
                ->min('dispatched_at');

            if (!$firstDispatchedAt) {
                throw new Exception('Order has not been dispatched yet.');
            }

            $returnWindowDays = (int) setting('return_window_days', 30);

            $firstDispatchedAt = Carbon::parse($firstDispatchedAt);

            $returnDeadline = $firstDispatchedAt->copy()
                ->addDays($returnWindowDays);

            if (now()->gt($returnDeadline)) {
                $context = $anchorOrder->id !== $order->id
                    ? ' (inherited from original order ' . $anchorOrder->order_reference . ')'
                    : '';

                throw new Exception(
                    "Return window has expired. Returns must be initiated within "
                        . "{$returnWindowDays} days from the original dispatch date "
                        . "({$firstDispatchedAt->toDateString()}){$context}."
                );
            }

            // 5. Normalize request item data
            $requestItems = $payload['items'] ?? [];

            if (!is_array($requestItems)) {
                $requestItems = [];
            }

            // Map request items by order_line_id
            $payloadItemsByLine = [];

            foreach ($requestItems as $index => $requestItem) {
                if (!is_array($requestItem)) {
                    continue;
                }

                $lineId = $requestItem['order_line_id'] ?? null;

                if ($lineId) {
                    $payloadItemsByLine[$lineId] = $requestItem;
                }
            }

            // Build return items
            $returnItems = [];
            $orderPaidAmount = 0.00;
            $nonReturnableItems = [];

            foreach ($deliveredLines as $index => $orderLine) {

                $productName = $orderLine->product?->name ?? 'Unknown Product';

                if ($orderLine->return_status === 'returned') {
                    throw new Exception(
                        "Item '{$productName}' has already been returned."
                    );
                }

                if (in_array($orderLine->return_status, ['pending', 'approved'], true)) {
                    throw new Exception(
                        "Item '{$productName}' already has a pending or approved return request."
                    );
                }

                if ($anchorOrder->id === $order->id && $orderLine->delivered_at) {
                    if (now()->diffInDays($orderLine->delivered_at) > $returnWindowDays) {
                        throw new Exception(
                            "Return window for '{$productName}' has expired "
                                . "({$returnWindowDays} days from delivery)."
                        );
                    }
                }

                if (!$orderLine->is_returnable) {
                    $nonReturnableItems[] = $productName;
                    continue;
                }

                $quantity = (int) $orderLine->quantity;

                $available = (int) $orderLine->getAvailableForReturnAttribute();

                if ($available <= 0) {
                    throw new Exception(
                        "No available quantity of '{$productName}' to return. "
                            . "Already returned: {$orderLine->returned_quantity}."
                    );
                }

                if ($available < $quantity) {
                    throw new Exception(
                        "Cannot return full quantity of '{$productName}'. "
                            . "Available: {$available}, required: {$quantity}."
                    );
                }

                /*
             * Match request item:
             * First by order_line_id, then by array index.
             */
                $userLine = $payloadItemsByLine[$orderLine->id]
                    ?? $requestItems[$index]
                    ?? [];

                $unitPrice = (float) $orderLine->unit_price;

                $lineAmountPaid = round((float) $orderLine->line_total, 2);

                $lineShipping = round(
                    (float) ($orderLine->shipping_charge ?? 0) * $quantity,
                    2
                );

                $itemReason = $userLine['reason'] ?? $returnReason;

                $imagePaths = $userLine['image_paths'] ?? [];

                if (!is_array($imagePaths)) {
                    $imagePaths = [];
                }

                $imagePaths = array_values(array_filter(
                    $imagePaths,
                    fn($path) => is_string($path) && $path !== ''
                ));

                $returnItems[] = [
                    'order_line_id' => $orderLine->id,
                    'product_id'    => $orderLine->product_id,
                    'product_name'  => $productName,
                    'quantity'      => $quantity,
                    'unit_price'    => $unitPrice,
                    'amount_paid'   => $lineAmountPaid,
                    'shipping_paid' => $lineShipping,
                    'reason'        => $itemReason,
                    'image_paths'   => $imagePaths,
                    'return_status' => 'pending',
                ];

                $orderPaidAmount += $lineAmountPaid + $lineShipping;
            }

            if (!empty($nonReturnableItems)) {
                throw new Exception(
                    "The following items are not returnable: "
                        . implode(', ', $nonReturnableItems)
                );
            }

            if (empty($returnItems)) {
                throw new Exception('No valid returnable items found in this order.');
            }

            // 6. Flat 5% deduction
            $orderPaidAmount = round($orderPaidAmount, 2);

            $deductionAmount = round($orderPaidAmount * 0.05, 2);

            $refundTotal = round($orderPaidAmount - $deductionAmount, 2);

            // 7. CV reversal
            $totalCvReversed = $this->calculateCvReversal($order, $returnItems);

            // 8. Normalize general images
            $generalImagePaths = $payload['general_image_paths'] ?? [];

            if (!is_array($generalImagePaths)) {
                $generalImagePaths = [];
            }

            $generalImagePaths = array_values(array_filter(
                $generalImagePaths,
                fn($path) => is_string($path) && $path !== ''
            ));

            /*
         * 9. Prepare general_images JSON structure.
         *
         * This is where item reasons and image paths are saved.
         */
            $generalImagesData = [
                'order_reference' => $order->order_reference,

                'items' => array_map(function ($item) {
                    return [
                        'order_line_id' => $item['order_line_id'],
                        'reason'        => $item['reason'],
                        'image_paths'   => $item['image_paths'],
                    ];
                }, $returnItems),

                'general_image_paths' => $generalImagePaths,
            ];

            // 10. Create return record
            $returnOrder = OrderReturn::create([
                'order_id'               => $order->id,
                'order_line_id'          => $returnItems[0]['order_line_id'],
                'user_id'                => $userId,
                'type'                   => 'return',
                'tracking_id'            => $trackingId,
                'courier'                => $courier,

                // Product/order-line details
                'items'                  => $returnItems,

                // Item reasons, item images and general images
                'general_images'         => $generalImagesData,

                'status'                 => OrderReturn::STATUS_PENDING,
                'reason'                 => $returnReason,
                'refund_subtotal'        => $orderPaidAmount,
                'refund_tax'             => 0,
                'refund_shipping'        => 0,
                'refund_gateway_charges' => $deductionAmount,
                'total_refund_amount'    => $refundTotal,
                'total_cv_reversed'      => $totalCvReversed,
            ]);

            // 11. Update order lines
            foreach ($returnItems as $item) {
                $line = OrderLine::lockForUpdate()->find($item['order_line_id']);

                if (!$line) {
                    continue;
                }

                $currentReturned = (int) ($line->returned_quantity ?? 0);

                $newReturned = $currentReturned + (int) $item['quantity'];

                $line->update([
                    'returned_quantity'   => $newReturned,
                    'return_status'       => 'pending',
                    'delivery_status'     => 'return_pending',
                    'return_requested_at' => now(),
                    'return_reason'       => $item['reason'] ?? $returnReason,
                ]);
            }

            // 12. Sync order statuses
            $this->updateOrderReturnStatus($order);

            $order->update([
                'status' => 'return_pending',
            ]);

            // 13. Notifications
            try {
                $this->sendReturnSms(
                    $userId,
                    "Hi {$order->user->name}! Your return request for order "
                        . "{$order->order_reference} (full order) has been submitted. "
                        . "We will notify you once it is reviewed.",
                    [
                        'event'           => 'return_initiated',
                        'return_id'       => $returnOrder->id,
                        'order_reference' => $order->order_reference,
                    ]
                );
            } catch (\Throwable $e) {
                Log::error('Return SMS failed', [
                    'return_id' => $returnOrder->id,
                    'error'     => $e->getMessage(),
                ]);
            }

            try {
                $this->createReturnNotification($returnOrder, 'pending');
            } catch (\Throwable $e) {
                Log::error('Return notification failed', [
                    'return_id' => $returnOrder->id,
                    'error'     => $e->getMessage(),
                ]);
            }

            try {
                // Mail::to($order->user->email)->send(
                //     new ReturnInitiatedMail(
                //         $returnOrder,
                //         $returnItems,
                //         [
                //             'order_paid' => $orderPaidAmount,
                //             'deduction'  => $deductionAmount,
                //             'total'      => $refundTotal,
                //         ],
                //         $order->user->name ?? 'Customer'
                //     )
                // );
                Mail::mailer('mailgun')->to($order->user->email)->send(
                    new ReturnInitiatedMail(
                        $returnOrder,
                        $returnItems,
                        [
                            'order_paid' => $orderPaidAmount,
                            'deduction'  => $deductionAmount,
                            'total'      => $refundTotal,
                        ],
                        $order->user->name ?? 'Customer'
                    )
                );
            } catch (\Throwable $e) {
                Log::error('Return mail failed', [
                    'return_id' => $returnOrder->id,
                    'error'     => $e->getMessage(),
                ]);
            }

            // 14. Logging
            Log::info('Order-level return initiated', [
                'return_id'        => $returnOrder->id,
                'order_reference'  => $order->order_reference,
                'anchor_order_ref' => $anchorOrder->order_reference,
                'is_replacement'   => (bool) ($order->is_replacement ?? false),
                'user_id'          => $userId,
                'order_paid'       => $orderPaidAmount,
                'deduction_5pct'   => $deductionAmount,
                'total_refund'     => $refundTotal,
                'items_returned'   => count($returnItems),
                'items'            => array_map(fn($item) => [
                    'order_line_id' => $item['order_line_id'],
                    'product_name'  => $item['product_name'],
                    'quantity'      => $item['quantity'],
                    'amount_paid'   => $item['amount_paid'],
                    'status'        => 'pending',
                    'image_count'   => count($item['image_paths'] ?? []),
                ], $returnItems),
            ]);

            // 15. Response
            $freshOrder = $order->fresh(['lines']);

            return [
                'success'             => true,
                'return_id'           => $returnOrder->id,
                'order_id'            => $order->id,
                'order_reference'     => $order->order_reference,
                'order_status'        => $freshOrder->status,
                'order_return_status' => $freshOrder->return_status,
                'status'              => OrderReturn::STATUS_PENDING,

                'message' => 'Return request submitted for the entire order. Admin will review and notify you.',

                'return_window' => [
                    'anchor_order_reference' => $anchorOrder->order_reference,
                    'anchor_dispatched_at'   => $firstDispatchedAt->toIso8601String(),
                    'deadline'               => $returnDeadline->toIso8601String(),
                    'window_days'            => $returnWindowDays,
                    'inherited'              => $anchorOrder->id !== $order->id,
                ],

                'refund_details' => [
                    'order_paid_amount' => $orderPaidAmount,
                    'deduction_percent' => 5,
                    'deduction_amount'  => $deductionAmount,
                    'total_refund'      => $refundTotal,
                    'cv_reversed'       => $totalCvReversed,
                ],

                'items_returned' => array_map(fn($item) => [
                    'order_line_id' => $item['order_line_id'],
                    'product_id'    => $item['product_id'],
                    'product_name'  => $item['product_name'],
                    'quantity'      => $item['quantity'],
                    'unit_price'    => $item['unit_price'],
                    'amount_paid'   => $item['amount_paid'],
                    'return_status' => 'pending',
                    'reason'        => $item['reason'],
                    'image_paths'   => $item['image_paths'] ?? [],
                ], $returnItems),

                'images' => [
                    'general'      => $generalImagePaths,
                    'general_urls' => $this->getImageUrls($generalImagePaths),
                ],
            ];
        });
    }

    // public function initiateReturn(
    //     int $userId,
    //     string $orderReference,
    //     ?string $trackingId,
    //     ?string $courier,
    //     ?string $returnReason,
    //     array $payload
    // ): array {
    //     /*
    //  * ============================================================
    //  * 0. NORMALIZE PAYLOAD
    //  * Accepts either full payload (with general_image_paths + items)
    //  * or a plain array of path strings (backward compat).
    //  * ============================================================
    //  */
    //     $generalImagePaths  = $this->extractGeneralImagePaths($payload);
    //     $payloadItemsByLine = $this->mapPayloadItemsByLine($payload);

    //     return DB::transaction(function () use (
    //         $userId,
    //         $orderReference,
    //         $trackingId,
    //         $courier,
    //         $returnReason,
    //         $generalImagePaths,
    //         $payloadItemsByLine
    //     ) {
    //         /*
    //      * ============================================================
    //      * 1. LOCK ORDER & LOAD LINES
    //      * ============================================================
    //      */
    //         $order = Order::where('order_reference', $orderReference)
    //             ->where('user_id', $userId)
    //             ->lockForUpdate()
    //             ->first();

    //         if (!$order) {
    //             throw new Exception('Order not found or does not belong to this user.');
    //         }

    //         $order->load(['lines.product', 'lines.variant', 'user']);

    //         /*
    //      * ============================================================
    //      * 2. RETURN-WINDOW ANCHOR RESOLUTION
    //      * ============================================================
    //      */
    //         $anchorOrder = $this->getReturnWindowAnchor($order);

    //         if ($anchorOrder->id !== $order->id) {
    //             $anchorOrder->loadMissing('lines');
    //         }

    //         /*
    //      * ============================================================
    //      * 3. DELIVERED ITEMS CHECK
    //      * ============================================================
    //      */
    //         if ($order->lines->isEmpty()) {
    //             throw new Exception('No items found in this order.');
    //         }

    //         $notDeliveredLines = $order->lines->filter(
    //             fn($line) => $line->delivery_status !== 'delivered'
    //         );

    //         if ($notDeliveredLines->isNotEmpty()) {
    //             $items = $notDeliveredLines->map(function ($line) {
    //                 $productName = $line->product?->name ?? "Line #{$line->id}";
    //                 return "{$productName} (Status: {$line->delivery_status})";
    //             })->implode(', ');

    //             throw new Exception(
    //                 "Return is allowed only when all items in the order are delivered. "
    //                     . "Remaining items: {$items}"
    //             );
    //         }

    //         $deliveredLines = $order->lines;

    //         /*
    //      * ============================================================
    //      * 4. RETURN WINDOW CHECK (anchored to ROOT order)
    //      * ============================================================
    //      */
    //         $firstDispatchedAt = $anchorOrder->lines
    //             ->whereNotNull('dispatched_at')
    //             ->min('dispatched_at');

    //         if (!$firstDispatchedAt) {
    //             throw new Exception('Order has not been dispatched yet.');
    //         }

    //         $returnWindowDays  = (int) setting('return_window_days', 30);
    //         $firstDispatchedAt = Carbon::parse($firstDispatchedAt);
    //         $returnDeadline    = $firstDispatchedAt->copy()->addDays($returnWindowDays);

    //         if (now()->gt($returnDeadline)) {
    //             $context = $anchorOrder->id !== $order->id
    //                 ? ' (inherited from original order ' . $anchorOrder->order_reference . ')'
    //                 : '';

    //             throw new Exception(
    //                 "Return window has expired. Returns must be initiated within "
    //                     . "{$returnWindowDays} days from the original dispatch date "
    //                     . "({$firstDispatchedAt->toDateString()}){$context}."
    //             );
    //         }

    //         /*
    //      * ============================================================
    //      * 5. BUILD RETURN ITEMS (FULL ORDER — ALL DELIVERED LINES)
    //      *    + MERGE PER-LINE IMAGES & REASONS FROM PAYLOAD
    //      * ============================================================
    //      */
    //         $returnItems        = [];
    //         $orderPaidAmount    = 0.00;
    //         $nonReturnableItems = [];

    //         foreach ($deliveredLines as $orderLine) {
    //             $productName = $orderLine->product?->name ?? 'Unknown Product';

    //             if ($orderLine->return_status === 'returned') {
    //                 throw new Exception("Item '{$productName}' has already been returned.");
    //             }

    //             if (in_array($orderLine->return_status, ['pending', 'approved'], true)) {
    //                 throw new Exception(
    //                     "Item '{$productName}' already has a pending or approved return request."
    //                 );
    //             }

    //             if ($anchorOrder->id === $order->id && $orderLine->delivered_at) {
    //                 if (now()->diffInDays($orderLine->delivered_at) > $returnWindowDays) {
    //                     throw new Exception(
    //                         "Return window for '{$productName}' has expired "
    //                             . "({$returnWindowDays} days from delivery)."
    //                     );
    //                 }
    //             }

    //             if (!$orderLine->is_returnable) {
    //                 $nonReturnableItems[] = $productName;
    //                 continue;
    //             }

    //             $quantity  = (int) $orderLine->quantity;
    //             $available = (int) $orderLine->getAvailableForReturnAttribute();

    //             if ($available <= 0) {
    //                 throw new Exception(
    //                     "No available quantity of '{$productName}' to return. "
    //                         . "Already returned: {$orderLine->returned_quantity}."
    //                 );
    //             }

    //             if ($available < $quantity) {
    //                 throw new Exception(
    //                     "Cannot return full quantity of '{$productName}'. "
    //                         . "Available: {$available}, required: {$quantity}."
    //                 );
    //             }

    //             $unitPrice      = (float) $orderLine->unit_price;
    //             $lineAmountPaid = round((float) $orderLine->line_total, 2);
    //             $lineShipping   = round((float) ($orderLine->shipping_charge ?? 0) * $quantity, 2);

    //             //  Per-line data from user payload (if provided)
    //             $userLine = $payloadItemsByLine->get($orderLine->id);

    //             $returnItems[] = [
    //                 'order_line_id' => $orderLine->id,
    //                 'product_id'    => $orderLine->product_id,
    //                 'product_name'  => $productName,
    //                 'quantity'      => $quantity,
    //                 'unit_price'    => $unitPrice,
    //                 'amount_paid'   => $lineAmountPaid,
    //                 'shipping_paid' => $lineShipping,
    //                 'reason'        => $userLine['reason'] ?? $returnReason,
    //                 'image_paths'   => $userLine['image_paths'] ?? [],
    //                 'return_status' => 'pending',
    //             ];

    //             $orderPaidAmount += $lineAmountPaid + $lineShipping;
    //         }

    //         if (!empty($nonReturnableItems)) {
    //             throw new Exception(
    //                 "The following items are not returnable: "
    //                     . implode(', ', $nonReturnableItems)
    //             );
    //         }

    //         if (empty($returnItems)) {
    //             throw new Exception('No valid returnable items found in this order.');
    //         }

    //         /*
    //      * ============================================================
    //      * 6. FLAT 5% DEDUCTION
    //      * ============================================================
    //      */
    //         $orderPaidAmount = round($orderPaidAmount, 2);
    //         $deductionAmount = round($orderPaidAmount * 0.05, 2);
    //         $refundTotal     = round($orderPaidAmount - $deductionAmount, 2);

    //         /*
    //      * ============================================================
    //      * 7. CV REVERSAL
    //      * ============================================================
    //      */
    //         $totalCvReversed = $this->calculateCvReversal($order, $returnItems);

    //         /*
    //      * ============================================================
    //      * 8. GENERAL IMAGES SANITIZE (already sanitized by normalizer,
    //      *    but keep defensive check)
    //      * ============================================================
    //      */
    //         if (!is_array($generalImagePaths)) {
    //             $generalImagePaths = [];
    //         }

    //         $generalImagePaths = array_values(array_filter(
    //             $generalImagePaths,
    //             fn($p) => is_string($p) && $p !== ''
    //         ));

    //         /*
    //      * ============================================================
    //      * 9. CREATE RETURN RECORD
    //      * ============================================================
    //      */
    //         $returnOrder = OrderReturn::create([
    //             'order_id'               => $order->id,
    //             'order_line_id'          => $returnItems[0]['order_line_id'],
    //             'user_id'                => $userId,
    //             'type'                   => 'return',
    //             'tracking_id'            => $trackingId,
    //             'courier'                => $courier,
    //             'items'                  => $returnItems,
    //             'status'                 => OrderReturn::STATUS_PENDING,
    //             'reason'                 => $returnReason,
    //             'general_images'         => $generalImagePaths,
    //             'refund_subtotal'        => $orderPaidAmount,
    //             'refund_tax'             => 0,
    //             'refund_shipping'        => 0,
    //             'refund_gateway_charges' => $deductionAmount,
    //             'total_refund_amount'    => $refundTotal,
    //             'total_cv_reversed'      => $totalCvReversed,
    //         ]);

    //         /*
    //      * ============================================================
    //      * 10. UPDATE ORDER LINES → return_pending
    //      * ============================================================
    //      */
    //         foreach ($returnItems as $item) {
    //             $line = OrderLine::lockForUpdate()->find($item['order_line_id']);

    //             if (!$line) {
    //                 continue;
    //             }

    //             $currentReturned = (int) ($line->returned_quantity ?? 0);
    //             $newReturned     = $currentReturned + (int) $item['quantity'];

    //             $line->update([
    //                 'returned_quantity'   => $newReturned,
    //                 'return_status'       => 'pending',
    //                 'delivery_status'     => 'return_pending',
    //                 'return_requested_at' => now(),
    //                 'return_reason'       => $item['reason'] ?? $returnReason,
    //             ]);
    //         }

    //         /*
    //      * ============================================================
    //      * 11. SYNC ORDER STATUSES
    //      * ============================================================
    //      */
    //         $this->updateOrderReturnStatus($order);

    //         if (method_exists($order, 'updateOrderStatus')) {
    //             $order->update([
    //                 'status' => 'return_pending',
    //             ]);
    //         }

    //         /*
    //      * ============================================================
    //      * 12. NOTIFICATIONS (NON-BLOCKING)
    //      * ============================================================
    //      */
    //         try {
    //             $this->sendReturnSms(
    //                 $userId,
    //                 "Hi {$order->user->name}! Your return request for order {$order->order_reference} "
    //                     . "(full order) has been submitted. We will notify you once it is reviewed.",
    //                 [
    //                     'event'           => 'return_initiated',
    //                     'return_id'       => $returnOrder->id,
    //                     'order_reference' => $order->order_reference,
    //                 ]
    //             );
    //         } catch (\Throwable $e) {
    //             Log::error('Return SMS failed', [
    //                 'return_id' => $returnOrder->id,
    //                 'error'     => $e->getMessage(),
    //             ]);
    //         }

    //         try {
    //             $this->createReturnNotification($returnOrder, 'pending');
    //         } catch (\Throwable $e) {
    //             Log::error('Return notification failed', [
    //                 'return_id' => $returnOrder->id,
    //                 'error'     => $e->getMessage(),
    //             ]);
    //         }

    //         try {
    //             Mail::to($order->user->email)->send(
    //                 new ReturnInitiatedMail(
    //                     $returnOrder,
    //                     $returnItems,
    //                     [
    //                         'order_paid' => $orderPaidAmount,
    //                         'deduction'  => $deductionAmount,
    //                         'total'      => $refundTotal,
    //                     ],
    //                     $order->user->name ?? 'Customer'
    //                 )
    //             );
    //         } catch (\Throwable $e) {
    //             Log::error('Return mail failed', [
    //                 'return_id' => $returnOrder->id,
    //                 'error'     => $e->getMessage(),
    //             ]);
    //         }

    //         /*
    //      * ============================================================
    //      * 13. LOGGING
    //      * ============================================================
    //      */
    //         Log::info('Order-level return initiated', [
    //             'return_id'        => $returnOrder->id,
    //             'order_reference'  => $order->order_reference,
    //             'anchor_order_ref' => $anchorOrder->order_reference,
    //             'is_replacement'   => (bool) ($order->is_replacement ?? false),
    //             'user_id'          => $userId,
    //             'order_paid'       => $orderPaidAmount,
    //             'deduction_5pct'   => $deductionAmount,
    //             'total_refund'     => $refundTotal,
    //             'items_returned'   => count($returnItems),
    //             'items'            => array_map(fn($item) => [
    //                 'order_line_id' => $item['order_line_id'],
    //                 'product_name'  => $item['product_name'],
    //                 'quantity'      => $item['quantity'],
    //                 'amount_paid'   => $item['amount_paid'],
    //                 'status'        => 'pending',
    //                 'image_count'   => count($item['image_paths'] ?? []),
    //             ], $returnItems),
    //         ]);

    //         /*
    //      * ============================================================
    //      * 14. RESPONSE
    //      * ============================================================
    //      */
    //         $freshOrder = $order->fresh(['lines']);

    //         return [
    //             'success'             => true,
    //             'return_id'           => $returnOrder->id,
    //             'order_id'            => $order->id,
    //             'order_reference'     => $order->order_reference,
    //             'order_status'        => $freshOrder->status,
    //             'order_return_status' => $freshOrder->return_status,
    //             'status'              => OrderReturn::STATUS_PENDING,
    //             'message'             => 'Return request submitted for the entire order. Admin will review and notify you.',
    //             'return_window'       => [
    //                 'anchor_order_reference' => $anchorOrder->order_reference,
    //                 'anchor_dispatched_at'   => $firstDispatchedAt->toIso8601String(),
    //                 'deadline'               => $returnDeadline->toIso8601String(),
    //                 'window_days'            => $returnWindowDays,
    //                 'inherited'              => $anchorOrder->id !== $order->id,
    //             ],
    //             'refund_details'      => [
    //                 'order_paid_amount' => $orderPaidAmount,
    //                 'deduction_percent' => 5,
    //                 'deduction_amount'  => $deductionAmount,
    //                 'total_refund'      => $refundTotal,
    //                 'cv_reversed'       => $totalCvReversed,
    //             ],
    //             'items_returned'      => array_map(fn($item) => [
    //                 'order_line_id' => $item['order_line_id'],
    //                 'product_id'    => $item['product_id'],
    //                 'product_name'  => $item['product_name'],
    //                 'quantity'      => $item['quantity'],
    //                 'unit_price'    => $item['unit_price'],
    //                 'amount_paid'   => $item['amount_paid'],
    //                 'return_status' => 'pending',
    //                 'reason'        => $item['reason'],
    //                 'image_paths'   => $item['image_paths'] ?? [],
    //             ], $returnItems),
    //             'images'              => [
    //                 'general'      => $generalImagePaths,
    //                 'general_urls' => $this->getImageUrls($generalImagePaths),
    //             ],
    //         ];
    //     });
    // }

    protected function sendReturnSms(?int $userId, string $message, array $context = []): void
    {
        if (!$userId) return;

        $phone = User::find($userId)?->phone;

        if (!$phone) return;

        try {
            app(\App\Services\TwilioSmsService::class)->send($phone, $message);
        } catch (\Throwable $e) {
            Log::error('Return SMS failed', array_merge($context, [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]));
        }
    }

    /**
     * Resolve the order whose dispatched_at anchors the return window.
     *
     * Replacement orders inherit the ORIGINAL (root) order's window —
     * they never get a fresh 30-day window, preventing infinite
     * replacement loops (A → A-R1 → A-R2 → ...).
     */
    protected function getReturnWindowAnchor(Order $order): Order
    {
        if (!$order->is_replacement || !$order->parent_order_id) {
            return $order;
        }

        $root  = $order;
        $depth = 0;

        // Safety: cap traversal to prevent infinite loop on corrupt data
        while ($root->is_replacement && $root->parent_order_id && $depth < 10) {
            $parent = Order::find($root->parent_order_id);
            if (!$parent) {
                break;
            }
            $root = $parent;
            $depth++;
        }

        return $root;
    }

    public function cancelReturn(int $userId, int $returnId): array
    {
        /*
     * Find the return request belonging to this user.
     */
        $returnOrder = OrderReturn::where('id', $returnId)
            ->where('user_id', $userId)
            ->first();

        if (!$returnOrder) {
            throw new Exception('Return request not found or does not belong to this user.');
        }

        /*
     * Only pending returns can be cancelled by the customer.
     * (Approved/rejected/completed returns should be handled by admin.)
     */
        if ($returnOrder->status != OrderReturn::STATUS_PENDING) {
            throw new Exception(
                "Only pending return requests can be cancelled. Current status: {$returnOrder->status}."
            );
        }

        /*
     * Load the parent order.
     */
        $order = $returnOrder->order;

        if (!$order) {
            throw new Exception('Associated order not found.');
        }

        return DB::transaction(function () use ($returnOrder, $order, $userId) {

            $returnItems = $returnOrder->items ?? [];

            /*
         * Restore each order line back to delivered.
         */
            foreach ($returnItems as $item) {
                $orderLine = OrderLine::find($item['order_line_id'] ?? null);

                if (!$orderLine) {
                    continue;
                }

                /*
             * Roll back returned_quantity that was added at initiate.
             */
                $currentReturnedQty = (int) ($orderLine->returned_quantity ?? 0);
                $newReturnedQty = max(0, $currentReturnedQty - (int) ($item['quantity'] ?? 0));

                $orderLine->update([
                    'returned_quantity'    => $newReturnedQty,
                    'return_status'        => 'cancelled',
                    'delivery_status'      => 'delivered',
                    'return_requested_at'  => null,
                    'return_reason'        => null,
                ]);
            }

            /*
         * Mark the return request as cancelled.
         */
            $returnOrder->update([
                'status' => OrderReturn::STATUS_CANCELLED,
            ]);

            /*
         * Recalculate order-level return status.
         */
            $this->updateOrderReturnStatus($order);
            $order->update([
                'status' => 'delivered',
            ]);
            // $this->updateOrderMainStatus($order);

            /*
         * Notify.
         */
            $this->createReturnNotification(
                $returnOrder,
                OrderReturn::STATUS_CANCELLED
            );

            Log::info('Return request cancelled', [
                'return_id'        => $returnOrder->id,
                'order_reference'  => $order->order_reference,
                'user_id'          => $userId,
                'cancelled_items'  => array_map(fn($i) => [
                    'order_line_id' => $i['order_line_id'] ?? null,
                    'product_name'  => $i['product_name'] ?? 'Unknown',
                    'quantity'      => $i['quantity'] ?? 0,
                ], $returnItems),
            ]);

            return [
                'success'         => true,
                'return_id'       => $returnOrder->id,
                'order_id'        => $order->id,
                'order_reference' => $order->order_reference,
                'return_status'   => OrderReturn::STATUS_CANCELLED,
                'order_status'    => $order->fresh()->status,
                'order_return_status' => $order->fresh()->return_status,
                'message'         => 'Return request cancelled successfully. Items are back to delivered status.',
                'items_restored'  => array_map(fn($i) => [
                    'order_line_id'  => $i['order_line_id'] ?? null,
                    'product_name'   => $i['product_name'] ?? 'Unknown',
                    'quantity'       => $i['quantity'] ?? 0,
                    'delivery_status' => 'delivered',
                    'return_status'  => 'cancelled',
                ], $returnItems),
            ];
        });
    }
    /**
     * Update the order's delivery status based on all its lines.
     */
    // private function updateOrderDeliveryStatus(Order $order): void
    // {
    //     $lines = $order->lines;
    //     $totalLines = $lines->count();

    //     if ($totalLines === 0) {
    //         $order->update(['delivery_status' => 'pending']);
    //         return;
    //     }

    //     $statusCounts = [
    //         'pending' => 0,
    //         'shipped' => 0,
    //         'delivered' => 0,
    //         'cancelled' => 0,
    //     ];

    //     foreach ($lines as $line) {
    //         $status = $line->delivery_status ?? 'pending';
    //         if (isset($statusCounts[$status])) {
    //             $statusCounts[$status]++;
    //         }
    //     }

    //     // Determine overall order delivery status
    //     $deliveryStatus = 'pending';

    //     // If all items are delivered
    //     if ($statusCounts['delivered'] === $totalLines) {
    //         $deliveryStatus = 'delivered';
    //     }
    //     // If some items are delivered
    //     elseif ($statusCounts['delivered'] > 0) {
    //         $deliveryStatus = 'partial_delivered';
    //     }
    //     // If all items are shipped
    //     elseif ($statusCounts['shipped'] === $totalLines) {
    //         $deliveryStatus = 'shipped';
    //     }
    //     // If some items are shipped
    //     elseif ($statusCounts['shipped'] > 0) {
    //         $deliveryStatus = 'processing'; // Mixed pending and shipped
    //     }

    //     $order->update(['delivery_status' => $deliveryStatus]);
    // }
    private function updateOrderDeliveryStatus(Order $order): void
    {
        $allLines = $order->lines;
        $totalLines = $allLines->count();

        if ($totalLines === 0) {
            $order->update(['delivery_status' => 'pending']);
            return;
        }

        // Get active lines (excluding returned and cancelled)
        $activeLines = $allLines->filter(function ($line) {
            return !in_array($line->delivery_status, ['returned', 'cancelled']);
        });

        $activeCount = $activeLines->count();

        if ($activeCount === 0) {
            $order->update(['delivery_status' => 'returned']);
            return;
        }

        // Count delivery statuses (including return_pending)
        $deliveryCounts = [
            'pending' => 0,
            'confirmed' => 0,
            'dispatched' => 0,
            'shipped' => 0,
            'delivered' => 0,
            'return_pending' => 0,
        ];

        foreach ($activeLines as $line) {
            $status = $line->delivery_status ?? 'pending';
            if (isset($deliveryCounts[$status])) {
                $deliveryCounts[$status]++;
            }
        }

        $deliveryStatus = 'pending';

        // Check if any return_pending exists
        if ($deliveryCounts['return_pending'] > 0) {
            // For delivery_status, we want to show the delivery progress
            // Return pending items should not affect delivery status negatively
            // Remove return_pending from active count for delivery determination
            $activeWithoutReturn = $activeCount - $deliveryCounts['return_pending'];

            if ($activeWithoutReturn === 0) {
                $deliveryStatus = 'pending'; // All items are pending return
            } elseif ($deliveryCounts['delivered'] === $activeWithoutReturn && $deliveryCounts['return_pending'] > 0) {
                $deliveryStatus = 'partial_delivered';
            } else {
                // Fall back to normal logic but exclude return_pending from count
                $normalActiveCount = $activeWithoutReturn;
                $deliveredCount = $deliveryCounts['delivered'];
                $shippedCount = $deliveryCounts['shipped'];
                $dispatchedCount = $deliveryCounts['dispatched'];
                $confirmedCount = $deliveryCounts['confirmed'];
                $pendingCount = $deliveryCounts['pending'];

                if ($normalActiveCount === 0) {
                    $deliveryStatus = 'pending';
                } elseif ($deliveredCount === $normalActiveCount) {
                    $deliveryStatus = 'delivered';
                } elseif ($deliveredCount > 0) {
                    $deliveryStatus = 'partial_delivered';
                } elseif ($shippedCount === $normalActiveCount) {
                    $deliveryStatus = 'shipped';
                } elseif ($shippedCount > 0) {
                    $deliveryStatus = 'partial_shipped';
                } elseif ($dispatchedCount === $normalActiveCount) {
                    $deliveryStatus = 'dispatched';
                } elseif ($dispatchedCount > 0) {
                    $deliveryStatus = 'partial_dispatched';
                } elseif ($confirmedCount === $normalActiveCount) {
                    $deliveryStatus = 'confirmed';
                } elseif ($confirmedCount > 0) {
                    $deliveryStatus = 'partial_confirmed';
                } else {
                    $deliveryStatus = 'pending';
                }
            }
        } else {
            // No return_pending, use original logic
            if ($deliveryCounts['delivered'] === $activeCount) {
                $deliveryStatus = 'delivered';
            } elseif ($deliveryCounts['delivered'] > 0) {
                $deliveryStatus = 'partial_delivered';
            } elseif ($deliveryCounts['shipped'] === $activeCount) {
                $deliveryStatus = 'shipped';
            } elseif ($deliveryCounts['shipped'] > 0) {
                $deliveryStatus = 'partial_shipped';
            } elseif ($deliveryCounts['dispatched'] === $activeCount) {
                $deliveryStatus = 'dispatched';
            } elseif ($deliveryCounts['dispatched'] > 0) {
                $deliveryStatus = 'partial_dispatched';
            } elseif ($deliveryCounts['confirmed'] === $activeCount) {
                $deliveryStatus = 'confirmed';
            } elseif ($deliveryCounts['confirmed'] > 0) {
                $deliveryStatus = 'partial_confirmed';
            }
        }

        $order->update(['delivery_status' => $deliveryStatus]);
    }

    /**
     * Update the order's return status based on all its lines.
     */
    // private function updateOrderReturnStatus(Order $order): void
    // {
    //     $lines = $order->lines;
    //     $totalLines = $lines->count();
    //     $deliveredLines = $lines->where('delivery_status', 'delivered')->count();

    //     if ($totalLines === 0 || $deliveredLines === 0) {
    //         $order->update(['return_status' => 'none']);
    //         return;
    //     }

    //     $statusCounts = [
    //         'pending' => 0,
    //         'approved' => 0,
    //         'rejected' => 0,
    //         'returned' => 0,
    //         'none' => 0,
    //     ];

    //     foreach ($lines as $line) {
    //         // Only consider delivered items for return status
    //         if ($line->delivery_status !== 'delivered') {
    //             continue;
    //         }

    //         $status = $line->return_status ?? 'none';
    //         if (isset($statusCounts[$status])) {
    //             $statusCounts[$status]++;
    //         }
    //     }

    //     $deliveredCount = array_sum($statusCounts);

    //     // Determine overall order return status
    //     $returnStatus = 'none';

    //     // If all delivered items are returned
    //     if ($statusCounts['returned'] === $deliveredCount && $deliveredCount > 0) {
    //         $returnStatus = 'fully_returned';
    //     }
    //     // If some delivered items are returned
    //     elseif ($statusCounts['returned'] > 0) {
    //         // Check if any other statuses exist among delivered items
    //         if ($statusCounts['pending'] > 0) {
    //             $returnStatus = 'partial_pending';
    //         } elseif ($statusCounts['approved'] > 0) {
    //             $returnStatus = 'partial_approved';
    //         } elseif ($statusCounts['rejected'] > 0) {
    //             $returnStatus = 'partial_rejected';
    //         } else {
    //             $returnStatus = 'partial_return';
    //         }
    //     }
    //     // If no items are returned but some are pending/approved/rejected
    //     elseif ($statusCounts['pending'] > 0) {
    //         $returnStatus = 'pending';
    //     } elseif ($statusCounts['approved'] > 0) {
    //         $returnStatus = 'approved';
    //     } elseif ($statusCounts['rejected'] > 0) {
    //         $returnStatus = 'rejected';
    //     }

    //     $order->update(['return_status' => $returnStatus]);
    // }
    private function updateOrderReturnStatus(Order $order): void
    {
        $lines = $order->lines;
        $totalLines = $lines->count();

        // Count returned items
        $returnedCount = $lines->where('delivery_status', 'returned')->count();
        $pendingReturns = $lines->where('return_status', 'pending')->count();
        $approvedReturns = $lines->where('return_status', 'approved')->count();
        $rejectedReturns = $lines->where('return_status', 'rejected')->count();

        // Count delivered items (active + returned)
        $deliveredCount = $lines->where('delivery_status', 'delivered')->count();
        $returnedDeliveredCount = $lines->where('delivery_status', 'returned')->count();
        $totalDelivered = $deliveredCount + $returnedDeliveredCount;

        if ($totalLines === 0 || $totalDelivered === 0) {
            $order->update(['return_status' => 'none']);
            return;
        }

        $returnStatus = 'none';

        // If all delivered items are returned
        if ($returnedCount === $totalDelivered && $totalDelivered > 0) {
            $returnStatus = 'fully_returned';
        }
        // If some delivered items are returned
        elseif ($returnedCount > 0) {
            if ($pendingReturns > 0) {
                $returnStatus = 'partial_pending';
            } elseif ($approvedReturns > 0) {
                $returnStatus = 'partial_approved';
            } elseif ($rejectedReturns > 0) {
                $returnStatus = 'partial_rejected';
            } else {
                $returnStatus = 'partial_returned';
            }
        }
        // If no items are returned but some are pending/approved/rejected
        elseif ($pendingReturns > 0) {
            $returnStatus = 'pending';
        } elseif ($approvedReturns > 0) {
            $returnStatus = 'approved';
        } elseif ($rejectedReturns > 0) {
            $returnStatus = 'rejected';
        }

        $order->update(['return_status' => $returnStatus]);
    }

    /**
     * Convert stored image paths into public URLs.
     */
    private function getImageUrls(array $paths): array
    {
        return array_values(
            array_map(
                function ($path) {

                    if (empty($path)) {
                        return null;
                    }

                    /*
                     * Already a URL.
                     */
                    if (
                        str_starts_with(
                            $path,
                            'http://'
                        ) ||
                        str_starts_with(
                            $path,
                            'https://'
                        )
                    ) {
                        return $path;
                    }

                    return asset(
                        'storage/' . ltrim($path, '/')
                    );
                },
                $paths
            )
        );
    }

    /**
     * Admin: Get all return requests
     */


    /**
     * Get user's return requests
     */
    public function getUserReturns(int $userId): array
    {
        $returns = OrderReturn::where('user_id', $userId)
            ->with('order')
            ->orderBy('created_at', 'desc')
            ->get();

        return $returns->map(function ($return) {
            return [
                'id' => $return->id,
                'order_reference' => $return->order->order_reference ?? null,
                'status' => $return->status,
                'items' => $return->return_items_with_details,
                'refund_amount' => (float) $return->total_refund_amount,
                'reason' => $return->reason,
                'admin_notes' => $return->admin_notes,
                'rejection_reason' => $return->rejection_reason,
                'created_at' => $return->created_at->toDateTimeString(),
                'approved_at' => $return->approved_at?->toDateTimeString(),
                'completed_at' => $return->completed_at?->toDateTimeString(),
            ];
        })->toArray();
    }

    /**
     * Get single return details for user
     */
    public function getUserReturn(int $userId, int $returnId): ?array
    {
        $return = OrderReturn::with(['order'])
            ->where('user_id', $userId)
            ->find($returnId);

        if (!$return) {
            return null;
        }

        return [
            'id' => $return->id,
            'order_reference' => $return->order->order_reference ?? null,
            'status' => $return->status,
            'items' => $return->return_items_with_details,
            'refund_details' => [
                'subtotal' => (float) $return->refund_subtotal,
                'tax' => (float) $return->refund_tax,
                'shipping' => (float) $return->refund_shipping,
                'total' => (float) $return->total_refund_amount - $return->refund_shipping,
            ],
            'reason' => $return->reason,
            'admin_notes' => $return->admin_notes,
            'rejection_reason' => $return->rejection_reason,
            'created_at' => $return->created_at->toDateTimeString(),
            'approved_at' => $return->approved_at?->toDateTimeString(),
            'completed_at' => $return->completed_at?->toDateTimeString(),
        ];
    }

    private function buildOrderLineTimeline($line): array
    {
        return [
            'created_at'                => optional($line->created_at)->toDateTimeString(),
            'dispatched_at'             => optional($line->dispatched_at)->toDateTimeString(),
            'shipped_at'                => optional($line->shipped_at)->toDateTimeString(),
            'delivered_at'              => optional($line->delivered_at)->toDateTimeString(),
            'cancellation_requested_at' => optional($line->cancellation_requested_at)->toDateTimeString(),
            'cancelled_at'              => optional($line->cancelled_at)->toDateTimeString(),
            'cancellation_rejected_at'  => optional($line->cancellation_rejected_at)->toDateTimeString(),
            'return_requested_at'       => optional($line->return_requested_at)->toDateTimeString(),
            'return_approved_at'        => optional($line->return_approved_at)->toDateTimeString(),
            'return_rejected_at'        => optional($line->return_rejected_at)->toDateTimeString(),
            'return_completed_at'       => optional($line->return_completed_at)->toDateTimeString(),
            'buyback_requested_at'      => optional($line->buyback_requested_at)->toDateTimeString(),
            'buyback_approved_at'       => optional($line->buyback_approved_at)->toDateTimeString(),
            'buyback_rejected_at'       => optional($line->buyback_rejected_at)->toDateTimeString(),
            'buyback_refunded_at'       => optional($line->buyback_refunded_at)->toDateTimeString(),
        ];
    }
    // public function getReturnsForAdmin(?string $status = null): array
    // {
    //     $query = OrderReturn::with([
    //         'order',
    //         'user',
    //         'order.lines',
    //         'refund',
    //     ])->orderBy('created_at', 'desc');

    //     if ($status && in_array($status, ['pending', 'approved', 'rejected', 'received', 'completed'])) {
    //         $query->where('status', $status);
    //     }

    //     $returns = $query->get();

    //     return [
    //         'total'     => $returns->count(),
    //         'pending'   => $returns->where('status', 'pending')->count(),
    //         'approved'  => $returns->where('status', 'approved')->count(),
    //         'rejected'  => $returns->where('status', 'rejected')->count(),
    //         'completed' => $returns->where('status', 'completed')->count(),
    //         'data'      => $returns->map(function ($return) {

    //             $refund = $return->refund;

    //             // ----- Decode items JSON safely -----
    //             $items = $return->items;
    //             if (is_string($items)) {
    //                 $items = json_decode($items, true) ?: [];
    //             }
    //             if (!is_array($items)) {
    //                 $items = [];
    //             }

    //             $itemLineIds = collect($items)
    //                 ->pluck('order_line_id')
    //                 ->filter()
    //                 ->unique()
    //                 ->values()
    //                 ->all();

    //             if (empty($itemLineIds) && $return->order_line_id) {
    //                 $itemLineIds = [$return->order_line_id];
    //             }

    //             // ----- SIMPLE FLAT 5% DEDUCTION -----
    //             $orderPaidAmount = (float) $return->refund_subtotal;
    //             $deductionAmount = round($orderPaidAmount * 0.05, 2);
    //             $refundTotal     = round($orderPaidAmount - $deductionAmount, 2);

    //             // ----- Timeline -----
    //             $linesTimeline = [];
    //             if ($return->order && $return->order->lines) {
    //                 $returnedLines = $return->order->lines->whereIn('id', $itemLineIds);

    //                 foreach ($returnedLines as $line) {
    //                     $matchedItem = collect($items)->firstWhere('order_line_id', $line->id);

    //                     $linesTimeline[] = [
    //                         'line_id'         => $line->id,
    //                         'is_inventory_back' => $line->is_inventory_back,
    //                         'item_reference'  => $line->item_reference_id,
    //                         'product_id'      => $line->product_id,
    //                         'variant_id'      => $line->variant_id,
    //                         'quantity'        => $line->quantity,
    //                         'returned_qty'    => $line->returned_quantity,
    //                         'delivery_status' => $line->delivery_status,
    //                         'return_status'   => $line->return_status,
    //                         'unit_price'      => (float) $line->unit_price,
    //                         'line_total'      => (float) $line->line_total,
    //                         'timeline'        => $this->buildOrderLineTimeline($line),

    //                         'return_item'     => $matchedItem ? [
    //                             'product_name'  => $matchedItem['product_name']  ?? null,
    //                             'quantity'      => $matchedItem['quantity']      ?? null,
    //                             'unit_price'    => $matchedItem['unit_price']    ?? null,
    //                             'amount_paid'   => $matchedItem['amount_paid']   ?? null,
    //                             'reason'        => $matchedItem['reason']        ?? null,
    //                             'image_paths'   => $matchedItem['image_paths']   ?? [],
    //                             'return_status' => $matchedItem['return_status'] ?? null,
    //                         ] : null,
    //                     ];
    //                 }
    //             }

    //             return [
    //                 'id'                     => $return->id,
    //                 'type'                   => $return->type,
    //                 'return_method'          => $return->return_method,
    //                 'refunded_amount'        => $refund ? (float) $refund->amount : null,
    //                 'tracking_id'            => $return->tracking_id,
    //                 'courier'                => $return->courier,
    //                 'order_reference'        => $return->order->order_reference ?? null,
    //                 'payment_gateway'        => $return->order->payment_gateway ?? null,
    //                 'user'                   => $return->user ? [
    //                     'id'           => $return->user->id,
    //                     'name'         => $return->user->full_name,
    //                     'email'        => $return->user->email,
    //                     'account_type' => $return->user->account_type,
    //                 ] : null,
    //                 'status'                 => $return->status,
    //                 'resolution'             => $return->resolution,
    //                 'reason'                 => $return->reason,

    //                 'items_count'            => collect($items)->sum('quantity'),

    //                 // ----- SIMPLE REFUND FIELDS -----
    //                 'order_paid_amount'      => $orderPaidAmount,
    //                 'deduction_percent'      => 5,
    //                 'deduction_amount'       => $deductionAmount,
    //                 'refund_amount'          => $refundTotal,

    //                 'refund_status'          => $return->refund_status,
    //                 'refund_approval_status' => $return->refund_approval_status,
    //                 'refund_transaction_id'  => $return->refund_transaction_id,
    //                 'refund_processed_at'    => optional($return->refund_processed_at)->toDateTimeString(),

    //                 'can_approve'            => $return->canApprove(),
    //                 'can_reject'             => $return->canReject(),

    //                 'approved_at'            => optional($return->approved_at)->toDateTimeString(),
    //                 'received_at'            => optional($return->received_at)->toDateTimeString(),
    //                 'completed_at'           => optional($return->completed_at)->toDateTimeString(),
    //                 'created_at'             => $return->created_at->toDateTimeString(),
    //                 'updated_at'             => $return->updated_at->toDateTimeString(),

    //                 'order_lines_timeline'   => $linesTimeline,

    //                 'refund_info'            => $refund ? [
    //                     'id'                => $refund->id,
    //                     'amount'            => (float) $refund->amount,
    //                     'status'            => $refund->status,
    //                     'gateway_reference' => $refund->gateway_reference,
    //                     'refund_method'     => $refund->refund_method,
    //                     'deduction_breakdown' => $refund->deduction_breakdown ?? null,
    //                     'notes'             => $refund->notes,
    //                     'approved_by'       => $refund->approved_by,
    //                     'completed_at'      => optional($refund->completed_at)->toDateTimeString(),
    //                     'created_at'        => $refund->created_at->toDateTimeString(),
    //                 ] : null,
    //             ];
    //         }),
    //     ];
    // }

    public function getReturnsForAdmin(?string $status = null): array
    {
        $query = OrderReturn::with([
            'order',
            'user',
            'order.lines',
            'refund',
        ])->orderBy('created_at', 'desc');

        if ($status && in_array($status, ['pending', 'approved', 'rejected', 'received', 'completed'])) {
            $query->where('status', $status);
        }

        $returns = $query->get();

        return [
            'total'     => $returns->count(),
            'pending'   => $returns->where('status', 'pending')->count(),
            'approved'  => $returns->where('status', 'approved')->count(),
            'rejected'  => $returns->where('status', 'rejected')->count(),
            'completed' => $returns->where('status', 'completed')->count(),

            'data' => $returns->map(function ($return) {

                $refund = $return->refund;

                // Decode order items JSON
                $items = $return->items;

                if (is_string($items)) {
                    $items = json_decode($items, true) ?: [];
                }

                if (!is_array($items)) {
                    $items = [];
                }

                // Decode general_images JSON
                $generalImagesData = $return->general_images;

                if (is_string($generalImagesData)) {
                    $generalImagesData = json_decode($generalImagesData, true) ?: [];
                }

                if (!is_array($generalImagesData)) {
                    $generalImagesData = [];
                }

                // Request details stored inside general_images.items
                $requestItems = $generalImagesData['items'] ?? [];

                if (!is_array($requestItems)) {
                    $requestItems = [];
                }

                // Merge reason and image_paths into order items
                foreach ($items as $index => &$item) {
                    $requestItem = $requestItems[$index] ?? [];

                    $item['reason'] = $requestItem['reason'] ?? null;

                    $imagePaths = $requestItem['image_paths'] ?? [];

                    if (!is_array($imagePaths)) {
                        $imagePaths = [];
                    }

                    $item['image_paths'] = array_map(function ($path) {
                        if (filter_var($path, FILTER_VALIDATE_URL)) {
                            return $path;
                        }

                        return asset('storage/' . ltrim($path, '/'));
                    }, $imagePaths);
                }

                unset($item);

                // General images only
                $generalImagePaths = $generalImagesData['general_image_paths'] ?? [];

                if (!is_array($generalImagePaths)) {
                    $generalImagePaths = [];
                }

                $generalImageUrls = array_map(function ($path) {
                    if (filter_var($path, FILTER_VALIDATE_URL)) {
                        return $path;
                    }

                    return asset('storage/' . ltrim($path, '/'));
                }, $generalImagePaths);

                $itemLineIds = collect($items)
                    ->pluck('order_line_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if (empty($itemLineIds) && $return->order_line_id) {
                    $itemLineIds = [$return->order_line_id];
                }

                // SIMPLE FLAT 5% DEDUCTION
                $orderPaidAmount = (float) $return->refund_subtotal;
                $deductionAmount = round($orderPaidAmount * 0.05, 2);
                $refundTotal = round($orderPaidAmount - $deductionAmount, 2);

                // Timeline
                $linesTimeline = [];

                if ($return->order && $return->order->lines) {
                    $returnedLines = $return->order->lines->whereIn('id', $itemLineIds);

                    foreach ($returnedLines as $line) {
                        $matchedItem = collect($items)->firstWhere('order_line_id', $line->id);

                        $linesTimeline[] = [
                            'line_id'           => $line->id,
                            'is_inventory_back' => $line->is_inventory_back,
                            'item_reference'    => $line->item_reference_id,
                            'product_id'        => $line->product_id,
                            'variant_id'        => $line->variant_id,
                            'quantity'           => $line->quantity,
                            'returned_qty'       => $line->returned_quantity,
                            'delivery_status'    => $line->delivery_status,
                            'return_status'      => $line->return_status,
                            'unit_price'         => (float) $line->unit_price,
                            'line_total'         => (float) $line->line_total,
                            'timeline'           => $this->buildOrderLineTimeline($line),

                            'return_item' => $matchedItem ? [
                                'product_name'  => $matchedItem['product_name'] ?? null,
                                'quantity'      => $matchedItem['quantity'] ?? null,
                                'unit_price'    => $matchedItem['unit_price'] ?? null,
                                'amount_paid'   => $matchedItem['amount_paid'] ?? null,
                                'reason'        => $matchedItem['reason'] ?? null,
                                'image_paths'   => $matchedItem['image_paths'] ?? [],
                                'return_status' => $matchedItem['return_status'] ?? null,
                            ] : null,
                        ];
                    }
                }

                return [
                    'id'                     => $return->id,
                    'type'                   => $return->type,
                    'return_method'          => $return->return_method,
                    'refunded_amount'        => $refund ? (float) $refund->amount : null,
                    'tracking_id'            => $return->tracking_id,
                    'courier'                => $return->courier,
                    'order_reference'        => $return->order->order_reference ?? null,
                    'payment_gateway'        => $return->order->payment_gateway ?? null,

                    'user' => $return->user ? [
                        'id'           => $return->user->id,
                        'name'         => $return->user->full_name,
                        'email'        => $return->user->email,
                        'account_type' => $return->user->account_type,
                    ] : null,

                    'status'     => $return->status,
                    'resolution' => $return->resolution,
                    'reason'     => $return->reason,

                    'items' => $items,

                    // General images
                    'general_image_paths' => $generalImageUrls,
                    'general_images'      => $generalImageUrls,
                    'general_image_urls'  => $generalImageUrls,

                    'items_count' => collect($items)->sum('quantity'),

                    // SIMPLE REFUND FIELDS
                    'order_paid_amount' => $orderPaidAmount,
                    'deduction_percent' => 5,
                    'deduction_amount'  => $deductionAmount,
                    'refund_amount'     => $refundTotal,

                    'refund_status'          => $return->refund_status,
                    'refund_approval_status' => $return->refund_approval_status,
                    'refund_transaction_id'  => $return->refund_transaction_id,
                    'refund_processed_at'    => optional($return->refund_processed_at)->toDateTimeString(),

                    'can_approve' => $return->canApprove(),
                    'can_reject'  => $return->canReject(),

                    'approved_at'  => optional($return->approved_at)->toDateTimeString(),
                    'received_at'  => optional($return->received_at)->toDateTimeString(),
                    'completed_at' => optional($return->completed_at)->toDateTimeString(),
                    'created_at'   => $return->created_at->toDateTimeString(),
                    'updated_at'   => $return->updated_at->toDateTimeString(),

                    'order_lines_timeline' => $linesTimeline,

                    'refund_info' => $refund ? [
                        'id'                 => $refund->id,
                        'amount'             => (float) $refund->amount,
                        'status'             => $refund->status,
                        'gateway_reference'  => $refund->gateway_reference,
                        'refund_method'      => $refund->refund_method,
                        'deduction_breakdown' => $refund->deduction_breakdown ?? null,
                        'notes'              => $refund->notes,
                        'approved_by'        => $refund->approved_by,
                        'completed_at'       => optional($refund->completed_at)->toDateTimeString(),
                        'created_at'         => $refund->created_at->toDateTimeString(),
                    ] : null,
                ];
            }),
        ];
    }




    // public function getReturnForAdmin(int $returnId): array
    // {
    //     $return = OrderReturn::with([
    //         'order',
    //         'user',
    //         'order.lines.product',
    //         'order.lines.variant',
    //         'refund',
    //     ])->findOrFail($returnId);

    //     $refund = $return->refund;

    //     // ----- Decode items JSON safely -----
    //     $items = $return->items;
    //     if (is_string($items)) {
    //         $items = json_decode($items, true) ?: [];
    //     }
    //     if (!is_array($items)) {
    //         $items = [];
    //     }

    //     $itemLineIds = collect($items)
    //         ->pluck('order_line_id')
    //         ->filter()
    //         ->unique()
    //         ->values()
    //         ->all();

    //     if (empty($itemLineIds) && $return->order_line_id) {
    //         $itemLineIds = [$return->order_line_id];
    //     }

    //     // ----- SIMPLE FLAT 5% DEDUCTION -----
    //     $orderPaidAmount = (float) $return->refund_subtotal;
    //     $deductionAmount = round($orderPaidAmount * 0.05, 2);
    //     $refundTotal     = round($orderPaidAmount - $deductionAmount, 2);

    //     /* Timeline — ONLY returned order_lines */
    //     $linesTimeline = [];

    //     if ($return->order && $return->order->lines) {
    //         $returnedLines = $return->order->lines->whereIn('id', $itemLineIds);

    //         foreach ($returnedLines as $line) {
    //             $matchedItem = collect($items)->firstWhere('order_line_id', $line->id);

    //             $linesTimeline[] = [
    //                 'line_id'         => $line->id,
    //                 'item_reference'  => $line->item_reference_id,
    //                 'product_id'      => $line->product_id,
    //                 'product'         => $line->product ? [
    //                     'id'   => $line->product->id,
    //                     'name' => $line->product->name,
    //                 ] : null,
    //                 'variant_id'      => $line->variant_id,
    //                 'variant'         => $line->variant ? [
    //                     'id'   => $line->variant->id,
    //                     'name' => $line->variant->name ?? null,
    //                 ] : null,
    //                 'quantity'        => $line->quantity,
    //                 'returned_qty'    => $line->returned_quantity,
    //                 'unit_price'      => (float) $line->unit_price,
    //                 'line_total'      => (float) $line->line_total,
    //                 'delivery_status' => $line->delivery_status,
    //                 'return_status'   => $line->return_status,
    //                 'timeline'        => $this->buildOrderLineTimeline($line),

    //                 'return_item'     => $matchedItem ? [
    //                     'product_name'  => $matchedItem['product_name']  ?? null,
    //                     'quantity'      => $matchedItem['quantity']      ?? null,
    //                     'unit_price'    => $matchedItem['unit_price']    ?? null,
    //                     'amount_paid'   => $matchedItem['amount_paid']   ?? null,
    //                     'reason'        => $matchedItem['reason']        ?? null,
    //                     'image_paths'   => $matchedItem['image_paths']   ?? [],
    //                     'return_status' => $matchedItem['return_status'] ?? null,
    //                 ] : null,
    //             ];
    //         }
    //     }

    //     return [
    //         'id'              => $return->id,
    //         'type'            => $return->type,
    //         'return_method'   => $return->return_method,
    //         'refunded_amount' => $refund ? (float) $refund->amount : null,
    //         'tracking_id'     => $return->tracking_id,
    //         'courier'         => $return->courier,

    //         'order' => $return->order ? [
    //             'id'              => $return->order->id,
    //             'order_reference' => $return->order->order_reference,
    //             'status'          => $return->order->status,
    //             'return_status'   => $return->order->return_status,
    //             'payment_gateway' => $return->order->payment_gateway,
    //             'delivered_at'    => $return->order->delivered_at?->toDateTimeString(),
    //         ] : null,

    //         'user' => $return->user ? [
    //             'id'           => $return->user->id,
    //             'name'         => $return->user->full_name,
    //             'email'        => $return->user->email,
    //             'account_type' => $return->user->account_type,
    //             'phone'        => $return->user->phone ?? null,
    //         ] : null,

    //         'status' => $return->status,
    //         'reason' => $return->reason,

    //         'items'                => $return->return_items_with_details,
    //         'order_lines_timeline' => $linesTimeline,
    //         'return_items_json'    => $items,

    //         // ----- SIMPLE REFUND DETAILS -----
    //         'refund_details' => [
    //             'method'            => $return->return_method ?? null,
    //             'order_paid_amount' => $orderPaidAmount,
    //             'deduction_percent' => 5,
    //             'deduction_amount'  => $deductionAmount,
    //             'total'             => $refundTotal,
    //         ],

    //         'admin_notes'      => $return->admin_notes,
    //         'rejection_reason' => $return->rejection_reason,

    //         'created_at'   => $return->created_at->toDateTimeString(),
    //         'updated_at'   => $return->updated_at->toDateTimeString(),
    //         'approved_at'  => $return->approved_at?->toDateTimeString(),
    //         'received_at'  => $return->received_at?->toDateTimeString(),
    //         'completed_at' => $return->completed_at?->toDateTimeString(),

    //         'can_approve'       => $return->canApprove(),
    //         'can_reject'        => $return->canReject(),
    //         'can_mark_received' => $return->canMarkReceived(),
    //         'can_complete'      => $return->canComplete(),

    //         'resolution' => $return->resolution,

    //         'refund_info' => $refund ? [
    //             'id'                => $refund->id,
    //             'amount'            => (float) $refund->amount,
    //             'status'            => $refund->status,
    //             'gateway_reference' => $refund->gateway_reference,
    //             'refund_method'     => $refund->refund_method,
    //             'notes'             => $refund->notes,
    //             'approved_by'       => $refund->approved_by,
    //             'failure_reason'    => $refund->failure_reason,
    //             'completed_at'      => optional($refund->completed_at)->toDateTimeString(),
    //             'created_at'        => $refund->created_at->toDateTimeString(),
    //         ] : null,
    //     ];
    // }


    public function getReturnForAdmin(int $returnId): array
    {
        $return = OrderReturn::with([
            'order',
            'user',
            'order.lines.product',
            'order.lines.variant',
            'refund',
        ])->findOrFail($returnId);

        $refund = $return->refund;

        // Decode order items JSON
        $items = $return->items;

        if (is_string($items)) {
            $items = json_decode($items, true) ?: [];
        }

        if (!is_array($items)) {
            $items = [];
        }

        // Decode general_images JSON
        $generalImagesData = $return->general_images;

        if (is_string($generalImagesData)) {
            $generalImagesData = json_decode($generalImagesData, true) ?: [];
        }

        if (!is_array($generalImagesData)) {
            $generalImagesData = [];
        }

        // Request item details are stored inside general_images.items
        $requestItems = $generalImagesData['items'] ?? [];

        if (!is_array($requestItems)) {
            $requestItems = [];
        }

        // Merge reason and image_paths with actual order items
        foreach ($items as $index => &$item) {
            $requestItem = $requestItems[$index] ?? [];

            $item['reason'] = $requestItem['reason'] ?? null;

            $imagePaths = $requestItem['image_paths'] ?? [];

            if (!is_array($imagePaths)) {
                $imagePaths = [];
            }

            $item['image_paths'] = array_map(function ($path) {
                if (filter_var($path, FILTER_VALIDATE_URL)) {
                    return $path;
                }

                return asset('storage/' . ltrim($path, '/'));
            }, $imagePaths);
        }

        unset($item);

        // General images only
        $generalImagePaths = $generalImagesData['general_image_paths'] ?? [];

        if (!is_array($generalImagePaths)) {
            $generalImagePaths = [];
        }

        $generalImageUrls = array_map(function ($path) {
            if (filter_var($path, FILTER_VALIDATE_URL)) {
                return $path;
            }

            return asset('storage/' . ltrim($path, '/'));
        }, $generalImagePaths);

        $itemLineIds = collect($items)
            ->pluck('order_line_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($itemLineIds) && $return->order_line_id) {
            $itemLineIds = [$return->order_line_id];
        }

        // SIMPLE FLAT 5% DEDUCTION
        $orderPaidAmount = (float) $return->refund_subtotal;
        $deductionAmount = round($orderPaidAmount * 0.05, 2);
        $refundTotal = round($orderPaidAmount - $deductionAmount, 2);

        // Timeline — ONLY returned order_lines
        $linesTimeline = [];

        if ($return->order && $return->order->lines) {
            $returnedLines = $return->order->lines->whereIn('id', $itemLineIds);

            foreach ($returnedLines as $line) {
                $matchedItem = collect($items)->firstWhere('order_line_id', $line->id);

                $linesTimeline[] = [
                    'line_id'         => $line->id,
                    'item_reference'  => $line->item_reference_id,
                    'product_id'      => $line->product_id,
                    'product'         => $line->product ? [
                        'id'   => $line->product->id,
                        'name' => $line->product->name,
                    ] : null,
                    'variant_id'      => $line->variant_id,
                    'variant'         => $line->variant ? [
                        'id'   => $line->variant->id,
                        'name' => $line->variant->name ?? null,
                    ] : null,
                    'quantity'        => $line->quantity,
                    'returned_qty'    => $line->returned_quantity,
                    'unit_price'      => (float) $line->unit_price,
                    'line_total'      => (float) $line->line_total,
                    'delivery_status' => $line->delivery_status,
                    'return_status'   => $line->return_status,
                    'timeline'        => $this->buildOrderLineTimeline($line),

                    'return_item' => $matchedItem ? [
                        'product_name'  => $matchedItem['product_name'] ?? null,
                        'quantity'      => $matchedItem['quantity'] ?? null,
                        'unit_price'    => $matchedItem['unit_price'] ?? null,
                        'amount_paid'   => $matchedItem['amount_paid'] ?? null,
                        'reason'        => $matchedItem['reason'] ?? null,
                        'image_paths'   => $matchedItem['image_paths'] ?? [],
                        'return_status' => $matchedItem['return_status'] ?? null,
                    ] : null,
                ];
            }
        }

        return [
            'id'              => $return->id,
            'type'            => $return->type,
            'return_method'   => $return->return_method,
            'refunded_amount' => $refund ? (float) $refund->amount : null,
            'tracking_id'     => $return->tracking_id,
            'courier'         => $return->courier,

            'order' => $return->order ? [
                'id'              => $return->order->id,
                'order_reference' => $return->order->order_reference,
                'status'          => $return->order->status,
                'return_status'   => $return->order->return_status,
                'payment_gateway' => $return->order->payment_gateway,
                'delivered_at'    => $return->order->delivered_at?->toDateTimeString(),
            ] : null,

            'user' => $return->user ? [
                'id'           => $return->user->id,
                'name'         => $return->user->full_name,
                'email'        => $return->user->email,
                'account_type' => $return->user->account_type,
                'phone'        => $return->user->phone ?? null,
            ] : null,

            'status' => $return->status,
            'reason' => $return->reason,

            'items'                => $items,
            'order_lines_timeline' => $linesTimeline,
            'return_items_json'    => $items,

            // General images
            'general_image_paths'  => $generalImageUrls,
            'general_images'       => $generalImageUrls,
            'general_image_urls'   => $generalImageUrls,

            // SIMPLE REFUND DETAILS
            'refund_details' => [
                'method'            => $return->return_method ?? null,
                'order_paid_amount' => $orderPaidAmount,
                'deduction_percent' => 5,
                'deduction_amount'  => $deductionAmount,
                'total'             => $refundTotal,
            ],

            'admin_notes'      => $return->admin_notes,
            'rejection_reason' => $return->rejection_reason,

            'created_at'   => $return->created_at->toDateTimeString(),
            'updated_at'   => $return->updated_at->toDateTimeString(),
            'approved_at'  => $return->approved_at?->toDateTimeString(),
            'received_at'  => $return->received_at?->toDateTimeString(),
            'completed_at' => $return->completed_at?->toDateTimeString(),

            'can_approve'       => $return->canApprove(),
            'can_reject'        => $return->canReject(),
            'can_mark_received' => $return->canMarkReceived(),
            'can_complete'      => $return->canComplete(),

            'resolution' => $return->resolution,

            'refund_info' => $refund ? [
                'id'                => $refund->id,
                'amount'            => (float) $refund->amount,
                'status'            => $refund->status,
                'gateway_reference' => $refund->gateway_reference,
                'refund_method'     => $refund->refund_method,
                'notes'             => $refund->notes,
                'approved_by'       => $refund->approved_by,
                'failure_reason'    => $refund->failure_reason,
                'completed_at'      => optional($refund->completed_at)->toDateTimeString(),
                'created_at'        => $refund->created_at->toDateTimeString(),
            ] : null,
        ];
    }




    protected function resolveDeliveryStatus(string $type, string $stage): string
    {
        $type  = strtolower(trim($type));
        $stage = strtolower(trim($stage));

        $map = [
            'return' => [
                'initiate'    => 'return_pending',
                'approve'     => 'return_approved',
                'reject'      => 'return_rejected',
                'receive'     => 'return_received',   // physical receipt, awaiting resolution
                'refund'      => 'refunded',          // resolution = refund
                'replacement' => 'replaced',          // resolution = replacement
            ],
            'buyback' => [
                'initiate'    => 'buyback_pending',
                'approve'     => 'buyback_approved',
                'reject'      => 'buyback_rejected',
                'receive'     => 'buyback_approved',  // buyback has no "received" enum; keep approved
                'refund'      => 'buyback_refunded',  // resolution = refund (payout)
            ],
        ];

        if (!isset($map[$type][$stage])) {
            throw new Exception("Unknown return type/stage: {$type}/{$stage}");
        }

        return $map[$type][$stage];
    }

    protected function resolveTimestampColumn(string $type, string $stage): string
    {
        $type  = strtolower(trim($type));
        $stage = strtolower(trim($stage));

        $map = [
            'return' => [
                'initiate'    => 'return_requested_at',
                'approve'     => 'return_approved_at',
                'reject'      => 'return_rejected_at',
                'receive'     => 'return_approved_at',
                'refund'      => 'return_completed_at',
                'replacement' => 'return_completed_at',
            ],
            'buyback' => [
                'initiate'    => 'buyback_requested_at',
                'approve'     => 'buyback_approved_at',
                'reject'      => 'buyback_rejected_at',
                'receive'     => 'buyback_approved_at',
                'refund'      => 'buyback_refunded_at',
            ],
        ];

        if (!isset($map[$type][$stage])) {
            throw new Exception("Unknown return type/stage: {$type}/{$stage}");
        }

        return $map[$type][$stage];
    }

    public function approveReturn(int $returnId, int $adminId, ?string $adminNotes = null): array
    {
        $returnOrder = OrderReturn::with(['order', 'user'])
            ->findOrFail($returnId);

        if (!$returnOrder->canApprove()) {
            throw new Exception('This return request cannot be approved (already processed).');
        }

        return DB::transaction(function () use ($returnOrder, $adminId, $adminNotes) {

            // ========== SIMPLE FLAT 5% DEDUCTION ==========
            $orderPaidAmount = (float) $returnOrder->refund_subtotal;
            $deductionAmount = round($orderPaidAmount * 0.05, 2);
            $netRefundAmount = round($orderPaidAmount - $deductionAmount, 2);

            // 1. Update return status
            $returnOrder->update([
                'status'                 => 'approved',
                'admin_id'               => $adminId,
                'admin_notes'            => $adminNotes,
                'approved_at'            => now(),
                'refund_approved_by'     => auth()->id(),
                'refund_gateway_charges' => $deductionAmount,
                'total_refund_amount'    => $netRefundAmount,
            ]);

            // 2. Update individual order lines
            foreach ($returnOrder->items as $item) {
                $orderLine = OrderLine::find($item['order_line_id']);
                if (!$orderLine) continue;

                $requestedQty = (int) ($item['quantity'] ?? $orderLine->quantity);
                $lineQty      = (int) $orderLine->quantity;
                $isPartial    = $requestedQty < $lineQty;

                $timestampColumn = $this->resolveTimestampColumn($returnOrder->type, 'approve');

                if ($isPartial) {
                    $orderLine->update([
                        'return_status'     => 'approved',
                        'returned_quantity' => $requestedQty,
                        $timestampColumn    => now(),
                    ]);
                } else {
                    $orderLine->update([
                        'return_status'     => 'approved',
                        'returned_quantity' => $lineQty,
                        'delivery_status'   => $this->resolveDeliveryStatus($returnOrder->type, 'approve'),
                        $timestampColumn    => now(),
                    ]);
                }
            }

            // 3. Update order-level statuses
            $returnOrder->order->update([
                'status'        => 'return_approved',
                'return_status' => 'approved',
            ]);

            // 4. Notifications
            $this->createReturnNotification($returnOrder, 'approved');
            $this->sendUserNotification($returnOrder, 'approved');

            DB::afterCommit(function () use ($returnOrder) {
                $this->sendReturnSms(
                    $returnOrder->user?->phone,
                    "Hi {$returnOrder->user?->full_name}! Your return request for order "
                        . "{$returnOrder->order->order_reference} has been approved.",
                    [
                        'event'           => 'return_approved',
                        'return_id'       => $returnOrder->id,
                        'order_reference' => $returnOrder->order->order_reference,
                    ]
                );
            });

            // 5. Response
            return [
                'success'            => true,
                'message'            => 'Return request approved successfully.',
                'return_id'          => $returnOrder->id,
                'order_status'       => $returnOrder->order->status,
                'order_return_status' => $returnOrder->order->return_status,
                'status'             => 'approved',
                'order_paid_amount'  => $orderPaidAmount,
                'deduction_percent'  => 5,
                'deduction_amount'   => $deductionAmount,
                'net_refund_amount'  => $netRefundAmount,
                'admin_notes'        => $adminNotes,
            ];
        });
    }

    /**
     * Approve a standard return request.
     *
     * NOTE: This only updates the local database status. Ignite cancellation
     * and local reversal events are intentionally NOT triggered here.
     * They will be handled in `completeReturn()` only if the admin chooses
     * the "refund" resolution.
     *
     * @param int $returnId
     * @param int $adminId
     * @param string|null $adminNotes
     * @return array
     * @throws Exception
     */

    /**
     * Admin: Reject return request
     */

    public function rejectReturn(int $returnId, int $adminId, string $rejectionReason): array
    {
        $returnOrder = OrderReturn::with(['order', 'user'])
            ->findOrFail($returnId);

        if (!$returnOrder->canReject()) {
            throw new Exception('This return request cannot be rejected (already processed).');
        }

        return DB::transaction(function () use ($returnOrder, $adminId, $rejectionReason) {

            $returnOrder->update([
                'status'           => 'rejected',
                'admin_id'         => $adminId,
                'rejection_reason' => $rejectionReason,
                'rejected_at'      => now(),
            ]);

            // Update individual order lines
            foreach ($returnOrder->items as $item) {
                $orderLine = OrderLine::find($item['order_line_id']);

                if ($orderLine && $orderLine->return_status === 'pending') {
                    $currentReturnedQuantity = (int) ($orderLine->returned_quantity ?? 0);
                    $returnQuantity          = (int) ($item['quantity'] ?? 0);
                    $newReturnedQuantity     = max(0, $currentReturnedQuantity - $returnQuantity);

                    $rejectTimestamp   = $this->resolveTimestampColumn($returnOrder->type, 'reject');
                    $requestTimestamp  = $this->resolveTimestampColumn($returnOrder->type, 'initiate');

                    $orderLine->update([
                        'return_status'           => 'rejected',
                        'delivery_status'         => $this->resolveDeliveryStatus($returnOrder->type, 'reject'),
                        $rejectTimestamp          => now(),
                        'return_rejection_reason' => $rejectionReason,
                        'returned_quantity'       => $newReturnedQuantity,
                    ]);
                }
            }

            // Update order-level statuses
            // $this->updateOrderReturnStatus($returnOrder->order);
            $returnOrder->order->update([
                'status' => 'return_rejected',
                'return_status' => 'rejected',
            ]);
            // $this->updateOrderMainStatus($returnOrder->order);

            // Notifications
            $this->createReturnNotification($returnOrder, 'rejected');
            $this->sendUserNotification($returnOrder, 'rejected');
            /* =============================================
                | SEND RETURN REJECTED SMS (TWILIO)
                ============================================= */
            DB::afterCommit(function () use ($returnOrder, $rejectionReason) {
                $this->sendReturnSms(
                    $returnOrder->user?->phone,
                    "Hi {$returnOrder->user?->full_name}! Your return request for order "
                        . "{$returnOrder->order->order_reference} has been rejected. "
                        . "Reason: {$rejectionReason}",
                    [
                        'event'           => 'return_rejected',
                        'return_id'       => $returnOrder->id,
                        'order_reference' => $returnOrder->order->order_reference,
                    ]
                );
            });

            Log::info('Return rejected', [
                'return_id'     => $returnOrder->id,
                'admin_id'      => $adminId,
                'reason'        => $rejectionReason,
                'order_status'  => $returnOrder->order->status,
                'items'         => array_map(function ($item) {
                    return [
                        'order_line_id' => $item['order_line_id'],
                        'product_name'  => $item['product_name'] ?? 'Unknown',
                        'status'        => 'rejected',
                    ];
                }, $returnOrder->items),
            ]);

            return [
                'success'             => true,
                'message'             => 'Return request rejected.',
                'return_id'           => $returnOrder->id,
                'order_status'        => $returnOrder->order->status,
                'order_return_status' => $returnOrder->order->return_status,
                'status'              => 'rejected',
                'rejection_reason'    => $rejectionReason,
                'items'               => array_map(function ($item) {
                    return [
                        'order_line_id' => $item['order_line_id'],
                        'product_name'  => $item['product_name'] ?? 'Unknown',
                        'return_status' => 'rejected',
                    ];
                }, $returnOrder->items),
            ];
        });
    }



    public function markReturnReceived(int $returnId): array
    {
        $returnOrder = OrderReturn::with([
            'order.deliveryAddress',
            'order.user',
            'order.lines',
            'user',
        ])->findOrFail($returnId);

        if (!$returnOrder->canMarkReceived()) {
            throw new Exception('Only approved returns can be marked as received.');
        }

        return DB::transaction(function () use ($returnOrder) {
            // 1. Mark return as received
            $returnOrder->update([
                'status'      => 'received',
                'received_at' => now(),
            ]);

            $this->createReturnNotification($returnOrder, 'received');

            // 2. Update individual order lines (physically received back)
            foreach ($returnOrder->items ?? [] as $item) {
                $orderLineId = is_array($item)
                    ? ($item['order_line_id'] ?? null)
                    : ($item->order_line_id ?? null);

                $returnedQuantity = is_array($item)
                    ? ($item['quantity'] ?? 0)
                    : ($item->quantity ?? 0);

                if (!$orderLineId || $returnedQuantity <= 0) {
                    continue;
                }

                $orderLine = OrderLine::with(['product', 'variant'])->find($orderLineId);

                if ($orderLine && $orderLine->return_status === 'approved') {

                    // Strict guard only for standard returns
                    if (
                        $returnOrder->type === 'return'
                        && $orderLine->delivery_status !== 'return_approved'
                    ) {
                        throw new Exception(
                            "Cannot receive return - item '{$orderLine->product->name}' is not approved."
                        );
                    }

                    $receiveTimestamp = $this->resolveTimestampColumn($returnOrder->type, 'receive');

                    $orderLine->update([
                        'return_status'   => 'returned',
                        'delivery_status' => $this->resolveDeliveryStatus($returnOrder->type, 'receive'),
                        $receiveTimestamp => now(),
                    ]);

                    // Restock items
                    if ($orderLine->product) {
                        $orderLine->product->increment('stock_quantity', $returnedQuantity);
                    }

                    if ($orderLine->variant_id && $orderLine->variant) {
                        $orderLine->variant->increment('stock_quantity', $returnedQuantity);
                    }
                }
            }

            // 3. Order-level return status
            // $this->updateOrderReturnStatus($returnOrder->order);
            $returnOrder->order->update([
                'status' => 'return_received',
                'return_status' => 'returned',
            ]);

            // 4. Order main status
            // $this->updateOrderMainStatus($returnOrder->order);

            /* =============================================
            | SEND RETURN RECEIVED SMS (TWILIO)
            ============================================= */
            DB::afterCommit(function () use ($returnOrder) {
                $this->sendReturnSms(
                    $returnOrder->user?->phone,
                    "Hi {$returnOrder->user?->full_name}! We have received your returned item(s) "
                        . "for order {$returnOrder->order->order_reference}. "
                        . "We will process your refund/replacement shortly.",
                    [
                        'event'           => 'return_received',
                        'return_id'       => $returnOrder->id,
                        'order_reference' => $returnOrder->order->order_reference,
                    ]
                );
            });

            return [
                'success'             => true,
                'message'             => 'Return marked as received. Awaiting resolution (refund / replacement).',
                'return_id'           => $returnOrder->id,
                'order_status'        => $returnOrder->order->status,
                'order_return_status' => $returnOrder->order->return_status,
                'status'              => 'received',
                'awaiting_resolution' => true,
            ];
        });
    }

    /**
     * Admin: Complete return
     *
     * @param int         $returnId
     * @param string      $resolution   'refund' | 'replacement'
     * @param float|null  $refundAmount
     * @param string|null $adminNotes
     * @param int|null    $approvedBy
     */

    public function completeReturn(
        int $returnId,
        string $resolution = 'refund',
        ?float $refundAmount = null,
        ?string $adminNotes = null,
        ?int $approvedBy = null
    ): array {
        if (!in_array($resolution, ['refund', 'replacement'], true)) {
            throw new Exception("Invalid resolution. Allowed: 'refund', 'replacement'.");
        }

        $returnOrder = OrderReturn::with(['order.lines'])->findOrFail($returnId);

        if (!$returnOrder->canComplete()) {
            throw new Exception(
                "Return cannot be completed. Order status must be 'return_received'. "
                    . "Current: '{$returnOrder->order?->status}'."
            );
        }

        return DB::transaction(function () use ($returnOrder, $resolution, $refundAmount, $adminNotes, $approvedBy) {

            $creditNote       = null;
            $refund           = null;
            $replacementOrder = null;
            $deductionAmount  = 0.0;

            // ============================================================
            // BRANCH A: REFUND
            // ============================================================
            if ($resolution === 'refund') {

                // ----- SIMPLE FLAT 5% DEDUCTION -----
                $orderPaidAmount = (float) $returnOrder->refund_subtotal;
                $deductionAmount = round($orderPaidAmount * 0.05, 2);
                $netRefundAmount = round($orderPaidAmount - $deductionAmount, 2);

                // 1. Process refund via Razorpay
                $refundResponse = $this->processRefund(
                    $returnOrder,
                    $netRefundAmount,
                    $adminNotes,
                    $approvedBy
                );

                if (!is_array($refundResponse) || empty($refundResponse['refund_id'])) {
                    throw new Exception('Refund failed. Razorpay refund ID was not returned.');
                }

                // 2. Fetch refund record
                $refund = Refund::where('return_id', $returnOrder->id)
                    ->where('gateway_reference', $refundResponse['refund_id'])
                    ->first();

                if (!$refund) {
                    throw new Exception('Refund record not found in database.');
                }

                // 3. Generate credit note (non-fatal)
                try {
                    $creditNoteService = app(\App\Services\CreditNoteService::class);
                    $creditNote = $creditNoteService->generateFromReturn(
                        $returnOrder,
                        $refund->id,
                        $netRefundAmount
                    );
                } catch (\Exception $e) {
                    Log::error('Credit note generation failed', [
                        'return_id' => $returnOrder->id,
                        'refund_id' => $refund->id,
                        'error'     => $e->getMessage(),
                    ]);
                }

                // 4. Mark return completed
                $returnOrder->update([
                    'status'                  => OrderReturn::STATUS_COMPLETED,
                    'resolution'              => 'refund',
                    'refund_gateway_charges'  => $deductionAmount,
                    'refund_extra_deductions' => $deductionAmount,
                    'total_refund_amount'     => $netRefundAmount,
                    'completed_at'            => now(),
                ]);

                // 5. Mark order lines as returned
                foreach ($returnOrder->items ?? [] as $item) {
                    $orderLineId = is_array($item)
                        ? ($item['order_line_id'] ?? null)
                        : ($item->order_line_id ?? null);
                    if (!$orderLineId) continue;

                    $orderLine = OrderLine::find($orderLineId);
                    if ($orderLine) {
                        $orderLine->update([
                            'return_status'       => 'returned',
                            'return_completed_at' => now(),
                            'delivery_status'     => $this->resolveDeliveryStatus($returnOrder->type, 'refund'),
                        ]);
                    }
                }

                // 6. SMS for refund completion
                DB::afterCommit(function () use ($returnOrder, $netRefundAmount) {
                    $this->sendReturnSms(
                        $returnOrder->user?->phone,
                        "Hi {$returnOrder->user?->full_name}! Your refund of ₹{$netRefundAmount} is completed. Please check your account.",
                        [
                            'event'      => 'return_completed',
                            'return_id'  => $returnOrder->id,
                            'resolution' => 'refund',
                        ]
                    );
                });

                // 7. Line-wise Ignite cancel & reversal
                $order = $returnOrder->order;
                foreach ($returnOrder->items ?? [] as $item) {
                    $orderLine = OrderLine::find($item['order_line_id'] ?? null);
                    if (!$orderLine) continue;

                    $linePayload = [
                        'eventId'             => 'evt_' . \Illuminate\Support\Str::random(24),
                        'action'              => 'REVERSAL',
                        'orderReference'      => $order->order_reference,
                        'orderLineId'         => $orderLine->id,
                        'productIdentifier'   => (string) $orderLine->product_id,
                        'productName'         => $orderLine->product?->name,
                        'quantity'            => (int) $item['quantity'],
                        'unitPriceCharged'    => (float) $orderLine->unit_price,
                        'lineTotal'           => (float) ($item['amount_paid'] ?? $item['line_total'] ?? 0),
                        'reversedValue'       => (float) ($item['amount_paid'] ?? $item['line_total'] ?? 0),
                        'originalCv'          => (float) ($orderLine->ignite_cv_posted ?? $orderLine->commissionable_volume ?? 0),
                        'igniteOrderNo'       => $orderLine->ignite_order_no,
                        'reason'              => $returnOrder->reason ?? 'Return completed with refund',
                        'purchaserIdentifier' => (string) $returnOrder->user_id,
                        'accountType'         => $order->order_type === 'distributor' ? 'DISTRIBUTOR' : 'CUSTOMER',
                        'eventTimestamp'      => now()->toIso8601String(),
                    ];

                    CommissionApiEvent::create([
                        'event_type'    => 'reversal',
                        'order_id'      => $order->id,
                        'payload'       => json_encode($linePayload),
                        'status'        => 'pending',
                        'retry_count'   => 0,
                        'max_retries'   => 5,
                        'last_attempt'  => null,
                        'error_message' => null,
                        'response_data' => null,
                    ]);

                    if (!empty($orderLine->ignite_order_no) && $orderLine->ignite_sync_status !== 'cancelled') {
                        DB::afterCommit(function () use ($orderLine) {
                            \App\Jobs\CancelOrderOnIgniteJob::dispatch($orderLine->id);
                        });
                    }
                }
            }

            // ============================================================
            // BRANCH B: REPLACEMENT
            // ============================================================
            else {
                $replacementOrder = $this->createReplacementOrder($returnOrder);

                $returnOrder->update([
                    'status'               => OrderReturn::STATUS_COMPLETED,
                    'resolution'           => 'replacement',
                    'replacement_order_id' => $replacementOrder->id,
                    'completed_at'         => now(),
                ]);

                foreach ($returnOrder->items ?? [] as $item) {
                    $orderLineId = is_array($item)
                        ? ($item['order_line_id'] ?? null)
                        : ($item->order_line_id ?? null);
                    if (!$orderLineId) continue;

                    $orderLine = OrderLine::find($orderLineId);
                    if ($orderLine) {
                        $orderLine->update([
                            'return_status'   => 'replaced',
                            'delivery_status' => $this->resolveDeliveryStatus($returnOrder->type, 'replacement'),
                        ]);
                    }
                }

                DB::afterCommit(function () use ($returnOrder) {
                    $this->sendReturnSms(
                        $returnOrder->user?->phone,
                        "Hi {$returnOrder->user?->full_name}! Your replacement order has been created for order {$returnOrder->order->order_reference}.",
                        [
                            'event'      => 'return_completed',
                            'return_id'  => $returnOrder->id,
                            'resolution' => 'replacement',
                        ]
                    );
                });
            }

            // ============================================================
            // RESPONSE
            // ============================================================
            return [
                'success'           => true,
                'message'           => 'Return completed successfully.',
                'return_id'         => $returnOrder->id,
                'resolution'        => $resolution,
                'deduction_percent' => $resolution === 'refund' ? 5 : 0,
                'deduction_amount'  => $resolution === 'refund' ? $deductionAmount : 0,
                'refund_amount'     => $resolution === 'refund' ? $netRefundAmount : null,
                'credit_note_id'    => $creditNote?->id ?? null,
                'refund_id'         => $refund?->id ?? null,
                'replacement_order_id' => $replacementOrder?->id ?? null,
            ];
        });
    }

    protected function createReplacementOrder(OrderReturn $returnOrder): Order
    {
        $originalOrder = $returnOrder->order;

        $rootOrder = method_exists($this, 'getReturnWindowAnchor')
            ? $this->getReturnWindowAnchor($originalOrder)
            : $originalOrder;

        return DB::transaction(function () use ($returnOrder, $originalOrder, $rootOrder) {

            // ============================================================
            // 1. Pre-calculate totals from return items (ACTUAL values)
            // ============================================================
            $subtotal      = 0;
            $totalCgst     = 0;
            $totalSgst     = 0;
            $totalIgst     = 0;
            $totalGst      = 0;
            $totalShipping = 0;

            $returnItems = $returnOrder->items ?? [];

            // Pre-fetch all original lines to avoid N+1
            $lineIds = [];
            foreach ($returnItems as $item) {
                $lineId = is_array($item)
                    ? ($item['order_line_id'] ?? null)
                    : ($item->order_line_id ?? null);
                if ($lineId) {
                    $lineIds[] = $lineId;
                }
            }

            $originalLines = OrderLine::with(['product', 'variant'])
                ->whereIn('id', $lineIds)
                ->get()
                ->keyBy('id');

            // Compute totals first
            foreach ($returnItems as $item) {
                $lineId = is_array($item)
                    ? ($item['order_line_id'] ?? null)
                    : ($item->order_line_id ?? null);
                $qty = is_array($item)
                    ? ($item['quantity'] ?? 0)
                    : ($item->quantity ?? 0);

                if (!$lineId || $qty <= 0 || !isset($originalLines[$lineId])) {
                    continue;
                }

                $originalLine = $originalLines[$lineId];

                // Base unit price (tax-exclusive) from original line
                $unitPrice     = (float) $originalLine->unit_price;
                $baseLineTotal = round($unitPrice * $qty, 2);

                // Tax rates from original line
                $gstRate  = (float) ($originalLine->gst_rate  ?? 0);
                $cgstRate = (float) ($originalLine->cgst_rate ?? 0);
                $sgstRate = (float) ($originalLine->sgst_rate ?? 0);
                $igstRate = (float) ($originalLine->igst_rate ?? 0);

                // Tax amounts on base line total
                $gstAmount  = round(($baseLineTotal * $gstRate)  / 100, 2);
                $cgstAmount = round(($baseLineTotal * $cgstRate) / 100, 2);
                $sgstAmount = round(($baseLineTotal * $sgstRate) / 100, 2);
                $igstAmount = round(($baseLineTotal * $igstRate) / 100, 2);

                // Shipping (proportional to qty)
                $shippingCharge = round((float) ($originalLine->shipping_charge ?? 0) * $qty, 2);

                // subtotal = tax-EXCLUSIVE base total
                $subtotal      += $baseLineTotal;
                $totalCgst     += $cgstAmount;
                $totalSgst     += $sgstAmount;
                $totalIgst     += $igstAmount;
                $totalGst      += $gstAmount;
                $totalShipping += $shippingCharge;
            }

            $subtotal      = round($subtotal, 2);
            $totalCgst     = round($totalCgst, 2);
            $totalSgst     = round($totalSgst, 2);
            $totalIgst     = round($totalIgst, 2);
            $totalGst      = round($totalGst, 2);
            $totalShipping = round($totalShipping, 2);

            // ============================================================
            //  ORDER VALUE = SUM OF LINE TOTALS (base + tax) + shipping
            //    total_payable  = actual order value (line_total sum + shipping)
            //    amount_paid    = same (free replacement — fully settled)
            // ============================================================
            $lineTotalsSum    = round($subtotal + $totalGst, 2);          // sum of line_total
            $actualOrderValue = round($lineTotalsSum + $totalShipping, 2); // + shipping

            $totalPayable = $actualOrderValue;   //  actual value, not 0
            $amountPaid   = $actualOrderValue;   //  actual value, not 0

            // ============================================================
            // 2. Create the replacement order
            // ============================================================
            $replacement = Order::create([
                // ── Identity / linkage ─────────────────────────────────
                'parent_order_id'         => $rootOrder->id,
                'is_replacement'          => true,
                'order_reference'         => $this->generateReplacementOrderNumber($rootOrder),

                // ── Customer / addresses ──────────────────────────────
                'user_id'                 => $originalOrder->user_id,
                'billing_address_id'      => $originalOrder->billing_address_id,
                'delivery_address_id'     => $originalOrder->delivery_address_id,

                // ── Type / status ─────────────────────────────────────
                'status'                  => 'confirmed',
                'return_status'           => null,
                'refund_status'           => null,

                // ── Money (ACTUAL values) ──────────────────────────────
                'subtotal'                => $subtotal,       // tax-exclusive
                'total_gst'               => $totalGst,
                'total_cgst'              => $totalCgst,
                'total_sgst'              => $totalSgst,
                'total_igst'              => $totalIgst,
                'shipping_charge'         => $totalShipping,
                'coin_redeemed'           => 0,
                'coin_redeemed_amount'    => 0,
                'total_payable'           => $totalPayable,   //  actual order value
                'commissionable_volume'   => 0,               // no commission on free replacement
                'amount_paid'             => $amountPaid,     //  actual order value
                'coupon_discount'         => 0,
                'coupon_code'             => null,

                // ── Payment (inherit, no new charge) ──────────────────
                'payment_gateway'         => $originalOrder->payment_gateway,
                'gateway_transaction_id'  => $originalOrder->gateway_transaction_id,
                'checkout_type'           => $originalOrder->checkout_type,

                // ── Shipping method inherit ───────────────────────────
                'shipping_method_id'      => $originalOrder->shipping_method_id,

                // ── Timestamps ────────────────────────────────────────
                'confirmed_at'            => now(),

                // ── Notes ─────────────────────────────────────────────
                'delivery_notes'          => "Replacement for return #{$returnOrder->id} "
                    . "(Order {$rootOrder->order_reference})",

                // ── Optional JSON snapshots ───────────────────────────
                'tax_breakdown'           => null,
                'summary_data'            => [
                    'is_replacement'         => true,
                    'return_id'              => $returnOrder->id,
                    'root_order_reference'   => $rootOrder->order_reference,
                    'immediate_parent_ref'   => $originalOrder->order_reference,
                    'billing_note'           => 'Free replacement — no charge to customer. '
                        . 'Values reflect actual product/tax for accounting.',
                    'line_totals_sum'        => $lineTotalsSum,
                    'shipping'               => $totalShipping,
                    'actual_value'           => $actualOrderValue,
                    'amount_charged'         => 0,
                ],
            ]);

            // ============================================================
            // 3. Copy items from the return as replacement lines
            //    (ACTUAL prices, with tax included in line_total)
            // ============================================================
            foreach ($returnItems as $item) {

                $orderLineId = is_array($item)
                    ? ($item['order_line_id'] ?? null)
                    : ($item->order_line_id ?? null);

                $qty = is_array($item)
                    ? ($item['quantity'] ?? 0)
                    : ($item->quantity ?? 0);

                if (!$orderLineId || $qty <= 0 || !isset($originalLines[$orderLineId])) {
                    continue;
                }

                $originalLine = $originalLines[$orderLineId];

                $productName = $originalLine->product->name
                    ?? $originalLine->product_name
                    ?? 'Unknown Product';

                // Base unit price (tax-exclusive)
                $unitPrice     = (float) $originalLine->unit_price;
                $baseLineTotal = round($unitPrice * $qty, 2);

                // Tax rates
                $gstRate  = (float) ($originalLine->gst_rate  ?? 0);
                $cgstRate = (float) ($originalLine->cgst_rate ?? 0);
                $sgstRate = (float) ($originalLine->sgst_rate ?? 0);
                $igstRate = (float) ($originalLine->igst_rate ?? 0);

                // Tax amounts on base
                $gstAmount  = round(($baseLineTotal * $gstRate)  / 100, 2);
                $cgstAmount = round(($baseLineTotal * $cgstRate) / 100, 2);
                $sgstAmount = round(($baseLineTotal * $sgstRate) / 100, 2);
                $igstAmount = round(($baseLineTotal * $igstRate) / 100, 2);

                //  line_total = base + tax
                $lineTotal = round($baseLineTotal + $gstAmount, 2);

                // Shipping (actual, proportional to qty)
                $shippingCharge = round((float) ($originalLine->shipping_charge ?? 0) * $qty, 2);

                OrderLine::create([
                    // ── Linkage ───────────────────────────────────────
                    'order_id'           => $replacement->id,
                    'parent_line_id'     => $originalLine->id,
                    'is_replacement'     => true,
                    'item_reference_id'  => $this->generateLineReference($replacement),

                    // ── Product ───────────────────────────────────────
                    'product_id'         => $originalLine->product_id,
                    'variant_id'         => $originalLine->variant_id,

                    // ── Quantity ──────────────────────────────────────
                    'quantity'           => $qty,
                    'returned_quantity'  => 0,

                    // ── Money ─────────────────────────────────────────
                    'unit_price'         => round($unitPrice, 2),   // tax-exclusive base
                    'shipping_charge'    => $shippingCharge,
                    'line_total'         => $lineTotal,             //  base + tax

                    // ── Tax ───────────────────────────────────────────
                    'gst_rate'           => $gstRate,
                    'cgst_rate'          => $cgstRate,
                    'sgst_rate'          => $sgstRate,
                    'igst_rate'          => $igstRate,
                    'gst_amount'         => $gstAmount,
                    'cgst_amount'        => $cgstAmount,
                    'sgst_amount'        => $sgstAmount,
                    'igst_amount'        => $igstAmount,

                    // ── Commission (zero — free replacement) ──────────
                    'commissionable_volume' => 0,

                    // ── Status ────────────────────────────────────────
                    'delivery_status'    => 'confirmed',
                    'return_status'      => null,

                    // ── Return eligibility ────────────────────────────
                    'is_returnable'      => true,

                    // ── Notes ─────────────────────────────────────────
                    'delivery_notes'     => "Replacement for line #{$originalLine->id} "
                        . "({$productName}) — free of charge",

                    // ── JSON snapshots ────────────────────────────────
                    'tax_data'           => null,
                ]);
            }

            // ============================================================
            // 4. Log
            // ============================================================
            Log::info('Replacement order created', [
                'replacement_order_id'   => $replacement->id,
                'replacement_reference'  => $replacement->order_reference,
                'root_order_id'          => $rootOrder->id,
                'root_order_reference'   => $rootOrder->order_reference,
                'immediate_parent_id'    => $originalOrder->id,
                'immediate_parent_ref'   => $originalOrder->order_reference,
                'return_id'              => $returnOrder->id,
                'line_count'             => $replacement->lines()->count(),
                'actual_subtotal'        => $subtotal,
                'actual_tax'             => $totalGst,
                'actual_shipping'        => $totalShipping,
                'line_totals_sum'        => $lineTotalsSum,
                'actual_order_value'     => $actualOrderValue,
                'total_payable'          => $totalPayable,
                'amount_paid'            => $amountPaid,
            ]);

            return $replacement;
        });
    }

    /**
     * Generate a unique order_reference for the replacement.
     * Format: {ROOT_REF}-R{NN}  (R1, R2, R3...)
     */
    protected function generateReplacementOrderNumber(Order $rootOrder): string
    {
        // Count existing replacements for this root
        $existing = Order::where('parent_order_id', $rootOrder->id)
            ->where('is_replacement', true)
            ->count();

        $sequence = $existing + 1;

        // Safety: ensure uniqueness even if sequence collides
        do {
            $candidate = $rootOrder->order_reference . '-R' . $sequence;
            $exists    = Order::where('order_reference', $candidate)->exists();
            if ($exists) {
                $sequence++;
            }
        } while ($exists);

        return $candidate;
    }

    /**
     * Generate a unique item_reference_id for a replacement line.
     * Adjust prefix/format to match your existing convention.
     */
    protected function generateLineReference(Order $order): string
    {
        return $order->order_reference . '-L' . (($order->lines()->count()) + 1) . '-' . strtoupper(Str::random(4));
    }



    /**
     * Build reversal lines for Commission API
     */
    private function buildReversalLines(OrderReturn $returnOrder): array
    {
        $lines = [];
        $items = $returnOrder->items ?? [];

        foreach ($items as $item) {
            // Fetch exact order line by ID
            $orderLine = OrderLine::find($item['order_line_id']);
            if (!$orderLine) {
                continue; // or log warning
            }

            $lines[] = [
                'productIdentifier' => (string) $orderLine->product_id,
                'quantity' => (int) $item['quantity'],
                'unitPriceCharged' => number_format((float) $orderLine->unit_price, 2, '.', ''),
                'taxCategory' => 'GST', // Consider dynamic if needed
            ];
        }
        return $lines;
    }

    /**
     * Restore stock for a return
     * Handles both simple products and product variants
     */
    protected function restoreStockForReturn(OrderReturn $returnOrder): void
    {
        $items = $returnOrder->items ?? [];
        $order = $returnOrder->order;

        Log::info('Starting stock restore', [
            'return_id' => $returnOrder->id,
            'type' => $returnOrder->type,
            'order_reference' => $order->order_reference ?? null,
            'items_count' => count($items),
        ]);

        foreach ($items as $item) {
            $orderLine = OrderLine::find($item['order_line_id']);
            if (!$orderLine) {
                Log::warning('Order line not found for stock restore', [
                    'return_id' => $returnOrder->id,
                    'order_line_id' => $item['order_line_id'],
                ]);
                continue;
            }

            $quantity = (int) ($item['quantity'] ?? 0);
            $productId = $orderLine->product_id;
            $variantId = $orderLine->variant_id;

            if ($quantity <= 0) {
                continue;
            }

            // Restore stock based on variant or product
            if ($variantId) {
                // Product with variant
                $variant = \App\Models\ProductVariant::find($variantId);
                if ($variant) {
                    $variant->stock_quantity += $quantity;
                    $variant->save();

                    Log::info('Variant stock restored', [
                        'return_id' => $returnOrder->id,
                        'variant_id' => $variantId,
                        'sku' => $variant->sku,
                        'quantity_restored' => $quantity,
                        'new_stock' => $variant->stock_quantity,
                    ]);
                } else {
                    Log::warning('Variant not found for stock restore', [
                        'variant_id' => $variantId,
                    ]);
                }
            } else {
                // Simple product
                $product = \App\Models\Product::find($productId);
                if ($product) {
                    $product->stock_quantity += $quantity;
                    $product->save();

                    Log::info('Product stock restored', [
                        'return_id' => $returnOrder->id,
                        'product_id' => $productId,
                        'product_name' => $product->name,
                        'quantity_restored' => $quantity,
                        'new_stock' => $product->stock_quantity,
                    ]);
                } else {
                    Log::warning('Product not found for stock restore', [
                        'product_id' => $productId,
                    ]);
                }
            }

            // Create stock movement record
            $availableAfter = $variantId
                ? (\App\Models\ProductVariant::find($variantId)?->stock_quantity ?? 0)
                : (\App\Models\Product::find($productId)?->stock_quantity ?? 0);

            $reason = match ($returnOrder->type) {
                'cooling_off' => 'Cooling-off withdrawal approved: ' . ($order->order_reference ?? ''),
                'buyback' => 'Buy-back approved: ' . ($order->order_reference ?? ''),
                default => 'Return approved: ' . ($order->order_reference ?? ''),
            };

            \App\Models\StockMovement::create([
                'product_id' => $productId,
                'variant_id' => $variantId,
                'quantity' => $quantity,
                'available_quantity_after' => $availableAfter,
                'reason' => $reason,
                'admin_id' => auth()->id() ?? 1,
                'order_id' => $order->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Update order line returned_quantity
            $orderLine->returned_quantity += $quantity;
            $orderLine->save();
        }

        Log::info('Stock restore completed', [
            'return_id' => $returnOrder->id,
            'items_restored' => count($items),
        ]);
    }


    /**
     * Update the order's main status based on delivery and return status.
     */
    public function markUndelivered(
        OrderLine $orderLine,
        ?string $reason = null
    ): array {
        $allowedFrom = [
            'confirmed',
            'shipped',
            'dispatched',
            'delivered',
        ];

        if (!in_array($orderLine->delivery_status, $allowedFrom, true)) {
            throw new \InvalidArgumentException(
                "Cannot mark as undelivered from status '{$orderLine->delivery_status}'."
            );
        }

        return DB::transaction(function () use ($orderLine, $reason) {
            $orderLine->update([
                'delivery_status' => 'undelivered',
            ]);

            $order = $orderLine->order;

            // Update main order status according to its order lines
            $this->updateOrderMainStatus($order);

            return [
                'order_line' => $orderLine->fresh(),
                'order'      => $order->fresh(),
            ];
        });
    }

    private function updateOrderMainStatus(Order $order): void
    {
        $lines = $order->lines()->get();

        if ($lines->isEmpty()) {
            $order->update(['status' => 'pending']);
            return;
        }

        // Exclude cancelled lines from main status calculation
        $activeLines = $lines->filter(fn($line) => $line->delivery_status !== 'cancelled');
        $activeCount = $activeLines->count();

        if ($activeCount === 0) {
            $order->update(['status' => 'cancelled']);
            return;
        }

        // ---- Count delivery statuses (single pass) ----
        $counts = $activeLines->countBy('delivery_status');

        $returnPendingCount   = $counts->get('return_pending', 0);
        $returnApprovedCount  = $counts->get('return_approved', 0);
        $returnRejectedCount  = $counts->get('return_rejected', 0);
        $refundedCount        = $counts->get('refunded', 0);
        $buybackRefundedCount = $counts->get('buyback_refunded', 0);

        $returnedCount = $refundedCount
            + $buybackRefundedCount
            + $counts->get('returned', 0);

        $deliveredCount    = $counts->get('delivered', 0);
        $undeliveredCount  = $counts->get('undelivered', 0);   // NEW
        $shippedCount      = $counts->get('shipped', 0);
        $dispatchedCount   = $counts->get('dispatched', 0);
        $confirmedCount    = $counts->get('confirmed', 0);

        // ---- Derived flags ----
        $deliveredOrRejectedCount = $deliveredCount + $returnRejectedCount;

        // undelivered behaves like a terminal "kept" state (item stays with seller / lost)
        $terminalKeptCount = $deliveredOrRejectedCount + $undeliveredCount;

        $approvedReturnCount  = $returnApprovedCount + $returnedCount;
        $anyReturnStatusCount = $returnPendingCount + $returnApprovedCount + $returnedCount;

        $allDeliveredOrRejected = ($deliveredOrRejectedCount === $activeCount);
        $allUndelivered         = ($undeliveredCount === $activeCount);        // NEW
        $allTerminalKept        = ($terminalKeptCount === $activeCount);       // NEW (delivered + rejected + undelivered)
        $allRefunded            = ($refundedCount === $activeCount);
        $allBuybackRefunded     = ($buybackRefundedCount === $activeCount);
        $allReturnPending       = ($returnPendingCount === $activeCount);
        $allReturnApproved      = ($returnApprovedCount === $activeCount);

        $hasReturnPending  = ($returnPendingCount > 0);
        $hasApprovedReturn = ($approvedReturnCount > 0);

        // ---- Decide final status (order matters!) ----
        if ($allRefunded || $allBuybackRefunded) {
            $finalStatus = 'refunded';
        } elseif ($allUndelivered) {
            // Every active line is undelivered → order is undelivered
            $finalStatus = 'undelivered';
        } elseif ($allReturnPending) {
            $finalStatus = 'return_pending';
        } elseif ($allReturnApproved) {
            $finalStatus = 'returned';
        } elseif ($hasReturnPending && !$hasApprovedReturn) {
            $finalStatus = 'partial_return_pending';
        } elseif ($allTerminalKept) {
            // all delivered, all rejected, all undelivered, or any mix
            // Note: if it were ALL undelivered we'd have caught it above,
            // so this branch means delivered/rejected/undelivered mixed → delivered
            $finalStatus = 'delivered';
        } elseif ($hasApprovedReturn || $buybackRefundedCount > 0) {
            $finalStatus = 'partial_returned';
        }
        // ---- Normal delivery flow ----
        elseif ($deliveredCount === $activeCount) {
            $finalStatus = 'delivered';
        } elseif ($deliveredCount > 0) {
            $finalStatus = 'partial_delivered';
        } elseif ($undeliveredCount > 0 && $undeliveredCount < $activeCount) {
            // Some undelivered but others still in transit → reflect the in-transit side
            // Fall through to shipped/dispatched logic below by not returning here.
            // We handle it explicitly to keep status meaningful.
            if ($shippedCount === $activeCount - $undeliveredCount) {
                $finalStatus = 'shipped';
            } elseif ($shippedCount > 0) {
                $finalStatus = 'partial_shipped';
            } elseif ($dispatchedCount === $activeCount - $undeliveredCount) {
                $finalStatus = 'dispatched';
            } elseif ($dispatchedCount > 0) {
                $finalStatus = 'partial_dispatched';
            } elseif ($confirmedCount > 0) {
                $finalStatus = 'confirmed';
            } else {
                $finalStatus = 'pending';
            }
        } elseif ($shippedCount === $activeCount) {
            $finalStatus = 'shipped';
        } elseif ($shippedCount > 0) {
            $finalStatus = 'partial_shipped';
        } elseif ($dispatchedCount === $activeCount) {
            $finalStatus = 'dispatched';
        } elseif ($dispatchedCount > 0) {
            $finalStatus = 'partial_dispatched';
        } elseif ($confirmedCount > 0) {
            $finalStatus = 'confirmed';
        } else {
            $finalStatus = 'pending';
        }

        $order->update(['status' => $finalStatus]);
    }

    private function determineOrderStatus(array $deliveryCounts, int $activeCount): string
    {
        // Check for return_pending items
        $hasReturnPending = ($deliveryCounts['return_pending'] ?? 0) > 0;

        // Remove return_pending from consideration for delivery status
        $deliveryCountsWithoutReturn = $deliveryCounts;
        unset($deliveryCountsWithoutReturn['return_pending']);

        $nonReturnCount = array_sum($deliveryCountsWithoutReturn);

        if ($nonReturnCount === 0) {
            return 'returned';
        }

        // Check delivery statuses (excluding return_pending items)
        if (($deliveryCounts['delivered'] ?? 0) === $nonReturnCount) {
            return $hasReturnPending ? 'partial_returned' : 'delivered';
        } elseif (($deliveryCounts['delivered'] ?? 0) > 0) {
            return $hasReturnPending ? 'partial_returned' : 'partial_delivered';
        } elseif (($deliveryCounts['shipped'] ?? 0) === $nonReturnCount) {
            return $hasReturnPending ? 'partial_returned' : 'shipped';
        } elseif (($deliveryCounts['shipped'] ?? 0) > 0) {
            return $hasReturnPending ? 'partial_returned' : 'partial_shipped';
        } elseif (($deliveryCounts['dispatched'] ?? 0) === $nonReturnCount) {
            return $hasReturnPending ? 'partial_returned' : 'dispatched';
        } elseif (($deliveryCounts['dispatched'] ?? 0) > 0) {
            return $hasReturnPending ? 'partial_returned' : 'partial_dispatched';
        } elseif (($deliveryCounts['confirmed'] ?? 0) === $nonReturnCount) {
            return $hasReturnPending ? 'partial_returned' : 'confirmed';
        } elseif (($deliveryCounts['confirmed'] ?? 0) > 0) {
            return $hasReturnPending ? 'partial_returned' : 'partial_confirmed';
        }

        return 'pending';
    }

    // =========================================================================
    // Helper Methods
    // =========================================================================

    /**
     * Get available return reasons
     */
    protected function getReturnReasons(): array
    {
        return [
            'damaged' => 'Product damaged or defective',
            'wrong_item' => 'Wrong item received',
            'not_as_described' => 'Product not as described',
            'size_issue' => 'Size/Fit issue',
            'quality_issue' => 'Quality issue',
            'changed_mind' => 'Changed mind / no longer needed',
            'other' => 'Other reason',
        ];
    }

    /**
     * Calculate CV reversal for return
     */
    protected function calculateCvReversal(Order $order, array $returnItems): float
    {
        $totalCv = 0;
        foreach ($returnItems as $item) {
            $orderLine = OrderLine::find($item['order_line_id']);
            if ($orderLine && $orderLine->commissionable_volume) {
                $cvPerUnit = (float) $orderLine->commissionable_volume / (float) $orderLine->quantity;
                $totalCv += $cvPerUnit * (int) $item['quantity'];
            }
        }
        return round($totalCv, 2);
    }

    /**
     * Process refund for return via Razorpay
     *
     * @param OrderReturn $returnOrder
     * @return array
     * @throws Exception
     */

    /**
     * Process refund for return via Razorpay
     *
     * SIMPLE VERSION: No gateway charge recomputation.
     * The 5% flat deduction is already applied BEFORE this method is called.
     * Whatever $refundAmount is passed, that exact amount gets refunded.
     *
     * @param OrderReturn $returnOrder
     * @param float|null  $refundAmount  Net amount to refund (already after 5% deduction)
     * @param string|null $adminNotes
     * @param int|null    $approvedBy
     * @return array
     * @throws Exception
     */
    // protected function processRefund(
    //     OrderReturn $returnOrder,
    //     ?float $refundAmount = null,
    //     ?string $adminNotes = null,
    //     ?int $approvedBy = null
    // ): array {
    //     $order = $returnOrder->order;

    //     if (!$order) {
    //         throw new Exception('Order not found for this return.');
    //     }

    //     $gateway   = strtolower($order->payment_gateway ?? 'razorpay');
    //     $paymentId = $order->gateway_transaction_id;

    //     // ---------------------------------------------
    //     // Resolve refund amount (already net after 5%)
    //     // ---------------------------------------------
    //     if ($refundAmount === null) {
    //         $refundAmount = (float) $returnOrder->total_refund_amount;
    //     }

    //     $refundAmount = round($refundAmount, 2);

    //     // ---------------------------------------------
    //     // Validations
    //     // ---------------------------------------------
    //     if ($refundAmount <= 0) {
    //         throw new Exception('Refund amount must be greater than zero.');
    //     }

    //     $supportedGateways = [
    //         'razorpay',
    //         'axispg',
    //         'hdfc_sg',
    //         'hdfc_ie',
    //     ];

    //     if (!in_array($gateway, $supportedGateways, true)) {
    //         throw new Exception(
    //             'Refund is not supported for payment gateway: ' . $gateway
    //         );
    //     }

    //     if (empty($paymentId)) {
    //         throw new Exception(
    //             ucfirst($gateway) . ' Transaction ID is missing for this order.'
    //         );
    //     }

    //     // Safety cap: net refund cannot exceed paid amount
    //     $orderPaidAmount = (float) $returnOrder->refund_subtotal;

    //     if ($orderPaidAmount > 0 && $refundAmount > $orderPaidAmount) {
    //         throw new Exception(
    //             "Refund amount ({$refundAmount}) cannot exceed the paid amount ({$orderPaidAmount}) "
    //                 . "for order {$order->order_reference}"
    //         );
    //     }

    //     // ---------------------------------------------
    //     // Deduction breakdown (for audit)
    //     // ---------------------------------------------
    //     $deductionAmount = round($orderPaidAmount - $refundAmount, 2);

    //     if ($deductionAmount < 0) {
    //         $deductionAmount = 0.0;
    //     }

    //     $deductionBreakdown = [
    //         'order_paid_amount' => round($orderPaidAmount, 2),
    //         'deduction_percent' => 5,
    //         'deduction_amount'  => $deductionAmount,
    //         'net_refund'        => $refundAmount,
    //         'calculated_at'     => now()->toDateTimeString(),
    //     ];

    //     try {
    //         Log::info('Starting refund processing', [
    //             'return_id'       => $returnOrder->id,
    //             'order_id'        => $order->id,
    //             'payment_id'      => $paymentId,
    //             'payment_gateway' => $gateway,
    //             'order_paid'      => $orderPaidAmount,
    //             'deduction_5pct'  => $deductionAmount,
    //             'refund_amount'   => $refundAmount,
    //             'admin_notes'     => $adminNotes,
    //             'approved_by'     => $approvedBy,
    //         ]);

    //         // ---------------------------------------------
    //         // Gateway-wise refund processing
    //         // ---------------------------------------------
    //         switch ($gateway) {

    //             case 'razorpay':

    //                 $refundResponse = $this->razorpayService
    //                     ->refundPayment($paymentId, $refundAmount);

    //                 break;

    //             case 'axispg':

    //                 $refundResponse = $this->axisPgService
    //                     ->refundPayment($paymentId, $refundAmount, $order);

    //                 break;

    //             // case 'hdfc_sg':

    //             //     $refundResponse = $this->hdfcSmartGatewayService
    //             //         ->refundPayment($paymentId, $refundAmount, $order);

    //             //     break;

    //             // case 'hdfc_ie':

    //             //     $refundResponse = $this->hdfcIeService
    //             //         ->refundPayment($paymentId, $refundAmount, $order);

    //             //     break;

    //             default:

    //                 throw new Exception(
    //                     'Refund not supported for gateway: ' . $gateway
    //                 );
    //         }

    //         // ---------------------------------------------
    //         // Validate gateway response
    //         // ---------------------------------------------
    //         if (
    //             !is_array($refundResponse) ||
    //             empty($refundResponse['refund_id']) ||
    //             empty($refundResponse['status'])
    //         ) {
    //             throw new Exception(
    //                 ucfirst($gateway) . ' refund failed: invalid refund response.'
    //             );
    //         }

    //         // ---------------------------------------------
    //         // Map gateway status to our enum
    //         // ---------------------------------------------
    //         $statusMap = [
    //             'processing' => 'initiated',
    //             'pending'    => 'initiated',
    //             'initiated'  => 'initiated',
    //             'processed'  => 'completed',
    //             'completed'  => 'completed',
    //             'success'    => 'completed',
    //             'failed'     => 'failed',
    //         ];

    //         $refundStatus = $statusMap[strtolower($refundResponse['status'])] ?? 'initiated';

    //         // ---------------------------------------------
    //         // Insert into refunds table
    //         // ---------------------------------------------
    //         $refund = Refund::create([
    //             'order_id'            => $order->id,
    //             'order_line_id'       => $returnOrder->order_line_id,
    //             'return_id'           => $returnOrder->id,
    //             'amount'              => $refundAmount,
    //             'gateway_reference'   => $refundResponse['refund_id'],
    //             'status'              => $refundStatus,
    //             'completed_at'        => ($refundStatus === 'completed')
    //                 ? now()
    //                 : null,
    //             'failure_reason'      => null,
    //             'notes'               => $adminNotes,
    //             'approved_by'         => $approvedBy,
    //             'refund_method'       => $gateway,
    //             'deduction_breakdown' => $deductionBreakdown,
    //         ]);

    //         // ---------------------------------------------
    //         // Update OrderReturn with refund details
    //         // ---------------------------------------------
    //         $updateData = [
    //             'refund_transaction_id'  => $refundResponse['refund_id'],
    //             'refund_status'          => $refundStatus,
    //             'refund_processed_at'    => now(),
    //             'refund_gateway_charges' => $deductionAmount,
    //         ];

    //         if (Schema::hasColumn('order_returns', 'refund_id')) {
    //             $updateData['refund_id'] = $refund->id;
    //         }

    //         $returnOrder->update($updateData);

    //         // ---------------------------------------------
    //         // Notify user (non-fatal)
    //         // ---------------------------------------------
    //         $user = $order->user;

    //         if ($user) {
    //             try {
    //                 // Keep your existing notification/email code here.
    //             } catch (\Throwable $e) {
    //                 Log::error('Refund notification failed', [
    //                     'return_id' => $returnOrder->id,
    //                     'error'     => $e->getMessage(),
    //                 ]);
    //             }
    //         }

    //         Log::info('Refund processed successfully', [
    //             'return_id'         => $returnOrder->id,
    //             'order_id'          => $order->id,
    //             'gateway'           => $gateway,
    //             'refund_id'         => $refund->id,
    //             'gateway_reference' => $refundResponse['refund_id'],
    //             'amount'            => $refundAmount,
    //             'status'            => $refundStatus,
    //         ]);

    //         return [
    //             'success'             => true,
    //             'refund_id'           => $refundResponse['refund_id'],
    //             'local_refund_id'     => $refund->id,
    //             'amount'              => $refundAmount,
    //             'status'              => $refundStatus,
    //             'deduction_breakdown' => $deductionBreakdown,
    //         ];
    //     } catch (\Throwable $e) {

    //         Log::error('Refund processing failed', [
    //             'return_id'     => $returnOrder->id,
    //             'order_id'      => $order->id,
    //             'payment_id'    => $paymentId,
    //             'gateway'       => $gateway,
    //             'refund_amount' => $refundAmount,
    //             'error'         => $e->getMessage(),
    //         ]);

    //         // Mark refund as failed if possible
    //         try {
    //             $returnOrder->update([
    //                 'refund_status' => 'failed',
    //             ]);
    //         } catch (\Throwable $inner) {
    //             Log::error('Failed to update return refund status', [
    //                 'return_id' => $returnOrder->id,
    //                 'error'     => $inner->getMessage(),
    //             ]);
    //         }

    //         throw new Exception(
    //             'Refund processing failed: ' . $e->getMessage(),
    //             (int) $e->getCode(),
    //             $e
    //         );
    //     }
    // }


    protected function processRefund(
        OrderReturn $returnOrder,
        ?float $refundAmount = null,
        ?string $adminNotes = null,
        ?int $approvedBy = null
    ): array {
        $order = $returnOrder->order;

        if (!$order) {
            throw new Exception('Order not found for this return.');
        }

        $gateway = strtolower($order->payment_gateway ?? 'razorpay');

        // ---------------------------------------------
        // Resolve refund amount
        // ---------------------------------------------
        $orderPaidAmount = (float) $returnOrder->refund_subtotal;

        if ($refundAmount === null) {
            $refundAmount = (float) $returnOrder->total_refund_amount;
        }

        $refundAmount = round($refundAmount, 2);

        // ---------------------------------------------
        // Validations
        // ---------------------------------------------
        if ($refundAmount <= 0) {
            throw new Exception('Refund amount must be greater than zero.');
        }

        if ($orderPaidAmount > 0 && $refundAmount > $orderPaidAmount) {
            throw new Exception(
                "Refund amount ({$refundAmount}) cannot exceed the paid amount ({$orderPaidAmount}) "
                    . "for order {$order->order_reference}"
            );
        }

        // ---------------------------------------------
        // Deduction breakdown
        // ---------------------------------------------
        // refundAmount is already the NET amount.
        // Do not deduct another 5% here.
        $deductionAmount = round($orderPaidAmount - $refundAmount, 2);

        if ($deductionAmount < 0) {
            $deductionAmount = 0.0;
        }

        $deductionBreakdown = [
            'order_paid_amount' => round($orderPaidAmount, 2),
            'deduction_percent' => $orderPaidAmount > 0
                ? round(($deductionAmount / $orderPaidAmount) * 100, 2)
                : 0,
            'deduction_amount' => $deductionAmount,
            'net_refund' => $refundAmount,
            'calculated_at' => now()->toDateTimeString(),
        ];

        try {
            Log::info('Starting refund processing', [
                'return_id' => $returnOrder->id,
                'order_id' => $order->id,
                'payment_gateway' => $gateway,
                'order_paid' => $orderPaidAmount,
                'deduction_amount' => $deductionAmount,
                'refund_amount' => $refundAmount,
                'admin_notes' => $adminNotes,
                'approved_by' => $approvedBy,
            ]);

            $refundStatus = 'completed';
            $gatewayReference = null;

            // ---------------------------------------------
            // Actual gateway refund ONLY for Razorpay
            // ---------------------------------------------
            if ($gateway === 'razorpay') {

                $paymentId = $order->gateway_transaction_id;

                if (empty($paymentId)) {
                    throw new Exception(
                        'Razorpay Payment ID is missing for order: '
                            . $order->order_reference
                    );
                }

                $refundResponse = $this->razorpayService->refundPayment(
                    $paymentId,
                    $refundAmount
                );

                if (
                    !is_array($refundResponse) ||
                    empty($refundResponse['refund_id']) ||
                    empty($refundResponse['status'])
                ) {
                    throw new Exception(
                        'Razorpay refund failed: invalid refund response.'
                    );
                }

                $statusMap = [
                    'processing' => 'initiated',
                    'pending' => 'initiated',
                    'initiated' => 'initiated',
                    'processed' => 'completed',
                    'completed' => 'completed',
                    'success' => 'completed',
                    'failed' => 'failed',
                ];

                $refundStatus = $statusMap[strtolower($refundResponse['status'])] ?? 'initiated';

                $gatewayReference = $refundResponse['refund_id'];

                if ($refundStatus === 'failed') {
                    throw new Exception('Razorpay refund failed.');
                }
            } else {

                // ---------------------------------------------
                // Other gateways: MANUAL REFUND
                // ---------------------------------------------
                $refundStatus = 'completed';
                $gatewayReference = null;
            }

            // ---------------------------------------------
            // Insert into refunds table
            // ---------------------------------------------
            $refundData = [
                'order_id' => $order->id,
                'order_line_id' => $returnOrder->order_line_id,
                'return_id' => $returnOrder->id,

                // Original amount before deduction
                'amount' => $orderPaidAmount > 0
                    ? $orderPaidAmount
                    : $refundAmount,

                'gateway_reference' => $gatewayReference,
                'status' => $refundStatus,
                'completed_at' => $refundStatus === 'completed'
                    ? now()
                    : null,
                'failure_reason' => null,
                'notes' => $adminNotes,
                'approved_by' => $approvedBy,
                'refund_method' => $gateway,
                'deduction_breakdown' => $deductionBreakdown,
            ];

            // Store final refund amount separately.
            if (Schema::hasColumn('refunds', 'adjusted_amount')) {
                $refundData['adjusted_amount'] = $refundAmount;
            }

            $refund = Refund::create($refundData);

            // ---------------------------------------------
            // Update OrderReturn
            // ---------------------------------------------
            $updateData = [
                'refund_transaction_id' => $gatewayReference,
                'refund_status' => $refundStatus,
                'refund_processed_at' => now(),
                'refund_gateway_charges' => $deductionAmount,
            ];

            if (Schema::hasColumn('order_returns', 'refund_id')) {
                $updateData['refund_id'] = $refund->id;
            }

            $returnOrder->update($updateData);

            // ---------------------------------------------
            // Notify user (non-fatal)
            // ---------------------------------------------
            $user = $order->user;

            if ($user) {
                try {
                    // Keep your existing notification/email code here.
                } catch (\Throwable $e) {
                    Log::error('Refund notification failed', [
                        'return_id' => $returnOrder->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            Log::info('Refund processed successfully', [
                'return_id' => $returnOrder->id,
                'order_id' => $order->id,
                'gateway' => $gateway,
                'refund_type' => $gateway === 'razorpay'
                    ? 'gateway'
                    : 'manual',
                'refund_id' => $refund->id,
                'gateway_reference' => $gatewayReference,
                'amount' => $refundAmount,
                'status' => $refundStatus,
            ]);

            return [
                'success' => true,

                // Gateway refund ID for Razorpay,
                // local refund ID for manual refunds.
                'refund_id' => $gatewayReference ?? $refund->id,

                'local_refund_id' => $refund->id,
                'amount' => $refundAmount,
                'status' => $refundStatus,
                'refund_type' => $gateway === 'razorpay'
                    ? 'gateway'
                    : 'manual',
                'deduction_breakdown' => $deductionBreakdown,
            ];
        } catch (\Throwable $e) {

            Log::error('Refund processing failed', [
                'return_id' => $returnOrder->id,
                'order_id' => $order->id,
                'gateway' => $gateway,
                'refund_amount' => $refundAmount,
                'error' => $e->getMessage(),
            ]);

            try {
                $returnOrder->update([
                    'refund_status' => 'failed',
                ]);
            } catch (\Throwable $inner) {
                Log::error('Failed to update return refund status', [
                    'return_id' => $returnOrder->id,
                    'error' => $inner->getMessage(),
                ]);
            }

            throw new Exception(
                'Refund processing failed: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
    }



    protected function calculateRefundAmountFromItems(OrderReturn $returnOrder): float
    {
        $totalLineTotal = 0.00;
        $items = $returnOrder->items ?? [];

        foreach ($items as $item) {
            // Handle both array and object access
            $lineTotal = is_array($item)
                ? ($item['line_total'] ?? 0)
                : ($item->line_total ?? 0);

            $totalLineTotal += (float) $lineTotal;
        }

        // Add shipping refund
        $shippingRefund = (float) ($returnOrder->refund_shipping ?? 0);

        // Total refund = line totals + shipping
        $totalRefund = $totalLineTotal + $shippingRefund;

        Log::debug('Refund amount calculation', [
            'return_id' => $returnOrder->id,
            'line_totals_sum' => $totalLineTotal,
            'shipping_refund' => $shippingRefund,
            'total_refund' => $totalRefund,
            'items_count' => count($items),
        ]);

        return round($totalRefund, 2);
    }

    /**
     * Get all line totals from the return items.
     */
    protected function getItemLineTotals(OrderReturn $returnOrder): array
    {
        $lineTotals = [];
        $items = $returnOrder->items ?? [];

        foreach ($items as $item) {
            $lineTotal = is_array($item)
                ? ($item['line_total'] ?? 0)
                : ($item->line_total ?? 0);

            $orderLineId = is_array($item)
                ? ($item['order_line_id'] ?? null)
                : ($item->order_line_id ?? null);

            $productName = is_array($item)
                ? ($item['product_name'] ?? 'Unknown')
                : ($item->product_name ?? 'Unknown');

            $lineTotals[] = [
                'order_line_id' => $orderLineId,
                'product_name' => $productName,
                'line_total' => (float) $lineTotal,
            ];
        }

        return $lineTotals;
    }

    /**
     * Validate if refund amount matches the expected calculation.
     * Useful for debugging and double-checking.
     */
    protected function validateRefundAmount(OrderReturn $returnOrder): bool
    {
        $calculatedAmount = $this->calculateRefundAmountFromItems($returnOrder);
        $storedAmount = (float) ($returnOrder->total_refund_amount ?? 0);

        $difference = abs($calculatedAmount - $storedAmount);

        if ($difference > 0.01) { // Allow small floating point differences
            Log::warning('Refund amount mismatch detected', [
                'return_id' => $returnOrder->id,
                'calculated_amount' => $calculatedAmount,
                'stored_amount' => $storedAmount,
                'difference' => $difference,
                'items' => $this->getItemLineTotals($returnOrder),
            ]);
            return false;
        }

        return true;
    }

    /**
     * Create admin notification for return
     */
    protected function createReturnNotification(OrderReturn $returnOrder, string $status): void
    {
        $messages = [
            'pending' => [
                'title' => 'New Return Request',
                'message' => "Order #{$returnOrder->order->order_reference} has a new return request. Total refund amount: ₹{$returnOrder->total_refund_amount}",
                'priority' => 'high',
            ],
            'approved' => [
                'title' => 'Return Request Approved',
                'message' => "Return for Order #{$returnOrder->order->order_reference} has been approved. Refund amount: ₹{$returnOrder->total_refund_amount}",
                'priority' => 'medium',
            ],
            'rejected' => [
                'title' => 'Return Request Rejected',
                'message' => "Return for Order #{$returnOrder->order->order_reference} has been rejected.",
                'priority' => 'medium',
            ],
            'received' => [
                'title' => 'Return Items Received',
                'message' => "Return for Order #{$returnOrder->order->order_reference} items have been received.",
                'priority' => 'medium',
            ],
            'completed' => [
                'title' => 'Return Completed',
                'message' => "Return for Order #{$returnOrder->order->order_reference} has been completed. Refund processed.",
                'priority' => 'low',
            ],
        ];

        $notification = $messages[$status] ?? $messages['pending'];

        AdminNotification::create([
            'admin_id' => 1, // Main admin - you can modify to send to multiple admins
            'type' => 'return_' . $status,
            'title' => $notification['title'],
            'message' => $notification['message'],
            'reference_type' => 'return',
            'reference_id' => $returnOrder->id,
            'priority' => $notification['priority'],
            'extra_data' => json_encode([
                'order_reference' => $returnOrder->order->order_reference ?? null,
                'user_id' => $returnOrder->user_id,
                'total_refund' => (float) $returnOrder->total_refund_amount,
                'items_count' => count($returnOrder->items),
                'status' => $returnOrder->status,
                'return_id' => $returnOrder->id,
            ]),
        ]);
    }

    /**
     * Send notification to user for cooling-off
     */
    protected function sendCoolingOffNotification(OrderReturn $returnOrder, string $status): void
    {
        $user = $returnOrder->user;
        $order = $returnOrder->order;

        if (!$user) {
            Log::warning('User not found for cooling-off notification', [
                'return_id' => $returnOrder->id,
                'user_id' => $returnOrder->user_id,
            ]);
            return;
        }

        // Build notification data
        $notificationData = [
            'type' => 'cooling_off_' . $status,
            'extra_data' => [
                'return_id' => $returnOrder->id,
                'order_id' => $order->id,
                'order_reference' => $order->order_reference,
                'refund_amount' => (float) $returnOrder->total_refund_amount,
                'status' => $status,
            ],
        ];

        if ($status === 'approved') {
            $notificationData['title'] = 'Cooling-Off Withdrawal Approved';
            $notificationData['message'] = "Your cooling-off withdrawal for Order #{$order->order_reference} has been approved. Stock has been restored and refund of ₹{$returnOrder->total_refund_amount} will be processed within 5-7 business days.";
            $notificationData['icon'] = 'check-circle';
            $notificationData['color'] = 'success';

            Log::info('Cooling-off approval notification sent to user', [
                'user_id' => $user->id,
                'return_id' => $returnOrder->id,
                'notification_type' => 'cooling_off_approved',
            ]);
        } elseif ($status === 'rejected') {
            $notificationData['title'] = 'Cooling-Off Withdrawal Rejected';
            $notificationData['message'] = "Your cooling-off withdrawal for Order #{$order->order_reference} has been rejected. Reason: " . ($returnOrder->rejection_reason ?? 'Not specified');
            $notificationData['icon'] = 'x-circle';
            $notificationData['color'] = 'danger';

            Log::info('Cooling-off rejection notification sent to user', [
                'user_id' => $user->id,
                'return_id' => $returnOrder->id,
                'notification_type' => 'cooling_off_rejected',
            ]);
        } else {
            // Pending status
            $notificationData['title'] = 'Cooling-Off Withdrawal Initiated';
            $notificationData['message'] = "Your cooling-off withdrawal for Order #{$order->order_reference} has been initiated. Awaiting admin approval.";
            $notificationData['icon'] = 'clock';
            $notificationData['color'] = 'warning';

            Log::info('Cooling-off initiated notification sent to user', [
                'user_id' => $user->id,
                'return_id' => $returnOrder->id,
                'notification_type' => 'cooling_off_initiated',
            ]);
        }

        // Store in database notifications table
        DB::table('notifications')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => 'App\\Notifications\\DynamicNotification',
            'notifiable_type' => 'App\\Models\\User',
            'notifiable_id' => $user->id,
            'data' => json_encode($notificationData),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Optional: Send email/SMS notification
        // Add email notification here if needed
    }

    /**
     * Send notification to user
     */
    // protected function sendUserNotification(OrderReturn $returnOrder, string $status): void
    // {
    //     try {
    //         $returnOrder->loadMissing(['order.user', 'user']);
    //         $user = $returnOrder->user ?? $returnOrder->order->user ?? null;

    //         if (!$user) {
    //             Log::warning('sendUserNotification: no user found', [
    //                 'return_id' => $returnOrder->id,
    //                 'status'    => $status,
    //             ]);
    //             return;
    //         }

    //         [$title, $message] = match ($status) {
    //             'received'  => ['Return received', 'We have received your returned item.'],
    //             'completed' => ['Return completed', 'Your refund has been processed successfully.'],
    //             'approved'  => ['Return approved', 'Your return request has been approved.'],
    //             'rejected'  => ['Return rejected', 'Unfortunately, your return request was rejected.'],
    //             default     => ['Return update', 'There is an update on your return request.'],
    //         };

    //         DB::table('notifications')->insert([
    //             'id'              => (string) Str::uuid(),
    //             'type'            => 'App\\Notifications\\ReturnStatusNotification',
    //             'notifiable_type' => get_class($user),
    //             'notifiable_id'   => $user->id,
    //             'data'            => json_encode([
    //                 'return_id' => $returnOrder->id,
    //                 'order_id'  => $returnOrder->order_id,
    //                 'status'    => $status,
    //                 'title'     => $title,
    //                 'message'   => $message,
    //                 'url'       => url('/returns/' . $returnOrder->id),
    //             ]),
    //             'read_at'    => null,
    //             'created_at' => now(),
    //             'updated_at' => now(),
    //         ]);

    //         Log::info('User notification stored', [
    //             'return_id' => $returnOrder->id,
    //             'user_id'   => $user->id,
    //             'status'    => $status,
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Failed to store user notification', [
    //             'return_id' => $returnOrder->id,
    //             'status'    => $status,
    //             'error'     => $e->getMessage(),
    //         ]);
    //     }
    // }
    protected function sendUserNotification(OrderReturn $returnOrder, string $status): void
    {
        try {
            $returnOrder->loadMissing(['order.user', 'user']);
            $user = $returnOrder->user ?? $returnOrder->order->user ?? null;

            if (!$user) {
                Log::warning('sendUserNotification: no user found', [
                    'return_id' => $returnOrder->id,
                    'status'    => $status,
                ]);
                return;
            }

            // ---- Dynamic event name: return vs buyback ----
            $type       = strtolower($returnOrder->type ?? 'return'); // 'return' | 'buyback'
            $eventType  = "{$type}_{$status}";                        // e.g. 'return_approved', 'buyback_rejected'

            // ---- Title / message map (works for both types) ----
            $label = $type === 'buyback' ? 'Buyback' : 'Return';

            [$title, $message] = match ($status) {
                'received'  => ["{$label} received",  "We have received your {$type} item."],
                'completed' => ["{$label} completed", "Your refund has been processed successfully."],
                'approved'  => ["{$label} approved",  "Your {$type} request has been approved."],
                'rejected'  => ["{$label} rejected",  "Unfortunately, your {$type} request was rejected."],
                default     => ["{$label} update",    "There is an update on your {$type} request."],
            };

            // ---- Build template data for NotificationService ----
            $templateData = [
                'title'           => $title,
                'message'         => $message,
                'return_id'       => $returnOrder->id,
                'order_id'        => $returnOrder->order_id,
                'order_reference' => $returnOrder->order->order_reference ?? '',
                'status'          => $status,
                'type'            => $type,
                'customer_name'   => $user->full_name ?? $user->name ?? 'Customer',
                'total_refund_amount' => number_format((float) ($returnOrder->total_refund_amount ?? 0), 2),
                'reason'          => $returnOrder->reason ?? '',
                'rejection_reason' => $returnOrder->rejection_reason ?? '',
                'admin_notes'     => $returnOrder->admin_notes ?? '',
                'approved_at'     => $returnOrder->approved_at?->format('d M Y, h:i A') ?? '',
                'rejected_at'     => $returnOrder->rejected_at?->format('d M Y, h:i A') ?? '',
                'received_at'     => $returnOrder->received_at?->format('d M Y, h:i A') ?? '',
                'completed_at'    => $returnOrder->completed_at?->format('d M Y, h:i A') ?? '',
                'url'             => rtrim(config('app.frontend_url', config('app.url')), '/')
                    . "/returns/{$returnOrder->id}",
            ];

            // ---- Send via NotificationService (DB + mail) ----
            $this->notificationService->sendUserNotification(
                $user,
                $eventType,
                $templateData,
                ['database', 'mail']
            );

            Log::info('User return/buyback notification dispatched', [
                'return_id'  => $returnOrder->id,
                'user_id'    => $user->id,
                'event_type' => $eventType,
                'status'     => $status,
                'type'       => $type,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to send user return/buyback notification', [
                'return_id' => $returnOrder->id,
                'status'    => $status,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /**
     * Approve a cooling-off withdrawal request.
     *
     * Because cooling-off withdrawals are always a refund (no replacement option),
     * we trigger the Ignite cancellation and local reversal events immediately upon approval.
     *
     * @param int $returnId
     * @param int $adminId
     * @param string|null $adminNotes
     * @return array
     * @throws Exception
     */
    public function approveCoolingOff(int $returnId, int $adminId, ?string $adminNotes = null): array
    {
        $returnOrder = OrderReturn::with(['order', 'user'])
            ->where('type', 'cooling_off')
            ->findOrFail($returnId);

        if (!$returnOrder->canApprove()) {
            throw new Exception('This cooling-off request cannot be approved (already processed).');
        }

        return DB::transaction(function () use ($returnOrder, $adminId, $adminNotes) {
            // 1. Update return status
            $returnOrder->update([
                'status' => 'approved',
                'admin_id' => $adminId,
                'admin_notes' => $adminNotes,
                'approved_at' => now(),
            ]);

            // 2. Update order lines
            foreach ($returnOrder->items as $item) {
                $orderLine = OrderLine::find($item['order_line_id']);
                if ($orderLine && $orderLine->return_status === 'pending') {
                    $orderLine->update([
                        'return_status' => 'approved',
                        'delivery_status' => 'return_approved',
                        'return_approved_at' => now(),
                    ]);
                }
            }

            // ========== STOCK RESTORE ==========
            try {
                $this->restoreStockForReturn($returnOrder);
                Log::info('Stock restored successfully for cooling-off', [
                    'return_id' => $returnOrder->id,
                    'order_reference' => $returnOrder->order->order_reference ?? null,
                ]);
            } catch (\Exception $e) {
                Log::error('Stock restore failed for cooling-off', [
                    'return_id' => $returnOrder->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
            // ========== END STOCK RESTORE ==========

            // 3. Update order-level return status
            $this->updateOrderReturnStatus($returnOrder->order);

            // 4. Update distributor status (if distributor)
            if ($returnOrder->user->account_type === 'distributor') {
                $returnOrder->user->update([
                    'distributor_status' => 'withdrawn',
                    'is_active' => false,
                ]);

                Log::info('Distributor withdrawn via cooling-off', [
                    'user_id' => $returnOrder->user->id,
                    'return_id' => $returnOrder->id,
                ]);
            }

            // ========== LINE-WISE IGNITE CANCEL & REVERSAL TRIGGER ==========
            // Cooling-off is always a refund, so we trigger it right away.
            $order = $returnOrder->order;

            foreach ($returnOrder->items ?? [] as $item) {
                $orderLine = OrderLine::find($item['order_line_id'] ?? null);

                if (!$orderLine) {
                    continue;
                }

                $linePayload = [
                    'eventId'             => 'evt_' . \Illuminate\Support\Str::random(24),
                    'action'              => 'REVERSAL',
                    'orderReference'      => $order->order_reference,
                    'orderLineId'         => $orderLine->id,
                    'productIdentifier'   => (string) $orderLine->product_id,
                    'productName'         => $orderLine->product?->name,
                    'quantity'            => (int) $item['quantity'],
                    'unitPriceCharged'    => (float) $orderLine->unit_price,
                    'lineTotal'           => (float) $item['line_total'],
                    'reversedValue'       => (float) $item['line_total'],
                    'originalCv'          => (float) ($orderLine->ignite_cv_posted ?? $orderLine->commissionable_volume ?? 0),
                    'igniteOrderNo'       => $orderLine->ignite_order_no,
                    'reason'              => 'Cooling-off withdrawal',
                    'purchaserIdentifier' => (string) $returnOrder->user_id,
                    'accountType'         => $order->order_type === 'distributor' ? 'DISTRIBUTOR' : 'CUSTOMER',
                    'eventTimestamp'      => now()->toIso8601String(),
                ];

                CommissionApiEvent::create([
                    'event_type'    => 'reversal',
                    'order_id'      => $order->id,
                    'payload'       => json_encode($linePayload),
                    'status'        => 'pending',
                    'retry_count'   => 0,
                    'max_retries'   => 5,
                    'last_attempt'  => null,
                    'error_message' => null,
                    'response_data' => null,
                ]);

                if (!empty($orderLine->ignite_order_no) && $orderLine->ignite_sync_status !== 'cancelled') {
                    DB::afterCommit(function () use ($orderLine) {
                        \App\Jobs\CancelOrderOnIgniteJob::dispatch($orderLine->id);
                    });
                }
            }
            // ========== END LINE-WISE REVERSAL ==========

            // 5. User Notifications
            try {
                $this->sendCoolingOffNotification($returnOrder, 'approved');
                Log::info('Cooling-off approval notification sent to user', [
                    'return_id' => $returnOrder->id,
                    'user_id' => $returnOrder->user_id,
                ]);
            } catch (\Exception $e) {
                Log::error('Failed to send cooling-off notification', [
                    'return_id' => $returnOrder->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // 6. Admin notification
            $this->createReturnNotification($returnOrder, 'approved');

            // 7. Logging
            Log::info('Cooling-off withdrawal approved', [
                'return_id' => $returnOrder->id,
                'admin_id' => $adminId,
                'refund_amount' => $returnOrder->total_refund_amount,
                'user_id' => $returnOrder->user_id,
                'stock_restored' => true,
            ]);

            return [
                'success' => true,
                'message' => 'Cooling-off withdrawal approved successfully. Stock restored and refund will be processed within 5-7 business days.',
                'return_id' => $returnOrder->id,
                'status' => 'approved',
                'refund_amount' => (float) $returnOrder->total_refund_amount,
                'admin_notes' => $adminNotes,
                'stock_restored' => true,
            ];
        });
    }

    /**
     * Admin: Reject Cooling-Off Withdrawal
     *
     * @param int $returnId
     * @param int $adminId
     * @param string $rejectionReason
     * @return array
     * @throws Exception
     */
    public function rejectCoolingOff(int $returnId, int $adminId, string $rejectionReason): array
    {
        $returnOrder = OrderReturn::with(['order', 'user'])
            ->where('type', 'cooling_off')
            ->findOrFail($returnId);

        if (!$returnOrder->canReject()) {
            throw new Exception('This cooling-off request cannot be rejected (already processed).');
        }

        return DB::transaction(function () use ($returnOrder, $adminId, $rejectionReason) {
            // 1. Update return status
            $returnOrder->update([
                'status' => 'rejected',
                'admin_id' => $adminId,
                'rejection_reason' => $rejectionReason,
                'rejected_at' => now(),
            ]);

            // 2. Reset order lines
            foreach ($returnOrder->items as $item) {
                $orderLine = OrderLine::find($item['order_line_id']);
                if ($orderLine && $orderLine->return_status === 'pending') {
                    $currentReturnedQuantity = (int) ($orderLine->returned_quantity ?? 0);
                    $returnQuantity = (int) ($item['quantity'] ?? 0);
                    $newReturnedQuantity = max(0, $currentReturnedQuantity - $returnQuantity);

                    $orderLine->update([
                        'return_status' => 'rejected',
                        'delivery_status' => 'return_rejected',
                        'return_rejected_at' => now(),
                        'return_rejection_reason' => $rejectionReason,
                        'return_requested_at' => null,
                        'returned_quantity' => $newReturnedQuantity,
                    ]);
                }
            }

            // 3. Update order-level return status
            $this->updateOrderReturnStatus($returnOrder->order);
            // $this->updateOrderMainStatus($returnOrder->order);

            // ========== NEW: USER NOTIFICATION ==========
            try {
                $this->sendCoolingOffNotification($returnOrder, 'rejected');
                Log::info('Cooling-off rejection notification sent to user', [
                    'return_id' => $returnOrder->id,
                    'user_id' => $returnOrder->user_id,
                ]);
            } catch (\Exception $e) {
                Log::error('Failed to send cooling-off rejection notification', [
                    'return_id' => $returnOrder->id,
                    'error' => $e->getMessage(),
                ]);
            }
            // ========== END USER NOTIFICATION ==========

            // 4. Admin notification (existing)
            $this->createReturnNotification($returnOrder, 'rejected');

            // 5. Logging
            Log::info('Cooling-off withdrawal rejected', [
                'return_id' => $returnOrder->id,
                'admin_id' => $adminId,
                'reason' => $rejectionReason,
            ]);

            return [
                'success' => true,
                'message' => 'Cooling-off withdrawal rejected.',
                'return_id' => $returnOrder->id,
                'status' => 'rejected',
                'rejection_reason' => $rejectionReason,
            ];
        });
    }
    public function getRefundableAmount(Order $order): float
    {
        $alreadyRefunded = Refund::where('order_id', $order->id)
            ->whereIn('status', ['initiated', 'completed'])
            ->sum('amount');

        return max(0, (float) $order->amount_paid - (float) $alreadyRefunded);
    }

    // app/Services/ReturnService.php

    /**
     * Process full refund for cancellation (creates refunds table & credit note)
     */


    // public function processRefundForOrder(
    //     Order $order,
    //     ?int $orderLineId,
    //     string $reason,
    //     ?float $refundAmount = null,
    //     ?string $adminNotes = null,
    //     ?int $approvedBy = null,
    //     ?string $cancel = null
    // ): void {
    //     $refundable = $this->getRefundableAmount($order);
    //     $refundAmount = $refundAmount ?? $refundable;

    //     if ($refundAmount > $refundable) {
    //         throw new Exception(
    //             "Refund amount ({$refundAmount}) exceeds refundable amount ({$refundable}) for order {$order->order_reference}"
    //         );
    //     }

    //     if ($refundAmount <= 0) {
    //         Log::warning('Refund skipped: refund amount is zero', [
    //             'order_id' => $order->id,
    //         ]);
    //         return;
    //     }

    //     $gateway = strtolower($order->payment_gateway ?? 'razorpay');

    //     try {
    //         // Gateway-wise refund processing
    //         switch ($gateway) {

    //             case 'razorpay':
    //                 $paymentId = $order->gateway_transaction_id;

    //                 if (empty($paymentId)) {
    //                     throw new Exception(
    //                         'Razorpay Payment ID missing for order: ' .
    //                             $order->order_reference
    //                     );
    //                 }

    //                 $refundResponse = $this->razorpayService
    //                     ->refundPayment($paymentId, $refundAmount);
    //                 break;

    //             case 'axispg':
    //                 $paymentId = $order->gateway_transaction_id;
    //                 dd($paymentId);

    //                 if (empty($paymentId)) {
    //                     throw new Exception(
    //                         'Axis PG Transaction ID missing for order: ' .
    //                             $order->order_reference
    //                     );
    //                 }

    //                 $refundResponse = $this->axisPgService
    //                     ->refundPayment($paymentId, $refundAmount, $order);
    //                 break;

    //             // case 'hdfc_sg':
    //             //     $paymentId = $order->gateway_transaction_id;

    //             //     if (empty($paymentId)) {
    //             //         throw new Exception(
    //             //             'HDFC SmartGateway Payment ID missing for order: ' .
    //             //                 $order->order_reference
    //             //         );
    //             //     }

    //             //     $refundResponse = $this->hdfcSmartGatewayService
    //             //         ->refundPayment($paymentId, $refundAmount, $order);
    //             //     break;

    //             // case 'hdfc_ie':
    //             //     $paymentId = $order->gateway_transaction_id;

    //             //     if (empty($paymentId)) {
    //             //         throw new Exception(
    //             //             'HDFC IE Payment ID missing for order: ' .
    //             //                 $order->order_reference
    //             //         );
    //             //     }

    //             //     $refundResponse = $this->hdfcIeService
    //             //         ->refundPayment($paymentId, $refundAmount, $order);
    //             //     break;

    //             default:
    //                 throw new Exception(
    //                     'Refund not supported for gateway: ' . $gateway
    //                 );
    //         }

    //         if (
    //             empty($refundResponse['refund_id']) ||
    //             empty($refundResponse['status'])
    //         ) {
    //             throw new Exception(
    //                 ucfirst($gateway) . ' refund failed: invalid refund response'
    //             );
    //         }

    //         $statusMap = [
    //             'processing' => 'initiated',
    //             'pending'    => 'initiated',
    //             'initiated'  => 'initiated',
    //             'processed'  => 'completed',
    //             'completed'  => 'completed',
    //             'success'    => 'completed',
    //             'failed'     => 'failed',
    //         ];

    //         $refundStatus = $statusMap[strtolower($refundResponse['status'])] ?? 'initiated';

    //         $refund = Refund::create([
    //             'order_id'          => $order->id,
    //             'order_line_id'     => $orderLineId,
    //             'return_id'         => null,
    //             'amount'            => $refundAmount,
    //             'gateway_reference' => $refundResponse['refund_id'],
    //             'status'            => $refundStatus,
    //             'completed_at'      => $refundStatus === 'completed'
    //                 ? now()
    //                 : null,
    //             'failure_reason'    => null,
    //             'notes'             => $adminNotes,
    //             'approved_by'       => $approvedBy,
    //             'refund_method'     => $gateway,
    //         ]);

    //         $totalRefunded = Refund::where('order_id', $order->id)
    //             ->whereIn('status', ['initiated', 'completed'])
    //             ->sum('amount');

    //         $fullyRefunded = $totalRefunded >= (float) $order->amount_paid;

    //         $order->update([
    //             'refund_status' => $fullyRefunded ? 'completed' : 'partial',
    //             'refunded_at'   => $fullyRefunded
    //                 ? now()
    //                 : $order->refunded_at,
    //         ]);

    //         Log::info('Refund processed successfully', [
    //             'order_id'       => $order->id,
    //             'gateway'        => $gateway,
    //             'refund_id'      => $refund->id,
    //             'gateway_refund' => $refundResponse['refund_id'],
    //             'order_line_id'  => $orderLineId,
    //             'amount'         => $refundAmount,
    //             'total_refunded' => $totalRefunded,
    //             'fully_refunded' => $fullyRefunded,
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Refund failed', [
    //             'order_id' => $order->id,
    //             'gateway'  => $gateway,
    //             'error'    => $e->getMessage(),
    //         ]);

    //         throw $e;
    //     }
    // }

    public function processRefundForOrder(
        Order $order,
        ?int $orderLineId,
        string $reason,
        ?float $refundAmount = null,
        ?string $adminNotes = null,
        ?int $approvedBy = null,
        ?string $cancel = null
    ): void {
        $refundable = $this->getRefundableAmount($order);
        $refundAmount = round($refundAmount ?? $refundable, 2);

        if ($refundAmount > $refundable) {
            throw new Exception(
                "Refund amount ({$refundAmount}) exceeds refundable amount ({$refundable}) for order {$order->order_reference}"
            );
        }

        if ($refundAmount <= 0) {
            Log::warning('Refund skipped: refund amount is zero', [
                'order_id' => $order->id,
            ]);

            return;
        }

        $gateway = strtolower($order->payment_gateway ?? 'razorpay');

        try {
            $refundStatus = 'completed';
            $gatewayReference = null;

            // ---------------------------------------------
            // Actual refund API only for Razorpay
            // ---------------------------------------------
            if ($gateway === 'razorpay') {

                $paymentId = $order->gateway_transaction_id;

                if (empty($paymentId)) {
                    throw new Exception(
                        'Razorpay Payment ID missing for order: '
                            . $order->order_reference
                    );
                }

                $refundResponse = $this->razorpayService->refundPayment(
                    $paymentId,
                    $refundAmount
                );

                if (
                    !is_array($refundResponse) ||
                    empty($refundResponse['refund_id']) ||
                    empty($refundResponse['status'])
                ) {
                    throw new Exception(
                        'Razorpay refund failed: invalid refund response'
                    );
                }

                $statusMap = [
                    'processing' => 'initiated',
                    'pending' => 'initiated',
                    'initiated' => 'initiated',
                    'processed' => 'completed',
                    'completed' => 'completed',
                    'success' => 'completed',
                    'failed' => 'failed',
                ];

                $refundStatus = $statusMap[strtolower($refundResponse['status'])] ?? 'initiated';

                $gatewayReference = $refundResponse['refund_id'];

                if ($refundStatus === 'failed') {
                    throw new Exception('Razorpay refund failed.');
                }
            } else {

                // ---------------------------------------------
                // Other gateways: MANUAL REFUND
                // ---------------------------------------------
                $refundStatus = 'completed';
                $gatewayReference = null;
            }

            // ---------------------------------------------
            // Prepare refund data
            // ---------------------------------------------
            $refundData = [
                'order_id' => $order->id,
                'order_line_id' => $orderLineId,
                'return_id' => null,
                'amount' => $refundAmount,
                'gateway_reference' => $gatewayReference,
                'status' => $refundStatus,
                'completed_at' => $refundStatus === 'completed'
                    ? now()
                    : null,
                'failure_reason' => null,
                'notes' => $adminNotes ?: $reason,
                'approved_by' => $approvedBy,
                'refund_method' => $gateway,
            ];

            // ---------------------------------------------
            // Save adjusted amount if column exists
            // ---------------------------------------------
            if (Schema::hasColumn('refunds', 'adjusted_amount')) {
                $refundData['adjusted_amount'] = $refundAmount;
            }

            // ---------------------------------------------
            // Insert refund record
            // ---------------------------------------------
            $refund = Refund::create($refundData);

            // ---------------------------------------------
            // Calculate total refunded amount
            // ---------------------------------------------
            $totalRefunded = Refund::where('order_id', $order->id)
                ->whereIn('status', ['initiated', 'completed'])
                ->sum('adjusted_amount');

            // Fallback for installations without adjusted_amount
            if (!Schema::hasColumn('refunds', 'adjusted_amount')) {
                $totalRefunded = Refund::where('order_id', $order->id)
                    ->whereIn('status', ['initiated', 'completed'])
                    ->sum('amount');
            }

            $totalRefunded = round((float) $totalRefunded, 2);

            $fullyRefunded = $totalRefunded >= (float) $order->amount_paid;

            // ---------------------------------------------
            // Update order refund status
            // ---------------------------------------------
            $order->update([
                'refund_status' => $fullyRefunded
                    ? 'completed'
                    : 'partial',
                'refunded_at' => $fullyRefunded
                    ? now()
                    : $order->refunded_at,
            ]);

            Log::info('Refund processed successfully', [
                'order_id' => $order->id,
                'gateway' => $gateway,
                'refund_id' => $refund->id,
                'gateway_refund' => $gatewayReference,
                'refund_type' => $gateway === 'razorpay'
                    ? 'gateway'
                    : 'manual',
                'order_line_id' => $orderLineId,
                'amount' => $refundAmount,
                'total_refunded' => $totalRefunded,
                'fully_refunded' => $fullyRefunded,
            ]);
        } catch (\Throwable $e) {

            Log::error('Refund failed', [
                'order_id' => $order->id,
                'gateway' => $gateway,
                'refund_amount' => $refundAmount,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }


    protected function generateCreditNoteForCancellation(Order $order, int $refundId, string $reason, $refundAmount): void
    {
        $creditNoteService = app(\App\Services\CreditNoteService::class);

        // Build items array
        $items = [];
        $refundSubtotal = 0;
        $refundTax = 0;

        foreach ($order->lines as $line) {
            $subtotal = (float) $line->unit_price * $line->quantity;
            $tax = (float) ($line->gst_amount ?? 0);
            $lineTotal = $subtotal + $tax;

            $items[] = [
                'order_line_id' => $line->id,
                'product_id'    => $line->product_id,
                'product_name'  => $line->product?->name ?? 'Unknown',
                'quantity'      => $line->quantity,
                'unit_price'    => (float) $line->unit_price,
                'gst_rate'      => (float) $line->gst_rate,
                'subtotal'      => $subtotal,
                'tax'           => $tax,
                'line_total'    => $lineTotal,
                'reason'        => $reason,
                'image_paths'   => [],
                'return_status' => 'completed',
            ];

            $refundSubtotal += $subtotal;
            $refundTax += $tax;
        }


        //  dummy OrderReturn – assign everything at once
        $returnOrder = new \App\Models\OrderReturn();
        // All setttt
        $returnOrder->order = $order;
        $returnOrder->user_id = $order->user_id;
        $returnOrder->type = 'cancellation';
        $returnOrder->reason = $reason;
        $returnOrder->items = $items;
        $returnOrder->refund_subtotal = $refundSubtotal;
        $returnOrder->refund_tax = $refundTax;
        $returnOrder->refund_shipping = (float) $order->shipping_charge; // full shipping refund
        $returnOrder->total_refund_amount = (float) $order->amount_paid;

        // Generate credit note
        $creditNoteService->generateFromReturn($returnOrder, $refundId, $refundAmount);
    }
}
