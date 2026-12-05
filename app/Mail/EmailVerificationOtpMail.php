<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class EmailVerificationOtpMail extends Mailable
{
    use Queueable, SerializesModels;

    public $foundUser;
    public $emailOtp;

    public function __construct($foundUser, $emailOtp)
    {
        $this->foundUser = $foundUser;
        $this->emailOtp = $emailOtp;
    }

    public function build()
    {
        return $this->subject('Email verification OTP')
            ->view('emails.email-verification-otp');
    }
}
