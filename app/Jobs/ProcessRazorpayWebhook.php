<?php

namespace App\Jobs;

use App\Services\PaymentGateway\RazorpayWebhookProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class ProcessRazorpayWebhook implements ShouldQueue
{
    use Queueable;
    public int $tries = 3;
    public int $timeout = 75;
    public array $backoff = [15, 60, 180];

    public function __construct(public int $eventId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('razorpay-event-' . $this->eventId))->releaseAfter(15)->expireAfter(120)];
    }

    public function handle(RazorpayWebhookProcessor $processor): void
    {
        $processor->process($this->eventId);
    }
}
