<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Services\CheckoutService;
use App\Services\InventoryReservationService;
use App\Services\PaymentGateway\RazorpayPaymentLifecycle;
use App\Services\PaymentGateway\RazorpayService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** Isolated payment-state regression tests; never point these tests at production. */
class RazorpayPaymentLifecycleTest extends TestCase
{
    private Order $order;
    private RazorpayService $gateway;
    private RazorpayPaymentLifecycle $lifecycle;
    private array $payments = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) { $this->markTestSkipped('pdo_sqlite required'); }
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        Schema::create('orders', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('order_reference')->unique();
            $table->string('payment_gateway'); $table->string('status'); $table->string('order_type')->default('retail');
            $table->decimal('total_payable', 12, 2); $table->decimal('amount_paid', 12, 2)->default(0);
            $table->string('gateway_transaction_id')->nullable(); $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('reservation_expires_at')->nullable(); $table->string('reservation_token')->nullable();
            $table->softDeletes(); $table->timestamps();
        });
        Schema::create('order_lines', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('order_id'); $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable(); $table->string('item_reference_id'); $table->integer('quantity'); $table->timestamps();
        });
        Schema::create('inventory_reservations', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('order_id'); $table->unsignedBigInteger('product_id');
            $table->string('item_reference_id'); $table->integer('quantity'); $table->string('status'); $table->timestamp('expires_at'); $table->timestamps();
        });
        (require database_path('migrations/2026_12_08_130000_create_razorpay_payment_tracking_tables.php'))->up();
        $this->order = Order::create(['user_id' => 1, 'order_reference' => 'ORDTEST', 'payment_gateway' => 'razorpay', 'status' => 'pending', 'total_payable' => 100, 'amount_paid' => 0]);
        DB::table('order_lines')->insert(['order_id' => $this->order->id, 'product_id' => 1, 'item_reference_id' => 'ITEM1', 'quantity' => 1]);
        DB::table('inventory_reservations')->insert(['order_id' => $this->order->id, 'product_id' => 1, 'item_reference_id' => 'ITEM1', 'quantity' => 1, 'status' => 'held', 'expires_at' => now()->addMinutes(10)]);
        $this->gateway = Mockery::mock(RazorpayService::class);
        $this->gateway->shouldReceive('fetchGatewayOrder')->with('order_TEST')->andReturn(['id' => 'order_TEST', 'receipt' => 'ORDTEST', 'currency' => 'INR', 'amount' => 10000, 'status' => 'attempted']);
        $this->gateway->shouldReceive('fetchOrderPayments')->with('order_TEST')->andReturnUsing(fn () => $this->payments);
        $this->lifecycle = new RazorpayPaymentLifecycle($this->gateway);
        $this->app->instance(InventoryReservationService::class, Mockery::mock(InventoryReservationService::class));
    }

    private function payment(string $id, string $status, int $amount = 10000): array
    {
        return ['id' => $id, 'order_id' => 'order_TEST', 'status' => $status, 'amount' => $amount, 'currency' => 'INR', 'method' => 'upi', 'amount_refunded' => 0];
    }

    private function mockFulfillment(bool $fail = false): void
    {
        $checkout = Mockery::mock(CheckoutService::class);
        $checkout->shouldReceive('confirmOrder')->once()->andReturnUsing(function ($reference, $data) use ($fail) {
            $this->assertSame('ORDTEST', $reference);
            $this->assertTrue($data['verified_capture']);
            if ($fail) { throw new \RuntimeException('Inventory unavailable'); }
            $this->order->fresh()->update(['status' => 'confirmed', 'confirmed_at' => now()]);
            return ['success' => true];
        });
        $this->app->instance(CheckoutService::class, $checkout);
    }

    public function test_failed_attempt_then_capture_and_delayed_failure_does_not_downgrade(): void
    {
        $this->mockFulfillment();
        $this->payments = [$this->payment('pay_FIRST', 'failed')];
        $this->lifecycle->synchronizeGatewayOrder('order_TEST');
        $this->assertSame('pending', $this->order->fresh()->status);
        $this->payments[] = $this->payment('pay_SECOND', 'captured');
        $this->lifecycle->synchronizeGatewayOrder('order_TEST');
        $this->payments = [$this->payment('pay_FIRST', 'failed'), $this->payment('pay_SECOND', 'failed')];
        $this->lifecycle->synchronizeGatewayOrder('order_TEST');
        $this->assertSame('confirmed', $this->order->fresh()->status);
        $this->assertSame('pay_SECOND', $this->order->fresh()->gateway_transaction_id);
        $this->assertDatabaseHas('razorpay_payment_attempts', ['gateway_payment_id' => 'pay_SECOND', 'gateway_status' => 'captured', 'resolution' => 'fulfilled']);
    }

    public function test_capture_is_durable_when_fulfillment_fails(): void
    {
        $this->mockFulfillment(true);
        $this->payments = [$this->payment('pay_CAPTURE', 'captured')];
        $this->lifecycle->synchronizeGatewayOrder('order_TEST');
        $this->assertSame('pending', $this->order->fresh()->status);
        $this->assertSame(100.0, (float) $this->order->fresh()->amount_paid);
        $summary = $this->lifecycle->summary($this->order->fresh());
        $this->assertFalse($summary['can_retry']);
        $this->assertSame('on_hold', $summary['fulfillment_status']);
    }

    public function test_amount_mismatch_is_recorded_for_review_without_fulfillment(): void
    {
        $this->payments = [$this->payment('pay_WRONG', 'captured', 9999)];
        $this->lifecycle->synchronizeGatewayOrder('order_TEST');
        $this->assertSame('pending', $this->order->fresh()->status);
        $this->assertSame(0.0, (float) $this->order->fresh()->amount_paid);
        $this->assertDatabaseHas('razorpay_payment_attempts', ['gateway_payment_id' => 'pay_WRONG', 'resolution' => 'review']);
    }

    public function test_multiple_captures_fulfill_once_and_flag_duplicate(): void
    {
        $this->mockFulfillment();
        $this->payments = [$this->payment('pay_ONE', 'captured'), $this->payment('pay_TWO', 'captured')];
        $this->lifecycle->synchronizeGatewayOrder('order_TEST');
        $this->assertDatabaseHas('razorpay_payment_attempts', ['gateway_payment_id' => 'pay_TWO', 'resolution' => 'duplicate']);
        $this->assertSame('pay_ONE', $this->order->fresh()->gateway_transaction_id);
    }

    public function test_authorized_is_not_paid_and_cannot_retry(): void
    {
        $this->payments = [$this->payment('pay_AUTH', 'authorized')];
        $this->lifecycle->synchronizeGatewayOrder('order_TEST');
        $this->assertSame('processing', $this->lifecycle->summary($this->order->fresh())['payment_status']);
        $this->assertFalse($this->lifecycle->summary($this->order->fresh())['can_retry']);
    }
}
