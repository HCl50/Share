<?php
/**
 * 通行密钥（WebAuthn / Passkey）。
 *
 * 设计要点：
 *  - 用 web-auth/webauthn-lib 完成 attestation(none) / assertion 的密码学校验；
 *  - challenge 存 session，5 分钟过期，一次性消费；
 *  - origin 用 .env 白名单做严格相等校验（库里自带的 CheckOrigin 只校验 https 与
 *    rpId 后缀，不足以满足「严格白名单」的要求，所以在进库之前自己先挡一道）；
 *  - signCount 不递增 → 标记 suspicious，强制密码复核后才可继续使用；
 *  - 支持多枚密钥，删除时保证不会把主人锁在门外。
 */

namespace App\Auth;

use App\Core\Config;
use App\Core\DB;
use App\Core\Session;
use Webauthn\AttestationStatement\AttestationObjectLoader;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialLoader;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialSource;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;
use Symfony\Component\Uid\Uuid;

class PasskeyAuth
{
    public const CHALLENGE_TTL = 300;

    // ---------------------------------------------------------------
    // 环境与基础
    // ---------------------------------------------------------------

    private static function ensureLibrary()
    {
        if (!class_exists('Webauthn\\PublicKeyCredentialCreationOptions')) {
            throw new AuthException('服务器未安装通行密钥依赖，请先执行 composer install');
        }
    }

    /** Passkey 必须 https（localhost 例外，仅供本机开发） */
    public static function ensureSecureContext()
    {
        $ok = false;
        foreach (Config::trustedOrigins() as $origin) {
            $host = parse_url($origin, PHP_URL_HOST);
            $scheme = parse_url($origin, PHP_URL_SCHEME);
            if ($scheme === 'https' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                $ok = true;
            }
        }
        if (!$ok) {
            throw new AuthException('通行密钥需要 HTTPS 与稳定域名（localhost 除外），当前环境请使用密码登录');
        }
    }

    private static function rp()
    {
        return PublicKeyCredentialRpEntity::create(Config::rpName(), Config::rpId());
    }

    private static function user($ownerId)
    {
        return PublicKeyCredentialUserEntity::create('owner', (string) $ownerId, '主人');
    }

    public static function b64urlEncode($bytes)
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function b64urlDecode($text)
    {
        $text = strtr((string) $text, '-_', '+/');
        $pad = strlen($text) % 4;
        if ($pad) {
            $text .= str_repeat('=', 4 - $pad);
        }
        return base64_decode($text, true) ?: '';
    }

