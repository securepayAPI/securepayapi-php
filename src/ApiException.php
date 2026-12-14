<?php

declare(strict_types=1);

namespace SecurePayAPI;

/**
 * Every failure of the client. getHttpStatus() is 0 when the API was not
 * reached; getErrorCode() is the API's own code (invalid_api_key,
 * currency_unsupported, intent_not_found...) or timeout / network_error.
 */
final class ApiException extends \RuntimeException
{
    /** @var int */
    private $httpStatus;
    /** @var string */
    private $errorType;
    /** @var string */
    private $errorCode;

    public function __construct(string $message, int $httpStatus = 0, string $errorType = 'client', string $errorCode = 'unknown')
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
        $this->errorType = $errorType;
        $this->errorCode = $errorCode;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getErrorType(): string
    {
        return $this->errorType;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
