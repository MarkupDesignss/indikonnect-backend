<?php

namespace App\Services\MemberProfile;

final class MemberProfileException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, public readonly int $httpStatus = 422, public readonly array $details = [])
    {
        parent::__construct($errorCode);
    }
}