    private static function clientData(array $payload)
    {
        $raw = isset($payload['response']['clientDataJSON']) ? $payload['response']['clientDataJSON'] : '';
        $json = self::b64urlDecode($raw);
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new AuthException('浏览器返回的客户端数据无法解析');
        }
        return $data;
    }

    /** 严格 origin 白名单校验（含协议、域名与端口） */
    private static function assertOrigin(array $clientData)
    {
        $origin = isset($clientData['origin']) ? rtrim((string) $clientData['origin'], '/') : '';
        if (!in_array($origin, Config::trustedOrigins(), true)) {
            throw new AuthException('来源校验失败：当前站点不在通行密钥白名单内');
        }
    }

    private static function loader()
    {
        $manager = new AttestationStatementSupportManager();
        return new PublicKeyCredentialLoader(new AttestationObjectLoader($manager));
    }

    // ---------------------------------------------------------------
    // 注册（必须先登录）
    // ---------------------------------------------------------------

    public static function beginRegistration($ownerId)
    {
        self::ensureLibrary();
        self::ensureSecureContext();

        $challenge = random_bytes(32);
        Session::set('_pk_register', [
            'challenge' => self::b64urlEncode($challenge),
            'user_handle' => (string) $ownerId,
            'ts' => time(),
        ]);

        $exclude = [];
        foreach (self::credentials() as $row) {
            $exclude[] = [
                'type' => 'public-key',
                'id' => self::b64urlEncode($row['credential_id']),
                'transports' => self::transportsOf($row),
            ];
        }

        return [
            'publicKey' => [
                'challenge' => self::b64urlEncode($challenge),
                'rp' => ['name' => Config::rpName(), 'id' => Config::rpId()],
                'user' => [
                    'id' => self::b64urlEncode((string) $ownerId),
                    'name' => 'owner',
                    'displayName' => '主人',
                ],
                'pubKeyCredParams' => [
                    ['type' => 'public-key', 'alg' => -7],   // ES256
                    ['type' => 'public-key', 'alg' => -257], // RS256
                ],
                'timeout' => self::CHALLENGE_TTL * 1000,
                'attestation' => 'none',
                'authenticatorSelection' => [
                    'residentKey' => 'preferred',
                    'userVerification' => 'preferred',
                    // 不限制 authenticatorAttachment，才能同时覆盖 iPhone/Mac/iPad 的 iCloud 钥匙串
                ],
                'excludeCredentials' => $exclude,
            ],
        ];
    }

    public static function finishRegistration(array $payload, $name, $ownerId)
    {
        self::ensureLibrary();
        self::ensureSecureContext();

        $state = Session::pull('_pk_register');
        if (!$state) {
            throw new AuthException('注册会话已失效，请重新发起绑定');
        }
        if (time() - (int) $state['ts'] > self::CHALLENGE_TTL) {
            throw new AuthException('注册已超时（5 分钟），请重新发起绑定');
        }

        $clientData = self::clientData($payload);
        self::assertOrigin($clientData);
        if (($clientData['type'] ?? '') !== 'webauthn.create') {
            throw new AuthException('注册响应类型不正确');
        }
        if (!hash_equals($state['challenge'], (string) ($clientData['challenge'] ?? ''))) {
            throw new AuthException('注册挑战值不匹配');
        }

        $challenge = self::b64urlDecode($state['challenge']);
        $options = PublicKeyCredentialCreationOptions::create(
            self::rp(),
            self::user($ownerId),
            $challenge,
            [
                PublicKeyCredentialParameters::create('public-key', -7),
                PublicKeyCredentialParameters::create('public-key', -257),
            ],
            AuthenticatorSelectionCriteria::create(null, 'preferred', 'preferred'),
            'none',
            []
        );

        try {
            $credential = self::loader()->load(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            /** @var AuthenticatorAttestationResponse $response */
            $response = $credential->response;
            $factory = new CeremonyStepManagerFactory();
            $factory->setSecuredRelyingPartyId(self::httpAllowedRpIds());
            $validator = new AuthenticatorAttestationResponseValidator(null, null, null, null, null, $factory->creationCeremony());
            $source = $validator->check($response, $options, Config::rpId());
        } catch (\Throwable $e) {
            app_log('passkey', '注册校验失败：' . $e->getMessage());
            throw new AuthException('通行密钥校验失败，请重试或改用密码登录');
        }

        $credentialId = $source->publicKeyCredentialId;
        $exists = DB::scalar('SELECT id FROM webauthn_credentials WHERE credential_id = ?', [$credentialId]);
        if ($exists) {
            throw new AuthException('这枚通行密钥已经绑定过了');
        }

        $name = trim((string) $name);
        if ($name === '') {
            $name = '通行密钥';
        }
        $now = DB::now();
        DB::exec(
            'INSERT INTO webauthn_credentials (credential_id, public_key, user_handle, sign_count, name, transports, aaguid, suspicious, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?)',
            [
                $credentialId,
                $source->credentialPublicKey,
                (string) $ownerId,
                (int) $source->counter,
                mb_substr($name, 0, 64),
                json_encode(array_values($source->transports)),
                $source->aaguid->toRfc4122(),
                $now,
            ]
        );
        return DB::lastInsertId();
    }

    // ---------------------------------------------------------------
    // 登录断言
    // ---------------------------------------------------------------

    public static function beginAssertion()
    {
        self::ensureLibrary();
        self::ensureSecureContext();

        $challenge = random_bytes(32);
        Session::set('_pk_assert', [
            'challenge' => self::b64urlEncode($challenge),
            'ts' => time(),
        ]);

        $allow = [];
        foreach (self::credentials() as $row) {
            $allow[] = [
                'type' => 'public-key',
                'id' => self::b64urlEncode($row['credential_id']),
                'transports' => self::transportsOf($row),
            ];
        }

        return [
            'publicKey' => [
                'challenge' => self::b64urlEncode($challenge),
                'rpId' => Config::rpId(),
                'timeout' => self::CHALLENGE_TTL * 1000,
                'userVerification' => 'preferred',
                'allowCredentials' => $allow,
            ],
        ];
    }

    public static function finishAssertion(array $payload)
    {
        self::ensureLibrary();
        self::ensureSecureContext();

        $state = Session::pull('_pk_assert');
        if (!$state) {
            throw new AuthException('登录会话已失效，请重新点击「使用通行密钥登录」');
        }
        if (time() - (int) $state['ts'] > self::CHALLENGE_TTL) {
            throw new AuthException('登录已超时（5 分钟），请重试');
        }

        $clientData = self::clientData($payload);
        self::assertOrigin($clientData);
        if (($clientData['type'] ?? '') !== 'webauthn.get') {
            throw new AuthException('登录响应类型不正确');
        }
        if (!hash_equals($state['challenge'], (string) ($clientData['challenge'] ?? ''))) {
            throw new AuthException('登录挑战值不匹配');
        }

        $rawId = self::b64urlDecode(isset($payload['rawId']) ? $payload['rawId'] : '');
        if ($rawId === '') {
            throw new AuthException('登录响应缺少凭据 ID');
        }
        $row = DB::one('SELECT * FROM webauthn_credentials WHERE credential_id = ?', [$rawId]);
        if (!$row) {
            throw new AuthException('未找到对应的通行密钥');
        }
        if ((int) $row['suspicious'] === 1) {
            throw new AuthException('这枚通行密钥的签名计数异常，为安全起见请先用密码登录并复核');
        }

        $source = new PublicKeyCredentialSource(
            $row['credential_id'],
            'public-key',
            self::transportsOf($row),
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString($row['aaguid'] ?: '00000000-0000-0000-0000-000000000000'),
            $row['public_key'],
            (string) $row['user_handle'],
            (int) $row['sign_count']
        );

        $options = PublicKeyCredentialRequestOptions::create(
            self::b64urlDecode($state['challenge']),
            Config::rpId(),
            [PublicKeyCredentialDescriptor::create('public-key', $row['credential_id'], self::transportsOf($row))],
            'preferred',
            self::CHALLENGE_TTL * 1000
        );

        $guard = new CounterGuard();
        try {
            $credential = self::loader()->load(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            /** @var AuthenticatorAssertionResponse $response */
            $response = $credential->response;
            $factory = new CeremonyStepManagerFactory();
            $factory->setSecuredRelyingPartyId(self::httpAllowedRpIds());
            $factory->setCounterChecker($guard);
            $validator = new AuthenticatorAssertionResponseValidator(null, null, null, null, null, $factory->requestCeremony());
            $validator->check($source, $response, $options, Config::rpId(), (string) $row['user_handle']);
        } catch (\Throwable $e) {
            app_log('passkey', '登录校验失败：' . $e->getMessage());
            throw new AuthException('通行密钥校验失败，请改用密码登录');
        }

        if ($guard->regressed) {
            DB::exec('UPDATE webauthn_credentials SET suspicious = 1 WHERE id = ?', [$row['id']]);
            app_log('passkey', 'signCount 未递增，已标记可疑', ['id' => $row['id'], 'previous' => $guard->previous, 'current' => $guard->current]);
            throw new AuthException('这枚通行密钥的签名计数异常，已标记可疑；请先用密码登录并在设置中复核');
        }

        DB::exec(
            'UPDATE webauthn_credentials SET sign_count = ?, last_used_at = ? WHERE id = ?',
            [(int) $source->counter, DB::now(), $row['id']]
        );

        OwnerAuth::login();
        return true;
    }

    // ---------------------------------------------------------------
    // 管理
    // ---------------------------------------------------------------

    public static function credentials()
    {
        return DB::all('SELECT * FROM webauthn_credentials ORDER BY id ASC');
    }

    public static function find($id)
    {
        return DB::one('SELECT * FROM webauthn_credentials WHERE id = ?', [(int) $id]);
    }

    public static function transportsOf(array $row)
    {
        $t = json_decode((string) $row['transports'], true);
        return is_array($t) ? array_values(array_filter($t, 'is_string')) : [];
    }

    /** http 白名单：只有 localhost 系域名允许非 https（开发环境） */
    private static function httpAllowedRpIds()
    {
        $rpId = Config::rpId();
        return in_array($rpId, ['localhost', '127.0.0.1', '::1'], true) ? [$rpId] : [];
    }

    public static function rename($id, $name)
    {
        $name = trim((string) $name);
        if ($name === '') {
            throw new AuthException('名称不能为空');
        }
        DB::exec('UPDATE webauthn_credentials SET name = ? WHERE id = ?', [mb_substr($name, 0, 64), (int) $id]);
    }

    /**
     * 删除保护：必须「密码已设置」或「至少还剩一枚可用（非可疑）通行密钥」。
     */
    public static function delete($id)
    {
        $row = self::find($id);
        if (!$row) {
            throw new AuthException('通行密钥不存在');
        }
        if (!OwnerAuth::hasPassword()) {
            $usable = (int) DB::scalar('SELECT COUNT(*) FROM webauthn_credentials WHERE id <> ? AND suspicious = 0', [(int) $id]);
            if ($usable < 1) {
                throw new AuthException('这是最后一枚可用通行密钥，且尚未设置密码，删除后你将无法登录；请先设置密码');
            }
        }
        DB::exec('DELETE FROM webauthn_credentials WHERE id = ?', [(int) $id]);
    }

    /** 密码复核后清除可疑标记 */
    public static function clearSuspicious($id, $password)
    {
        if (!OwnerAuth::hasPassword() || !PasswordAuth::verify($password, OwnerAuth::owner()['password_hash'])) {
            throw new AuthException('密码不正确，无法复核');
        }
        DB::exec('UPDATE webauthn_credentials SET suspicious = 0 WHERE id = ?', [(int) $id]);
    }
}
