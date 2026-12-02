<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use InvalidArgumentException;
use Widget\Options;

final class Settings
{
    public const NUMBERS = [
        'emailCount' => [1, 1, 20, '单邮箱申请次数'],
        'ipCount' => [1, 1, 100, '单 IP 或 IPv6 /64 申请次数'],
        'siteCount' => [20, 1, 500, '全站申请次数'],
        'emailHours' => [24, 1, 720, '单邮箱额度窗口（小时）'],
        'ipHours' => [24, 1, 720, '单 IP 额度窗口（小时）'],
        'siteHours' => [24, 1, 720, '全站额度窗口（小时）'],
        'tokenHours' => [48, 1, 168, '确认链接有效期（小时）'],
        'grantDays' => [3650, 2, 3650, '评论授权有效期（天）'],
        'renewDays' => [7, 1, 365, '最短续期间隔（天）'],
        'smtpPort' => [587, 1, 65535, 'SMTP 端口'],
        'smtpTimeout' => [10, 5, 10, 'SMTP 连接超时（秒）'],
    ];

    public const STRINGS = [
        'smtpHost' => ['', 'SMTP 服务器'],
        'smtpUser' => ['', 'SMTP 账户'],
        'fromAddress' => ['', '发件地址'],
        'fromName' => ['评论邮箱验证', '发件人名称'],
    ];

    public readonly array $values;
    public readonly array $blocked;
    public readonly array $allowed;

    public function __construct(array $settings)
    {
        $values = [];
        foreach (self::NUMBERS as $key => [$default, $min, $max]) {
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

    public function allows(string $email): bool
    {
        return EmailPolicy::allows($email, $this->blocked, $this->allowed, EmailPolicy::builtIn());
    }
}
