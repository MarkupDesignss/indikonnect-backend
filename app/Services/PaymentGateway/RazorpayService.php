<?php

namespace App\Services\PaymentGateway;

use Razorpay\Api\Api;
use Illuminate\Support\Facades\Log;

class RazorpayService
{
    protected Api $api;

    public function __construct()
    {
        $this->api = new Api(
            config('services.razorpay.key_id'),
            config('services.razorpay.key_secret')
        );
    }

    /**
     * Create a Razorpay order
     */
    public function createOrder($order): array
    {
        try {
            $razorpayOrder = $this->api->order->create([
                'receipt' => $order->order_reference,
                'amount' => (int) round($order->total_payable * 100),
                'currency' => 'INR',
                'payment_capture' => 1,
                'notes' => [
                    'order_reference' => $order->order_reference,
                    'user_id' => $order->user_id,
                ],
            ]);

            return [
                'id' => $razorpayOrder['id'],
                'receipt' => $razorpayOrder['receipt'],
                'amount' => $razorpayOrder['amount'],
                'currency' => $razorpayOrder['currency'],
                'status' => $razorpayOrder['status'],
            ];
        } catch (\Exception $e) {
            Log::error('Razorpay order creation failed: ' . $e->getMessage());
            throw new \Exception('Payment gateway error: ' . $e->getMessage());
        }
    }

    /**
     * Process a refund for a payment
     */
    // public function refundPayment(string $paymentId, float $amount): array
    // {
    //     try {
    //         // Fetch the payment
    //         $payment = $this->api->payment->fetch($paymentId);

    //         // Create refund
    //         $refund = $payment->refund([
    //             'amount' => (int)($amount * 100),
    //             'speed' => 'normal',
    //             'notes' => [
    //                 'refund_reason' => 'Product return - items received',
    //                 'processed_at' => now()->toDateTimeString(),
    //             ]
    //         ]);

    //         Log::info('Razorpay refund processed successfully', [
    //             'payment_id' => $paymentId,
    //             'refund_id' => $refund->id,
    //             'amount' => $amount,
    //         ]);

