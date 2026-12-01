<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminNotification;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OrderShippingDetail;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Setting;
use App\Services\CheckoutService;
use App\Services\InvoiceService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use App\Services\CancellationService;
use Exception;
use App\Traits\AuditLogTrait;
use Illuminate\Support\Facades\Log;
use App\Services\NotificationService;
use App\Services\ReturnService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;

class OrderController extends Controller
{
    use AuditLogTrait;

    protected $checkoutService;
    protected $invoiceService;
    protected NotificationService $notificationService;
    protected $cancellationService;
    protected $returnService;
    public function __construct(CheckoutService $checkoutService, NotificationService $notificationService, InvoiceService $invoiceService, CancellationService $cancellationService, ReturnService $returnService)
    {
        $this->checkoutService = $checkoutService;
        $this->notificationService = $notificationService;
        $this->cancellationService = $cancellationService;
        $this->invoiceService = $invoiceService;
        $this->returnService = $returnService;
    }

    public function requestCancellation(Request $request, string $orderReference): JsonResponse
    {
        $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        try {
            $result = $this->cancellationService->requestCancellation(
                auth()->id(),
                $orderReference,
                $request->reason
            );

            $order = Order::where('order_reference', $orderReference)->firstOrFail();

            // Admin notification (order-level)
            $this->sendAdminNotification(
                'New Cancellation Request',
                "User " . auth()->user()->name . " requested cancellation for order #{$orderReference}",
                'order_cancellation_request',
                $order->id,
                'high',
                [
                    'order_reference'  => $orderReference,
                    'user_id'          => auth()->id(),
                    'user_name'        => auth()->user()->full_name,
                    'user_email'       => auth()->user()->email,
                    'reason'           => $request->reason,
                    'order_total'      => $order->total,
                    'affected_lines'   => $result['affected_lines'],
                    'line_count'       => count($result['affected_lines']),
                    'requested_at'     => now()->toDateTimeString(),
                ]
            );

            Log::info('Order-level cancellation requested', [
                'order_reference' => $orderReference,
                'user_id'         => auth()->id(),
                'line_count'      => count($result['affected_lines']),
                'reason'          => $request->reason,
            ]);

            return response()->json([
                'success' => true,
                'data'    => $result,
                'message' => 'Cancellation request submitted for the entire order. Waiting for admin approval.',
            ]);
        } catch (\Exception $e) {
            Log::error('Cancellation request failed: ' . $e->getMessage(), [
                'order_reference' => $orderReference,
                'user_id'         => auth()->id(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    protected function sendAdminNotification($title, $message, $type, $referenceId, $priority = 'medium', $extraData = [])
    {
        AdminNotification::create([
            'admin_id' => "1",
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'reference_type' => 'order_line',
            'reference_id' => $referenceId,
            'priority' => $priority,
            'extra_data' => json_encode($extraData),
            'read' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function getConfirmedOrder(string $orderReference): JsonResponse
    {
        try {
            // Fetch the single order by reference for this user
            $order = Order::with([
                'user',
                'lines.product',
                'lines.product.images',
                'lines.variant',
                'billingAddress',
                'deliveryAddress',
            ])
                ->where('order_reference', $orderReference)
                ->where('user_id', auth()->id())
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'No order found for reference: ' . $orderReference,
                ], 404);
            }

            // Order must be confirmed
            if ($order->status !== 'confirmed') {
                return response()->json([
                    'success' => false,
                    'message' => 'Order is not confirmed yet. Current status: ' . $order->status,
                ], 400);
            }

            // Format the order
            $formattedOrder = $this->formatOrderDetails($order);

            // =============================================
            // ORDER SUMMARY (single order)
            // =============================================
            $summary = [
                'order_reference'      => $order->order_reference,
                'order_id'             => $order->id,
                'status'               => $order->status,

                'subtotal'             => round($order->subtotal, 2),
                'total_gst'            => round($order->total_gst, 2),
                'total_cgst'           => round($order->total_cgst, 2),
                'total_sgst'           => round($order->total_sgst, 2),
                'total_igst'           => round($order->total_igst, 2),

                // Shipping from order_lines (source of truth)
                'shipping_charge'      => round(
                    $order->lines->sum(function ($line) {
                        return ($line->shipping_charge ?? 0) * $line->quantity;
                    }),
                    2
                ),

                'coupon_code'          => $order->coupon_code,
                'coupon_discount'      => round($order->coupon_discount, 2),
                'coin_redeemed'        => $order->coin_redeemed,
                'coin_redeemed_amount' => round($order->coin_redeemed_amount, 2),
                'total_payable'        => round($order->total_payable, 2),
                'amount_paid'          => round($order->amount_paid, 2),

                'total_items'          => $order->lines->count(),
            ];

            return response()->json([
                'success' => true,
                'data' => [
                    'order_reference'   => $orderReference,
                    'summary'           => $summary,
                    'order'             => $formattedOrder,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 404);
        }
    }

    public function withdrawCancel(Request $request, string $orderReference): JsonResponse
    {
        $validator = Validator::make(
            ['order_reference' => $orderReference],
            ['order_reference' => 'required|string|exists:orders,order_reference']
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid order reference.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        try {
            $result = DB::transaction(function () use ($orderReference, $request) {

                $order = Order::where('order_reference', $orderReference)
                    ->lockForUpdate()
                    ->first();

                if (!$order) {
                    throw new \Exception('Order not found.');
                }

                if ($request->user() && $order->user_id !== $request->user()->id) {
                    throw new \Exception('You are not authorized to withdraw the cancellation.');
                }

                // Sirf cancel_pending lines uthao
                $pendingLines = $order->lines()
                    ->where('delivery_status', 'cancel_pending')
                    ->lockForUpdate()
                    ->get();

                if ($pendingLines->isEmpty()) {
                    throw new \Exception('No cancellation is pending for this order.');
                }

                // Saari pending lines ko confirmed wapas karo
                $restored = [];
                foreach ($pendingLines as $line) {
                    $line->update([
                        'delivery_status'           => 'confirmed',
                        'cancellation_requested_at' => null,
                        'cancelled_at'              => null,
                        'cancellation_reason'       => null,
                    ]);

                    $restored[] = $line->id;
                }

                $order->updateOrderStatus();

                return [
                    'order'          => $order->fresh(),
                    'restored_lines' => $restored,
                ];
            });

            return response()->json([
                'success' => true,
                'message' => 'Cancellation withdrawn successfully for the entire order.',
                'data' => [
                    'order_id'        => $result['order']->id,
                    'order_reference' => $result['order']->order_reference,
                    'order_status'    => $result['order']->status,
                    'restored_lines'  => $result['restored_lines'],
                ],
            ], 200);
        } catch (\Exception $e) {
            Log::error('Withdraw cancellation failed', [
                'order_reference' => $orderReference,
                'error'           => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Format order details — pulls shipping charge from order_lines
     */

    private function formatOrderDetails(Order $order): array
    {
        $lines = $order->lines->map(function ($line) {
            // Shipping charge from order_lines table
            $shippingChargePerUnit = $line->shipping_charge ?? 0;
            $lineShippingCharge    = $shippingChargePerUnit * $line->quantity;

            // Product image
            $primaryImage = $line->product?->images?->where('is_primary', true)->first()
                ?? $line->product?->images?->first();

            return [
                'id'                        => $line->id,
                'product_id'                => $line->product_id,
                'variant_id'                => $line->variant_id,
                'product_name'              => $line->product?->name,
                'product_code'              => $line->product?->product_code,
                'variant_sku'               => $line->variant?->sku,
                'variant_attributes'        => $line->variant?->attributes,
                'quantity'                  => $line->quantity,
                'unit_price'                => round($line->unit_price, 2),

                // Shipping from order_lines
                'shipping_charge_per_unit'  => round($shippingChargePerUnit, 2),
                'total_shipping_charge'     => round($lineShippingCharge, 2),

                // Tax
                'gst_rate'                  => $line->gst_rate,
                'cgst_rate'                 => $line->cgst_rate,
                'sgst_rate'                 => $line->sgst_rate,
                'igst_rate'                 => $line->igst_rate,
                'gst_amount'                => round($line->gst_amount, 2),
                'cgst_amount'               => round($line->cgst_amount, 2),
                'sgst_amount'               => round($line->sgst_amount, 2),
                'igst_amount'               => round($line->igst_amount, 2),

                // Line total
                'line_total'                => round($line->line_total, 2),

                // Delivery
                'delivery_status'           => $line->delivery_status,
                'return_status'             => $line->return_status,

                // Image
                'product_image'             => $primaryImage
                    ? asset('storage/' . $primaryImage->image)
                    : null,
            ];
        })->values()->toArray();

        // Sum shipping from order lines (source of truth)
        $totalShippingFromLines = collect($lines)->sum('total_shipping_charge');

        return [
            'order_id'                => $order->id,
            'order_reference'         => $order->order_reference,
            // removed: 'order_group_id' => $order->order_group_id,
            'status'                  => $order->status,
            'order_type'              => $order->order_type,
            'checkout_type'           => $order->checkout_type,
            'confirmed_at'            => $order->confirmed_at,

            // Financials
            'subtotal'                => round($order->subtotal, 2),
            'coupon_code'             => $order->coupon_code,
            'coupon_discount'         => round($order->coupon_discount, 2),
            'coin_redeemed'           => $order->coin_redeemed,
            'coin_redeemed_amount'    => round($order->coin_redeemed_amount, 2),

            // Tax
            'total_gst'               => round($order->total_gst, 2),
            'total_cgst'              => round($order->total_cgst, 2),
            'total_sgst'              => round($order->total_sgst, 2),
            'total_igst'              => round($order->total_igst, 2),

            // Shipping pulled from order_lines (not from orders.shipping_charge)
            'shipping_charge'         => round($totalShippingFromLines, 2),

            'total_payable'           => round($order->total_payable, 2),
            'amount_paid'             => round($order->amount_paid, 2),

            // Payment
            'payment_gateway'         => $order->payment_gateway,
            'gateway_transaction_id'  => $order->gateway_transaction_id,

            // Addresses
            'billing_address' => $order->billingAddress ? [
                'id'             => $order->billingAddress->id,
                'address_line_1' => $order->billingAddress->billing_address_line_1,
                'address_line_2' => $order->billingAddress->billing_address_line_2,
                'city'           => $order->billingAddress->billing_city,
                'state'          => $order->billingAddress->billing_state,
                'pincode'        => $order->billingAddress->billing_postcode,
                'country'        => $order->billingAddress->billing_country,
            ] : null,

            'delivery_address' => $order->deliveryAddress ? [
                'id'             => $order->deliveryAddress->id,
                'address_line_1' => $order->deliveryAddress->address_line_1,
                'address_line_2' => $order->deliveryAddress->address_line_2,
                'city'           => $order->deliveryAddress->city,
                'state'          => $order->deliveryAddress->state,
                'pincode'        => $order->deliveryAddress->pincode,
                'country'        => $order->deliveryAddress->country,
            ] : null,

            // User
            'user' => $order->user ? [
                'id'    => $order->user->id,
                'name'  => $order->user->name,
                'email' => $order->user->email,
                'phone' => $order->user->phone ?? null,
            ] : null,

            // Line items
            'items'          => $lines,
            'items_count'    => count($lines),

            // Timestamps
            'created_at'     => $order->created_at,
            'updated_at'     => $order->updated_at,
        ];
    }

    private function formatAddress($address): string
    {
        $parts = [
            $address->address_line_1,
            $address->address_line_2,
            $address->city,
            $address->state,
            $address->postal_code,
            $address->country ?? 'India',
        ];

        return implode(', ', array_filter($parts));
    }


    // public function getOrder()
    // {
    //     try {
    //         // ============================================================
    //         // AUTO-EXPIRE: pending + unpaid orders older than 30 min -> cancelled
    //         // ============================================================
    //         $expiredOrderIds = Order::where('user_id', auth()->id())
    //             ->where('status', 'pending')
    //             ->where('amount_paid', 0)
    //             ->where('created_at', '<', now()->subMinutes(30))
    //             ->pluck('id');

    //         if ($expiredOrderIds->isNotEmpty()) {
    //             DB::transaction(function () use ($expiredOrderIds) {
    //                 Order::whereIn('id', $expiredOrderIds)
    //                     ->update(['status' => 'cancelled']);

    //                 OrderLine::whereIn('order_id', $expiredOrderIds)
    //                     ->update(['delivery_status' => 'cancelled']);
    //             });
    //         }

    //         // ============================================================
    //         // FETCH ORDER LINES
    //         // ============================================================
    //         $orderLines = OrderLine::with([
    //             'order.user',
    //             'order.billingAddress',
    //             'order.deliveryAddress',
    //             'order.shippingMethod',
    //             'order.invoice',
    //             'order.returns',
    //             'order.creditNotes',
    //             'product',
    //             'refunds',
    //             'product.images',
    //             'product.reviews' => function ($query) {
    //                 $query->where('status', 'approved')
    //                     ->with(['user', 'images']);
    //             },
    //         ])
    //             ->whereHas('order', function ($query) {
    //                 $query->where('user_id', auth()->id());
    //             })
    //             ->latest('id')
    //             ->get();

    //         $comboChildren = $this->buildComboChildrenMap(
    //             $orderLines->pluck('product')->filter()->unique('id')->values()
    //         );

    //         $buybackActivate = Setting::where('key', 'buyback_activate')->value('value');
    //         $returnWindowDays = (int) setting('return_window_days', 30);

    //         $gatewayChargesMap = [
    //             'razorpay'  => (float) Setting::where('key', 'gateway_charges')->value('value'),
    //             'hdfc_sg'   => (float) Setting::where('key', 'hdfc_gateway_charges')->value('value'),
    //             'hdfc_ie'   => (float) Setting::where('key', 'hdfc_gateway_charges')->value('value'),
    //             'axispg'    => (float) Setting::where('key', 'freecharge_gateway_charges')->value('value'),
    //         ];

    //         // Helper to format dates
    //         $formatDate = function ($date) {
    //             if (!$date) return null;
    //             if ($date instanceof \Carbon\Carbon) return $date->toDateTimeString();
    //             if (is_string($date)) {
    //                 try {
    //                     return \Carbon\Carbon::parse($date)->toDateTimeString();
    //                 } catch (\Exception $e) {
    //                     return $date;
    //                 }
    //             }
    //             return null;
    //         };

    //         // ============================================================
    //         // GROUP ORDER LINES BY ORDER
    //         // ============================================================
    //         $groupedByOrder = $orderLines->groupBy('order_id');

    //         $orders = [];

    //         foreach ($groupedByOrder as $orderId => $lines) {
    //             $order   = $lines->first()->order;
    //             $user    = $order->user;
    //             $product = null; // will be set per line

    //             $gateway = strtolower($order->payment_gateway ?? 'razorpay');
    //             $gatewayChargesPercent = $gatewayChargesMap[$gateway]
    //                 ?? $gatewayChargesMap['razorpay']
    //                 ?? 2.36;

    //             // Repay window
    //             $repayDeadline = $order->created_at?->copy()->addMinutes(30);
    //             $canRepay = $order->status === 'pending'
    //                 && (float) $order->amount_paid === 0.0
    //                 && $repayDeadline
    //                 && now()->lessThan($repayDeadline);

    //             // Format returns once per order
    //             $returns = $order->returns->map(function ($return) {
    //                 $returnItems = [];
    //                 if ($return->items) {
    //                     $items = is_string($return->items) ? json_decode($return->items, true) : $return->items;
    //                     foreach ($items as $item) {
    //                         $imagePaths = $item['image_paths'] ?? [];
    //                         $fullImageUrls = array_map(fn($p) => asset('storage/' . $p), $imagePaths);
    //                         $returnItems[] = [
    //                             'order_line_id' => $item['order_line_id'] ?? null,
    //                             'product_id'    => $item['product_id'] ?? null,
    //                             'product_name'  => $item['product_name'] ?? 'Unknown',
    //                             'quantity'      => $item['quantity'] ?? 0,
    //                             'unit_price'    => (float) ($item['unit_price'] ?? 0),
    //                             'gst_rate'      => (float) ($item['gst_rate'] ?? 0),
    //                             'subtotal'      => (float) ($item['subtotal'] ?? 0),
    //                             'tax'           => (float) ($item['tax'] ?? 0),
    //                             'line_total'    => (float) ($item['line_total'] ?? 0),
    //                             'reason'        => $item['reason'] ?? null,
    //                             'image_paths'   => $imagePaths,
    //                             'image_urls'    => $fullImageUrls,
    //                             'return_status' => $item['return_status'] ?? 'pending',
    //                         ];
    //                     }
    //                 }

    //                 $generalImages = [];
    //                 if ($return->general_images) {
    //                     $images = is_string($return->general_images)
    //                         ? json_decode($return->general_images, true)
    //                         : $return->general_images;
    //                     foreach ($images as $image) {
    //                         $generalImages[] = ['path' => $image, 'url' => asset('storage/' . $image)];
    //                     }
    //                 }

    //                 return [
    //                     'id'                  => $return->id,
    //                     'order_id'            => $return->order_id,
    //                     'user_id'             => $return->user_id,
    //                     'type'                => $return->type,
    //                     'items'               => $returnItems,
    //                     'status'              => $return->status,
    //                     'refund_subtotal'     => (float) $return->refund_subtotal,
    //                     'refund_tax'          => (float) $return->refund_tax,
    //                     'refund_line_total'   => (float) ($return->refund_line_total ?? 0),
    //                     'refund_shipping'     => (float) $return->refund_shipping,
    //                     'total_refund_amount' => (float) $return->total_refund_amount,
    //                     'refund_status'       => $return->refund_status,
    //                     'refund_processed_at' => $return->refund_processed_at?->toDateTimeString(),
    //                     'admin_notes'         => $return->admin_notes,
    //                     'rejection_reason'    => $return->rejection_reason,
    //                 ];
    //             })->values()->toArray();

    //             // Build items for this order
    //             $items = [];

    //             foreach ($lines as $line) {
    //                 $product = $line->product;

    //                 $completedRefunds = $line->refunds->where('status', 'completed');
    //                 $refundedAmount = $completedRefunds->isNotEmpty()
    //                     ? (float) $completedRefunds->sum('amount')
    //                     : null;

    //                 // Product images
    //                 $images = [];
    //                 $primaryImage = null;
    //                 if ($product && $product->images) {
    //                     foreach ($product->images as $image) {
    //                         $images[] = [
    //                             'id'         => $image->id,
    //                             'image_url'  => asset('storage/' . $image->image),
    //                             'is_primary' => $image->is_primary,
    //                         ];
    //                         if ($image->is_primary) {
    //                             $primaryImage = asset('storage/' . $image->image);
    //                         }
    //                     }
    //                     if (!$primaryImage && !empty($images)) {
    //                         $primaryImage = $images[0]['image_url'];
    //                     }
    //                 }

    //                 // Approved reviews for this line only
    //                 $productReviews = [];
    //                 if ($product && $product->reviews) {
    //                     foreach ($product->reviews as $review) {
    //                         if ($review->status === 'approved' && (int) $review->order_line_id === (int) $line->id) {
    //                             $productReviews[] = [
    //                                 'id'                   => $review->id,
    //                                 'user_id'              => $review->user_id,
    //                                 'user_name'            => $review->user?->full_name ?? $review->user?->name ?? 'Unknown User',
    //                                 'rating'               => (int) $review->rating,
    //                                 'review_text'          => $review->review_text,
    //                                 'order_id'             => $review->order_id,
    //                                 'order_line_id'        => $review->order_line_id,
    //                                 'status'               => $review->status,
    //                                 'is_verified_purchase' => true,
    //                                 'images' => $review->images
    //                                     ? $review->images->map(fn($img) => [
    //                                         'id'         => $img->id,
    //                                         'image_url'  => $img->image_url ?? asset('storage/' . $img->image),
    //                                         'sort_order' => $img->sort_order ?? 0,
    //                                     ])->values()->toArray()
    //                                     : [],
    //                                 'created_at' => $review->created_at?->toDateTimeString(),
    //                                 'updated_at' => $review->updated_at?->toDateTimeString(),
    //                             ];
    //                         }
    //                     }
    //                 }

    //                 // Per-line credit notes
    //                 $itemCreditNotes = [];
    //                 $orderCreditNotes = $order->creditNotes ?? collect();
    //                 foreach ($orderCreditNotes as $cn) {
    //                     $cnItems = is_string($cn->items) ? json_decode($cn->items, true) : $cn->items;
    //                     if (is_array($cnItems)) {
    //                         foreach ($cnItems as $cnItem) {
    //                             if (($cnItem['order_line_id'] ?? null) == $line->id) {
    //                                 $itemCreditNotes[] = [
    //                                     'id'                     => $cn->id,
    //                                     'credit_note_number'     => $cn->credit_note_number,
    //                                     'original_invoice_number' => $cn->original_invoice_number,
    //                                     'amount'                 => (float) $cn->amount,
    //                                     'issued_at'              => $formatDate($cn->issued_at),
    //                                     'download_url'           => "/api/credit-notes/{$cn->id}/download-data",
    //                                 ];
    //                                 break;
    //                             }
    //                         }
    //                     }
    //                 }

    //                 // Return estimate calculations
    //                 $quantity         = (int) $line->quantity;
    //                 $unitPrice        = (float) $line->unit_price;
    //                 $gstRate          = (float) $line->gst_rate;
    //                 $shippingPerUnit  = (float) $line->shipping_charge;
    //                 $lineTotal        = (float) $line->line_total;
    //                 $gstAmount        = (float) $line->gst_amount;
    //                 $finalAmount      = $lineTotal + ($quantity * $shippingPerUnit);

    //                 $returnMethod = null;
    //                 foreach ($order->returns as $return) {
    //                     $returnItems = is_string($return->items)
    //                         ? json_decode($return->items, true)
    //                         : $return->items;
    //                     if (is_array($returnItems)) {
    //                         foreach ($returnItems as $rItem) {
    //                             if (($rItem['order_line_id'] ?? null) == $line->id) {
    //                                 $returnMethod = $rItem['return_method']
    //                                     ?? $return->return_method
    //                                     ?? null;
    //                                 break 2;
    //                             }
    //                         }
    //                     }
    //                 }

    //                 $totalShippingForLine = $quantity * $shippingPerUnit;
    //                 $deductedShippingCharges = 0;
    //                 if ($returnMethod === 'doorstep') {
    //                     $deductedShippingCharges = 2 * $totalShippingForLine;
    //                 } elseif ($returnMethod === 'courier') {
    //                     $deductedShippingCharges = 1 * $totalShippingForLine;
    //                 }

    //                 $gatewayCharges = $finalAmount * ($gatewayChargesPercent / 100);
    //                 $taxAmount = $gstAmount;
    //                 $totalReturnableAmount = $finalAmount - $deductedShippingCharges - $gatewayCharges;
    //                 if ($totalReturnableAmount < 0) $totalReturnableAmount = 0;

    //                 // Per-line reviewed check
    //                 $isReviewed = \App\Models\ProductReview::where('user_id', auth()->id())
    //                     ->where('product_id', $line->product_id)
    //                     ->where('order_line_id', $line->id)
    //                     ->where('status', 'approved')
    //                     ->exists();

    //                 $items[] = [
    //                     // Line item details
    //                     'line_id'              => $line->id,
    //                     'product_id'           => $line->product_id,
    //                     'item_reference_id'    => $line->item_reference_id,
    //                     'product_name'         => $product?->name ?? 'Product Not Found',
    //                     'product_slug'         => $product?->slug ?? 'Not Found',
    //                     'product_code'         => $product?->product_code ?? 'N/A',
    //                     'quantity'             => $line->quantity,
    //                     'unit_price'           => (float) $line->unit_price,
    //                     'gst_rate'             => (float) $line->gst_rate,
    //                     'gst_amount'           => (float) $line->gst_amount,
    //                     'line_total'           => (float) $line->line_total,
    //                     'refunded_amount'      => $refundedAmount,
    //                     'final_amount'         => (float) $finalAmount,
    //                     'delivery_charges'     => (float) $totalShippingForLine,
    //                     'commissionable_volume' => (float) $line->commissionable_volume,

    //                     // Product status
    //                     'delivery_status'             => $line->delivery_status ?? 'pending',
    //                     'return_status'               => $line->return_status ?? 'none',
    //                     'returned_quantity'           => (int) ($line->returned_quantity ?? 0),
    //                     'available_for_return'        => $line->getAvailableForReturnAttribute(),
    //                     'is_returnable'               => $line->isReturnable() ?? true,
    //                     'is_cancel_return_allowed'    => $line->is_cancel_return_allowed,

    //                     // Timeline
    //                     'timeline' => [
    //                         'order_placed'           => $formatDate($order->created_at),
    //                         'order_confirmed'        => $formatDate($order->confirmed_at),
    //                         'shipped_at'             => $formatDate($line->shipped_at),
    //                         'cancelled_at'           => $formatDate($line->cancelled_at),
    //                         'dispatched_at'          => $formatDate($line->dispatched_at),
    //                         'return_applicable_till' => $line->dispatched_at
    //                             ? $formatDate(\Carbon\Carbon::parse($line->dispatched_at)->addDays($returnWindowDays))
    //                             : null,
    //                         'delivered_at'           => $formatDate($line->delivered_at),
    //                         'return_requested_at'    => $formatDate($line->return_requested_at),
    //                         'return_approved_at'     => $formatDate($line->return_approved_at),
    //                         'return_rejected_at'     => $formatDate($line->return_rejected_at),
    //                         'return_completed_at'    => $formatDate($line->return_completed_at),
    //                         'buyback_requested_at'   => $formatDate($line->buyback_requested_at),
    //                         'buyback_approved_at'    => $formatDate($line->buyback_approved_at),
    //                         'buyback_rejected_at'    => $formatDate($line->buyback_rejected_at),
    //                         'buyback_refunded_at'    => $formatDate($line->buyback_refunded_at),
    //                     ],

    //                     'is_reviewed'      => $isReviewed,
    //                     'images'           => $images,
    //                     'primary_image'    => $primaryImage,
    //                     'product_type'     => ($product && $this->isComboProduct($product)) ? 'combo' : 'single',
    //                     'combo_products'   => ($product && $this->isComboProduct($product))
    //                         ? ($comboChildren[$product->id] ?? [])
    //                         : [],
    //                     'product_reviews'  => $productReviews,

    //                     // Return estimate
    //                     'return_method'              => $returnMethod,
    //                     'deducted_shipping_charges'  => round($deductedShippingCharges, 2),
    //                     'gateway_charges'            => round($gatewayCharges, 2),
    //                     'gateway_charges_percent'    => $gatewayChargesPercent,
    //                     'tax_amount'                 => round($taxAmount, 2),
    //                     'total_returnable_amount'    => round($totalReturnableAmount, 2),

    //                     'credit_notes' => $itemCreditNotes,
    //                 ];
    //             }

    //             // Billing / delivery address
    //             $billingAddress  = $order->billingAddress;
    //             $deliveryAddress = $order->deliveryAddress;
    //             $shippingMethod  = $order->shippingMethod;

    //             // Build the final order object
    //             $orders[] = [
    //                 // Order level info
    //                 'order_id'         => $order->id,
    //                 'order_reference'  => $order->order_reference,
    //                 'is_cancel_return_allowed'  => $order->is_cancel_return_allowed ?? false,
    //                 'order_status'     => $order->status,
    //                 'order_type'       => $order->order_type,
    //                 'order_date'       => $formatDate($order->created_at),
    //                 'confirmed_date'   => $formatDate($order->confirmed_at),

    //                 // Payment / financials
    //                 'payment_gateway'         => $order->payment_gateway ?? 'Razorpay',
    //                 'gateway_transaction_id'  => $order->gateway_transaction_id,
    //                 'amount_paid'             => (float) $order->amount_paid,
    //                 'payment_status'          => $order->amount_paid > 0 ? 'paid' : 'unpaid',
    //                 'subtotal'                => (float) $order->subtotal,
    //                 'total_gst'               => (float) $order->total_gst,
    //                 'shipping_charge'         => (float) $order->shipping_charge,
    //                 'coin_redeemed'           => (int) $order->coin_redeemed,
    //                 'coin_redeemed_amount'    => (float) $order->coin_redeemed_amount,
    //                 'total_payable'           => (float) $order->total_payable,

    //                 // Repay
    //                 'can_repay'          => $canRepay,
    //                 'payment_expires_at' => $repayDeadline?->toDateTimeString(),
    //                 'payment_expires_in' => $canRepay ? now()->diffInSeconds($repayDeadline, false) : 0,

    //                 // Tax breakdown
    //                 'tax_breakdown' => !empty($order->tax_breakdown)
    //                     ? (is_string($order->tax_breakdown) ? json_decode($order->tax_breakdown, true) : $order->tax_breakdown)
    //                     : [],

    //                 // Shipping method
    //                 'shipping_method' => $shippingMethod ? [
    //                     'id'               => $shippingMethod->id,
    //                     'name'             => $shippingMethod->name,
    //                     'code'             => $shippingMethod->code,
    //                     'description'      => $shippingMethod->description,
    //                     'base_rate'        => (float) $shippingMethod->base_rate,
    //                     'rate_type'        => $shippingMethod->rate_type,
    //                     'rate_value'       => (float) $shippingMethod->rate_value,
    //                     'min_order_amount' => (float) $shippingMethod->min_order_amount,
    //                     'max_order_amount' => (float) $shippingMethod->max_order_amount,
    //                     'estimated_days'   => $shippingMethod->estimated_days,
    //                     'is_active'        => (bool) $shippingMethod->is_active,
    //                 ] : null,

    //                 // Addresses
    //                 'billing_address' => $billingAddress ? [
    //                     'id'             => $billingAddress->id,
    //                     'full_name'      => $billingAddress->billing_recipient_name ?? null,
    //                     'phone'          => $billingAddress->billing_contact_number ?? null,
    //                     'address_line_1' => $billingAddress->billing_address_line_1,
    //                     'address_line_2' => $billingAddress->billing_address_line_2 ?? null,
    //                     'city'           => $billingAddress->billing_city,
    //                     'type'           => $billingAddress->type ?? null,
    //                     'state'          => $billingAddress->billing_state,
    //                     'postal_code'    => $billingAddress->billing_postcode,
    //                     'country'        => $billingAddress->billing_country ?? 'India',
    //                     'full_address'   => collect([
    //                         $billingAddress->billing_address_line_1,
    //                         $billingAddress->billing_address_line_2,
    //                         $billingAddress->billing_city,
    //                         $billingAddress->billing_state,
    //                         $billingAddress->billing_postcode,
    //                         $billingAddress->billing_country ?? 'India',
    //                     ])->filter()->implode(', '),
    //                 ] : null,

    //                 'delivery_address' => $deliveryAddress ? [
    //                     'id'             => $deliveryAddress->id,
    //                     'full_name'      => $deliveryAddress->recipient_name ?? null,
    //                     'phone'          => $deliveryAddress->contact_number ?? null,
    //                     'address_line_1' => $deliveryAddress->address_line_1,
    //                     'address_line_2' => $deliveryAddress->address_line_2 ?? null,
    //                     'city'           => $deliveryAddress->city,
    //                     'type'           => $deliveryAddress->type ?? null,
    //                     'state'          => $deliveryAddress->state,
    //                     'postal_code'    => $deliveryAddress->postal_code,
    //                     'country'        => $deliveryAddress->country ?? 'India',
    //                     'full_address'   => collect([
    //                         $deliveryAddress->address_line_1,
    //                         $deliveryAddress->address_line_2,
    //                         $deliveryAddress->city,
    //                         $deliveryAddress->state,
    //                         $deliveryAddress->postal_code,
    //                         $deliveryAddress->country ?? 'India',
    //                     ])->filter()->implode(', '),
    //                 ] : null,

    //                 // User
    //                 'user' => [
    //                     'id'             => $user->id,
    //                     'name'           => $user->name,
    //                     'email'          => $user->email,
    //                     'phone'          => $user->phone ?? null,
    //                     'is_distributor' => $user->isDistributor(),
    //                 ],

    //                 // Invoice
    //                 'invoice' => $order->invoice ? [
    //                     'invoice_number' => $order->invoice->invoice_number,
    //                     'generated_at'   => $formatDate($order->invoice->created_at),
    //                 ] : null,

    //                 // Returns
    //                 'returns' => $returns,

    //                 // Buyback flag
    //                 'is_buyback_enabled' => $buybackActivate,

    //                 // ============================================================
    //                 // ITEMS (the actual order lines under this order)
    //                 // ============================================================
    //                 'items' => $items,
    //             ];
    //         }

    //         return response()->json([
    //             'success' => true,
    //             'data' => $orders,
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Error in getOrder: ' . $e->getMessage());
    //         Log::error($e->getTraceAsString());

    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    // public function getOrder(Request $request)
    // {
    //     try {
    //         // ============================================================
    //         // AUTO-EXPIRE: pending + unpaid orders older than 30 min -> cancelled
    //         // ============================================================
    //         $expiredOrderIds = Order::where('user_id', auth()->id())
    //             ->where('status', 'pending')
    //             ->where('amount_paid', 0)
    //             ->where('created_at', '<', now()->subMinutes(30))
    //             ->pluck('id');

    //         if ($expiredOrderIds->isNotEmpty()) {
    //             DB::transaction(function () use ($expiredOrderIds) {
    //                 Order::whereIn('id', $expiredOrderIds)
    //                     ->update(['status' => 'cancelled']);

    //                 OrderLine::whereIn('order_id', $expiredOrderIds)
    //                     ->update(['delivery_status' => 'cancelled']);
    //             });
    //         }

    //         // ============================================================
    //         // SEARCH TERM
    //         // ============================================================
    //         $search = trim((string) $request->input('search', ''));

    //         // ============================================================
    //         // FETCH ORDER LINES
    //         // ============================================================
    //         $orderLines = OrderLine::with([
    //             'order.user',
    //             'order.billingAddress',
    //             'order.deliveryAddress',
    //             'order.shippingMethod',
    //             'order.invoice',
    //             'order.returns',
    //             'order.creditNotes',
    //             'product',
    //             'product.category',
    //             'product.brand',
    //             'refunds',
    //             'product.images',
    //             'product.reviews' => function ($query) {
    //                 $query->where('status', 'approved')
    //                     ->with(['user', 'images']);
    //             },
    //         ])
    //             ->whereHas('order', function ($query) {
    //                 $query->where('user_id', auth()->id());
    //             })
    //             ->when($search !== '', function ($query) use ($search) {
    //                 $like = '%' . $search . '%';
    //                 $query->where(function ($q) use ($like) {
    //                     $q->whereHas('order', function ($oq) use ($like) {
    //                         $oq->where('order_reference', 'like', $like);
    //                     })
    //                         ->orWhereHas('product', function ($pq) use ($like) {
    //                             $pq->where('name', 'like', $like)
    //                                 ->orWhereHas('category', function ($cq) use ($like) {
    //                                     $cq->where('categories.title', 'like', $like); // belongsTo -> categories table
    //                                 })
    //                                 ->orWhereHas('brand', function ($bq) use ($like) {
    //                                     $bq->where('brands.title', 'like', $like);
    //                                 });
    //                         });
    //                 });
    //             })
    //             ->latest('id')
    //             ->get();

    //         $comboChildren = $this->buildComboChildrenMap(
    //             $orderLines->pluck('product')->filter()->unique('id')->values()
    //         );

    //         $buybackActivate = Setting::where('key', 'buyback_activate')->value('value');
    //         $returnWindowDays = (int) setting('return_window_days', 30);

    //         $gatewayChargesMap = [
    //             'razorpay'  => (float) Setting::where('key', 'gateway_charges')->value('value'),
    //             'hdfc_sg'   => (float) Setting::where('key', 'hdfc_gateway_charges')->value('value'),
    //             'hdfc_ie'   => (float) Setting::where('key', 'hdfc_gateway_charges')->value('value'),
    //             'axispg'    => (float) Setting::where('key', 'freecharge_gateway_charges')->value('value'),
    //         ];

    //         // Helper to format dates
    //         $formatDate = function ($date) {
    //             if (!$date) return null;
    //             if ($date instanceof \Carbon\Carbon) return $date->toDateTimeString();
    //             if (is_string($date)) {
    //                 try {
    //                     return \Carbon\Carbon::parse($date)->toDateTimeString();
    //                 } catch (\Exception $e) {
    //                     return $date;
    //                 }
    //             }
    //             return null;
    //         };

    //         // ============================================================
    //         // GROUP ORDER LINES BY ORDER
    //         // ============================================================
    //         $groupedByOrder = $orderLines->groupBy('order_id');

    //         $orders = [];

    //         foreach ($groupedByOrder as $orderId => $lines) {
    //             $order   = $lines->first()->order;
    //             $user    = $order->user;
    //             $product = null; // will be set per line

    //             $gateway = strtolower($order->payment_gateway ?? 'razorpay');
    //             $gatewayChargesPercent = $gatewayChargesMap[$gateway]
    //                 ?? $gatewayChargesMap['razorpay']
    //                 ?? 2.36;

    //             // Repay window
    //             $repayDeadline = $order->created_at?->copy()->addMinutes(30);
    //             $canRepay = $order->status === 'pending'
    //                 && (float) $order->amount_paid === 0.0
    //                 && $repayDeadline
    //                 && now()->lessThan($repayDeadline);

    //             // Format returns once per order
    //             $returns = $order->returns->map(function ($return) {
    //                 $returnItems = [];
    //                 if ($return->items) {
    //                     $items = is_string($return->items) ? json_decode($return->items, true) : $return->items;
    //                     foreach ($items as $item) {
    //                         $imagePaths = $item['image_paths'] ?? [];
    //                         $fullImageUrls = array_map(fn($p) => asset('storage/' . $p), $imagePaths);
    //                         $returnItems[] = [
    //                             'order_line_id' => $item['order_line_id'] ?? null,
    //                             'product_id'    => $item['product_id'] ?? null,
    //                             'product_name'  => $item['product_name'] ?? 'Unknown',
    //                             'quantity'      => $item['quantity'] ?? 0,
    //                             'unit_price'    => (float) ($item['unit_price'] ?? 0),
    //                             'gst_rate'      => (float) ($item['gst_rate'] ?? 0),
    //                             'subtotal'      => (float) ($item['subtotal'] ?? 0),
    //                             'tax'           => (float) ($item['tax'] ?? 0),
    //                             'line_total'    => (float) ($item['line_total'] ?? 0),
    //                             'reason'        => $item['reason'] ?? null,
    //                             'image_paths'   => $imagePaths,
    //                             'image_urls'    => $fullImageUrls,
    //                             'return_status' => $item['return_status'] ?? 'pending',
    //                         ];
    //                     }
    //                 }

    //                 $generalImages = [];
    //                 if ($return->general_images) {
    //                     $images = is_string($return->general_images)
    //                         ? json_decode($return->general_images, true)
    //                         : $return->general_images;
    //                     foreach ($images as $image) {
    //                         $generalImages[] = ['path' => $image, 'url' => asset('storage/' . $image)];
    //                     }
    //                 }

    //                 return [
    //                     'id'                  => $return->id,
    //                     'order_id'            => $return->order_id,
    //                     'user_id'             => $return->user_id,
    //                     'type'                => $return->type,
    //                     'items'               => $returnItems,
    //                     'status'              => $return->status,
    //                     'refund_subtotal'     => (float) $return->refund_subtotal,
    //                     'refund_tax'          => (float) $return->refund_tax,
    //                     'refund_line_total'   => (float) ($return->refund_line_total ?? 0),
    //                     'refund_shipping'     => (float) $return->refund_shipping,
    //                     'total_refund_amount' => (float) $return->total_refund_amount,
    //                     'refund_status'       => $return->refund_status,
    //                     'refund_processed_at' => $return->refund_processed_at?->toDateTimeString(),
    //                     'admin_notes'         => $return->admin_notes,
    //                     'rejection_reason'    => $return->rejection_reason,
    //                 ];
    //             })->values()->toArray();

    //             // Build items for this order
    //             $items = [];

    //             foreach ($lines as $line) {
    //                 $product = $line->product;

    //                 $completedRefunds = $line->refunds->where('status', 'completed');
    //                 $refundedAmount = $completedRefunds->isNotEmpty()
    //                     ? (float) $completedRefunds->sum('amount')
    //                     : null;

    //                 // Product images
    //                 $images = [];
    //                 $primaryImage = null;
    //                 if ($product && $product->images) {
    //                     foreach ($product->images as $image) {
    //                         $images[] = [
    //                             'id'         => $image->id,
    //                             'image_url'  => asset('storage/' . $image->image),
    //                             'is_primary' => $image->is_primary,
    //                         ];
    //                         if ($image->is_primary) {
    //                             $primaryImage = asset('storage/' . $image->image);
    //                         }
    //                     }
    //                     if (!$primaryImage && !empty($images)) {
    //                         $primaryImage = $images[0]['image_url'];
    //                     }
    //                 }

    //                 // Approved reviews for this line only
    //                 $productReviews = [];
    //                 if ($product && $product->reviews) {
    //                     foreach ($product->reviews as $review) {
    //                         if ($review->status === 'approved' && (int) $review->order_line_id === (int) $line->id) {
    //                             $productReviews[] = [
    //                                 'id'                   => $review->id,
    //                                 'user_id'              => $review->user_id,
    //                                 'user_name'            => $review->user?->full_name ?? $review->user?->name ?? 'Unknown User',
    //                                 'rating'               => (int) $review->rating,
    //                                 'review_text'          => $review->review_text,
    //                                 'order_id'             => $review->order_id,
    //                                 'order_line_id'        => $review->order_line_id,
    //                                 'status'               => $review->status,
    //                                 'is_verified_purchase' => true,
    //                                 'images' => $review->images
    //                                     ? $review->images->map(fn($img) => [
    //                                         'id'         => $img->id,
    //                                         'image_url'  => $img->image_url ?? asset('storage/' . $img->image),
    //                                         'sort_order' => $img->sort_order ?? 0,
    //                                     ])->values()->toArray()
    //                                     : [],
    //                                 'created_at' => $review->created_at?->toDateTimeString(),
    //                                 'updated_at' => $review->updated_at?->toDateTimeString(),
    //                             ];
    //                         }
    //                     }
    //                 }

    //                 // Per-line credit notes
    //                 $itemCreditNotes = [];
    //                 $orderCreditNotes = $order->creditNotes ?? collect();
    //                 foreach ($orderCreditNotes as $cn) {
    //                     $cnItems = is_string($cn->items) ? json_decode($cn->items, true) : $cn->items;
    //                     if (is_array($cnItems)) {
    //                         foreach ($cnItems as $cnItem) {
    //                             if (($cnItem['order_line_id'] ?? null) == $line->id) {
    //                                 $itemCreditNotes[] = [
    //                                     'id'                     => $cn->id,
    //                                     'credit_note_number'     => $cn->credit_note_number,
    //                                     'original_invoice_number' => $cn->original_invoice_number,
    //                                     'amount'                 => (float) $cn->amount,
    //                                     'issued_at'              => $formatDate($cn->issued_at),
    //                                     'download_url'           => "/api/credit-notes/{$cn->id}/download-data",
    //                                 ];
    //                                 break;
    //                             }
    //                         }
    //                     }
    //                 }

    //                 // Return estimate calculations
    //                 $quantity         = (int) $line->quantity;
    //                 $unitPrice        = (float) $line->unit_price;
    //                 $gstRate          = (float) $line->gst_rate;
    //                 $shippingPerUnit  = (float) $line->shipping_charge;
    //                 $lineTotal        = (float) $line->line_total;
    //                 $gstAmount        = (float) $line->gst_amount;
    //                 $finalAmount      = $lineTotal + ($quantity * $shippingPerUnit);

    //                 $returnMethod = null;
    //                 foreach ($order->returns as $return) {
    //                     $returnItems = is_string($return->items)
    //                         ? json_decode($return->items, true)
    //                         : $return->items;
    //                     if (is_array($returnItems)) {
    //                         foreach ($returnItems as $rItem) {
    //                             if (($rItem['order_line_id'] ?? null) == $line->id) {
    //                                 $returnMethod = $rItem['return_method']
    //                                     ?? $return->return_method
    //                                     ?? null;
    //                                 break 2;
    //                             }
    //                         }
    //                     }
    //                 }

    //                 $totalShippingForLine = $quantity * $shippingPerUnit;
    //                 $deductedShippingCharges = 0;
    //                 if ($returnMethod === 'doorstep') {
    //                     $deductedShippingCharges = 2 * $totalShippingForLine;
    //                 } elseif ($returnMethod === 'courier') {
    //                     $deductedShippingCharges = 1 * $totalShippingForLine;
    //                 }

    //                 $gatewayCharges = $finalAmount * ($gatewayChargesPercent / 100);
    //                 $taxAmount = $gstAmount;
    //                 $totalReturnableAmount = $finalAmount - $deductedShippingCharges - $gatewayCharges;
    //                 if ($totalReturnableAmount < 0) $totalReturnableAmount = 0;

    //                 // Per-line reviewed check
    //                 $isReviewed = \App\Models\ProductReview::where('user_id', auth()->id())
    //                     ->where('product_id', $line->product_id)
    //                     ->where('order_line_id', $line->id)
    //                     ->where('status', 'approved')
    //                     ->exists();

    //                 $items[] = [
    //                     // Line item details
    //                     'line_id'              => $line->id,
    //                     'product_id'           => $line->product_id,
    //                     'item_reference_id'    => $line->item_reference_id,
    //                     'product_name'         => $product?->name ?? 'Product Not Found',
    //                     'product_slug'         => $product?->slug ?? 'Not Found',
    //                     'product_code'         => $product?->product_code ?? 'N/A',
    //                     'quantity'             => $line->quantity,
    //                     'unit_price'           => (float) $line->unit_price,
    //                     'gst_rate'             => (float) $line->gst_rate,
    //                     'gst_amount'           => (float) $line->gst_amount,
    //                     'line_total'           => (float) $line->line_total,
    //                     'refunded_amount'      => $refundedAmount,
    //                     'final_amount'         => (float) $finalAmount,
    //                     'delivery_charges'     => (float) $totalShippingForLine,
    //                     'commissionable_volume' => (float) $line->commissionable_volume,

    //                     // Product status
    //                     'delivery_status'             => $line->delivery_status ?? 'pending',
    //                     'return_status'               => $line->return_status ?? 'none',
    //                     'returned_quantity'           => (int) ($line->returned_quantity ?? 0),
    //                     'available_for_return'        => $line->getAvailableForReturnAttribute(),
    //                     'is_returnable'               => $line->isReturnable() ?? true,
    //                     'is_cancel_return_allowed'    => $line->is_cancel_return_allowed,

    //                     // Timeline
    //                     'timeline' => [
    //                         'order_placed'           => $formatDate($order->created_at),
    //                         'order_confirmed'        => $formatDate($order->confirmed_at),
    //                         'shipped_at'             => $formatDate($line->shipped_at),
    //                         'cancelled_at'           => $formatDate($line->cancelled_at),
    //                         'dispatched_at'          => $formatDate($line->dispatched_at),
    //                         'return_applicable_till' => $line->dispatched_at
    //                             ? $formatDate(\Carbon\Carbon::parse($line->dispatched_at)->addDays($returnWindowDays))
    //                             : null,
    //                         'delivered_at'           => $formatDate($line->delivered_at),
    //                         'return_requested_at'    => $formatDate($line->return_requested_at),
    //                         'return_approved_at'     => $formatDate($line->return_approved_at),
    //                         'return_rejected_at'     => $formatDate($line->return_rejected_at),
    //                         'return_completed_at'    => $formatDate($line->return_completed_at),
    //                         'buyback_requested_at'   => $formatDate($line->buyback_requested_at),
    //                         'buyback_approved_at'    => $formatDate($line->buyback_approved_at),
    //                         'buyback_rejected_at'    => $formatDate($line->buyback_rejected_at),
    //                         'buyback_refunded_at'    => $formatDate($line->buyback_refunded_at),
    //                     ],

    //                     'is_reviewed'      => $isReviewed,
    //                     'images'           => $images,
    //                     'primary_image'    => $primaryImage,
    //                     'product_type'     => ($product && $this->isComboProduct($product)) ? 'combo' : 'single',
    //                     'combo_products'   => ($product && $this->isComboProduct($product))
    //                         ? ($comboChildren[$product->id] ?? [])
    //                         : [],
    //                     'product_reviews'  => $productReviews,

    //                     // Return estimate
    //                     'return_method'              => $returnMethod,
    //                     'deducted_shipping_charges'  => round($deductedShippingCharges, 2),
    //                     'gateway_charges'            => round($gatewayCharges, 2),
    //                     'gateway_charges_percent'    => $gatewayChargesPercent,
    //                     'tax_amount'                 => round($taxAmount, 2),
    //                     'total_returnable_amount'    => round($totalReturnableAmount, 2),

    //                     'credit_notes' => $itemCreditNotes,
    //                 ];
    //             }

    //             // Billing / delivery address
    //             $billingAddress  = $order->billingAddress;
    //             $deliveryAddress = $order->deliveryAddress;
    //             $shippingMethod  = $order->shippingMethod;

    //             // Build the final order object
    //             $orders[] = [
    //                 // Order level info
    //                 'order_id'         => $order->id,
    //                 'order_reference'  => $order->order_reference,
    //                 'is_cancel_return_allowed'  => $order->is_cancel_return_allowed ?? false,
    //                 'order_status'     => $order->status,
    //                 'order_type'       => $order->order_type,
    //                 'order_date'       => $formatDate($order->created_at),
    //                 'confirmed_date'   => $formatDate($order->confirmed_at),

    //                 // Payment / financials
    //                 'payment_gateway'         => $order->payment_gateway ?? 'Razorpay',
    //                 'gateway_transaction_id'  => $order->gateway_transaction_id,
    //                 'amount_paid'             => (float) $order->amount_paid,
    //                 'payment_status'          => $order->amount_paid > 0 ? 'paid' : 'unpaid',
    //                 'subtotal'                => (float) $order->subtotal,
    //                 'total_gst'               => (float) $order->total_gst,
    //                 'shipping_charge'         => (float) $order->shipping_charge,
    //                 'coin_redeemed'           => (int) $order->coin_redeemed,
    //                 'coin_redeemed_amount'    => (float) $order->coin_redeemed_amount,
    //                 'total_payable'           => (float) $order->total_payable,

    //                 // Repay
    //                 'can_repay'          => $canRepay,
    //                 'payment_expires_at' => $repayDeadline?->toDateTimeString(),
    //                 'payment_expires_in' => $canRepay ? now()->diffInSeconds($repayDeadline, false) : 0,

    //                 // Tax breakdown
    //                 'tax_breakdown' => !empty($order->tax_breakdown)
    //                     ? (is_string($order->tax_breakdown) ? json_decode($order->tax_breakdown, true) : $order->tax_breakdown)
    //                     : [],

    //                 // Shipping method
    //                 'shipping_method' => $shippingMethod ? [
    //                     'id'               => $shippingMethod->id,
    //                     'name'             => $shippingMethod->name,
    //                     'code'             => $shippingMethod->code,
    //                     'description'      => $shippingMethod->description,
    //                     'base_rate'        => (float) $shippingMethod->base_rate,
    //                     'rate_type'        => $shippingMethod->rate_type,
    //                     'rate_value'       => (float) $shippingMethod->rate_value,
    //                     'min_order_amount' => (float) $shippingMethod->min_order_amount,
    //                     'max_order_amount' => (float) $shippingMethod->max_order_amount,
    //                     'estimated_days'   => $shippingMethod->estimated_days,
    //                     'is_active'        => (bool) $shippingMethod->is_active,
    //                 ] : null,

    //                 // Addresses
    //                 'billing_address' => $billingAddress ? [
    //                     'id'             => $billingAddress->id,
    //                     'full_name'      => $billingAddress->billing_recipient_name ?? null,
    //                     'phone'          => $billingAddress->billing_contact_number ?? null,
    //                     'address_line_1' => $billingAddress->billing_address_line_1,
    //                     'address_line_2' => $billingAddress->billing_address_line_2 ?? null,
    //                     'city'           => $billingAddress->billing_city,
    //                     'type'           => $billingAddress->type ?? null,
    //                     'state'          => $billingAddress->billing_state,
    //                     'postal_code'    => $billingAddress->billing_postcode,
    //                     'country'        => $billingAddress->billing_country ?? 'India',
    //                     'full_address'   => collect([
    //                         $billingAddress->billing_address_line_1,
    //                         $billingAddress->billing_address_line_2,
    //                         $billingAddress->billing_city,
    //                         $billingAddress->billing_state,
    //                         $billingAddress->billing_postcode,
    //                         $billingAddress->billing_country ?? 'India',
    //                     ])->filter()->implode(', '),
    //                 ] : null,

    //                 'delivery_address' => $deliveryAddress ? [
    //                     'id'             => $deliveryAddress->id,
    //                     'full_name'      => $deliveryAddress->recipient_name ?? null,
    //                     'phone'          => $deliveryAddress->contact_number ?? null,
    //                     'address_line_1' => $deliveryAddress->address_line_1,
    //                     'address_line_2' => $deliveryAddress->address_line_2 ?? null,
    //                     'city'           => $deliveryAddress->city,
    //                     'type'           => $deliveryAddress->type ?? null,
    //                     'state'          => $deliveryAddress->state,
    //                     'postal_code'    => $deliveryAddress->postal_code,
    //                     'country'        => $deliveryAddress->country ?? 'India',
    //                     'full_address'   => collect([
    //                         $deliveryAddress->address_line_1,
    //                         $deliveryAddress->address_line_2,
    //                         $deliveryAddress->city,
    //                         $deliveryAddress->state,
    //                         $deliveryAddress->postal_code,
    //                         $deliveryAddress->country ?? 'India',
    //                     ])->filter()->implode(', '),
    //                 ] : null,

    //                 // User
    //                 'user' => [
    //                     'id'             => $user->id,
    //                     'name'           => $user->name,
    //                     'email'          => $user->email,
    //                     'phone'          => $user->phone ?? null,
    //                     'is_distributor' => $user->isDistributor(),
    //                 ],

    //                 // Invoice
    //                 'invoice' => $order->invoice ? [
    //                     'invoice_number' => $order->invoice->invoice_number,
    //                     'generated_at'   => $formatDate($order->invoice->created_at),
    //                 ] : null,

    //                 // Returns
    //                 'returns' => $returns,

    //                 // Buyback flag
    //                 'is_buyback_enabled' => $buybackActivate,

    //                 // ============================================================
    //                 // ITEMS (the actual order lines under this order)
    //                 // ============================================================
    //                 'items' => $items,
    //             ];
    //         }

    //         return response()->json([
    //             'success' => true,
    //             'search'  => $search !== '' ? $search : null,
    //             'data'    => $orders,
    //         ]);
    //     } catch (\Exception $e) {
    //         Log::error('Error in getOrder: ' . $e->getMessage());
    //         Log::error($e->getTraceAsString());

    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 500);
    //     }
    // }
    public function getOrder(Request $request)
    {
        try {
            // ============================================================
            // AUTO-EXPIRE: pending + unpaid orders older than 30 min -> cancelled
            // ============================================================
            $expiredOrderIds = Order::where('user_id', auth()->id())
                ->where('status', 'pending')
                ->where('amount_paid', 0)
                ->where('created_at', '<', now()->subMinutes(30))
                ->pluck('id');

            if ($expiredOrderIds->isNotEmpty()) {
                DB::transaction(function () use ($expiredOrderIds) {
                    Order::whereIn('id', $expiredOrderIds)
                        ->update(['status' => 'cancelled']);

                    OrderLine::whereIn('order_id', $expiredOrderIds)
                        ->update(['delivery_status' => 'cancelled']);
                });
            }

            // ============================================================
            // SEARCH TERM
            // ============================================================
            $search = trim((string) $request->input('search', ''));

            // ============================================================
            // FETCH ORDER LINES
            // ============================================================
            $orderLines = OrderLine::with([
                'order.user',
                'order.billingAddress',
                'order.deliveryAddress',
                'order.shippingMethod',
                'order.invoice',
                'order.returns',
                'order.creditNotes',
                'product',
                'product.category',
                'product.brand',
                'refunds',
                'product.images',
                'product.reviews' => function ($query) {
                    $query->where('status', 'approved')
                        ->with(['user', 'images']);
                },
            ])
                ->whereHas('order', function ($query) {
                    $query->where('user_id', auth()->id());
                })
                ->when($search !== '', function ($query) use ($search) {
                    $like = '%' . $search . '%';
                    $query->where(function ($q) use ($like) {
                        $q->whereHas('order', function ($oq) use ($like) {
                            $oq->where('order_reference', 'like', $like);
                        })
                            ->orWhereHas('product', function ($pq) use ($like) {
                                $pq->where('name', 'like', $like)
                                    ->orWhereHas('category', function ($cq) use ($like) {
                                        $cq->where('categories.title', 'like', $like);
                                    })
                                    ->orWhereHas('brand', function ($bq) use ($like) {
                                        $bq->where('brands.title', 'like', $like);
                                    });
                            });
                    });
                })
                ->latest('id')
                ->get();

            $comboChildren = $this->buildComboChildrenMap(
                $orderLines->pluck('product')->filter()->unique('id')->values()
            );

            $buybackActivate = Setting::where('key', 'buyback_activate')->value('value');
            $returnWindowDays = (int) setting('return_window_days', 30);

            $gatewayChargesMap = [
                'razorpay'  => (float) Setting::where('key', 'gateway_charges')->value('value'),
                'hdfc_sg'   => (float) Setting::where('key', 'hdfc_gateway_charges')->value('value'),
                'hdfc_ie'   => (float) Setting::where('key', 'hdfc_gateway_charges')->value('value'),
                'axispg'    => (float) Setting::where('key', 'freecharge_gateway_charges')->value('value'),
            ];

            // ============================================================
            // INVOICE ELIGIBLE DELIVERY STATUSES
            // ============================================================
            $invoiceEligibleStatuses = [
                'delivered',
                'return_initiated',
                'return_pending',
                'return_approved',
                'return_received',
                'return_rejected',
                'returned',
                'replacement_pending',
                'replacement_approved',
                'replacement_rejected',
                'replaced',
                'refunded',
                'buyback_pending',
                'buyback_approved',
                'buyback_rejected',
                'buyback_refunded',
                'buyback_cancelled',
            ];

            // Helper to format dates
            $formatDate = function ($date) {
                if (!$date) return null;
                if ($date instanceof \Carbon\Carbon) return $date->toDateTimeString();
                if (is_string($date)) {
                    try {
                        return \Carbon\Carbon::parse($date)->toDateTimeString();
                    } catch (\Exception $e) {
                        return $date;
                    }
                }
                return null;
            };

            // ============================================================
            // GROUP ORDER LINES BY ORDER
            // ============================================================
            $groupedByOrder = $orderLines->groupBy('order_id');

            $orders = [];

            foreach ($groupedByOrder as $orderId => $lines) {
                $order   = $lines->first()->order;
                $user    = $order->user;
                $product = null; // will be set per line

                $gateway = strtolower($order->payment_gateway ?? 'razorpay');
                $gatewayChargesPercent = $gatewayChargesMap[$gateway]
                    ?? $gatewayChargesMap['razorpay']
                    ?? 2.36;

                // Repay window
                $repayDeadline = $order->created_at?->copy()->addMinutes(30);
                $canRepay = $order->status === 'pending'
                    && (float) $order->amount_paid === 0.0
                    && $repayDeadline
                    && now()->lessThan($repayDeadline);

                // Format returns once per order
                $returns = $order->returns->map(function ($return) {
                    $returnItems = [];
                    if ($return->items) {
                        $items = is_string($return->items) ? json_decode($return->items, true) : $return->items;
                        foreach ($items as $item) {
                            $imagePaths = $item['image_paths'] ?? [];
                            $fullImageUrls = array_map(fn($p) => asset('storage/' . $p), $imagePaths);
                            $returnItems[] = [
                                'order_line_id' => $item['order_line_id'] ?? null,
                                'product_id'    => $item['product_id'] ?? null,
                                'product_name'  => $item['product_name'] ?? 'Unknown',
                                'quantity'      => $item['quantity'] ?? 0,
                                'unit_price'    => (float) ($item['unit_price'] ?? 0),
                                'gst_rate'      => (float) ($item['gst_rate'] ?? 0),
                                'subtotal'      => (float) ($item['subtotal'] ?? 0),
                                'tax'           => (float) ($item['tax'] ?? 0),
                                'line_total'    => (float) ($item['line_total'] ?? 0),
                                'reason'        => $item['reason'] ?? null,
                                'image_paths'   => $imagePaths,
                                'image_urls'    => $fullImageUrls,
                                'return_status' => $item['return_status'] ?? 'pending',
                            ];
                        }
                    }

                    $generalImages = [];
                    if ($return->general_images) {
                        $images = is_string($return->general_images)
                            ? json_decode($return->general_images, true)
                            : $return->general_images;
                        foreach ($images as $image) {
                            $generalImages[] = ['path' => $image, 'url' => asset('storage/' . $image)];
                        }
                    }

                    return [
                        'id'                  => $return->id,
                        'order_id'            => $return->order_id,
                        'user_id'             => $return->user_id,
                        'type'                => $return->type,
                        'items'               => $returnItems,
                        'status'              => $return->status,
                        'refund_subtotal'     => (float) $return->refund_subtotal,
                        'refund_tax'          => (float) $return->refund_tax,
                        'refund_line_total'   => (float) ($return->refund_line_total ?? 0),
                        'refund_shipping'     => (float) $return->refund_shipping,
                        'total_refund_amount' => (float) $return->total_refund_amount,
                        'refund_status'       => $return->refund_status,
                        'refund_processed_at' => $return->refund_processed_at?->toDateTimeString(),
                        'admin_notes'         => $return->admin_notes,
                        'rejection_reason'    => $return->rejection_reason,
                    ];
                })->values()->toArray();

                // Build items for this order
                $items = [];

                foreach ($lines as $line) {
                    $product = $line->product;

                    $completedRefunds = $line->refunds->where('status', 'completed');
                    $refundedAmount = $completedRefunds->isNotEmpty()
                        ? (float) $completedRefunds->sum('amount')
                        : null;

                    // Product images
                    $images = [];
                    $primaryImage = null;
                    if ($product && $product->images) {
                        foreach ($product->images as $image) {
                            $images[] = [
                                'id'         => $image->id,
                                'image_url'  => asset('storage/' . $image->image),
                                'is_primary' => $image->is_primary,
                            ];
                            if ($image->is_primary) {
                                $primaryImage = asset('storage/' . $image->image);
                            }
                        }
                        if (!$primaryImage && !empty($images)) {
                            $primaryImage = $images[0]['image_url'];
                        }
                    }

                    // Approved reviews for this line only
                    $productReviews = [];
                    if ($product && $product->reviews) {
                        foreach ($product->reviews as $review) {
                            if ($review->status === 'approved' && (int) $review->order_line_id === (int) $line->id) {
                                $productReviews[] = [
                                    'id'                   => $review->id,
                                    'user_id'              => $review->user_id,
                                    'user_name'            => $review->user?->full_name ?? $review->user?->name ?? 'Unknown User',
                                    'rating'               => (int) $review->rating,
                                    'review_text'          => $review->review_text,
                                    'order_id'             => $review->order_id,
                                    'order_line_id'        => $review->order_line_id,
                                    'status'               => $review->status,
                                    'is_verified_purchase' => true,
                                    'images' => $review->images
                                        ? $review->images->map(fn($img) => [
                                            'id'         => $img->id,
                                            'image_url'  => $img->image_url ?? asset('storage/' . $img->image),
                                            'sort_order' => $img->sort_order ?? 0,
                                        ])->values()->toArray()
                                        : [],
                                    'created_at' => $review->created_at?->toDateTimeString(),
                                    'updated_at' => $review->updated_at?->toDateTimeString(),
                                ];
                            }
                        }
                    }

                    // Per-line credit notes
                    $itemCreditNotes = [];
                    $orderCreditNotes = $order->creditNotes ?? collect();
                    foreach ($orderCreditNotes as $cn) {
                        $cnItems = is_string($cn->items) ? json_decode($cn->items, true) : $cn->items;
                        if (is_array($cnItems)) {
                            foreach ($cnItems as $cnItem) {
                                if (($cnItem['order_line_id'] ?? null) == $line->id) {
                                    $itemCreditNotes[] = [
                                        'id'                     => $cn->id,
                                        'credit_note_number'     => $cn->credit_note_number,
                                        'original_invoice_number' => $cn->original_invoice_number,
                                        'amount'                 => (float) $cn->amount,
                                        'issued_at'              => $formatDate($cn->issued_at),
                                        'download_url'           => "/api/credit-notes/{$cn->id}/download-data",
                                    ];
                                    break;
                                }
                            }
                        }
                    }

                    // Return estimate calculations
                    $quantity         = (int) $line->quantity;
                    $unitPrice        = (float) $line->unit_price;
                    $gstRate          = (float) $line->gst_rate;
                    $shippingPerUnit  = (float) $line->shipping_charge;
                    $lineTotal        = (float) $line->line_total;
                    $gstAmount        = (float) $line->gst_amount;
                    $finalAmount      = $lineTotal + ($quantity * $shippingPerUnit);

                    $returnMethod = null;
                    foreach ($order->returns as $return) {
                        $returnItems = is_string($return->items)
                            ? json_decode($return->items, true)
                            : $return->items;
                        if (is_array($returnItems)) {
                            foreach ($returnItems as $rItem) {
                                if (($rItem['order_line_id'] ?? null) == $line->id) {
                                    $returnMethod = $rItem['return_method']
                                        ?? $return->return_method
                                        ?? null;
                                    break 2;
                                }
                            }
                        }
                    }

                    $totalShippingForLine = $quantity * $shippingPerUnit;
                    $deductedShippingCharges = 0;
                    if ($returnMethod === 'doorstep') {
                        $deductedShippingCharges = 2 * $totalShippingForLine;
                    } elseif ($returnMethod === 'courier') {
                        $deductedShippingCharges = 1 * $totalShippingForLine;
                    }

                    $gatewayCharges = $finalAmount * ($gatewayChargesPercent / 100);
                    $taxAmount = $gstAmount;
                    $totalReturnableAmount = $finalAmount - $deductedShippingCharges - $gatewayCharges;
                    if ($totalReturnableAmount < 0) $totalReturnableAmount = 0;

                    // Per-line reviewed check
                    $isReviewed = \App\Models\ProductReview::where('user_id', auth()->id())
                        ->where('product_id', $line->product_id)
                        ->where('order_line_id', $line->id)
                        ->where('status', 'approved')
                        ->exists();

                    // Invoice availability based on delivery status
                    $normalizedDeliveryStatus = strtolower(trim((string) $line->delivery_status));
                    $invoiceAvailable = in_array($normalizedDeliveryStatus, $invoiceEligibleStatuses, true);

                    $items[] = [
                        // Line item details
                        'line_id'              => $line->id,
                        'product_id'           => $line->product_id,
                        'item_reference_id'    => $line->item_reference_id,
                        'product_name'         => $product?->name ?? 'Product Not Found',
                        'product_slug'         => $product?->slug ?? 'Not Found',
                        'product_code'         => $product?->product_code ?? 'N/A',
                        'quantity'             => $line->quantity,
                        'unit_price'           => (float) $line->unit_price,
                        'gst_rate'             => (float) $line->gst_rate,
                        'gst_amount'           => (float) $line->gst_amount,
                        'line_total'           => (float) $line->line_total,
                        'refunded_amount'      => $refundedAmount,
                        'final_amount'         => (float) $finalAmount,
                        'delivery_charges'     => (float) $totalShippingForLine,
                        'commissionable_volume' => (float) $line->commissionable_volume,

                        // Product status
                        'delivery_status'             => $line->delivery_status ?? 'pending',
                        'return_status'               => $line->return_status ?? 'none',
                        'returned_quantity'           => (int) ($line->returned_quantity ?? 0),
                        'available_for_return'        => $line->getAvailableForReturnAttribute(),
                        'is_returnable'               => $line->isReturnable() ?? true,
                        'is_cancel_return_allowed'    => $line->is_cancel_return_allowed,
                        'invoice_available'           => $invoiceAvailable,

                        // Timeline
                        'timeline' => [
                            'order_placed'           => $formatDate($order->created_at),
                            'order_confirmed'        => $formatDate($order->confirmed_at),
                            'shipped_at'             => $formatDate($line->shipped_at),
                            'cancelled_at'           => $formatDate($line->cancelled_at),
                            'dispatched_at'          => $formatDate($line->dispatched_at),
                            'return_applicable_till' => $line->dispatched_at
                                ? $formatDate(\Carbon\Carbon::parse($line->dispatched_at)->addDays($returnWindowDays))
                                : null,
                            'delivered_at'           => $formatDate($line->delivered_at),
                            'return_requested_at'    => $formatDate($line->return_requested_at),
                            'return_approved_at'     => $formatDate($line->return_approved_at),
                            'return_rejected_at'     => $formatDate($line->return_rejected_at),
                            'return_completed_at'    => $formatDate($line->return_completed_at),
                            'buyback_requested_at'   => $formatDate($line->buyback_requested_at),
                            'buyback_approved_at'    => $formatDate($line->buyback_approved_at),
                            'buyback_rejected_at'    => $formatDate($line->buyback_rejected_at),
                            'buyback_refunded_at'    => $formatDate($line->buyback_refunded_at),
                        ],

                        'is_reviewed'      => $isReviewed,
                        'images'           => $images,
                        'primary_image'    => $primaryImage,
                        'product_type'     => ($product && $this->isComboProduct($product)) ? 'combo' : 'single',
                        'combo_products'   => ($product && $this->isComboProduct($product))
                            ? ($comboChildren[$product->id] ?? [])
                            : [],
                        'product_reviews'  => $productReviews,

                        // Return estimate
                        'return_method'              => $returnMethod,
                        'deducted_shipping_charges'  => round($deductedShippingCharges, 2),
                        'gateway_charges'            => round($gatewayCharges, 2),
                        'gateway_charges_percent'    => $gatewayChargesPercent,
                        'tax_amount'                 => round($taxAmount, 2),
                        'total_returnable_amount'    => round($totalReturnableAmount, 2),

                        'credit_notes' => $itemCreditNotes,
                    ];
                }

                // Billing / delivery address
                $billingAddress  = $order->billingAddress;
                $deliveryAddress = $order->deliveryAddress;
                $shippingMethod  = $order->shippingMethod;

                // Build the final order object
                $orders[] = [
                    // Order level info
                    'order_id'         => $order->id,
                    'order_reference'  => $order->order_reference,
                    'is_cancel_return_allowed'  => $order->is_cancel_return_allowed ?? false,
                    'order_status'     => $order->status,
                    'order_type'       => $order->order_type,
                    'order_date'       => $formatDate($order->created_at),
                    'confirmed_date'   => $formatDate($order->confirmed_at),

                    // Payment / financials
                    'payment_gateway'         => $order->payment_gateway ?? 'Razorpay',
                    'gateway_transaction_id'  => $order->gateway_transaction_id,
                    'amount_paid'             => (float) $order->amount_paid,
                    'payment_status'          => $order->amount_paid > 0 ? 'paid' : 'unpaid',
                    'subtotal'                => (float) $order->subtotal,
                    'total_gst'               => (float) $order->total_gst,
                    'shipping_charge'         => (float) $order->shipping_charge,
                    'coin_redeemed'           => (int) $order->coin_redeemed,
                    'coin_redeemed_amount'    => (float) $order->coin_redeemed_amount,
                    'total_payable'           => (float) $order->total_payable,

                    // Repay
                    'can_repay'          => $canRepay,
                    'payment_expires_at' => $repayDeadline?->toDateTimeString(),
                    'payment_expires_in' => $canRepay ? now()->diffInSeconds($repayDeadline, false) : 0,

                    // Tax breakdown
                    'tax_breakdown' => !empty($order->tax_breakdown)
                        ? (is_string($order->tax_breakdown) ? json_decode($order->tax_breakdown, true) : $order->tax_breakdown)
                        : [],

                    // Shipping method
                    'shipping_method' => $shippingMethod ? [
                        'id'               => $shippingMethod->id,
                        'name'             => $shippingMethod->name,
                        'code'             => $shippingMethod->code,
                        'description'      => $shippingMethod->description,
                        'base_rate'        => (float) $shippingMethod->base_rate,
                        'rate_type'        => $shippingMethod->rate_type,
                        'rate_value'       => (float) $shippingMethod->rate_value,
                        'min_order_amount' => (float) $shippingMethod->min_order_amount,
                        'max_order_amount' => (float) $shippingMethod->max_order_amount,
                        'estimated_days'   => $shippingMethod->estimated_days,
                        'is_active'        => (bool) $shippingMethod->is_active,
                    ] : null,

                    // Addresses
                    'billing_address' => $billingAddress ? [
                        'id'             => $billingAddress->id,
                        'full_name'      => $billingAddress->billing_recipient_name ?? null,
                        'phone'          => $billingAddress->billing_contact_number ?? null,
                        'address_line_1' => $billingAddress->billing_address_line_1,
                        'address_line_2' => $billingAddress->billing_address_line_2 ?? null,
                        'city'           => $billingAddress->billing_city,
                        'type'           => $billingAddress->type ?? null,
                        'state'          => $billingAddress->billing_state,
                        'postal_code'    => $billingAddress->billing_postcode,
                        'country'        => $billingAddress->billing_country ?? 'India',
                        'full_address'   => collect([
                            $billingAddress->billing_address_line_1,
                            $billingAddress->billing_address_line_2,
                            $billingAddress->billing_city,
                            $billingAddress->billing_state,
                            $billingAddress->billing_postcode,
                            $billingAddress->billing_country ?? 'India',
                        ])->filter()->implode(', '),
                    ] : null,

                    'delivery_address' => $deliveryAddress ? [
                        'id'             => $deliveryAddress->id,
                        'full_name'      => $deliveryAddress->recipient_name ?? null,
                        'phone'          => $deliveryAddress->contact_number ?? null,
                        'address_line_1' => $deliveryAddress->address_line_1,
                        'address_line_2' => $deliveryAddress->address_line_2 ?? null,
                        'city'           => $deliveryAddress->city,
                        'type'           => $deliveryAddress->type ?? null,
                        'state'          => $deliveryAddress->state,
                        'postal_code'    => $deliveryAddress->postal_code,
                        'country'        => $deliveryAddress->country ?? 'India',
                        'full_address'   => collect([
                            $deliveryAddress->address_line_1,
                            $deliveryAddress->address_line_2,
                            $deliveryAddress->city,
                            $deliveryAddress->state,
                            $deliveryAddress->postal_code,
                            $deliveryAddress->country ?? 'India',
                        ])->filter()->implode(', '),
                    ] : null,

                    // User
                    'user' => [
                        'id'             => $user->id,
                        'name'           => $user->name,
                        'email'          => $user->email,
                        'phone'          => $user->phone ?? null,
                        'is_distributor' => $user->isDistributor(),
                    ],

                    // Invoice
                    'invoice' => $order->invoice ? [
                        'invoice_number' => $order->invoice->invoice_number,
                        'generated_at'   => $formatDate($order->invoice->created_at),
                    ] : null,

                    // Returns
                    'returns' => $returns,

                    // Buyback flag
                    'is_buyback_enabled' => $buybackActivate,

                    // ============================================================
                    // ITEMS (the actual order lines under this order)
                    // ============================================================
                    'items' => $items,
                ];
            }

            return response()->json([
                'success' => true,
                'search'  => $search !== '' ? $search : null,
                'data'    => $orders,
            ]);
        } catch (\Exception $e) {
            Log::error('Error in getOrder: ' . $e->getMessage());
            Log::error($e->getTraceAsString());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
    protected function buildComboChildrenMap($products): array
    {
        // 1) Collect all unique child IDs across every combo product on this page
        $childIdsByParent = [];
        $allChildIds      = [];

        foreach ($products as $product) {
            if (($product->product_type ?? 'single') !== 'combo') {
                continue;
            }

            $groups = \App\Models\Product::normalizeComboGroups($product->parent_combo_id);

            // Flatten all groups -> unique IDs, preserve order
            $ids = collect($groups)
                ->flatten()
                ->map(fn($v) => (int) $v)
                ->unique()
                ->values()
                ->all();

            if (empty($ids)) {
                $childIdsByParent[$product->id] = [];
                continue;
            }

            $childIdsByParent[$product->id] = $ids;
            $allChildIds = array_merge($allChildIds, $ids);
        }

        $allChildIds = array_values(array_unique($allChildIds));

        if (empty($allChildIds)) {
            return [];
        }

        // 2) Fetch all children in one query with needed relations
        $children = \App\Models\Product::query()
            ->whereIn('id', $allChildIds)
            ->whereNull('deleted_at')
            ->with([
                'category:id,title,slug',
                'subcategory:id,category_id,name,slug',
                'brand:id,title,logo,banner',
                'taxCategory:id,name,rate',
                'images',
            ])
            ->get()
            ->keyBy('id');

        // 3) Build the payload per parent, preserving child order from parent_combo_id
        $map = [];

        foreach ($childIdsByParent as $parentId => $childIds) {
            $payload = [];

            foreach ($childIds as $cid) {
                $child = $children->get($cid);
                if (!$child) {
                    continue;
                }

                $images = $child->images
                    ->sortBy(fn($img) => $img->is_primary ? 0 : 1)  // primary first
                    ->take(2)
                    ->map(fn($img) => [
                        'id'         => $img->id,
                        'image_url'  => asset('storage/' . $img->image),
                        'is_primary' => (bool) $img->is_primary,
                        'sort_order' => $img->sort_order,
                    ])
                    ->values()
                    ->all();

                $payload[] = [
                    'id'                    => $child->id,
                    'product_code'          => $child->product_code,
                    'name'                  => $child->name,
                    'slug'                  => $child->slug,
                    'is_mandatory'          => $child->is_mandatory ?? null,
                    'commission_value'      => $child->commission_value ?? null,

                    // both prices
                    'retail_price'          => $child->retail_price,
                    'retail_mrp'            => $child->retail_mrp,
                    'distributor_price'     => $child->distributor_price,
                    'distributor_mrp'       => $child->distributor_mrp,

                    // up to 2 images (primary first)
                    'images'                => $images,

                    // taxonomy / brand
                    'category'              => $child->category ? [
                        'id'   => $child->category->id,
                        'name' => $child->category->title,
                        'slug' => $child->category->slug,
                    ] : null,

                    'subcategory'           => $child->subcategory ? [
                        'id'          => $child->subcategory->id,
                        'category_id' => $child->subcategory->category_id,
                        'name'        => $child->subcategory->name,
                        'slug'        => $child->subcategory->slug,
                    ] : null,

                    'brand'                 => $child->brand ? [
                        'id'     => $child->brand->id,
                        'name'   => $child->brand->title,
                        'logo'   => $child->brand->logo
                            ? asset('storage/' . $child->brand->logo)
                            : null,
                        'banner' => $child->brand->banner
                            ? asset('storage/' . $child->brand->banner)
                            : null,
                    ] : null,

                    'tax_category'          => $child->taxCategory ? [
                        'id'   => $child->taxCategory->id,
                        'name' => $child->taxCategory->name,
                        'rate' => $child->taxCategory->rate,
                    ] : null,
                ];
            }

            $map[$parentId] = $payload;
        }

        return $map;
    }
    /**
     * Whether this product should be treated as a combo.
     * Uses product_type as the source of truth, with a defensive
     * fallback to a non-empty parent_combo_id (for legacy rows).
     */
    protected function isComboProduct($product): bool
    {
        if (($product->product_type ?? null) === 'combo') {
            return true;
        }

        $groups = \App\Models\Product::normalizeComboGroups($product->parent_combo_id ?? null);

        return !empty(collect($groups)->flatten()->filter()->all());
    }

    /**
     * Load and format the combo children of a single combo product.
     * Returns the same shape as buildComboChildrenMap() so index & show match.
     */
    protected function formatComboChildren($product): array
    {
        $groups = \App\Models\Product::normalizeComboGroups($product->parent_combo_id ?? null);

        $childIds = collect($groups)
            ->flatten()
            ->map(fn($v) => (int) $v)
            ->filter(fn($id) => $id > 0 && $id !== (int) $product->id)
            ->unique()
            ->values()
            ->all();

        if (empty($childIds)) {
            return [];
        }

        $children = \App\Models\Product::query()
            ->whereIn('id', $childIds)
            ->whereNull('deleted_at')
            ->with([
                'category:id,title,slug',
                'subcategory:id,category_id,name,slug',
                'brand:id,title,logo,banner',
                'taxCategory:id,name,rate',
                'images',
            ])
            ->get()
            ->keyBy('id');

        $payload = [];

        foreach ($childIds as $cid) {
            $child = $children->get($cid);
            if (!$child) {
                continue;
            }

            $images = $child->images
                ->sortBy(fn($img) => $img->is_primary ? 0 : 1)
                ->take(2)
                ->map(fn($img) => [
                    'id'         => $img->id,
                    'image_url'  => asset('storage/' . ltrim($img->image, '/')),
                    'is_primary' => (bool) $img->is_primary,
                    'sort_order' => (int) $img->sort_order,
                ])
                ->values()
                ->all();

            $payload[] = [
                'id'               => $child->id,
                'product_code'     => $child->product_code,
                'name'             => $child->name,
                'slug'             => $child->slug,
                'is_mandatory'     => $child->is_mandatory ?? null,
                'commission_value' => $child->commission_value ?? null,

                // both prices
                'retail_price'      => $child->retail_price,
                'retail_mrp'        => $child->retail_mrp,
                'distributor_price' => $child->distributor_price,
                'distributor_mrp'   => $child->distributor_mrp,

                // up to 2 images (primary first)
                'images'            => $images,

                'category'          => $child->category ? [
                    'id'   => $child->category->id,
                    'name' => $child->category->title,
                    'slug' => $child->category->slug,
                ] : null,

                'subcategory'       => $child->subcategory ? [
                    'id'          => $child->subcategory->id,
                    'category_id' => $child->subcategory->category_id,
                    'name'        => $child->subcategory->name,
                    'slug'        => $child->subcategory->slug,
                ] : null,

                'brand'             => $child->brand ? [
                    'id'     => $child->brand->id,
                    'name'   => $child->brand->title,
                    'logo'   => $child->brand->logo
                        ? asset('storage/' . ltrim($child->brand->logo, '/'))
                        : null,
                    'banner' => $child->brand->banner
                        ? asset('storage/' . ltrim($child->brand->banner, '/'))
                        : null,
                ] : null,

                'tax_category'      => $child->taxCategory ? [
                    'id'   => $child->taxCategory->id,
                    'name' => $child->taxCategory->name,
                    'rate' => $child->taxCategory->rate,
                ] : null,
            ];
        }

        return $payload;
    }


    // public function allOrder(Request $request)
    // {
    //     try {
    //         // ── Read filters from request ──────────────────────
    //         $categoryId = $request->get('category_id');
    //         $brandId    = $request->get('brand_id');

    //         // Single search parameter
    //         $search = trim((string) $request->query('search', ''));

    //         // Per-page (default 20, capped)
    //         $perPage = (int) $request->query('per_page', 20);
    //         $perPage = $perPage > 0 ? min($perPage, 100) : 20;

    //         $ordersQuery = Order::with([
    //             'user',
    //             'billingAddress',
    //             'deliveryAddress',
    //             'shippingMethod',
    //             'invoice',
    //             'returns',
    //             'lines',
    //             'lines.product',
    //             'lines.product.images',
    //             'lines.product.category',
    //             'lines.product.brand',
    //             'lines.shippingDetails',
    //             'lines.invoice',
    //         ]);

    //         // ── Apply Category & Brand Filters ──
    //         if ($categoryId || $brandId) {
    //             $ordersQuery->whereHas('lines.product', function ($p) use ($categoryId, $brandId) {
    //                 if ($categoryId) {
    //                     $p->where('category_id', $categoryId);
    //                 }
    //                 if ($brandId) {
    //                     $p->where('brand_id', $brandId);
    //                 }
    //             });
    //         }

    //         // ── Apply Global Search (Finds the Order) ──
    //         if ($search !== '') {
    //             $ordersQuery->where(function ($q) use ($search) {

    //                 // 1. Order Reference
    //                 $q->where('order_reference', 'LIKE', "%{$search}%")

    //                     // 2. Order-Level Invoice
    //                     ->orWhereHas('invoice', function ($inv) use ($search) {
    //                         $inv->where('invoice_number', 'LIKE', "%{$search}%");
    //                     })

    //                     // 3. User Phone, Distributor ID, or Full Name
    //                     ->orWhereHas('user', function ($u) use ($search) {
    //                         $u->where('phone', 'LIKE', "%{$search}%")
    //                             ->orWhere('distributor_id', 'LIKE', "%{$search}%")
    //                             ->orWhere('full_name', 'LIKE', "%{$search}%");
    //                     })

    //                     // 4. Search inside Order Lines (Items)
    //                     ->orWhereHas('lines', function ($line) use ($search) {
    //                         // a) Item Reference
    //                         $line->where('item_reference_id', 'LIKE', "%{$search}%")

    //                             // b) Line-Level Invoice Number
    //                             ->orWhereHas('invoice', function ($lineInv) use ($search) {
    //                                 $lineInv->where('invoice_number', 'LIKE', "%{$search}%");
    //                             })

    //                             // c) Courier Tracking Number & Company
    //                             ->orWhereHas('shippingDetails', function ($sd) use ($search) {
    //                                 $sd->where('courier_tracking_number', 'LIKE', "%{$search}%")
    //                                     ->orWhere('courier_company', 'LIKE', "%{$search}%");
    //                             })

    //                             // d) Search inside Product (Name, Code, Brand, Category)
    //                             ->orWhereHas('product', function ($p) use ($search) {
    //                                 $p->where('name', 'LIKE', "%{$search}%")
    //                                     ->orWhere('product_code', 'LIKE', "%{$search}%")
    //                                     ->orWhereHas('brand', function ($b) use ($search) {
    //                                         $b->where('title', 'LIKE', "%{$search}%");
    //                                     })
    //                                     ->orWhereHas('category', function ($c) use ($search) {
    //                                         $c->where('title', 'LIKE', "%{$search}%");
    //                                     });
    //                             });
    //                     });
    //             });
    //         }

    //         // ── PAGINATE (20 per page default) ──
    //         $orders = $ordersQuery->latest('id')->paginate($perPage);

    //         // Work on the paginated collection
    //         $ordersCollection = collect($orders->items());

    //         $allOrderProducts = $ordersCollection
    //             ->flatMap(fn($order) => $order->lines->pluck('product'))
    //             ->filter()
    //             ->unique('id')
    //             ->values();

    //         $comboChildren = $this->buildComboChildrenMap($allOrderProducts);

    //         $returnWindowDays = (int) setting('return_window_days', 30);

    //         // Helper to safely format any date value
    //         $formatDate = function ($date) {
    //             if (!$date) {
    //                 return null;
    //             }
    //             if ($date instanceof \Carbon\Carbon) {
    //                 return $date->toDateTimeString();
    //             }
    //             if (is_string($date)) {
    //                 try {
    //                     return \Carbon\Carbon::parse($date)->toDateTimeString();
    //                 } catch (\Exception $e) {
    //                     return $date;
    //                 }
    //             }
    //             return null;
    //         };

    //         $formattedOrders = [];
    //         $searchLower = strtolower($search);

    //         foreach ($ordersCollection as $order) {
    //             $formattedItems = [];

    //             // ── 1. CHECK IF SEARCH MATCHED ORDER-LEVEL FIELDS ──
    //             $isOrderLevelMatch = false;
    //             if ($search !== '') {
    //                 if (str_contains(strtolower($order->order_reference ?? ''), $searchLower)) $isOrderLevelMatch = true;

    //                 if ($order->invoice && str_contains(strtolower($order->invoice->invoice_number ?? ''), $searchLower)) $isOrderLevelMatch = true;

    //                 if ($order->user) {
    //                     if (str_contains(strtolower($order->user->phone ?? ''), $searchLower)) $isOrderLevelMatch = true;
    //                     if (str_contains(strtolower($order->user->distributor_id ?? ''), $searchLower)) $isOrderLevelMatch = true;
    //                     if (str_contains(strtolower($order->user->full_name ?? ''), $searchLower)) $isOrderLevelMatch = true;
    //                 }
    //             }

    //             foreach ($order->lines as $line) {
    //                 $product = $line->product;

    //                 // ── Skip lines that don't match the category/brand filter ──
    //                 if (($categoryId || $brandId) && $product) {
    //                     if ($categoryId && $product->category_id != $categoryId) {
    //                         continue;
    //                     }
    //                     if ($brandId && $product->brand_id != $brandId) {
    //                         continue;
    //                     }
    //                 }

    //                 // ── 2. IF IT'S NOT AN ORDER-LEVEL MATCH, CHECK IF ITEM MATCHES SEARCH ──
    //                 if ($search !== '' && !$isOrderLevelMatch) {
    //                     $matchesItem = false;

    //                     if (str_contains(strtolower($line->item_reference_id ?? ''), $searchLower)) $matchesItem = true;

    //                     if ($line->invoice && str_contains(strtolower($line->invoice->invoice_number ?? ''), $searchLower)) $matchesItem = true;

    //                     if ($line->shippingDetails) {
    //                         if (str_contains(strtolower($line->shippingDetails->courier_tracking_number ?? ''), $searchLower)) $matchesItem = true;
    //                         if (str_contains(strtolower($line->shippingDetails->courier_company ?? ''), $searchLower)) $matchesItem = true;
    //                     }

    //                     if ($product) {
    //                         if (str_contains(strtolower($product->name ?? ''), $searchLower)) $matchesItem = true;
    //                         if (str_contains(strtolower($product->product_code ?? ''), $searchLower)) $matchesItem = true;
    //                         if (str_contains(strtolower($product->brand?->title ?? ''), $searchLower)) $matchesItem = true;
    //                         if (str_contains(strtolower($product->category?->title ?? ''), $searchLower)) $matchesItem = true;
    //                     }

    //                     if (!$matchesItem) {
    //                         continue;
    //                     }
    //                 }

    //                 // Get product images
    //                 $images = [];
    //                 $primaryImage = null;

    //                 if ($product && $product->images) {
    //                     foreach ($product->images as $image) {
    //                         $images[] = [
    //                             'image_url'  => asset('storage/' . $image->image),
    //                             'is_primary' => $image->is_primary,
    //                         ];

    //                         if ($image->is_primary) {
    //                             $primaryImage = asset('storage/' . $image->image);
    //                         }
    //                     }

    //                     if (!$primaryImage && !empty($images)) {
    //                         $primaryImage = $images[0]['image_url'];
    //                     }
    //                 }

    //                 // ── SERVICE CHARGE + SHIPPING + LINE TOTAL ──
    //                 $serviceChargePerUnit = $product && $product->service_charge !== null
    //                     ? (float) $product->service_charge
    //                     : null;

    //                 $totalServiceCharge = $serviceChargePerUnit !== null
    //                     ? round($serviceChargePerUnit * (int) $line->quantity, 2)
    //                     : 0.0;

    //                 $totalShippingCharge = (float) $line->shipping_charge * (int) $line->quantity;

    //                 $lineTotalWithCharges = (float) $line->line_total
    //                     + $totalShippingCharge
    //                     + $totalServiceCharge;

    //                 $isReviewed = \App\Models\ProductReview::where('user_id', auth()->id())
    //                     ->where('product_id', $line->product_id)
    //                     ->where('order_id', $order->id)
    //                     ->exists();

    //                 $formattedItems[] = [
    //                     'line_id'           => $line->id,
    //                     'item_reference_id' => $line->item_reference_id,
    //                     'product_name'      => $product?->name ?? 'Product Not Found',
    //                     'product_code'      => $product?->product_code ?? 'N/A',
    //                     'quantity'          => $line->quantity,
    //                     'unit_price'        => (float) $line->unit_price,

    //                     'service_charge'       => $serviceChargePerUnit,
    //                     'total_service_charge' => round($totalServiceCharge, 2),

    //                     'gst_rate'   => (float) $line->gst_rate,
    //                     'gst_amount' => (float) $line->gst_amount,

    //                     'line_total'       => round($lineTotalWithCharges, 2),
    //                     'delivery_charges' => round($totalShippingCharge, 2),

    //                     'is_cancel_return_allowed' => (bool) $line->is_cancel_return_allowed,
    //                     'courier_tracking_id'  => $line->shippingDetails->courier_tracking_number ?? null,

    //                     'category_name' => $product?->category?->title,
    //                     'brand_name'    => $product?->brand?->title,

    //                     'delivery_status'      => $line->delivery_status ?? 'pending',
    //                     'return_status'        => $line->return_status ?? 'none',
    //                     'returned_quantity'    => (int) ($line->returned_quantity ?? 0),
    //                     'available_for_return' => $line->getAvailableForReturnAttribute(),
    //                     'is_returnable'        => $line->is_returnable ?? true,

    //                     'is_reviewed' => $isReviewed,

    //                     'images'         => $images,
    //                     'primary_image'  => $primaryImage,
    //                     'product_type'   => ($product && $this->isComboProduct($product)) ? 'combo' : 'single',
    //                     'combo_products' => ($product && $this->isComboProduct($product))
    //                         ? ($comboChildren[$product->id] ?? [])
    //                         : [],

    //                     'timeline' => [
    //                         'shipped_at'           => $formatDate($line->shipped_at),
    //                         'cancelled_at'         => $formatDate($line->cancelled_at),
    //                         'dispatched_at'        => $formatDate($line->dispatched_at),
    //                         'return_applicable_till' => $line->dispatched_at
    //                             ? $formatDate(\Carbon\Carbon::parse($line->dispatched_at)->addDays($returnWindowDays))
    //                             : null,
    //                         'delivered_at'         => $formatDate($line->delivered_at),
    //                         'return_requested_at'  => $formatDate($line->return_requested_at),
    //                         'return_approved_at'   => $formatDate($line->return_approved_at),
    //                         'return_rejected_at'   => $formatDate($line->return_rejected_at),
    //                         'return_completed_at'  => $formatDate($line->return_completed_at),
    //                         'buyback_requested_at' => $formatDate($line->buyback_requested_at),
    //                         'buyback_approved_at'  => $formatDate($line->buyback_approved_at),
    //                         'buyback_rejected_at'  => $formatDate($line->buyback_rejected_at),
    //                         'buyback_refunded_at'  => $formatDate($line->buyback_refunded_at),
    //                     ],

    //                     'shipping_details' => $line->shippingDetails ? [
    //                         'courier_tracking_id'     => $line->shippingDetails->courier_tracking_number ?? null,
    //                         'courier_company'         => $line->shippingDetails->courier_company,
    //                         'delivery_notes'          => $line->shippingDetails->delivery_notes,
    //                         'courier_delivery_date'   => $line->shippingDetails->courier_delivery_date,
    //                         'status'                  => $line->shippingDetails->status,
    //                     ] : null,

    //                     'invoice' => $line->invoice ? [
    //                         'invoice_number' => $line->invoice->invoice_number,
    //                     ] : null,
    //                 ];
    //             }

    //             // ── Skip orders that have no matching lines ──
    //             if (($categoryId || $brandId || $search !== '') && empty($formattedItems)) {
    //                 continue;
    //             }

    //             // Format returns with full image URLs (order-level)
    //             $returns = $order->returns->map(function ($return) {
    //                 $returnItems = [];
    //                 if ($return->items) {
    //                     $items = is_string($return->items)
    //                         ? json_decode($return->items, true)
    //                         : $return->items;

    //                     foreach ($items as $item) {
    //                         $imagePaths = $item['image_paths'] ?? [];
    //                         $fullImageUrls = [];

    //                         foreach ($imagePaths as $path) {
    //                             $fullImageUrls[] = asset('storage/' . $path);
    //                         }

    //                         $returnItems[] = [
    //                             'order_line_id' => $item['order_line_id'] ?? null,
    //                             'product_id'    => $item['product_id'] ?? null,
    //                             'product_name'  => $item['product_name'] ?? 'Unknown',
    //                             'quantity'      => $item['quantity'] ?? 0,
    //                             'unit_price'    => (float) ($item['unit_price'] ?? 0),
    //                             'gst_rate'      => (float) ($item['gst_rate'] ?? 0),
    //                             'subtotal'      => (float) ($item['subtotal'] ?? 0),
    //                             'tax'           => (float) ($item['tax'] ?? 0),
    //                             'line_total'    => (float) ($item['line_total'] ?? 0),
    //                             'reason'        => $item['reason'] ?? null,
    //                             'image_paths'   => $imagePaths,
    //                             'image_urls'    => $fullImageUrls,
    //                             'return_status' => $item['return_status'] ?? 'pending',
    //                         ];
    //                     }
    //                 }

    //                 return [
    //                     'id'                  => $return->id,
    //                     'order_id'            => $return->order_id,
    //                     'user_id'             => $return->user_id,
    //                     'type'                => $return->type,
    //                     'items'               => $returnItems,
    //                     'status'              => $return->status,
    //                     'refund_subtotal'     => (float) $return->refund_subtotal,
    //                     'refund_tax'          => (float) $return->refund_tax,
    //                     'refund_line_total'   => (float) ($return->refund_line_total ?? 0),
    //                     'refund_shipping'     => (float) $return->refund_shipping,
    //                     'total_refund_amount' => (float) $return->total_refund_amount,
    //                     'refund_status'       => $return->refund_status,
    //                     'refund_processed_at' => $return->refund_processed_at?->toDateTimeString(),
    //                     'admin_notes'         => $return->admin_notes,
    //                     'rejection_reason'    => $return->rejection_reason,
    //                 ];
    //             })->values()->toArray();

    //             // ── ORDER block ──
    //             $formattedOrders[] = [
    //                 'id'                     => $order->id,
    //                 'order_reference'        => $order->order_reference,
    //                 'order_status'           => $order->status,
    //                 'order_type'             => $order->order_type,
    //                 'order_date'             => $formatDate($order->created_at),
    //                 'confirmed_date'         => $formatDate($order->confirmed_at),

    //                 'is_cancel_return_allowed' => (bool) $order->is_cancel_return_allowed,

    //                 'payment_gateway'        => $order->payment_gateway ?? 'Razorpay',
    //                 'gateway_transaction_id' => $order->gateway_transaction_id,
    //                 'amount_paid'            => (float) $order->amount_paid,
    //                 'payment_status'         => $order->amount_paid > 0 ? 'paid' : 'unpaid',
    //                 'subtotal'               => (float) $order->subtotal,
    //                 'total_gst'              => (float) $order->total_gst,
    //                 'shipping_charge'        => (float) $order->shipping_charge,
    //                 'coin_redeemed'          => (int) $order->coin_redeemed,
    //                 'coin_redeemed_amount'   => (float) $order->coin_redeemed_amount,
    //                 'total_payable'          => (float) $order->total_payable,

    //                 'timeline' => [
    //                     'order_placed'    => $formatDate($order->created_at),
    //                     'order_confirmed' => $formatDate($order->confirmed_at),
    //                 ],

    //                 'user' => $order->user ? [
    //                     'name'           => $order->user->full_name,
    //                     'email'          => $order->user->email,
    //                     'phone'          => $order->user->phone ?? null,
    //                     'ba_id'          => $order->user->distributor_id ?? null,
    //                     'is_distributor' => $order->user->isDistributor(),
    //                 ] : null,

    //                 'shipping_address' => $order->deliveryAddress ? [
    //                     'address_line_1' => $order->deliveryAddress->address_line_1,
    //                     'address_line_2' => $order->deliveryAddress->address_line_2,
    //                     'city'           => $order->deliveryAddress->city,
    //                     'state'          => $order->deliveryAddress->state,
    //                     'postal_code'    => $order->deliveryAddress->postal_code,
    //                     'country'        => $order->deliveryAddress->country ?? 'India',
    //                     'full_address'   => $this->formatAddress($order->deliveryAddress),
    //                 ] : null,

    //                 'invoice' => $order->invoice ? [
    //                     'invoice_number' => $order->invoice->invoice_number,
    //                 ] : null,

    //                 'items' => $formattedItems,

    //                 'returns' => $returns,
    //             ];
    //         }

    //         // ── Response with pagination meta ──
    //         return response()->json([
    //             'success' => true,
    //             'data'    => $formattedOrders,
    //             'pagination' => [
    //                 'current_page' => $orders->currentPage(),
    //                 'per_page'     => $orders->perPage(),
    //                 'total'        => $orders->total(),
    //                 'last_page'    => $orders->lastPage(),
    //                 'from'         => $orders->firstItem(),
    //                 'to'           => $orders->lastItem(),
    //                 'has_more'     => $orders->hasMorePages(),
    //                 'next_page_url' => $orders->nextPageUrl(),
    //                 'prev_page_url' => $orders->previousPageUrl(),
    //             ],
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 500);
    //     }
    // }
    public function allOrder(Request $request)
    {
        try {
            // ── Read filters from request ──────────────────────
            $categoryId  = $request->get('category_id');
            $brandId     = $request->get('brand_id');
            $status      = $request->get('status'); // e.g., confirmed, delivered, pending
            $accountType = $request->get('account_type'); // customer, distributor
            $fromDate    = $request->get('from_date');
            $toDate      = $request->get('to_date');

            // Single search parameter
            $search = trim((string) $request->query('search', ''));

            // Per-page (default 20, capped)
            $perPage = (int) $request->query('per_page', 20);
            $perPage = $perPage > 0 ? min($perPage, 100) : 20;

            // ============================================================
            // TOP CARDS STATS (Calculated before pagination)
            // ============================================================
            $statsQuery = Order::query();
            $this->applyOrderFilters($statsQuery, $request); // Helper to apply all filters

            $totalItems = $statsQuery->join('order_lines', 'orders.id', '=', 'order_lines.order_id')
                ->sum('order_lines.quantity');

            $confirmedCount = (clone $statsQuery)->where('status', 'confirmed')->count();
            $deliveredCount = (clone $statsQuery)->where('status', 'delivered')->count();
            $netCollections = (clone $statsQuery)->sum('amount_paid');

            $stats = [
                'total_items'     => (int) $totalItems,
                'confirmed'       => $confirmedCount,
                'delivered'       => $deliveredCount,
                'net_collections' => (float) $netCollections,
            ];

            // ============================================================
            // MAIN QUERY FOR LISTING
            // ============================================================
            $ordersQuery = Order::with([
                'user',
                'billingAddress',
                'deliveryAddress',
                'shippingMethod',
                'invoice',
                'returns',
                'lines',
                'lines.product',
                'lines.product.images',
                'lines.product.category',
                'lines.product.brand',
                'lines.shippingDetails',
                'lines.invoice',
            ]);

            // Apply all filters to the listing query
            $this->applyOrderFilters($ordersQuery, $request);

            // ── PAGINATE ──
            $orders = $ordersQuery->latest('id')->paginate($perPage);

            // Work on the paginated collection
            $ordersCollection = collect($orders->items());

            $allOrderProducts = $ordersCollection
                ->flatMap(fn($order) => $order->lines->pluck('product'))
                ->filter()
                ->unique('id')
                ->values();

            $comboChildren = $this->buildComboChildrenMap($allOrderProducts);

            $returnWindowDays = (int) setting('return_window_days', 30);

            // Helper to safely format any date value
            $formatDate = function ($date) {
                if (!$date) return null;
                if ($date instanceof \Carbon\Carbon) return $date->toDateTimeString();
                if (is_string($date)) {
                    try {
                        return \Carbon\Carbon::parse($date)->toDateTimeString();
                    } catch (\Exception $e) {
                        return $date;
                    }
                }
                return null;
            };

            $formattedOrders = [];
            $searchLower = strtolower($search);

            foreach ($ordersCollection as $order) {
                $formattedItems = [];

                // ── 1. CHECK IF SEARCH MATCHED ORDER-LEVEL FIELDS ──
                $isOrderLevelMatch = false;
                if ($search !== '') {
                    if (str_contains(strtolower($order->order_reference ?? ''), $searchLower)) $isOrderLevelMatch = true;
                    if ($order->invoice && str_contains(strtolower($order->invoice->invoice_number ?? ''), $searchLower)) $isOrderLevelMatch = true;
                    if ($order->user) {
                        if (str_contains(strtolower($order->user->phone ?? ''), $searchLower)) $isOrderLevelMatch = true;
                        if (str_contains(strtolower($order->user->distributor_id ?? ''), $searchLower)) $isOrderLevelMatch = true;
                        if (str_contains(strtolower($order->user->full_name ?? ''), $searchLower)) $isOrderLevelMatch = true;
                    }
                }

                foreach ($order->lines as $line) {
                    $product = $line->product;

                    // ── 2. IF IT'S NOT AN ORDER-LEVEL MATCH, CHECK IF ITEM MATCHES SEARCH ──
                    if ($search !== '' && !$isOrderLevelMatch) {
                        $matchesItem = false;

                        if (str_contains(strtolower($line->item_reference_id ?? ''), $searchLower)) $matchesItem = true;
                        if ($line->invoice && str_contains(strtolower($line->invoice->invoice_number ?? ''), $searchLower)) $matchesItem = true;
                        if ($line->shippingDetails) {
                            if (str_contains(strtolower($line->shippingDetails->courier_tracking_number ?? ''), $searchLower)) $matchesItem = true;
                            if (str_contains(strtolower($line->shippingDetails->courier_company ?? ''), $searchLower)) $matchesItem = true;
                        }

                        if ($product) {
                            if (str_contains(strtolower($product->name ?? ''), $searchLower)) $matchesItem = true;
                            if (str_contains(strtolower($product->product_code ?? ''), $searchLower)) $matchesItem = true;
                            if (str_contains(strtolower($product->brand?->title ?? ''), $searchLower)) $matchesItem = true;
                            if (str_contains(strtolower($product->category?->title ?? ''), $searchLower)) $matchesItem = true;
                        }

                        if (!$matchesItem) continue; // Skip this line if it doesn't match
                    }

                    // Get product images
                    $images = [];
                    $primaryImage = null;

                    if ($product && $product->images) {
                        foreach ($product->images as $image) {
                            $images[] = [
                                'image_url'  => asset('storage/' . $image->image),
                                'is_primary' => $image->is_primary,
                            ];
                            if ($image->is_primary) {
                                $primaryImage = asset('storage/' . $image->image);
                            }
                        }
                        if (!$primaryImage && !empty($images)) {
                            $primaryImage = $images[0]['image_url'];
                        }
                    }

                    // ── SERVICE CHARGE + SHIPPING + LINE TOTAL ──
                    $serviceChargePerUnit = $product && $product->service_charge !== null ? (float) $product->service_charge : null;
                    $totalServiceCharge = $serviceChargePerUnit !== null ? round($serviceChargePerUnit * (int) $line->quantity, 2) : 0.0;
                    $totalShippingCharge = (float) $line->shipping_charge * (int) $line->quantity;
                    $lineTotalWithCharges = (float) $line->line_total + $totalShippingCharge + $totalServiceCharge;

                    $isReviewed = \App\Models\ProductReview::where('user_id', auth()->id())
                        ->where('product_id', $line->product_id)
                        ->where('order_id', $order->id)
                        ->exists();

                    $formattedItems[] = [
                        'line_id'           => $line->id,
                        'item_reference_id' => $line->item_reference_id,
                        'product_name'      => $product?->name ?? 'Product Not Found',
                        'product_code'      => $product?->product_code ?? 'N/A',
                        'quantity'          => $line->quantity,
                        'unit_price'        => (float) $line->unit_price,
                        'service_charge'       => $serviceChargePerUnit,
                        'total_service_charge' => round($totalServiceCharge, 2),
                        'gst_rate'   => (float) $line->gst_rate,
                        'gst_amount' => (float) $line->gst_amount,
                        'line_total'       => round($lineTotalWithCharges, 2),
                        'delivery_charges' => round($totalShippingCharge, 2),
                        'is_cancel_return_allowed' => (bool) $line->is_cancel_return_allowed,
                        'courier_tracking_id'  => $line->shippingDetails->courier_tracking_number ?? null,
                        'category_name' => $product?->category?->title,
                        'brand_name'    => $product?->brand?->title,
                        'delivery_status'      => $line->delivery_status ?? 'pending',
                        'return_status'        => $line->return_status ?? 'none',
                        'returned_quantity'    => (int) ($line->returned_quantity ?? 0),
                        'available_for_return' => $line->getAvailableForReturnAttribute(),
                        'is_returnable'        => $line->is_returnable ?? true,
                        'is_reviewed' => $isReviewed,
                        'images'         => $images,
                        'primary_image'  => $primaryImage,
                        'product_type'   => ($product && $this->isComboProduct($product)) ? 'combo' : 'single',
                        'combo_products' => ($product && $this->isComboProduct($product)) ? ($comboChildren[$product->id] ?? []) : [],
                        'timeline' => [
                            'shipped_at'           => $formatDate($line->shipped_at),
                            'cancelled_at'         => $formatDate($line->cancelled_at),
                            'dispatched_at'        => $formatDate($line->dispatched_at),
                            'return_applicable_till' => $line->dispatched_at ? $formatDate(\Carbon\Carbon::parse($line->dispatched_at)->addDays($returnWindowDays)) : null,
                            'delivered_at'         => $formatDate($line->delivered_at),
                            'return_requested_at'  => $formatDate($line->return_requested_at),
                            'return_approved_at'   => $formatDate($line->return_approved_at),
                            'return_rejected_at'   => $formatDate($line->return_rejected_at),
                            'return_completed_at'  => $formatDate($line->return_completed_at),
                            'buyback_requested_at' => $formatDate($line->buyback_requested_at),
                            'buyback_approved_at'  => $formatDate($line->buyback_approved_at),
                            'buyback_rejected_at'  => $formatDate($line->buyback_rejected_at),
                            'buyback_refunded_at'  => $formatDate($line->buyback_refunded_at),
                        ],
                        'shipping_details' => $line->shippingDetails ? [
                            'courier_tracking_id'     => $line->shippingDetails->courier_tracking_number ?? null,
                            'courier_company'         => $line->shippingDetails->courier_company,
                            'delivery_notes'          => $line->shippingDetails->delivery_notes,
                            'courier_delivery_date'   => $line->shippingDetails->courier_delivery_date,
                            'status'                  => $line->shippingDetails->status,
                        ] : null,
                        'invoice' => $line->invoice ? [
                            'invoice_number' => $line->invoice->invoice_number,
                        ] : null,
                    ];
                }

                // ── Skip orders that have no matching lines ──
                if (($categoryId || $brandId || $search !== '') && empty($formattedItems)) {
                    continue;
                }

                // Format returns with full image URLs (order-level)
                $returns = $order->returns->map(function ($return) {
                    $returnItems = [];
                    if ($return->items) {
                        $items = is_string($return->items) ? json_decode($return->items, true) : $return->items;
                        foreach ($items as $item) {
                            $imagePaths = $item['image_paths'] ?? [];
                            $fullImageUrls = [];
                            foreach ($imagePaths as $path) {
                                $fullImageUrls[] = asset('storage/' . $path);
                            }
                            $returnItems[] = [
                                'order_line_id' => $item['order_line_id'] ?? null,
                                'product_id'    => $item['product_id'] ?? null,
                                'product_name'  => $item['product_name'] ?? 'Unknown',
                                'quantity'      => $item['quantity'] ?? 0,
                                'unit_price'    => (float) ($item['unit_price'] ?? 0),
                                'gst_rate'      => (float) ($item['gst_rate'] ?? 0),
                                'subtotal'      => (float) ($item['subtotal'] ?? 0),
                                'tax'           => (float) ($item['tax'] ?? 0),
                                'line_total'    => (float) ($item['line_total'] ?? 0),
                                'reason'        => $item['reason'] ?? null,
                                'image_paths'   => $imagePaths,
                                'image_urls'    => $fullImageUrls,
                                'return_status' => $item['return_status'] ?? 'pending',
                            ];
                        }
                    }

                    return [
                        'id'                  => $return->id,
                        'order_id'            => $return->order_id,
                        'user_id'             => $return->user_id,
                        'type'                => $return->type,
                        'items'               => $returnItems,
                        'status'              => $return->status,
                        'refund_subtotal'     => (float) $return->refund_subtotal,
                        'refund_tax'          => (float) $return->refund_tax,
                        'refund_line_total'   => (float) ($return->refund_line_total ?? 0),
                        'refund_shipping'     => (float) $return->refund_shipping,
                        'total_refund_amount' => (float) $return->total_refund_amount,
                        'refund_status'       => $return->refund_status,
                        'refund_processed_at' => $return->refund_processed_at?->toDateTimeString(),
                        'admin_notes'         => $return->admin_notes,
                        'rejection_reason'    => $return->rejection_reason,
                    ];
                })->values()->toArray();

                // ── ORDER block ──
                $formattedOrders[] = [
                    'id'                     => $order->id,
                    'order_reference'        => $order->order_reference,
                    'order_status'           => $order->status,
                    'order_type'             => $order->order_type,
                    'order_date'             => $formatDate($order->created_at),
                    'confirmed_date'         => $formatDate($order->confirmed_at),
                    'is_cancel_return_allowed' => (bool) $order->is_cancel_return_allowed,
                    'payment_gateway'        => $order->payment_gateway ?? 'Razorpay',
                    'gateway_transaction_id' => $order->gateway_transaction_id,
                    'amount_paid'            => (float) $order->amount_paid,
                    'payment_status'         => $order->amount_paid > 0 ? 'paid' : 'unpaid',
                    'subtotal'               => (float) $order->subtotal,
                    'total_gst'              => (float) $order->total_gst,
                    'shipping_charge'        => (float) $order->shipping_charge,
                    'coin_redeemed'          => (int) $order->coin_redeemed,
                    'coin_redeemed_amount'   => (float) $order->coin_redeemed_amount,
                    'total_payable'          => (float) $order->total_payable,
                    'timeline' => [
                        'order_placed'    => $formatDate($order->created_at),
                        'order_confirmed' => $formatDate($order->confirmed_at),
                    ],
                    'user' => $order->user ? [
                        'name'           => $order->user->full_name,
                        'email'          => $order->user->email,
                        'phone'          => $order->user->phone ?? null,
                        'ba_id'          => $order->user->distributor_id ?? null,
                        'is_distributor' => $order->user->isDistributor(),
                    ] : null,
                    'shipping_address' => $order->deliveryAddress ? [
                        'address_line_1' => $order->deliveryAddress->address_line_1,
                        'address_line_2' => $order->deliveryAddress->address_line_2,
                        'city'           => $order->deliveryAddress->city,
                        'state'          => $order->deliveryAddress->state,
                        'postal_code'    => $order->deliveryAddress->postal_code,
                        'country'        => $order->deliveryAddress->country ?? 'India',
                        'full_address'   => $this->formatAddress($order->deliveryAddress),
                    ] : null,
                    'invoice' => $order->invoice ? [
                        'invoice_number' => $order->invoice->invoice_number,
                    ] : null,
                    'items' => $formattedItems,
                    'returns' => $returns,
                ];
            }

            // ── Response with pagination meta ──
            return response()->json([
                'success' => true,
                'stats'   => $stats, // TOP CARDS DATA
                'data'    => $formattedOrders,
                'pagination' => [
                    'current_page' => $orders->currentPage(),
                    'per_page'     => $orders->perPage(),
                    'total'        => $orders->total(),
                    'last_page'    => $orders->lastPage(),
                    'from'         => $orders->firstItem(),
                    'to'           => $orders->lastItem(),
                    'has_more'     => $orders->hasMorePages(),
                    'next_page_url' => $orders->nextPageUrl(),
                    'prev_page_url' => $orders->previousPageUrl(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Helper to apply all filters from ?filter= and ?search=
     */
    private function applyOrderFilters($query, Request $request)
    {
        // 1. Global Search (?search=)
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('orders.order_reference', 'LIKE', "%{$search}%")
                    ->orWhereHas('invoice', fn($inv) => $inv->where('invoice_number', 'LIKE', "%{$search}%"))
                    ->orWhereHas('user', function ($u) use ($search) {
                        $u->where('phone', 'LIKE', "%{$search}%")
                            ->orWhere('distributor_id', 'LIKE', "%{$search}%")
                            ->orWhere('full_name', 'LIKE', "%{$search}%");
                    })
                    ->orWhereHas('lines', function ($line) use ($search) {
                        $line->where('item_reference_id', 'LIKE', "%{$search}%")
                            ->orWhereHas('invoice', fn($lineInv) => $lineInv->where('invoice_number', 'LIKE', "%{$search}%"))
                            ->orWhereHas('shippingDetails', function ($sd) use ($search) {
                                $sd->where('courier_tracking_number', 'LIKE', "%{$search}%")
                                    ->orWhere('courier_company', 'LIKE', "%{$search}%");
                            })
                            ->orWhereHas('product', function ($p) use ($search) {
                                $p->where('name', 'LIKE', "%{$search}%")
                                    ->orWhere('product_code', 'LIKE', "%{$search}%")
                                    ->orWhereHas('brand', fn($b) => $b->where('title', 'LIKE', "%{$search}%"))
                                    ->orWhereHas('category', fn($c) => $c->where('title', 'LIKE', "%{$search}%"));
                            });
                    });
            });
        }

        // 2. Custom Filters (?filter=key:value, key2:value2)
        $filterString = trim((string) $request->query('filter', ''));

        if ($filterString !== '') {
            $filters = [];
            foreach (explode(',', $filterString) as $pair) {
                if (str_contains($pair, ':')) {
                    [$key, $value] = explode(':', $pair, 2);
                    $filters[trim(strtolower($key))] = trim($value);
                }
            }

            if (!empty($filters['status']) && strtolower($filters['status']) !== 'all') {
                $query->where('orders.status', $filters['status']);           // ✅ qualified
            }

            if (!empty($filters['account_type']) && strtolower($filters['account_type']) !== 'all') {
                $query->whereHas('user', function ($u) use ($filters) {
                    $u->where('account_type', $filters['account_type']);
                });
            }

            if (!empty($filters['from'])) {
                $query->whereDate('orders.created_at', '>=', $filters['from']); // ✅ qualified
            }
            if (!empty($filters['to'])) {
                $query->whereDate('orders.created_at', '<=', $filters['to']);   // ✅ qualified
            }

            if (!empty($filters['category'])) {
                $query->whereHas('lines.product.category', function ($c) use ($filters) {
                    $c->where('title', 'LIKE', "%{$filters['category']}%");
                });
            }

            if (!empty($filters['brand'])) {
                $query->whereHas('lines.product.brand', function ($b) use ($filters) {
                    $b->where('title', 'LIKE', "%{$filters['brand']}%");
                });
            }
        }
    }
    // private function applyOrderFilters($query, Request $request)
    // {
    //     // 1. Global Search (?search=)
    //     $search = trim((string) $request->query('search', ''));
    //     if ($search !== '') {
    //         $query->where(function ($q) use ($search) {
    //             $q->where('order_reference', 'LIKE', "%{$search}%")
    //                 ->orWhereHas('invoice', fn($inv) => $inv->where('invoice_number', 'LIKE', "%{$search}%"))
    //                 ->orWhereHas('user', function ($u) use ($search) {
    //                     $u->where('phone', 'LIKE', "%{$search}%")
    //                         ->orWhere('distributor_id', 'LIKE', "%{$search}%")
    //                         ->orWhere('full_name', 'LIKE', "%{$search}%");
    //                 })
    //                 ->orWhereHas('lines', function ($line) use ($search) {
    //                     $line->where('item_reference_id', 'LIKE', "%{$search}%")
    //                         ->orWhereHas('invoice', fn($lineInv) => $lineInv->where('invoice_number', 'LIKE', "%{$search}%"))
    //                         ->orWhereHas('shippingDetails', function ($sd) use ($search) {
    //                             $sd->where('courier_tracking_number', 'LIKE', "%{$search}%")
    //                                 ->orWhere('courier_company', 'LIKE', "%{$search}%");
    //                         })
    //                         ->orWhereHas('product', function ($p) use ($search) {
    //                             $p->where('name', 'LIKE', "%{$search}%")
    //                                 ->orWhere('product_code', 'LIKE', "%{$search}%")
    //                                 ->orWhereHas('brand', fn($b) => $b->where('title', 'LIKE', "%{$search}%"))
    //                                 ->orWhereHas('category', fn($c) => $c->where('title', 'LIKE', "%{$search}%"));
    //                         });
    //                 });
    //         });
    //     }

    //     // 2. Custom Filters (?filter=key:value, key2:value2)
    //     $filterString = trim((string) $request->query('filter', ''));

    //     if ($filterString !== '') {
    //         // Parse the string into an associative array
    //         $filters = [];
    //         $pairs = explode(',', $filterString);
    //         foreach ($pairs as $pair) {
    //             if (str_contains($pair, ':')) {
    //                 [$key, $value] = explode(':', $pair, 2);
    //                 $filters[trim(strtolower($key))] = trim($value);
    //             }
    //         }

    //         // Apply Status (e.g., status:confirmed)
    //         if (!empty($filters['status']) && strtolower($filters['status']) !== 'all') {
    //             $query->where('status', $filters['status']);
    //         }

    //         // Apply Account Type (e.g., account_type:distributor)
    //         if (!empty($filters['account_type']) && strtolower($filters['account_type']) !== 'all') {
    //             $query->whereHas('user', function ($u) use ($filters) {
    //                 $u->where('account_type', $filters['account_type']);
    //             });
    //         }

    //         // Apply Date Range (e.g., from:2026-05-01, to:2026-05-31)
    //         if (!empty($filters['from'])) {
    //             $query->whereDate('created_at', '>=', $filters['from']);
    //         }
    //         if (!empty($filters['to'])) {
    //             $query->whereDate('created_at', '<=', $filters['to']);
    //         }

    //         // Apply Category by Name (e.g., category:Electronics)
    //         if (!empty($filters['category'])) {
    //             $query->whereHas('lines.product.category', function ($c) use ($filters) {
    //                 $c->where('title', 'LIKE', "%{$filters['category']}%");
    //             });
    //         }

    //         // Apply Brand by Name (e.g., brand:Samsung)
    //         if (!empty($filters['brand'])) {
    //             $query->whereHas('lines.product.brand', function ($b) use ($filters) {
    //                 $b->where('title', 'LIKE', "%{$filters['brand']}%");
    //             });
    //         }
    //     }
    // }

    public function getOrderDetails(int $id)
    {
        try {
            $order = Order::with([
                'user',
                'billingAddress',
                'deliveryAddress',
                'shippingMethod',
                'invoice',
                'returns',
                'lines.product',
                'lines.product.images',
            ])->find($id);

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found.',
                ], 404);
            }

            $formatDate = function ($date) {
                if (!$date) {
                    return null;
                }

                return \Carbon\Carbon::parse($date)->toDateTimeString();
            };

            $items = $order->lines->map(function ($line) use ($formatDate) {
                $product = $line->product;

                $images = $product?->images?->map(function ($image) {
                    return [
                        'id' => $image->id,
                        'image_url' => asset('storage/' . $image->image),
                        'is_primary' => (bool) $image->is_primary,
                    ];
                })->values()->toArray() ?? [];

                $primaryImage = collect($images)
                    ->firstWhere('is_primary', true)['image_url']
                    ?? ($images[0]['image_url'] ?? null);

                return [
                    'line_id' => $line->id,
                    'product_id' => $line->product_id,
                    'product_name' => $product?->name ?? 'Product Not Found',
                    'product_code' => $product?->product_code ?? 'N/A',

                    'quantity' => (int) $line->quantity,
                    'unit_price' => (float) $line->unit_price,
                    'gst_rate' => (float) $line->gst_rate,
                    'gst_amount' => (float) $line->gst_amount,
                    'line_total' => (float) $line->line_total,
                    'commissionable_volume' => (float) $line->commissionable_volume,

                    'delivery_status' => $line->delivery_status ?? 'pending',
                    'return_status' => $line->return_status ?? 'none',
                    'returned_quantity' => (int) ($line->returned_quantity ?? 0),
                    'available_for_return' => $line->getAvailableForReturnAttribute(),
                    'is_returnable' => (bool) ($line->is_returnable ?? true),

                    'timeline' => [
                        'shipped_at' => $formatDate($line->shipped_at),
                        'delivered_at' => $formatDate($line->delivered_at),
                        'return_requested_at' => $formatDate($line->return_requested_at),
                        'return_approved_at' => $formatDate($line->return_approved_at),
                        'return_rejected_at' => $formatDate($line->return_rejected_at),
                        'return_completed_at' => $formatDate($line->return_completed_at),
                    ],

                    'images' => $images,
                    'primary_image' => $primaryImage,
                ];
            })->values();

            return response()->json([
                'success' => true,
                'message' => 'Order details retrieved successfully.',
                'data' => [

                    // Order
                    'id' => $order->id,
                    'order_reference' => $order->order_reference,
                    'order_status' => $order->status,
                    'order_type' => $order->order_type,
                    'order_date' => $formatDate($order->created_at),
                    'confirmed_date' => $formatDate($order->confirmed_at),

                    // Customer
                    'user' => $order->user ? [
                        'id' => $order->user->id,
                        'name' => $order->user->full_name ?? $order->user->name,
                        'email' => $order->user->email,
                        'phone' => $order->user->phone ?? null,
                        'account_type' => $order->user->account_type ?? null,
                        'is_distributor' => $order->user->isDistributor(),
                    ] : null,

                    // Products
                    'items' => $items,

                    // Payment
                    'payment' => [
                        'payment_gateway' => $order->payment_gateway,
                        'gateway_transaction_id' => $order->gateway_transaction_id,
                        'amount_paid' => (float) $order->amount_paid,
                        'payment_status' => $order->amount_paid > 0 ? 'paid' : 'unpaid',
                    ],

                    // Financial Summary
                    'summary' => [
                        'subtotal' => (float) $order->subtotal,
                        'total_gst' => (float) $order->total_gst,
                        'shipping_charge' => (float) $order->shipping_charge,
                        'coupon_code' => $order->coupon_code ?? null,
                        'coupon_discount' => (float) ($order->coupon_discount ?? 0),
                        'coin_redeemed' => (int) ($order->coin_redeemed ?? 0),
                        'coin_redeemed_amount' => (float) ($order->coin_redeemed_amount ?? 0),
                        'total_payable' => (float) $order->total_payable,
                    ],

                    // Tax
                    'tax_breakdown' => !empty($order->tax_breakdown)
                        ? (is_string($order->tax_breakdown)
                            ? json_decode($order->tax_breakdown, true)
                            : $order->tax_breakdown)
                        : [],

                    // Shipping
                    'shipping_method' => $order->shippingMethod ? [
                        'id' => $order->shippingMethod->id,
                        'name' => $order->shippingMethod->name,
                        'code' => $order->shippingMethod->code,
                        'description' => $order->shippingMethod->description,
                        'estimated_days' => $order->shippingMethod->estimated_days,
                    ] : null,

                    // Billing Address
                    'billing_address' => $order->billingAddress ? [
                        'id' => $order->billingAddress->id,
                        'full_name' => $order->billingAddress->full_name,
                        'phone' => $order->billingAddress->phone,
                        'address_line_1' => $order->billingAddress->address_line_1,
                        'address_line_2' => $order->billingAddress->address_line_2,
                        'city' => $order->billingAddress->city,
                        'state' => $order->billingAddress->state,
                        'postal_code' => $order->billingAddress->postal_code,
                        'country' => $order->billingAddress->country ?? 'India',
                        'full_address' => $this->formatAddress($order->billingAddress),
                    ] : null,

                    // Delivery Address
                    'delivery_address' => $order->deliveryAddress ? [
                        'id' => $order->deliveryAddress->id,
                        'full_name' => $order->deliveryAddress->full_name,
                        'phone' => $order->deliveryAddress->phone,
                        'address_line_1' => $order->deliveryAddress->address_line_1,
                        'address_line_2' => $order->deliveryAddress->address_line_2,
                        'city' => $order->deliveryAddress->city,
                        'state' => $order->deliveryAddress->state,
                        'postal_code' => $order->deliveryAddress->postal_code,
                        'country' => $order->deliveryAddress->country ?? 'India',
                        'full_address' => $this->formatAddress($order->deliveryAddress),
                    ] : null,

                    // Invoice
                    'invoice' => $order->invoice ? [
                        'id' => $order->invoice->id,
                        'invoice_number' => $order->invoice->invoice_number,
                        'generated_at' => $formatDate($order->invoice->created_at),
                    ] : null,

                    // Returns
                    'returns' => $order->returns,
                ],
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function statuses(): JsonResponse
    {
        try {
            $result = DB::select("
            SHOW COLUMNS FROM order_lines WHERE Field = 'delivery_status'
        ");

            if (empty($result)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Delivery status column not found.',
                ], 404);
            }

            $type = $result[0]->Type;

            // Extract enum values
            preg_match('/^enum\((.*)\)$/', $type, $matches);

            $statuses = [];

            if (isset($matches[1])) {
                $statuses = str_getcsv($matches[1], ',', "'");
            }

            return response()->json([
                'success' => true,
                'data' => $statuses,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
    /**
     * ============================================================
     * OUTBOUND API METHODS (FR-IN-003)
     * For external systems (Commission System)
     * ============================================================
     */

    public function externalIndex(Request $request): JsonResponse
    {
        $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'status' => 'nullable|string|in:pending,confirmed,processing,dispatched,delivered,cancelled,returned',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $perPage = (int) $request->input('per_page', 50);

        $query = Order::with(['user', 'lines.product', 'billingAddress', 'deliveryAddress'])
            ->whereIn('status', ['confirmed', 'processing', 'dispatched', 'delivered']);

        if ($request->has('from')) {
            $query->where('created_at', '>=', $request->from . ' 00:00:00');
        }
        if ($request->has('to')) {
            $query->where('created_at', '<=', $request->to . ' 23:59:59');
        }
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $orders = $query->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $orders->items()->map(function ($order) {
                return [
                    'id' => $order->id,
                    'order_reference' => $order->order_reference,
                    'user_id' => $order->user_id,
                    'distributor_id' => $order->user->distributor_id ?? null,
                    'account_type' => $order->user->account_type ?? 'customer',
                    'order_type' => $order->order_type,
                    'status' => $order->status,
                    'return_status' => $order->return_status,
                    'total_payable' => (float) $order->total_payable,
                    'subtotal' => (float) $order->subtotal,
                    'total_gst' => (float) $order->total_gst,
                    'shipping_charge' => (float) $order->shipping_charge,
                    'coupon_code' => $order->coupon_code,
                    'coupon_discount' => (float) $order->coupon_discount,
                    'coin_redeemed' => (float) $order->coin_redeemed_amount,
                    'commissionable_volume' => (float) $order->commissionable_volume,
                    'lines' => $order->lines->map(function ($line) {
                        return [
                            'order_line_id' => $line->id,
                            'product_id' => $line->product_id,
                            'product_name' => $line->product->name ?? null,
                            'product_code' => $line->product->product_code ?? null,
                            'quantity' => $line->quantity,
                            'unit_price' => (float) $line->unit_price,
                            'gst_rate' => (float) $line->gst_rate,
                            'gst_amount' => (float) $line->gst_amount,
                            'line_total' => (float) $line->line_total,
                            'commissionable_volume' => (float) $line->commissionable_volume,
                            'return_status' => $line->return_status,
                            'returned_quantity' => $line->returned_quantity,
                        ];
                    }),
                    'delivery_address' => $order->deliveryAddress ? [
                        'recipient_name' => $order->deliveryAddress->recipient_name,
                        'address_line_1' => $order->deliveryAddress->address_line_1,
                        'address_line_2' => $order->deliveryAddress->address_line_2,
                        'city' => $order->deliveryAddress->city,
                        'state' => $order->deliveryAddress->state,
                        'postcode' => $order->deliveryAddress->postcode,
                        'country' => $order->deliveryAddress->country,
                    ] : null,
                    'payment_gateway' => $order->payment_gateway,
                    'gateway_transaction_id' => $order->gateway_transaction_id,
                    'confirmed_at' => $order->confirmed_at?->toISOString(),
                    'delivered_at' => $order->delivered_at?->toISOString(),
                    'created_at' => $order->created_at->toISOString(),
                    'updated_at' => $order->updated_at->toISOString(),
                ];
            }),
            'meta' => [
                'total' => $orders->total(),
                'per_page' => $orders->perPage(),
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
            ],
        ]);
    }

    /**
     * Get single order by order_reference for external systems.
     *
     * @param Request $request
     * @param string $orderReference
     * @return JsonResponse
     */
    public function externalShow(Request $request, string $orderReference): JsonResponse
    {
        $order = Order::with(['user', 'lines.product', 'billingAddress', 'deliveryAddress'])
            ->where('order_reference', $orderReference)
            ->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found.'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $order,
        ]);
    }

    public function orderstatuses(): JsonResponse
    {
        try {
            $orderResult = DB::select("
            SHOW COLUMNS FROM orders WHERE Field = 'status'
        ");

            $orderLineResult = DB::select("
            SHOW COLUMNS FROM order_lines WHERE Field = 'delivery_status'
        ");

            if (empty($orderResult) || empty($orderLineResult)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Status column not found.',
                ], 404);
            }

            // Order statuses
            preg_match('/^enum\((.*)\)$/', $orderResult[0]->Type, $orderMatches);

            $orderStatuses = isset($orderMatches[1])
                ? str_getcsv($orderMatches[1], ',', "'")
                : [];

            // Order line delivery statuses
            preg_match('/^enum\((.*)\)$/', $orderLineResult[0]->Type, $orderLineMatches);

            $orderLineStatuses = isset($orderLineMatches[1])
                ? str_getcsv($orderLineMatches[1], ',', "'")
                : [];

            // Excluded statuses
            $excludedStatuses = [
                'processing',
                'failed',
                'payment_failed',
                'n/a',
                '',
                'return_initiated',
                'undefined',
                'undelivered',
                'buyback_pending',
                'buyback_approved',
                'buyback_rejected',
                'buyback_refunded',
                'buyback_cancelled',
            ];

            // Merge both statuses, remove duplicates and excluded statuses
            $statuses = array_values(array_filter(
                array_unique([
                    ...$orderStatuses,
                    ...$orderLineStatuses,
                ]),
                function ($status) use ($excludedStatuses) {
                    return stripos($status, 'partial') === false
                        && !in_array(strtolower(trim($status)), $excludedStatuses, true);
                }
            ));

            return response()->json([
                'success' => true,
                'data' => $statuses,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Dispatch order items or entire order
     */

    public function dispatch(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_reference'         => 'required|string|exists:orders,order_reference',
            'items'                   => 'nullable|array|min:1',
            'items.*.order_line_id'   => 'required|integer|exists:order_lines,id',
            'courier_tracking_id' => 'nullable|string|max:100',
            'courier_company'         => 'nullable|string|max:100',
            'delivery_notes'          => 'nullable|string|max:500',
            'courier_delivery_date'   => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        try {
            DB::beginTransaction();

            $order = Order::where('order_reference', $request->order_reference)->lockForUpdate()->firstOrFail();

            // Determine which items to dispatch
            $itemsToDispatch = $this->getItemsToProcess($order, $request->items ?? []);

            if (empty($itemsToDispatch)) {
                throw new Exception('No valid items found to dispatch. Items must be confirmed.');
            }

            $processedItems  = [];
            $dispatchedLines = [];   // Collect lines for invoice generation

            foreach ($itemsToDispatch as $orderLine) {
                $this->validateDispatchable($orderLine);

                $orderLine->update([
                    'delivery_status' => 'dispatched',
                    'dispatched_at'   => now(),
                ]);

                $processedItems[] = [
                    'order_line_id' => $orderLine->id,
                    'product_name'  => $orderLine->product->name ?? 'Unknown',
                    'status'        => 'dispatched',
                ];

                $dispatchedLines[] = $orderLine;

                $this->createShippingDetail($order, $orderLine, $request, 'dispatched');
            }

            $order->updateOrderStatus();

            // InvoiceService will generate an invoice for each line.
            // We filter out lines that already have an invoice.
            $linesNeedingInvoice = collect($dispatchedLines)->filter(function ($line) {
                return !Invoice::where('order_line_id', $line->id)->exists();
            })->values();

            if ($linesNeedingInvoice->isNotEmpty()) {
                $this->invoiceService->generateInvoice($order, $linesNeedingInvoice);
            }

            // ============================================================
            // E-WAY BILL PART A GENERATION (per invoice, no vehicle number)
            // Non-blocking: failure here will NOT roll back invoice generation.
            // ============================================================
            $ewayBillErrors = [];   // collect per-line errors for response

            try {
                $ewayBillService = app(\App\Services\EwayBillService::class);
                $transporterId   = config('services.india_post.transporter_id'); // TRANSIN

                // Validate transporter ID once — before looping
                if (empty($transporterId) || strlen($transporterId) !== 15) {
                    throw new Exception(
                        'Transporter ID (TRANSIN) not configured or invalid. Expected 15 chars.'
                    );
                }

                foreach ($linesNeedingInvoice as $line) {
                    $invoice = Invoice::where('order_line_id', $line->id)->first();

                    if (!$invoice) {
                        Log::warning('Invoice missing for E-Way Bill', [
                            'order_line_id' => $line->id,
                            'order_ref'     => $order->order_reference,
                        ]);
                        $ewayBillErrors[] = "Invoice missing for order line {$line->id}";
                        continue;
                    }

                    // Idempotency: skip if EWB already generated for this invoice
                    if (!empty($invoice->eway_bill_no)) {
                        continue;
                    }

                    // Optional threshold — uncomment if you only want EWB >= ₹50,000
                    // if ((float) $invoice->total_value < 50000) {
                    //     Log::info('E-Way Bill skipped (below ₹50,000)', [
                    //         'invoice' => $invoice->invoice_number,
                    //         'value'   => $invoice->total_value,
                    //     ]);
                    //     continue;
                    // }

                    try {
                        $result = $ewayBillService->generatePartA($invoice, $transporterId);

                        if (empty($result['eway_bill_no'])) {
                            Log::error('E-Way Bill returned empty EBN', [
                                'invoice' => $invoice->invoice_number,
                                'alert'   => $result['alert'] ?? null,
                            ]);
                            $ewayBillErrors[] = "No EBN for invoice {$invoice->invoice_number}";
                            continue;
                        }

                        if (!empty($result['alert'])) {
                            Log::warning('E-Way Bill alert', [
                                'invoice' => $invoice->invoice_number,
                                'alert'   => $result['alert'],
                            ]);
                        }

                        $invoice->update([
                            'eway_bill_no'     => $result['eway_bill_no'],
                            'eway_bill_date'   => $result['eway_bill_date'],
                            'eway_valid_upto'  => $result['valid_upto'],
                            'eway_bill_status' => 'part_a_generated',
                        ]);

                        Log::info('E-Way Bill Part A generated', [
                            'invoice_number' => $invoice->invoice_number,
                            'eway_bill_no'   => $result['eway_bill_no'],
                        ]);
                    } catch (Exception $lineEx) {
                        // Per-line failure should NOT stop other lines
                        Log::error('E-Way Bill failed for single invoice', [
                            'invoice'         => $invoice->invoice_number ?? null,
                            'order_line_id'   => $line->id,
                            'order_reference' => $order->order_reference,
                            'error'           => $lineEx->getMessage(),
                        ]);
                        $ewayBillErrors[] = "Invoice {$invoice->invoice_number}: {$lineEx->getMessage()}";
                        continue;
                    }
                }
            } catch (Exception $e) {
                // Config/global failure (transporter ID missing, service init failed, etc.)
                Log::error('E-Way Bill Part A generation failed during dispatch', [
                    'order_reference' => $order->order_reference,
                    'error'           => $e->getMessage(),
                ]);
                $ewayBillErrors[] = $e->getMessage();
            }

            DB::commit();

            $this->sendOrderDispatchedNotification($order, $processedItems, $request);

            $message = count($processedItems) === $order->lines->count()
                ? 'Entire order dispatched successfully'
                : count($processedItems) . ' item(s) dispatched successfully';

            return response()->json([
                'success'         => true,
                'message'         => $message,
                'order_reference' => $order->order_reference,
                'order_status'    => $order->fresh()->status,
                'processed_items' => $processedItems,
                // Surface EWB issues to admin/caller without failing dispatch
                'eway_bill_errors' => $ewayBillErrors ?: null,
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }
    // public function dispatch(Request $request)
    // {
    //     $validator = Validator::make($request->all(), [
    //         'order_reference'         => 'required|string|exists:orders,order_reference',
    //         'courier_tracking_number' => 'nullable|string|max:100',
    //         'courier_company'         => 'nullable|string|max:100',
    //         'delivery_notes'          => 'nullable|string|max:500',
    //         'courier_delivery_date'   => 'nullable|date',
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json(['error' => $validator->errors()->first()], 422);
    //     }

    //     try {
    //         DB::beginTransaction();

    //         $order = Order::with('lines.product')
    //             ->where('order_reference', $request->order_reference)
    //             ->firstOrFail();

    //         // Full order: saari lines jo abhi dispatchable hain
    //         $itemsToDispatch = $order->lines->filter(function ($line) {
    //             return in_array($line->delivery_status, ['pending', 'confirmed', 'processing'], true);
    //         })->values();

    //         if ($itemsToDispatch->isEmpty()) {
    //             throw new Exception('No dispatchable items found. All items may already be dispatched/shipped/delivered.');
    //         }

    //         $processedItems  = [];
    //         $dispatchedLines = [];

    //         foreach ($itemsToDispatch as $orderLine) {
    //             $this->validateDispatchable($orderLine);

    //             $orderLine->update([
    //                 'delivery_status' => 'dispatched',
    //                 'dispatched_at'   => now(),
    //             ]);

    //             $processedItems[] = [
    //                 'order_line_id' => $orderLine->id,
    //                 'product_name'  => $orderLine->product->name ?? 'Unknown',
    //                 'status'        => 'dispatched',
    //             ];

    //             $dispatchedLines[] = $orderLine;

    //             $this->createShippingDetail($order, $orderLine, $request, 'dispatched');
    //         }

    //         $order->updateOrderStatus();

    //         // Invoice generation (idempotent)
    //         $linesNeedingInvoice = collect($dispatchedLines)->filter(function ($line) {
    //             return !Invoice::where('order_line_id', $line->id)->exists();
    //         })->values();

    //         if ($linesNeedingInvoice->isNotEmpty()) {
    //             $this->invoiceService->generateInvoice($order, $linesNeedingInvoice);
    //         }

    //         // E-Way Bill Part A (non-blocking)
    //         $ewayBillErrors = [];

    //         try {
    //             $ewayBillService = app(\App\Services\EwayBillService::class);
    //             $transporterId   = config('services.india_post.transporter_id');

    //             if (empty($transporterId) || strlen($transporterId) !== 15) {
    //                 throw new Exception('Transporter ID (TRANSIN) not configured or invalid. Expected 15 chars.');
    //             }

    //             foreach ($linesNeedingInvoice as $line) {
    //                 $invoice = Invoice::where('order_line_id', $line->id)->first();

    //                 if (!$invoice) {
    //                     Log::warning('Invoice missing for E-Way Bill', [
    //                         'order_line_id' => $line->id,
    //                         'order_ref'     => $order->order_reference,
    //                     ]);
    //                     $ewayBillErrors[] = "Invoice missing for order line {$line->id}";
    //                     continue;
    //                 }

    //                 if (!empty($invoice->eway_bill_no)) {
    //                     continue;
    //                 }

    //                 try {
    //                     $result = $ewayBillService->generatePartA($invoice, $transporterId);

    //                     if (empty($result['eway_bill_no'])) {
    //                         Log::error('E-Way Bill returned empty EBN', [
    //                             'invoice' => $invoice->invoice_number,
    //                             'alert'   => $result['alert'] ?? null,
    //                         ]);
    //                         $ewayBillErrors[] = "No EBN for invoice {$invoice->invoice_number}";
    //                         continue;
    //                     }

    //                     $invoice->update([
    //                         'eway_bill_no'     => $result['eway_bill_no'],
    //                         'eway_bill_date'   => $result['eway_bill_date'],
    //                         'eway_valid_upto'  => $result['valid_upto'],
    //                         'eway_bill_status' => 'part_a_generated',
    //                     ]);

    //                     Log::info('E-Way Bill Part A generated', [
    //                         'invoice_number' => $invoice->invoice_number,
    //                         'eway_bill_no'   => $result['eway_bill_no'],
    //                     ]);
    //                 } catch (Exception $lineEx) {
    //                     Log::error('E-Way Bill failed for single invoice', [
    //                         'invoice'         => $invoice->invoice_number ?? null,
    //                         'order_line_id'   => $line->id,
    //                         'order_reference' => $order->order_reference,
    //                         'error'           => $lineEx->getMessage(),
    //                     ]);
    //                     $ewayBillErrors[] = "Invoice {$invoice->invoice_number}: {$lineEx->getMessage()}";
    //                 }
    //             }
    //         } catch (Exception $e) {
    //             Log::error('E-Way Bill Part A generation failed during dispatch', [
    //                 'order_reference' => $order->order_reference,
    //                 'error'           => $e->getMessage(),
    //             ]);
    //             $ewayBillErrors[] = $e->getMessage();
    //         }

    //         DB::commit();

    //         $this->sendOrderDispatchedNotification($order, $processedItems, $request);

    //         $totalLines = $order->lines->count();
    //         $message = count($processedItems) === $totalLines
    //             ? 'Entire order dispatched successfully'
    //             : count($processedItems) . " of {$totalLines} item(s) dispatched successfully";

    //         return response()->json([
    //             'success'          => true,
    //             'message'          => $message,
    //             'order_reference'  => $order->order_reference,
    //             'order_status'     => $order->fresh()->status,
    //             'processed_items'  => $processedItems,
    //             'eway_bill_errors' => $ewayBillErrors ?: null,
    //         ]);
    //     } catch (Exception $e) {
    //         DB::rollBack();
    //         return response()->json(['error' => $e->getMessage()], 400);
    //     }
    // }

    protected function insertNotification($user, string $type, array $data): void
    {
        DB::table('notifications')->insert([
            'id'              => (string) Str::uuid(),   // notifications.id is usually CHAR(36) UUID
            'type'            => $type,                   // e.g. 'order_dispatched'
            'notifiable_type' => get_class($user),        // e.g. 'App\Models\User'
            'notifiable_id'   => $user->id,
            'data'            => json_encode($data),      // must be JSON
            'read_at'         => null,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    protected function sendOrderDispatchedNotification($order, $processedItems, $request): void
    {
        try {
            $user = $order->user;

            $message = sprintf(
                "Order #%s has been dispatched. Items: %d. Customer: %s",
                $order->order_reference,
                count($processedItems),
                $user->name ?? 'Guest'
            );

            // ---------- Admin notification (keep as-is) ----------
            \App\Models\AdminNotification::create([
                'admin_id'       => 1,
                'type'           => 'order_dispatched',
                'title'          => 'Order Dispatched',
                'message'        => $message,
                'reference_type' => 'order',
                'reference_id'   => $order->id,
                'priority'       => 'medium',
                'extra_data'     => json_encode([
                    'order_reference'         => $order->order_reference,
                    'total_payable'           => $order->total_payable,
                    'customer_name'           => $user->full_name ?? 'Guest',
                    'dispatched_at'           => now()->toDateTimeString(),
                    'items_count'             => count($processedItems),
                    'courier_tracking_number' => $request->courier_tracking_number,
                    'courier_company'         => $request->courier_company,
                    'courier_delivery_date'   => $request->courier_delivery_date,
                    'delivery_notes'          => $request->delivery_notes,
                ]),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            // ---------- User notification via NotificationService ----------
            if ($user) {
                $templateData = [
                    'title'                   => 'Order Dispatched',
                    'message'                 => $message,
                    'order_id'                => $order->id,
                    'order_reference'         => $order->order_reference,
                    'total_payable'           => number_format($order->total_payable, 2),
                    'order_date'              => $order->created_at->format('d M Y, h:i A'),
                    'customer_name'           => $user->full_name ?? $user->name ?? 'Customer',
                    'dispatched_at'           => now()->format('d M Y, h:i A'),
                    'courier_tracking_number' => $request->courier_tracking_number ?? 'N/A',
                    'courier_company'         => $request->courier_company ?? 'N/A',
                    'courier_delivery_date'   => $request->courier_delivery_date ?? 'N/A',
                    'delivery_notes'          => $request->delivery_notes ?? '',
                    'items'                   => $processedItems,
                ];

                $this->notificationService->sendUserNotification(
                    $user,
                    'order_dispatched',
                    $templateData,
                    ['database', 'mail']
                );
            }
        } catch (\Exception $e) {
            Log::error('Failed to send order dispatched notification: ' . $e->getMessage(), [
                'order_id' => $order->id,
            ]);
        }
    }

    protected function sendOrderShippedNotification($order, $processedItems, $request): void
    {
        try {
            $user = $order->user;

            $message = sprintf(
                "Order #%s has been shipped. Items: %d. Customer: %s",
                $order->order_reference,
                count($processedItems),
                $user->name ?? 'Guest'
            );

            \App\Models\AdminNotification::create([
                'admin_id'       => 1,
                'type'           => 'order_shipped',
                'title'          => 'Order Shipped',
                'message'        => $message,
                'reference_type' => 'order',
                'reference_id'   => $order->id,
                'priority'       => 'medium',
                'extra_data'     => json_encode([
                    'order_reference'         => $order->order_reference,
                    'total_payable'           => $order->total_payable,
                    'customer_name'           => $user->full_name ?? 'Guest',
                    'shipped_at'              => now()->toDateTimeString(),
                    'items_count'             => count($processedItems),
                    'courier_tracking_number' => $request->courier_tracking_number,
                    'courier_company'         => $request->courier_company,
                    'courier_delivery_date'   => $request->courier_delivery_date,
                    'delivery_notes'          => $request->delivery_notes,
                ]),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            if ($user) {
                $templateData = [
                    'title'                   => 'Order Shipped',
                    'message'                 => $message,
                    'order_id'                => $order->id,
                    'order_reference'         => $order->order_reference,
                    'total_payable'           => number_format($order->total_payable, 2),
                    'order_date'              => $order->created_at->format('d M Y, h:i A'),
                    'customer_name'           => $user->full_name ?? $user->name ?? 'Customer',
                    'shipped_at'              => now()->format('d M Y, h:i A'),
                    'courier_tracking_number' => $request->courier_tracking_number ?? 'N/A',
                    'courier_company'         => $request->courier_company ?? 'N/A',
                    'courier_delivery_date'   => $request->courier_delivery_date ?? 'N/A',
                    'delivery_notes'          => $request->delivery_notes ?? '',
                    'items'                   => $processedItems,
                ];

                $this->notificationService->sendUserNotification(
                    $user,
                    'order_shipped',
                    $templateData,
                    ['database', 'mail']
                );
            }
        } catch (\Exception $e) {
            Log::error('Failed to send order shipped notification: ' . $e->getMessage(), [
                'order_id' => $order->id,
            ]);
        }
    }

    protected function sendOrderDeliveredNotification($order, $processedItems, $request): void
    {
        try {
            $user = $order->user;

            $message = sprintf(
                "Order #%s has been delivered. Items: %d. User: %s",
                $order->order_reference,
                count($processedItems),
                $user->full_name ?? 'Guest'
            );

            \App\Models\AdminNotification::create([
                'admin_id'       => 1,
                'type'           => 'order_delivered',
                'title'          => 'Order Delivered',
                'message'        => $message,
                'reference_type' => 'order',
                'reference_id'   => $order->id,
                'priority'       => 'high',
                'extra_data'     => json_encode([
                    'order_reference' => $order->order_reference,
                    'total_payable'   => $order->total_payable,
                    'customer_name'   => $user->full_name ?? 'Guest',
                    'delivered_at'    => now()->toDateTimeString(),
                    'items_count'     => count($processedItems),
                    'delivery_notes'  => $request->delivery_notes,
                ]),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            if ($user) {
                $templateData = [
                    'title'           => 'Order Delivered',
                    'message'         => $message,
                    'order_id'        => $order->id,
                    'order_reference' => $order->order_reference,
                    'total_payable'   => number_format($order->total_payable, 2),
                    'order_date'      => $order->created_at->format('d M Y, h:i A'),
                    'customer_name'   => $user->full_name ?? $user->name ?? 'Customer',
                    'delivered_at'    => now()->format('d M Y, h:i A'),
                    'delivery_notes'  => $request->delivery_notes ?? '',
                    'items'           => $processedItems,
                ];

                $this->notificationService->sendUserNotification(
                    $user,
                    'order_delivered',
                    $templateData,
                    ['database', 'mail']
                );
            }
        } catch (\Exception $e) {
            Log::error('Failed to send order delivered notification: ' . $e->getMessage(), [
                'order_id' => $order->id,
            ]);
        }
    }

    /**
     * Ship order items or entire order
     */
    public function ship(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_reference' => 'required|string|exists:orders,order_reference',
            'items' => 'nullable|array|min:1',
            'items.*.order_line_id' => 'required|integer|exists:order_lines,id',
            'courier_tracking_number' => 'nullable|string|max:100',
            'courier_company' => 'nullable|string|max:100',
            'delivery_notes' => 'nullable|string|max:500',
            'courier_delivery_date' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        try {
            DB::beginTransaction();

            $order = Order::where('order_reference', $request->order_reference)->firstOrFail();

            // Determine which items to ship
            $itemsToShip = $this->getItemsToProcess($order, $request->items ?? []);

            if (empty($itemsToShip)) {
                throw new Exception('No valid items found to ship. Items must be dispatched.');
            }

            $processedItems = [];

            foreach ($itemsToShip as $orderLine) {
                $this->validateShippable($orderLine);

                $orderLine->update([
                    'delivery_status' => 'shipped',
                    'shipped_at' => now(),
                ]);

                $processedItems[] = [
                    'order_line_id' => $orderLine->id,
                    'product_name' => $orderLine->product->name ?? 'Unknown',
                    'status' => 'shipped'
                ];

                $this->updateShippingDetail($order, $orderLine, $request, 'shipped');
            }

            $order->updateOrderStatus();

            DB::commit();
            $this->sendOrderShippedNotification($order, $processedItems, $request);
            $message = count($processedItems) === $order->lines->count()
                ? 'Entire order shipped successfully'
                : count($processedItems) . ' item(s) shipped successfully';

            /* =============================================
            | SEND SHIPPED SMS (TWILIO)
            ============================================= */
            $phone = $order->user?->phone;

            if ($phone) {
                $itemCount = count($processedItems);
                $isFullOrder = $itemCount === $order->lines->count();

                $message = "Hi {$order->user->name}! "
                    . ($isFullOrder ? "Your order {$order->order_reference} has been shipped." : "{$itemCount} item(s) from your order {$order->order_reference} have been shipped.")
                    . ($request->courier_company ? " Courier: {$request->courier_company}." : '')
                    . ($request->courier_tracking_number ? " Tracking: {$request->courier_tracking_number}." : '');

                try {
                    app(\App\Services\TwilioSmsService::class)->send($phone, $message);
                } catch (\Throwable $e) {
                    Log::error('Order shipped SMS failed', [
                        'order_reference' => $order->order_reference,
                        'error'           => $e->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'order_reference' => $order->order_reference,
                'order_status' => $order->fresh()->status,
                'processed_items' => $processedItems,
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Deliver order items or entire order
     */

    public function deliver(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_reference' => 'required|string|exists:orders,order_reference',
            'items' => 'nullable|array|min:1',
            'items.*.order_line_id' => 'required|integer|exists:order_lines,id',
            'delivery_notes' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first()], 422);
        }

        try {
            DB::beginTransaction();

            $order = Order::where('order_reference', $request->order_reference)
                ->with('lines.product', 'lines.variant')
                ->firstOrFail();

            // Determine which items to deliver
            $itemsToDeliver = $this->getItemsToProcess($order, $request->items ?? []);

            if (empty($itemsToDeliver)) {
                throw new Exception('No valid items found to deliver. Items must be shipped or dispatched.');
            }

            $processedItems = [];

            foreach ($itemsToDeliver as $orderLine) {
                $this->validateDeliverable($orderLine);

                // $this->decreaseStock($orderLine);

                $orderLine->update([
                    'delivery_status' => 'delivered',
                    'delivered_at' => now(),
                ]);

                $processedItems[] = [
                    'order_line_id' => $orderLine->id,
                    'product_name' => $orderLine->product->name ?? 'Unknown',
                    'status' => 'delivered'
                ];

                $this->updateShippingDetail(
                    $order,
                    $orderLine,
                    $request,
                    'delivered'
                );
            }

            // Update main order status
            $order->updateOrderStatus();

            // Refresh order
            $order = $order->fresh(['lines']);

            DB::commit();
            $this->sendOrderDeliveredNotification($order, $processedItems, $request);
            $message = count($processedItems) === $order->lines->count()
                ? 'Entire order delivered successfully'
                : count($processedItems) . ' item(s) delivered successfully';

            /* =============================================
            | SEND DELIVERED SMS (TWILIO)
            ============================================= */
            $phone = $order->user?->phone;

            if ($phone) {
                $itemCount = count($processedItems);
                $isFullOrder = $itemCount === $order->lines->count();

                $message = "Hi {$order->user->name}! "
                    . ($isFullOrder ? "Your order {$order->order_reference} has been delivered." : "{$itemCount} item(s) from your order {$order->order_reference} have been delivered.")
                    . " We hope you love it! Thank you for shopping with us.";

                try {
                    app(\App\Services\TwilioSmsService::class)->send($phone, $message);
                } catch (\Throwable $e) {
                    Log::error('Order delivered SMS failed', [
                        'order_reference' => $order->order_reference,
                        'error'           => $e->getMessage(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'order_reference' => $order->order_reference,
                'order_status' => $order->status,
                'processed_items' => $processedItems,
            ]);
        } catch (Exception $e) {

            DB::rollBack();

            return response()->json([
                'error' => $e->getMessage()
            ], 400);
        }
    }

    protected function decreaseStock($orderLine)
    {
        $quantity = $orderLine->quantity ?? 1;

        if (!empty($orderLine->variant_id) && $orderLine->variant) {
            $variant = $orderLine->variant;

            if ($variant->stock_quantity < $quantity) {
                throw new Exception(
                    "Insufficient stock for variant '{$variant->name}' of product '{$orderLine->product->name}'. " .
                        "Available: {$variant->stock_quantity}, Required: {$quantity}"
                );
            }

            $variant->decrement('stock_quantity', $quantity);

            // Optional: also update parent product stock if you maintain aggregate
            if ($orderLine->product) {
                $orderLine->product->decrement('stock_quantity', $quantity);
            }

            return;
        }

        if ($orderLine->product) {
            $product = $orderLine->product;

            if ($product->stock_quantity < $quantity) {
                throw new Exception(
                    "Insufficient stock for product '{$product->name}'. " .
                        "Available: {$product->stock_quantity}, Required: {$quantity}"
                );
            }

            $product->decrement('stock_quantity', $quantity);
        }
    }

    /**
     * Get items to process based on request
     * If items array is empty, process entire order
     * If items array is provided, process only those items
     */
    private function getItemsToProcess(Order $order, array $requestedItems = []): array
    {
        // If no specific items requested, process entire order
        if (empty($requestedItems)) {
            return $order->lines->all();
        }

        // Process only requested items
        $lineIds = array_column($requestedItems, 'order_line_id');
        $processedItems = [];

        foreach ($lineIds as $lineId) {
            $orderLine = $order->lines->firstWhere('id', $lineId);
            if ($orderLine) {
                $processedItems[] = $orderLine;
            }
        }

        return $processedItems;
    }

    /**
     * Get order shipping details
     */
    public function getShippingDetails($orderReference)
    {
        $order = Order::where('order_reference', $orderReference)->firstOrFail();

        $shippingDetails = OrderShippingDetail::where('order_id', $order->id)
            ->with('orderLine.product')
            ->get();

        return response()->json([
            'order_reference' => $order->order_reference,
            'order_status' => $order->status,
            'shipping_details' => $shippingDetails->map(function ($detail) {
                return [
                    'id' => $detail->id,
                    'order_line_id' => $detail->order_line_id,
                    'product_name' => $detail->orderLine->product->name ?? 'Unknown',
                    'courier_company' => $detail->courier_company,
                    'courier_tracking_number' => $detail->courier_tracking_number,
                    'delivery_notes' => $detail->delivery_notes,
                    'courier_delivery_date' => $detail->courier_delivery_date,
                    'status' => $detail->status,
                    'created_at' => $detail->created_at,
                    'updated_at' => $detail->updated_at,
                ];
            })
        ]);
    }

    // Validation Methods
    private function validateDispatchable(OrderLine $orderLine)
    {
        if ($orderLine->delivery_status !== 'confirmed') {
            throw new Exception(
                "Item '{$orderLine->product->name}' must be confirmed before dispatch. Current status: {$orderLine->delivery_status}"
            );
        }

        if (in_array($orderLine->delivery_status, ['dispatched', 'shipped', 'delivered'])) {
            throw new Exception(
                "Item '{$orderLine->product->name}' has already been dispatched/shipped/delivered."
            );
        }

        if ($orderLine->delivery_status === 'cancelled') {
            throw new Exception(
                "Item '{$orderLine->product->name}' is cancelled and cannot be dispatched."
            );
        }
    }

    private function validateShippable(OrderLine $orderLine)
    {
        if ($orderLine->delivery_status !== 'dispatched') {
            throw new Exception(
                "Item '{$orderLine->product->name}' must be dispatched before shipping. Current status: {$orderLine->delivery_status}"
            );
        }

        if ($orderLine->delivery_status === 'delivered') {
            throw new Exception(
                "Item '{$orderLine->product->name}' is already delivered."
            );
        }
    }

    private function validateDeliverable(OrderLine $orderLine)
    {
        if (!in_array($orderLine->delivery_status, ['dispatched', 'shipped', 'undelivered'])) {
            throw new Exception(
                "Item '{$orderLine->product->name}' must be dispatched or shipped before delivery. Current status: {$orderLine->delivery_status}"
            );
        }

        if ($orderLine->delivery_status === 'delivered') {
            throw new Exception(
                "Item '{$orderLine->product->name}' is already delivered."
            );
        }
    }

    // Helper Methods
    private function createShippingDetail(Order $order, OrderLine $orderLine, Request $request, string $status)
    {
        return OrderShippingDetail::create([
            'order_id' => $order->id,
            'order_line_id' => $orderLine->id,
            'courier_tracking_number' => $request->courier_tracking_id,
            'courier_company' => $request->courier_company,
            'delivery_notes' => $request->delivery_notes,
            'courier_delivery_date' => $request->courier_delivery_date,
            'status' => $status,
        ]);
    }

    private function updateShippingDetail(Order $order, OrderLine $orderLine, Request $request, string $status)
    {
        $detail = OrderShippingDetail::where('order_id', $order->id)
            ->where('order_line_id', $orderLine->id)
            ->first();

        if ($detail) {
            $detail->update([
                'courier_tracking_number' => $request->courier_tracking_number ?? $detail->courier_tracking_number,
                'courier_company' => $request->courier_company ?? $detail->courier_company,
                'delivery_notes' => $request->delivery_notes ?? $detail->delivery_notes,
                'courier_delivery_date' => $request->courier_delivery_date ?? $detail->courier_delivery_date,
                'status' => $status,
            ]);
        } else {
            $this->createShippingDetail($order, $orderLine, $request, $status);
        }
    }

    public function markUndelivered(Request $request, OrderLine $orderLine)
    {
        $validated = $request->validate(['reason' => 'nullable|string|max:1000',]);
        try {
            $result = $this->returnService->markUndelivered($orderLine, $validated['reason'] ?? null);
            return response()->json(['message' => 'Item marked as undelivered.', 'order_line' => $result['order_line'], 'order' => $result['order'],]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(),], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Something went wrong while marking the order line as undelivered.', 'error' => $e->getMessage(),], 500);
        }
    }

    protected function getRefundableAmount(Order $order): float
    {
        $alreadyRefunded = Refund::where('order_id', $order->id)
            ->whereIn('status', ['initiated', 'completed'])
            ->sum('amount');

        return max(0, (float) $order->amount_paid - (float) $alreadyRefunded);
    }

    public function adminCancel(Request $request, OrderLine $orderLine)
    {
        // ------------------------------------------------------------
        // VALIDATION
        // ------------------------------------------------------------
        $validated = $request->validate([
            'cancellation_reason' => 'nullable|string|max:1000',
            'admin_notes'         => 'nullable|string|max:2000',
            'refund_amount'       => 'nullable|numeric|min:0',
        ]);

        // ------------------------------------------------------------
        // LOAD RELATIONS
        // ------------------------------------------------------------
        $orderLine->load(['order']);
        $order = $orderLine->order;

        // ------------------------------------------------------------
        // GUARDS
        // ------------------------------------------------------------
        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found for this order line.',
            ], 404);
        }

        if ($order->deleted_at) {
            return response()->json([
                'success' => false,
                'message' => 'Order has been deleted. Cannot cancel its line.',
            ], 422);
        }

        if ($orderLine->delivery_status === 'cancelled' || $orderLine->cancelled_at) {
            return response()->json([
                'success' => false,
                'message' => 'This order line is already cancelled.',
            ], 422);
        }

        $cancellableStatuses = ['confirmed'];

        if (!in_array($orderLine->delivery_status, $cancellableStatuses)) {
            return response()->json([
                'success' => false,
                'message' => "Cannot cancel a line with delivery status '{$orderLine->delivery_status}'. Only 'confirmed' or 'dispatched' lines can be cancelled.",
            ], 422);
        }

        // ------------------------------------------------------------
        // REFUND AMOUNT VALIDATION (BEFORE TRANSACTION)
        // ------------------------------------------------------------
        $refundAmount = $request->filled('refund_amount')
            ? (float) $request->refund_amount
            : null;

        if ($refundAmount !== null) {
            $refundable = $this->getRefundableAmount($order);

            if ($refundAmount < 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Refund amount cannot be negative.',
                ], 422);
            }

            if ($refundAmount > $refundable) {
                return response()->json([
                    'success' => false,
                    'message' => "Refund amount ({$refundAmount}) cannot exceed the refundable amount ({$refundable}).",
                ], 422);
            }
        }

        // ------------------------------------------------------------
        // DELEGATE TO CHECKOUT SERVICE (same as approve)
        // ------------------------------------------------------------
        try {
            $previousLineStatus  = $orderLine->delivery_status;
            $previousOrderStatus = $order->status;

            $result = $this->checkoutService->cancelOrder(
                $order->user_id,
                $order->order_reference,
                $orderLine->id,
                $validated['cancellation_reason'] ?? 'Admin cancelled order line',
                $refundAmount,
                $validated['admin_notes'] ?? null,
                auth()->id(),
            );

            $order->refresh();
            $orderLine->refresh();

            // --------------------------------------------------------
            // MARK ADMIN NOTIFICATION AS READ (if any)
            // --------------------------------------------------------
            AdminNotification::where('reference_type', 'order_line')
                ->where('reference_id', $orderLine->id)
                ->where('type', 'order_cancellation_request')
                ->update(['read' => true]);

            return response()->json([
                'success' => true,
                'message' => $result['all_items_cancelled']
                    ? 'Order line cancelled. All lines are now cancelled, so the order is marked as cancelled.'
                    : 'Order line cancelled successfully. Order status remains unchanged.',
                'data' => [
                    'order_line_id'        => $orderLine->id,
                    'order_id'             => $orderLine->order_id,
                    'product_id'           => $orderLine->product_id,
                    'variant_id'           => $orderLine->variant_id,
                    'quantity'             => (int) $orderLine->quantity,
                    'previous_line_status' => $previousLineStatus,
                    'new_line_status'      => 'cancelled',
                    'cancelled_at'         => $orderLine->cancelled_at?->toISOString(),
                    'cancellation_reason'  => $orderLine->cancellation_reason,
                    'refund_amount'        => $refundAmount,

                    // Order-level info
                    'order_all_cancelled'   => $result['all_items_cancelled'],
                    'previous_order_status' => $previousOrderStatus,
                    'current_order_status'  => $order->status,
                    'refund_status'         => $order->refund_status,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Admin order line cancel failed', [
                'order_line_id' => $orderLine->id,
                'error'         => $e->getMessage(),
                'trace'         => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel order line.',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
