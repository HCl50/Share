<?php
namespace App\Model;

class ApiException extends \RuntimeException
{
    /** @var string */
    public $errorCode;

    /** @var int */
    public $status;

    /** @var bool */
    public $retryable;

    public function __construct($message, $errorCode = 'api_error', $status = 0, $retryable = false)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->status = (int) $status;
        $this->retryable = (bool) $retryable;
    }
}