    //         return [
    //             'success' => true,
    //             'refund_id' => $refund->id,
    //         'payment_id' => $paymentId,
    //             'amount' => $amount,
    //             'status' => $refund->status,
    //             'created_at' => $refund->created_at,
    //         ];
    //     } catch (\Exception $e) {
    //         Log::error('Razorpay refund failed', [
    //             'payment_id' => $paymentId,
    //             'amount' => $amount,
    //             'error' => $e->getMessage(),
    //         ]);
    //         throw new \Exception('Refund processing failed: ' . $e->getMessage());
    //     }
    // }
    public function processPartialRefund(string $paymentId, float $amount): array
    {
        try {
            // Validate amount
            if ($amount <= 0) {
                throw new \Exception('Refund amount must be greater than zero.');
            }

            // Amount in paise (Razorpay expects amount in paise)
            $amountInPaise = (int) round($amount * 100);

            Log::info('Processing Razorpay partial refund', [
                'payment_id' => $paymentId,
                'amount' => $amount,
                'amount_in_paise' => $amountInPaise,
            ]);

            // Fetch the payment
            $payment = $this->api->payment->fetch($paymentId);

            // Verify payment exists and is captured
            if ($payment->status !== 'captured') {
                throw new \Exception(
                    "Payment is not captured. Current status: {$payment->status}"
                );
            }

            // Payment amount in rupees
            $paymentAmount = (float) ($payment->amount / 100);

            // Verify current refund doesn't exceed payment amount
            if ($amount > $paymentAmount) {
                throw new \Exception(
                    "Refund amount ({$amount}) exceeds payment amount ({$paymentAmount})."
                );
            }

            // Get total amount already refunded
            $totalRefunded = $this->getTotalRefundedAmount($paymentId);

            // Calculate total refunds after current refund
            $totalRefundedWithCurrent = $totalRefunded + $amount;

            // Verify total refunds don't exceed payment amount
            if ($totalRefundedWithCurrent > $paymentAmount) {
                throw new \Exception(
                    "Total refunds ({$totalRefundedWithCurrent}) would exceed payment amount ({$paymentAmount})."
                );
            }

            // Remaining balance after this refund
            $remainingBalance = $paymentAmount - $totalRefundedWithCurrent;

            // Create partial refund
            $refund = $payment->refund([
                'amount' => $amountInPaise,
                'speed' => 'normal',
                'notes' => [
                    'refund_reason' => 'Partial refund - item cancelled',
                    'processed_at' => now()->toDateTimeString(),
                    'refund_type' => 'partial_refund',
                    'partial_amount' => $amount,
                    'total_payment_amount' => $paymentAmount,
                    'remaining_balance' => $remainingBalance,
                ],
            ]);

            Log::info('Razorpay partial refund processed successfully', [
                'payment_id' => $paymentId,
                'refund_id' => $refund->id,
                'amount' => $amount,
                'amount_in_paise' => $amountInPaise,
                'status' => $refund->status,
                'refund_type' => 'partial_refund',
                'total_refunded_so_far' => $totalRefundedWithCurrent,
                'remaining_balance' => $remainingBalance,
                'created_at' => $refund->created_at,
            ]);

            return [
                'success' => true,
                'refund_id' => $refund->id,
                'payment_id' => $paymentId,
                'amount' => $amount,
                'amount_in_paise' => $amountInPaise,
                'status' => $refund->status,
                'refund_type' => 'partial_refund',
                'total_refunded_so_far' => $totalRefundedWithCurrent,
                'remaining_balance' => $remainingBalance,
                'created_at' => $refund->created_at,
            ];
        } catch (\Razorpay\Api\Errors\Error $e) {

            // Razorpay specific errors
            Log::error('Razorpay API error during partial refund', [
                'payment_id' => $paymentId,
                'amount' => $amount,
                'error_code' => $e->getCode(),
                'error_message' => $e->getMessage(),
            ]);

            throw new \Exception(
                'Razorpay partial refund failed: ' . $e->getMessage()
            );
        } catch (\Exception $e) {

            // General errors
            Log::error('Unexpected error during Razorpay partial refund', [
                'payment_id' => $paymentId,
                'amount' => $amount,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw new \Exception(
                'Partial refund processing failed: ' . $e->getMessage()
            );
        }
    }


    // Helper method to get total refunded amount for a payment
    protected function getTotalRefundedAmount(string $paymentId): float
    {
        try {
            $payment = $this->api->payment->fetch($paymentId);
            $totalRefunded = 0;

            if ($payment->refunds) {
                foreach ($payment->refunds as $refund) {
                    $totalRefunded += (float) ($refund->amount / 100);
                }
            }

            return $totalRefunded;
        } catch (\Exception $e) {
            Log::error('Failed to get total refunded amount', [
                'payment_id' => $paymentId,
                'error' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    public function refundPayment(string $paymentId, float $amount): array
    {
        try {
            // Validate amount
            if ($amount <= 0) {
                throw new \Exception('Refund amount must be greater than zero.');
            }

            // Amount in paise (Razorpay expects amount in paise)
            $amountInPaise = (int) round($amount * 100);

            Log::info('Processing Razorpay refund', [
                'payment_id' => $paymentId,
                'amount' => $amount,
                'amount_in_paise' => $amountInPaise,
            ]);

            // Fetch the payment
            $payment = $this->api->payment->fetch($paymentId);

            // Verify payment exists and is captured
            if ($payment->status !== 'captured') {
                throw new \Exception(
                    "Payment is not captured. Current status: {$payment->status}"
                );
            }

            // Verify refund amount doesn't exceed payment amount
            $paymentAmount = (float) ($payment->amount / 100);
            if ($amount > $paymentAmount) {
                throw new \Exception(
                    "Refund amount ({$amount}) exceeds payment amount ({$paymentAmount})"
                );
            }

            // Create refund
            $refund = $payment->refund([
                'amount' => $amountInPaise,
                'speed' => 'normal',
                'notes' => [
                    'refund_reason' => 'Product return - items received',
                    'processed_at' => now()->toDateTimeString(),
                    'refund_type' => 'partial_return',
                ]
            ]);

            Log::info('Razorpay refund processed successfully', [
                'payment_id' => $paymentId,
                'refund_id' => $refund->id,
                'amount' => $amount,
                'amount_in_paise' => $amountInPaise,
                'status' => $refund->status,
                'created_at' => $refund->created_at,
            ]);

            return [
                'success' => true,
                'refund_id' => $refund->id,
                'payment_id' => $paymentId,
                'amount' => $amount,
                'amount_in_paise' => $amountInPaise,
                'status' => $refund->status,
                'created_at' => $refund->created_at,
            ];
        } catch (\Razorpay\Api\Errors\Error $e) {
            // Razorpay specific errors
            Log::error('Razorpay API error during refund', [
                'payment_id' => $paymentId,
                'amount' => $amount,
                'error_code' => $e->getCode(),
                'error_message' => $e->getMessage(),
            ]);

            throw new \Exception('Razorpay refund failed: ' . $e->getMessage());
        } catch (\Exception $e) {
            // General errors
            Log::error('Unexpected error during Razorpay refund', [
                'payment_id' => $paymentId,
                'amount' => $amount,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw new \Exception('Refund processing failed: ' . $e->getMessage());
        }
    }

    public function calculateRefundAmount(): float
    {
        $total = 0.00;

        // Get items from the return
        $items = $this->items ?? [];

        foreach ($items as $item) {
            // Handle both array and object access
            $lineTotal = is_array($item)
                ? ($item['line_total'] ?? 0)
                : ($item->line_total ?? 0);

            $total += (float) $lineTotal;
        }

        // Add shipping if applicable
        $total += (float) ($this->refund_shipping ?? 0);

        return round($total, 2);
    }

    /**
     * Get all line totals from items.
     */
    public function getLineTotals(): array
    {
        $totals = [];
        $items = $this->items ?? [];

        foreach ($items as $item) {
            $orderLineId = is_array($item)
                ? ($item['order_line_id'] ?? null)
                : ($item->order_line_id ?? null);

            $lineTotal = is_array($item)
                ? ($item['line_total'] ?? 0)
                : ($item->line_total ?? 0);

            $productName = is_array($item)
                ? ($item['product_name'] ?? 'Unknown')
                : ($item->product_name ?? 'Unknown');

            $totals[] = [
                'order_line_id' => $orderLineId,
                'product_name' => $productName,
                'line_total' => (float) $lineTotal,
            ];
        }

        return $totals;
    }

    /**
     * Check refund status
     */
    public function checkRefundStatus(string $refundId): array
    {
        try {
            $refund = $this->api->refund->fetch($refundId);

            return [
                'id' => $refund->id,
                'payment_id' => $refund->payment_id,
                'amount' => $refund->amount / 100,
                'status' => $refund->status,
                'created_at' => $refund->created_at,
            ];
        } catch (\Exception $e) {
            Log::error('Failed to fetch refund status', [
                'refund_id' => $refundId,
                'error' => $e->getMessage(),
            ]);
            throw new \Exception('Failed to fetch refund status: ' . $e->getMessage());
        }
    }

    /**
     * Verify webhook signature
     */
    public function verifyWebhook(string $rawBody, ?string $signature): bool
    {
        $secret = (string) config('services.razorpay.webhook_secret');
        return $secret !== '' && $signature !== null && $rawBody !== ''
            && hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
    }

    public function verifyCheckoutSignature(string $orderId, string $paymentId, string $signature): bool
    {
        $secret = (string) config('services.razorpay.key_secret');
        return $secret !== '' && hash_equals(hash_hmac('sha256', $orderId . '|' . $paymentId, $secret), $signature);
    }

    // Read-only requests only: never blindly retry a payment-creating POST.
    private function read(string $path, array $query = []): array
    {
        $key = (string) config('services.razorpay.key_id');
        $secret = (string) config('services.razorpay.key_secret');
        if ($key === '' || $secret === '') {
            throw new \RuntimeException('Razorpay credentials are missing.');
        }
        $data = \Illuminate\Support\Facades\Http::withBasicAuth($key, $secret)
            ->acceptJson()->connectTimeout(5)->timeout(15)
            ->get('https://api.razorpay.com/v1/' . $path, $query)->throw()->json();
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid Razorpay response.');
        }
        return $data;
    }

    public function fetchGatewayOrder(string $id): array
    {
        if (!preg_match('/^order_[A-Za-z0-9]+$/D', $id)) {
            throw new \InvalidArgumentException('Invalid gateway order ID.');
        }
        return $this->read('orders/' . $id);
    }

    public function fetchGatewayPayment(string $id): array
    {
        if (!preg_match('/^pay_[A-Za-z0-9]+$/D', $id)) {
            throw new \InvalidArgumentException('Invalid gateway payment ID.');
        }
        return $this->read('payments/' . $id);
    }

    public function fetchOrderPayments(string $id): array
    {
        if (!preg_match('/^order_[A-Za-z0-9]+$/D', $id)) {
            throw new \InvalidArgumentException('Invalid gateway order ID.');
        }
        $result = $this->read('orders/' . $id . '/payments');
        if (!isset($result['items']) || !is_array($result['items'])) {
            throw new \RuntimeException('Invalid payment collection.');
        }
        return $result['items'];
    }

    public function findOrdersByReceipt(string $receipt): array
    {
        $found = [];
        for ($skip = 0; $skip < 1000; $skip += 100) {
            $page = $this->read('orders', ['receipt' => $receipt, 'count' => 100, 'skip' => $skip]);
            if (!isset($page['items']) || !is_array($page['items'])) {
                throw new \RuntimeException('Invalid order collection.');
            }
            foreach ($page['items'] as $item) {
                if (($item['receipt'] ?? null) === $receipt) {
                    $found[] = $item;
                }
            }
            if (count($page['items']) < 100) {
                return $found;
            }
        }
        throw new \RuntimeException('Too many gateway orders; manual reconciliation required.');
    }

    public function createOrderForGroup(
        float $amount,
        string $orderGroupId,
        array $notes = []
    ): array {
        $amountInPaise = (int) round($amount * 100);

        if ($amountInPaise <= 0) {
            throw new \Exception('Invalid Razorpay order amount.');
        }

        $razorpay = new \Razorpay\Api\Api(
            config('services.razorpay.key_id'),
            config('services.razorpay.key_secret')
        );

        $razorpayOrder = $razorpay->order->create([
            'amount' => $amountInPaise,
            'currency' => 'INR',
            'receipt' => $orderGroupId,
            'notes' => $notes,
        ]);

        return [
            'id' => $razorpayOrder['id'],
            'entity' => $razorpayOrder['entity'] ?? 'order',
            'amount' => $razorpayOrder['amount'],
            'currency' => $razorpayOrder['currency'],
            'status' => $razorpayOrder['status'] ?? 'created',
            'receipt' => $razorpayOrder['receipt'] ?? $orderGroupId,
            'notes' => $razorpayOrder['notes'] ?? $notes,
        ];
    }
}
