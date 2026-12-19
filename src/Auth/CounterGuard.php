<?php
/**
 * 通行密钥签名计数器守卫。
 *
 * web-auth/webauthn-lib 默认的 ThrowExceptionIfInvalid 会直接抛异常，
 * 但业务上我们需要「标记可疑 + 要求密码复核」，而不是把主人锁在门外，
 * 所以换成只记录、不抛异常的检查器，由 PasskeyAuth 决定后续动作。
 */

namespace App\Auth;

use Webauthn\Counter\CounterChecker;
use Webauthn\PublicKeyCredentialSource;

class CounterGuard implements CounterChecker
{
    /** @var bool */
    public $regressed = false;

    /** @var int */
    public $previous = 0;

    /** @var int */
    public $current = 0;

    public function check(PublicKeyCredentialSource $publicKeyCredentialSource, int $currentCounter): void
    {
        $this->previous = (int) $publicKeyCredentialSource->counter;
        $this->current = (int) $currentCounter;
        // 首次（previous=0）允许；之后必须严格递增，否则视为可能被克隆
        if ($this->previous > 0 && $this->current <= $this->previous) {
            $this->regressed = true;
        }
    }
}
