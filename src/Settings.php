<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use InvalidArgumentException;
use Widget\Options;

final class Settings
{
    public const NUMBERS = [
        'emailCount' => [1, 1, 20, '单邮箱未确认申请次数'],
        'ipCount' => [1, 1, 100, '单 IP 或 IPv6 /64 未确认申请次数'],
        'siteCount' => [20, 1, 500, '全站申请次数'],
        'emailHours' => [24, 1, 720, '单邮箱额度窗口（小时）'],
        'ipHours' => [24, 1, 720, '单 IP 额度窗口（小时）'],
        'siteHours' => [24, 1, 720, '全站额度窗口（小时）'],
        'tokenHours' => [48, 1, 168, '确认链接有效期（小时）'],
        'grantDays' => [3650, 2, 3650, '评论授权有效期（天）'],
        'renewDays' => [7, 1, 365, '最短续期间隔（天）'],
        'smtpPort' => [587, 1, 65535, 'SMTP 端口'],
        'smtpTimeout' => [10, 5, 10, 'SMTP 连接超时（秒）'],
        'smtpParallel' => [2, 1, 8, '评论验证邮件并发数'],
    ];

    public const STRINGS = [
        'smtpHost' => ['', 'SMTP 服务器'],
        'smtpUser' => ['', 'SMTP 账户'],
        'fromAddress' => ['', '发件地址'],
        'fromName' => ['评论邮箱验证', '发件人名称'],
    ];

    public const LOGS = [
        'send' => [5000, 90, '邮件发送'],
        'confirmed' => [5000, 90, '验证成功'],
        'blocked' => [2000, 7, '申请拦截采样'],
        'smtp' => [1000, 30, 'SMTP 错误'],
        'admin' => [2000, 180, '管理员操作'],
    ];

    public static function numbers(): array
    {
        $result = self::NUMBERS;
        foreach (self::LOGS as $key => [$count, $days, $label]) {
            $result['logCount_' . $key] = [$count, 1, 10000, $label . '保留条数'];
            $result['logDays_' . $key] = [$days, 1, 365, $label . '保留天数'];
        }
        return $result;
    }

    public readonly array $values;
    public readonly array $blocked;
    public readonly array $allowed;
    public const DOMAIN_KEYS = ['useBuiltInDomains', 'blockedDomains', 'allowedDomains'];

    public function __construct(array $settings)
    {
        $values = [];
        foreach (self::numbers() as $key => [$default, $min, $max]) {
            $raw = $settings[$key] ?? $default;
            $value = is_scalar($raw) && !is_bool($raw)
                ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) : false;
            if ($value === false) {
                throw new InvalidArgumentException('Invalid integer setting');
            }
            $values[$key] = $value;
        }
        if ($values['renewDays'] >= $values['grantDays']) {
            throw new InvalidArgumentException('Invalid renewal interval');
        }
        foreach (self::STRINGS as $key => [$default]) {
            $value = $settings[$key] ?? $default;
            if (!is_string($value) || strlen($value) > 254 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new InvalidArgumentException('Invalid mail configuration');
            }
            $values[$key] = trim($value);
        }
        $host = $values['smtpHost'];
        if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new InvalidArgumentException('Invalid SMTP host');
        }
        if ($values['fromAddress'] !== '') {
            $values['fromAddress'] = EmailPolicy::normalize($values['fromAddress']);
        }
        $values['smtpSecurity'] = $settings['smtpSecurity'] ?? 'tls';
        if (!in_array($values['smtpSecurity'], ['tls', 'ssl'], true)) {
            throw new InvalidArgumentException('Invalid SMTP security mode');
        }
        $builtIn = $settings['useBuiltInDomains'] ?? '1';
        if (!in_array($builtIn, ['0', '1'], true)) {
            throw new InvalidArgumentException('Invalid built-in domain policy switch');
        }
        $values['useBuiltInDomains'] = $builtIn;
        $values['confirmationBackgroundUrl'] = $settings['confirmationBackgroundUrl'] ?? '';
        foreach (['blockedDomains', 'allowedDomains'] as $key) {
            $list = $settings[$key] ?? '';
            if (!is_string($list)) {
                throw new InvalidArgumentException('Invalid domain configuration');
            }
            $values[$key] = $list;
        }
        $this->blocked = EmailPolicy::index($values['blockedDomains']);
        $this->allowed = EmailPolicy::index($values['allowedDomains']);
        $this->values = $values;
    }

    public static function current(): self
    {
        return new self(Options::alloc()->plugin(Plugin::NAME)->toArray());
    }

    public static function confirmationBackground(mixed $value, string $siteUrl): string
    {
        if (!is_string($value) || strlen($value) > 2048) {
            throw new InvalidArgumentException('Invalid background image URL');
        }
        $url = trim($value);
        if ($url === '') {
            return '';
        }
        if (preg_match('/[\x00-\x20\x7f]/', $url) || strpbrk($url, "'\"<>\\") !== false) {
            throw new InvalidArgumentException('Invalid background image URL');
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return $url;
        }

        $parts = parse_url($url);
        $site = parse_url($siteUrl);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts) || !is_array($site)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || self::imageOrigin($parts) !== self::imageOrigin($site)) {
            throw new InvalidArgumentException('Invalid background image URL');
        }
        return $url;
    }

    private static function imageOrigin(array $parts): array
    {
        $scheme = strtolower($parts['scheme'] ?? '');
        return [$scheme, strtolower($parts['host'] ?? ''), $parts['port'] ?? ($scheme === 'https' ? 443 : 80)];
    }

    public function allows(string $email): bool
    {
        return EmailPolicy::allows($email, $this->blocked, $this->allowed, $this->builtInDomains());
    }

    public function builtInDomains(): array
    {
        return $this->values['useBuiltInDomains'] === '1' ? EmailPolicy::builtIn() : [];
    }
}
