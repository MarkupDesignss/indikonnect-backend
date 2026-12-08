<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Models\Order;
use App\Services\CheckoutService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Services\InventoryReservationService;
use App\Services\PaymentGateway\AxisPgService;
use Illuminate\Support\Facades\Log;

class CheckoutController extends Controller
{
    protected CheckoutService $checkoutService;

    public function __construct(CheckoutService $checkoutService)
    {
        $this->checkoutService = $checkoutService;
    }

    /**
     * Get cart summary
     */

    // public function summary(Request $request)
    // {
    //     try {
    //         $validated = $request->validate([
    //             'address_id'     => 'nullable|exists:addresses,id,user_id,' . auth()->id(),
    //             'coupon_code'    => 'nullable|string|max:50',

    //             // Coin redemption (replaces coins)
    //             'redemption_id'  => 'nullable|exists:coin_redemptions,id,user_id,' . auth()->id(),

    //             // Buy Now
    //             'product_id'     => 'nullable|exists:products,id',
    //             'variant_id'     => 'nullable|exists:product_variants,id',
    //             'quantity'       => 'nullable|integer|min:1',
    //         ]);

    //         // Buy Now validation
    //         $hasProduct  = isset($validated['product_id']);
    //         $hasVariant  = isset($validated['variant_id']);
    //         $hasQuantity = isset($validated['quantity']);

    //         if (($hasProduct || $hasVariant) && !$hasQuantity) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Quantity is required for Buy Now.',
    //             ], 422);
    //         }

    //         if ($hasProduct && $hasVariant) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'You cannot provide both product_id and variant_id.',
    //             ], 422);
    //         }

    //         $addressId = $validated['address_id'] ?? null;
    //         $isBuyNow  = $hasProduct || $hasVariant;

    //         $summary = $this->checkoutService->calculateSummary(
    //             auth()->id(),
    //             isset($validated['address_id'])    ? (int) $validated['address_id']    : null,
    //             $validated['coupon_code']   ?? null,
    //             null,
    //             isset($validated['redemption_id']) ? (int) $validated['redemption_id'] : null,
    //             isset($validated['product_id'])    ? (int) $validated['product_id']    : null,
    //             isset($validated['variant_id'])    ? (int) $validated['variant_id']    : null,
    //             isset($validated['quantity'])      ? (int) $validated['quantity']      : null
    //         );

    //         return response()->json([
    //             'success' => true,
    //             'data' => array_merge($summary, [
    //                 'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',
    //             ]),
    //         ]);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Invalid parameters provided',
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 400);
    //     }
    // }

    // public function summary(Request $request)
    // {
    //     try {
    //         $validated = $request->validate([
    //             'address_id'     => 'nullable|exists:addresses,id,user_id,' . auth()->id(),
    //             'coupon_code'    => 'nullable|string|max:50',

    //             // Coin redemption (replaces coins)
    //             'redemption_id'  => 'nullable|exists:coin_redemptions,id,user_id,' . auth()->id(),

    //             // Buy Now
    //             'product_id'     => 'nullable|exists:products,id',
    //             'variant_id'     => 'nullable|exists:product_variants,id',
    //             'quantity'       => 'nullable|integer|min:1',
    //         ]);

    //         // Buy Now validation
    //         $hasProduct  = isset($validated['product_id']);
    //         $hasVariant  = isset($validated['variant_id']);
    //         $hasQuantity = isset($validated['quantity']);

    //         if (($hasProduct || $hasVariant) && !$hasQuantity) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Quantity is required for Buy Now.',
    //             ], 422);
    //         }

    //         if ($hasProduct && $hasVariant) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'You cannot provide both product_id and variant_id.',
    //             ], 422);
    //         }

    //         $addressId = $validated['address_id'] ?? null;
    //         $isBuyNow  = $hasProduct || $hasVariant;

    //         $summary = $this->checkoutService->calculateSummary(
    //             auth()->id(),
    //             isset($validated['address_id'])    ? (int) $validated['address_id']    : null,
    //             $validated['coupon_code']   ?? null,
    //             null,
    //             isset($validated['redemption_id']) ? (int) $validated['redemption_id'] : null,
    //             isset($validated['product_id'])    ? (int) $validated['product_id']    : null,
    //             isset($validated['variant_id'])    ? (int) $validated['variant_id']    : null,
    //             isset($validated['quantity'])      ? (int) $validated['quantity']      : null
    //         );

    //         // ── NEW: Ignite CV allocation preview (distributor only) ──
    //         $cvPreview = null;
    //         if (auth()->user()->account_type === 'distributor') {
    //             try {
    //                 $cvPreview = $this->checkoutService->previewIgniteCvAllocation(
    //                     auth()->id(),
    //                     isset($validated['product_id']) ? (int) $validated['product_id'] : null,
    //                     isset($validated['variant_id']) ? (int) $validated['variant_id'] : null,
    //                     isset($validated['quantity'])   ? (int) $validated['quantity']   : null
    //                 );
    //             } catch (\Throwable $e) {
    //                 // Preview failure should never break checkout summary
    //                 \Log::warning('Ignite CV preview failed in summary', [
    //                     'user_id' => auth()->id(),
    //                     'error'   => $e->getMessage(),
    //                 ]);
    //                 $cvPreview = null;
    //             }
    //         }
    //         // ── END NEW ──

    //         return response()->json([
    //             'success' => true,
    //             'data' => array_merge($summary, [
    //                 'checkout_type'      => $isBuyNow ? 'buy_now' : 'cart',
    //                 'ignite_cv_preview'  => $cvPreview,   // ← new key
    //             ]),
    //         ]);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Invalid parameters provided',
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 400);
    //     }
    // }

    public function summary(Request $request)
    {
        try {
            $validated = $request->validate([
                'address_id'     => 'nullable|exists:addresses,id,user_id,' . auth()->id(),
                'coupon_code'    => 'nullable|string|max:50',
                'redemption_id'  => 'nullable|exists:coin_redemptions,id,user_id,' . auth()->id(),
                'product_id'     => 'nullable|exists:products,id',
                'variant_id'     => 'nullable|exists:product_variants,id',
                'quantity'       => 'nullable|integer|min:1',
            ]);

            $hasProduct  = isset($validated['product_id']);
            $hasVariant  = isset($validated['variant_id']);
            $hasQuantity = isset($validated['quantity']);

            if (($hasProduct || $hasVariant) && !$hasQuantity) {
                return response()->json([
                    'success' => false,
                    'message' => 'Quantity is required for Buy Now.',
                ], 422);
            }

            if ($hasProduct && $hasVariant) {
                return response()->json([
                    'success' => false,
                    'message' => 'You cannot provide both product_id and variant_id.',
                ], 422);
            }

            $isBuyNow = $hasProduct || $hasVariant;

            $summary = $this->checkoutService->calculateSummary(
                auth()->id(),
                isset($validated['address_id'])    ? (int) $validated['address_id']    : null,
                $validated['coupon_code']   ?? null,
                null,
                isset($validated['redemption_id']) ? (int) $validated['redemption_id'] : null,
                isset($validated['product_id'])    ? (int) $validated['product_id']    : null,
                isset($validated['variant_id'])    ? (int) $validated['variant_id']    : null,
                isset($validated['quantity'])      ? (int) $validated['quantity']      : null
            );

            // ── Ignite CV preview (distributor only) ──
            $cvPreview = null;
            if (auth()->user()->account_type === 'distributor') {
                try {
                    $cvPreview = $this->checkoutService->previewIgniteCvAllocation(
                        auth()->id(),
                        isset($validated['product_id']) ? (int) $validated['product_id'] : null,
                        isset($validated['variant_id']) ? (int) $validated['variant_id'] : null,
                        isset($validated['quantity'])   ? (int) $validated['quantity']   : null
                    );
                } catch (\Throwable $e) {
                    \Log::warning('Ignite CV preview failed in summary', [
                        'user_id' => auth()->id(),
                        'error'   => $e->getMessage(),
                    ]);
                    $cvPreview = null;
                }
            }

            return response()->json([
                'success' => true,
                'data' => array_merge($summary, [
                    'checkout_type'     => $isBuyNow ? 'buy_now' : 'cart',
                    'ignite_cv_preview' => $cvPreview,
                ]),
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid parameters provided',
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Apply coupon to cart
     */
    public function applyCoupon(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'address_id' => 'required|exists:addresses,id,user_id,' . auth()->id(),
            'coupon_code' => 'required|string|max:50',
            'coins' => 'nullable|integer|min:0',
        ]);

        try {
            $summary = $this->checkoutService->applyCoupon(
                auth()->id(),
                $validated['address_id'],
                $validated['coupon_code'],
                $validated['coins'] ?? null
            );

            return response()->json([
                'success' => true,
                'message' => 'Coupon applied successfully',
                'data' => $summary,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Apply shipping method
     */
    public function applyShipping(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'address_id' => 'required|exists:addresses,id,user_id,' . auth()->id(),
            'shipping_method_id' => 'required|exists:shipping_methods,id',
            'coupon_code' => 'nullable|string|max:50',
            'coins' => 'nullable|integer|min:0',
        ]);

        try {
            $summary = $this->checkoutService->applyShipping(
                auth()->id(),
                $validated['address_id'],
                $validated['shipping_method_id'],
                $validated['coupon_code'] ?? null,
                $validated['coins'] ?? null
            );

            return response()->json([
                'success' => true,
                'message' => 'Shipping method applied successfully',
                'data' => $summary,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Remove coupon
     */
    public function removeCoupon(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'address_id' => 'required|exists:addresses,id,user_id,' . auth()->id(),
            'shipping_method_id' => 'nullable|exists:shipping_methods,id',
            'coins' => 'nullable|integer|min:0',
        ]);

        try {
            $summary = $this->checkoutService->calculateSummary(
                auth()->id(),
                $validated['address_id'],
                null, // Remove coupon
                $validated['shipping_method_id'] ?? null,
                $validated['coins'] ?? null
            );

            return response()->json([
                'success' => true,
                'message' => 'Coupon removed successfully',
                'data' => $summary,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * FR-CO-004: Apply coin redemption (distributor only)
     */

    public function applyCoins(Request $request): JsonResponse
    {
        if (!auth()->user()->isDistributor() || empty(auth()->user()->distributor_id)) {
            return response()->json(['success' => false, 'message' => 'Only distributors can redeem coins.'], 403);
        }

        $validated = $request->validate([
            'coins' => 'required|integer|min:1',
            'point_type' => 'required|in:yellow_bal,blue_bal',
        ]);

        try {
            $result = $this->checkoutService->applyCoins(auth()->id(), (int) $validated['coins'], $validated['point_type']);
            return response()->json(['success' => true, 'data' => $result]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
    }

    /**
     * FR-CO-005: Place order and initiate Razorpay payment
     */
    // public function placeOrder(Request $request): JsonResponse
    // {
    //     $validated = $request->validate([
    //         'address_id' => 'required|exists:addresses,id,user_id,' . auth()->id(),
    //         'grand_total' => 'required|numeric|min:0',
    //         'payment_gateway' => 'required|in:razorpay,hdfc_sg,hdfc_ie,axispg',

    //         'redemption_id' => 'nullable|exists:coin_redemptions,id,user_id,' . auth()->id(),
    //         'checkout_type' => 'nullable|in:cart,buy_now',

    //         'summary_data' => 'required|array',
    //         'summary_data.items' => 'required_if:checkout_type,buy_now|array|min:1',
    //         'summary_data.items.*.product_id' => 'required_if:checkout_type,buy_now|integer|exists:products,id',
    //         'summary_data.items.*.quantity' => 'required_if:checkout_type,buy_now|integer|min:1',
    //         'summary_data.items.*.variant_id' => 'nullable|integer|exists:product_variants,id',

    //         'summary_data.subtotal' => 'sometimes|numeric|min:0',
    //         'summary_data.total_tax' => 'sometimes|numeric|min:0',
    //         'summary_data.coupon_code' => 'nullable|string|max:50',
    //         'summary_data.coupon_discount' => 'nullable|numeric|min:0',
    //         'summary_data.shipping_charge' => 'nullable|numeric|min:0',
    //         'summary_data.shipping_method_id' => 'nullable|exists:shipping_methods,id',
    //         'summary_data.coin_redeemed' => 'nullable|numeric|min:0',
    //         'summary_data.amount_redeemed' => 'nullable|numeric|min:0',
    //         'summary_data.net_subtotal' => 'nullable|numeric|min:0',

    //         'summary_data.tax_breakdown' => 'sometimes|array',
    //         'summary_data.tax_breakdown.*.product_name' => 'required_with:summary_data.tax_breakdown|string|max:255',
    //         'summary_data.tax_breakdown.*.tax_category' => 'required_with:summary_data.tax_breakdown|string|max:100',
    //         'summary_data.tax_breakdown.*.rate' => 'required_with:summary_data.tax_breakdown|min:0',
    //     ]);

    //     try {
    //         $result = $this->checkoutService->placeOrder(
    //             Auth::user()->id,
    //             $validated
    //         );

    //         return response()->json([
    //             'success' => true,
    //             'data' => array_merge($result, [
    //                 'reservation_expires_at'  => $result['reservation_expires_at'] ?? null,
    //                 'reservation_ttl_seconds' => 300,
    //             ]),
    //         ]);
    //     } catch (\ValidationException $e) {
    //         throw $e;
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 400);
    //     }
    // }

    public function placeOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'address_id' => 'required|exists:addresses,id,user_id,' . Auth::id(),
            'grand_total' => 'required|numeric|min:0',
            'payment_gateway' => 'required|in:razorpay,hdfc_sg,hdfc_ie,axispg',

            'redemption_id' => 'nullable|exists:coin_redemptions,id,user_id,' . Auth::id(),
            'checkout_type' => 'nullable|in:cart,buy_now',

            'summary_data' => 'required|array',
            'summary_data.items' => 'required_if:checkout_type,buy_now|array|min:1',
            'summary_data.items.*.product_id' => 'required_if:checkout_type,buy_now|integer|exists:products,id',
            'summary_data.items.*.quantity' => 'required_if:checkout_type,buy_now|integer|min:1',
            'summary_data.items.*.variant_id' => 'nullable|integer|exists:product_variants,id',

            'summary_data.subtotal' => 'sometimes|numeric|min:0',
            'summary_data.total_tax' => 'sometimes|numeric|min:0',
            'summary_data.coupon_code' => 'nullable|string|max:50',
            'summary_data.coupon_discount' => 'nullable|numeric|min:0',
            'summary_data.shipping_charge' => 'nullable|numeric|min:0',
            'summary_data.shipping_method_id' => 'nullable|exists:shipping_methods,id',
            'summary_data.coin_redeemed' => 'nullable|numeric|min:0',
            'summary_data.amount_redeemed' => 'nullable|numeric|min:0',
            'summary_data.net_subtotal' => 'nullable|numeric|min:0',

            'summary_data.tax_breakdown' => 'sometimes|array',
            'summary_data.tax_breakdown.*.product_name' => 'required_with:summary_data.tax_breakdown|string|max:255',
            'summary_data.tax_breakdown.*.tax_category' => 'required_with:summary_data.tax_breakdown|string|max:100',
            'summary_data.tax_breakdown.*.rate' => 'required_with:summary_data.tax_breakdown|min:0',
        ]);

        try {
            $key = $request->header('Idempotency-Key');
            if ($validated['payment_gateway'] === 'axispg' && $key !== null) {
                if (!preg_match('/^[A-Za-z0-9_-]{16,100}$/D', $key)) {
                    return response()->json(['success' => false, 'message' => 'Invalid Idempotency-Key.'], 422);
                }
                $result = DB::transaction(function () use ($key, $validated) {
                    \App\Models\User::whereKey(Auth::id())->lockForUpdate()->firstOrFail();
                    $hash = hash('sha256', json_encode($validated, JSON_THROW_ON_ERROR));
                    $previous = DB::table('axispg_payment_checks')->where('user_id', Auth::id())->where('request_key', $key)->first();
                    if ($previous) {
                        if (!hash_equals($previous->request_hash, $hash)) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['idempotency_key' => 'This key was already used with different checkout details.']);
                        }
                        $existing = Order::whereKey($previous->order_id)->firstOrFail();
                        return ['axispg_existing_checkout' => true, 'order_reference' => $existing->order_reference, 'order_id' => $existing->id];
                    }
                    $result = $this->checkoutService->placeOrder(Auth::id(), $validated);
                    DB::table('axispg_payment_checks')->where('order_id', $result['order_id'])->update([
                        'request_key' => $key, 'request_hash' => $hash, 'updated_at' => now(),
                    ]);
                    return $result;
                });
                if (!empty($result['axispg_existing_checkout'])) {
                    return response()->json(['success' => false, 'message' => 'Existing Axis checkout. Verify its payment before continuing.', 'data' => $result], 409);
                }
            } else if ($validated['payment_gateway'] === 'razorpay' && $key !== null) {
                if (!preg_match('/^[A-Za-z0-9_-]{16,100}$/D', $key)) {
                    return response()->json(['success' => false, 'message' => 'Invalid Idempotency-Key.'], 422);
                }
                $result = DB::transaction(function () use ($key, $validated) {
                    // Serialize duplicate checkout requests for the same authenticated user.
                    \App\Models\User::whereKey(Auth::id())->lockForUpdate()->firstOrFail();
                    $hash = hash('sha256', json_encode($validated, JSON_THROW_ON_ERROR));
                    $previous = DB::table('razorpay_checkout_requests')->where('user_id', Auth::id())->where('request_key', $key)->first();
                    if ($previous) {
                        if (!hash_equals($previous->request_hash, $hash)) {
                            throw \Illuminate\Validation\ValidationException::withMessages(['idempotency_key' => 'This key was already used with different checkout details.']);
                        }
                        return json_decode($previous->response_json, true, 512, JSON_THROW_ON_ERROR);
                    }
                    $result = $this->checkoutService->placeOrder(Auth::id(), $validated);
                    DB::table('razorpay_checkout_requests')->insert([
                        'user_id' => Auth::id(), 'request_key' => $key, 'request_hash' => $hash,
                        'order_id' => $result['order_id'], 'response_json' => json_encode($result, JSON_THROW_ON_ERROR),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    return $result;
                });
                // A replay must not tell the frontend to reopen an already-paid checkout.
                $existing = Order::findOrFail($result['order_id']);
                if ($existing->confirmed_at || (float) $existing->amount_paid > 0 || $existing->status !== 'pending') {
                    return response()->json(['success' => false, 'message' => 'This checkout already exists. Check payment status before continuing.', 'data' => ['order_reference' => $existing->order_reference]], 409);
                }
            } else {
                $result = $this->checkoutService->placeOrder(Auth::id(), $validated);
            }

            return response()->json([
                'success' => true,
                'data' => array_merge($result, [
                    'reservation_expires_at'  => $result['reservation_expires_at'] ?? null,
                    'reservation_ttl_seconds' => ($validated['payment_gateway'] ?? null) === 'razorpay'
                        ? (int) config('services.razorpay.reservation_minutes', 15) * 60
                        : (($validated['payment_gateway'] ?? null) === 'axispg'
                            ? (int) config('services.axispg.reservation_minutes', 15) * 60 : 300),
                ]),
            ]);
        } catch (\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }


    public function repayOrder(Request $request, string $orderReference): JsonResponse
    {
        // ----------------------------------------------------------
        // 0. Validate request
        // ----------------------------------------------------------
        $validated = $request->validate([
            'payment_gateway' => 'required|in:razorpay,hdfc_sg,hdfc_ie,axispg',
        ]);

        $gateway = $validated['payment_gateway'];

        $order = Order::where('order_reference', $orderReference)
            ->where('user_id', auth()->id())
            ->with(['lines.product', 'user', 'deliveryAddress'])
            ->firstOrFail();

        // Do not switch between gateways while an earlier payment can still settle.
        if ($order->payment_gateway === 'razorpay' || $gateway === 'razorpay') {
            if ($order->payment_gateway !== 'razorpay' || $gateway !== 'razorpay') {
                return response()->json(['success' => false, 'message' => 'Gateway switching requires payment reconciliation.'], 409);
            }
            try {
                $result = app(\App\Services\PaymentGateway\RazorpayPaymentLifecycle::class)->retry($order);
                return response()->json($result, $result['success'] ? 200 : 409);
            } catch (\Throwable $e) {
                Log::warning('Razorpay retry unavailable', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                return response()->json(['success' => false, 'message' => 'Payment verification is currently unavailable. Do not pay again until verified.'], 503);
            }
        }

        // Axis uses a unique merchantTxnId per order. Never reissue it or switch
        // gateways while the previous transaction may settle.
        if ($order->payment_gateway === 'axispg' || $gateway === 'axispg') {
            if ($order->payment_gateway !== 'axispg' || $gateway !== 'axispg') {
                return response()->json(['success' => false, 'message' => 'Gateway switching requires payment verification.'], 409);
            }
            try {
                $result = app(\App\Services\PaymentGateway\AxisPgPaymentLifecycle::class)->sync($order);
                return response()->json(['success' => false, 'message' => 'Existing payment checked. Do not pay again until its final status is verified.', 'data' => $result], 409);
            } catch (\Throwable $e) {
                Log::warning('AxisPG retry verification unavailable', ['order_id' => $order->id]);
                return response()->json(['success' => false, 'message' => 'Payment verification unavailable. Do not pay again.'], 503);
            }
        }

        // ----------------------------------------------------------
        // 1. Basic guards  
        // ----------------------------------------------------------
        if ((float) $order->amount_paid > 0 || $order->status === 'confirmed') {
            return response()->json([
                'success' => false,
                'message' => 'Order is already paid.',
            ], 422);
        }

        if (!in_array($order->status, ['pending', 'failed', 'payment_failed'], true)) {
            return response()->json([
                'success' => false,
                'message' => "Order cannot be repaid in status: {$order->status}",
            ], 422);
        }

        // ----------------------------------------------------------
        // 2. 30-min window check (created_at + 30 min)
        // ----------------------------------------------------------
        $deadline = $order->created_at?->copy()->addMinutes(30);

        if (!$deadline || now()->greaterThanOrEqualTo($deadline)) {
            if ($order->status === 'pending') {
                DB::transaction(function () use ($order) {
                    $order->update(['status' => 'cancelled']);
                    $order->lines()->update(['delivery_status' => 'cancelled']);
                });
            }

            return response()->json([
                'success' => false,
                'message' => 'Repayment window has expired. Please place a new order.',
            ], 410);
        }

        /** @var InventoryReservationService $reservationService */
        $reservationService = app(InventoryReservationService::class);

        try {
            // ------------------------------------------------------
            // 3. PRE-CHECK: verify stock availability for ALL lines
            //    (before creating gateway session)
            // ------------------------------------------------------
            $stockFailures = [];

            foreach ($order->lines as $line) {
                // If this line still has a held reservation, stock is already
                // reserved → available check should pass automatically.
                $hasHeld = \App\Models\InventoryReservation::where('order_id', $order->id)
                    ->where('product_id', $line->product_id)
                    ->where('status', 'held')
                    ->where('expires_at', '>', now())
                    ->exists();

                if ($hasHeld) {
                    continue; // already reserved
                }

                if (!$reservationService->hasAvailability($line->product_id, $line->quantity)) {
                    $stockFailures[] = [
                        'product_id'   => $line->product_id,
                        'product_name' => $line->product?->name,
                        'quantity'     => $line->quantity,
                    ];
                }
            }

            if (!empty($stockFailures)) {
                return response()->json([
                    'success'        => false,
                    'message'        => 'Insufficient stock for some items. Please place a new order.',
                    'stock_failures' => $stockFailures,
                ], 409);
            }

            // ------------------------------------------------------
            // 4. RE-RESERVE stock atomically (inside a transaction)
            //    Only reserve lines that don't already have a valid held reservation.
            // ------------------------------------------------------
            DB::transaction(function () use ($order, $reservationService) {
                // Release any stale held reservations (expired but not yet cron-released)
                $staleHeld = \App\Models\InventoryReservation::where('order_id', $order->id)
                    ->where('status', 'held')
                    ->lockForUpdate()
                    ->get();

                foreach ($staleHeld as $res) {
                    if ($res->expires_at && $res->expires_at->isPast()) {
                        $reservationService->release($res);
                    }
                }

                // Determine which lines still need reservation
                $alreadyHeldProductIds = \App\Models\InventoryReservation::where('order_id', $order->id)
                    ->where('status', 'held')
                    ->where('expires_at', '>', now())
                    ->pluck('product_id')
                    ->toArray();

                $reservationItems = [];
                foreach ($order->lines as $line) {
                    if (in_array($line->product_id, $alreadyHeldProductIds, true)) {
                        continue; // still reserved
                    }

                    $reservationItems[] = [
                        'product_id'        => $line->product_id,
                        'variant_id'        => $line->variant_id,
                        'quantity'          => $line->quantity,
                        'item_reference_id' => $line->item_reference_id,
                    ];
                }

                if (!empty($reservationItems)) {
                    $reservation = $reservationService->reserve($order->id, $reservationItems, 1);

                    $order->update([
                        'reservation_token'      => $reservation['token'],
                        'reservation_expires_at' => $reservation['expires_at'],
                    ]);
                } else {
                    // Extend expiry of existing held reservations by 5 min
                    $newExpiry = now()->addMinutes(5);

                    \App\Models\InventoryReservation::where('order_id', $order->id)
                        ->where('status', 'held')
                        ->where('expires_at', '>', now())
                        ->update(['expires_at' => $newExpiry]);

                    $order->update(['reservation_expires_at' => $newExpiry]);
                }
            });

            // ------------------------------------------------------
            // 5. Re-create gateway session (same shape as placeOrder)
            // ------------------------------------------------------
            $gatewayPayload = [];

            if ($gateway === 'razorpay') {
                $razorpayService = app(\App\Services\PaymentGateway\RazorpayService::class);
                $razorpayOrder   = $razorpayService->createOrder($order);
                $gatewayPayload  = [
                    'razorpay_order_id' => $razorpayOrder['id'],
                    'razorpay_key'      => config('services.razorpay.key_id'),
                ];
            } elseif (in_array($gateway, ['hdfc_sg', 'hdfc_ie'], true)) {
                $configKey = $gateway === 'hdfc_sg' ? 'sg' : 'ie';
                $config    = config("services.hdfc.{$configKey}");

                if (!$config || empty($config['api_key'])) {
                    throw new \Exception("HDFC merchant [{$gateway}] is not configured.");
                }

                $hdfcService = new \App\Services\PaymentGateway\HdfcService($config, $gateway);
                $hdfcOrder   = $hdfcService->createOrder($order);

                $gatewayPayload = [
                    'hdfc_order_id'     => $hdfcOrder['id'],
                    'hdfc_payment_link' => $hdfcOrder['payment_link'],
                    'hdfc_sdk_payload'  => $hdfcOrder['sdk_payload'],
                    'hdfc_merchant_id'  => $config['merchant_id'],
                    'hdfc_gateway_key'  => $gateway,
                ];
            }

            // ------------------------------------------------------
            // 6. Re-open order + lines AND update gateway
            // ------------------------------------------------------
            DB::transaction(function () use ($order, $gateway) {
                $order->update([
                    'status'          => 'pending',
                    'payment_gateway' => $gateway,
                ]);
                $order->lines()->update(['delivery_status' => 'pending']);
            });

            // ------------------------------------------------------
            // 7. Same response shape as placeOrder()
            // ------------------------------------------------------
            return response()->json([
                'success' => true,
                'message' => 'Repayment session created.',
                'data'    => array_merge([
                    'order_id'               => $order->id,
                    'order_reference'        => $order->order_reference,
                    'total_items'            => $order->lines()->count(),
                    'total_amount'           => (float) $order->total_payable,
                    'status'                 => 'pending',
                    'checkout_type'          => $order->checkout_type ?? 'cart',
                    'gateway'                => $gateway,
                    'payment_expires_at'     => $deadline->toDateTimeString(),
                    'reservation_expires_at' => $order->reservation_expires_at?->toIso8601String(),
                    'tax_split'              => [
                        'delivery_state' => strtolower(optional($order->deliveryAddress)->state ?? ''),
                        'supplier_state' => strtolower(config('app.supplier_state', 'Maharashtra')),
                        'total_cgst'     => (float) $order->total_cgst,
                        'total_sgst'     => (float) $order->total_sgst,
                        'total_igst'     => (float) $order->total_igst,
                    ],
                ], $gatewayPayload),
            ]);
        } catch (\Exception $e) {
            Log::error('repayOrder failed', [
                'order_reference' => $orderReference,
                'gateway'         => $gateway,
                'error'           => $e->getMessage(),
                'trace'           => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    // public function updateCvAllocation(Request $request): JsonResponse
    // {
    //     $user = $request->user();

    //     if (
    //         !$user ||
    //         $user->account_type !== 'distributor' ||
    //         empty($user->distributor_id)
    //     ) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Not a distributor.',
    //         ], 403);
    //     }

    //     $validated = $request->validate([
    //         'allocations' => 'required|array|min:1',
    //         'allocations.*' => 'required|array',

    //         'allocations.*.ba_id' => 'nullable|string|max:100',
    //         'allocations.*.extra_tc' => 'nullable|integer|min:0',
    //         'allocations.*.cv' => 'required|numeric|min:1',

    //         'extra_tcs' => 'present|array',
    //         'extra_tcs.*' => 'required|array',

    //         'extra_tcs.*.placement_member_id' =>
    //         'nullable|integer|min:1',

    //         'extra_tcs.*.placement_ba_id' =>
    //         'nullable|string|max:100',

    //         'extra_tcs.*.side' =>
    //         'required|integer|in:1,2',
    //     ]);

    //     $allocation = $this->checkoutService
    //         ->normalizeIgniteAllocation(
    //             $validated['allocations'],
    //             $validated['extra_tcs']
    //         );

    //     \Illuminate\Support\Facades\Cache::put(
    //         "ignite_manual_alloc:{$user->id}",
    //         $allocation,
    //         now()->addMinutes(30)
    //     );

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'Allocation updated.',
    //         'data' => $allocation,
    //     ]);
    // }


    public function updateCvAllocation(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user || $user->account_type !== 'distributor' || empty($user->distributor_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Not a distributor.',
            ], 403);
        }

        $validated = $request->validate([
            'allocations' => 'required|array|min:1|max:3',
            'allocations.*' => 'required|array',
            'allocations.*.ba_id' => 'required|string|max:100',
            'allocations.*.cv' => 'required|integer|min:0',
            'allocations.*.extra_tc' => 'prohibited',
            // Empty array remains accepted for existing frontend clients.
            'extra_tcs' => 'sometimes|array|max:0',
        ]);

        $allocation = $this->checkoutService->normalizeIgniteAllocation(
            $validated['allocations'],
            $validated['extra_tcs'] ?? [],
            (string) $user->distributor_id
        );

        if (empty($allocation['allocations'])) {
            throw ValidationException::withMessages([
                'allocations' => ['At least one positive CV allocation is required.'],
            ]);
        }

        \Illuminate\Support\Facades\Cache::put(
            "ignite_manual_alloc:{$user->id}",
            $allocation,
            now()->addMinutes(30)
        );

        return response()->json([
            'success' => true,
            'message' => 'Allocation updated.',
            'data' => $allocation,
        ]);
    }
}
