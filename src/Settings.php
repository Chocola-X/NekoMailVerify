<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use InvalidArgumentException;
use Widget\Options;

final class Settings
{
    public const PAGE_SIZE = 50;
    public const PENDING_GRACE = 7 * 86400;
    private const LAST_COOKIE_TIMESTAMP = 253402300799;

    public const NUMBERS = [
        'emailCount' => [1, 1, null, '单邮箱未确认申请次数', '每个邮箱在对应窗口内可发起的未确认申请数。建议 1–3 次。'],
        'ipCount' => [1, 1, null, '单 IP 或 IPv6 /64 未确认申请次数', '同一 IPv4 地址或 IPv6 /64 网段在窗口内可发起的未确认申请数。共享网络可适当提高。'],
        'siteCount' => [100, 1, null, '全站申请次数', '全站每个窗口默认允许 100 次评论验证邮件申请，已确认和发送失败的申请也计入。建议结合 SMTP 配额设置。'],
        'emailHours' => [24, 1, 720, '单邮箱额度窗口（小时）', '按当前时间向前计算。建议 24 小时，最长 720 小时，与发送记录保留期一致。'],
        'ipHours' => [24, 1, 720, '单 IP 额度窗口（小时）', '按当前时间向前计算。建议 24 小时，最长 720 小时，与发送记录保留期一致。'],
        'siteHours' => [24, 1, 720, '全站额度窗口（小时）', '按当前时间向前计算。建议 24 小时，最长 720 小时，与发送记录保留期一致。'],
        'tokenHours' => [48, 1, null, '确认链接有效期（小时）', '从发起验证申请时起计算。建议 24–72 小时。'],
        'grantDays' => [3650, 2, null, '评论授权有效期（天）', '授权从最近一次续期起保留的天数。浏览器可能更早清除 Cookie。'],
        'renewDays' => [7, 1, null, '最短续期间隔（天）', '两次常规续期之间至少间隔的天数。建议 7 天，须短于授权有效期。'],
        'smtpPort' => [587, 1, 65535, 'SMTP 端口', '填写邮件服务商提供的端口，常见为 STARTTLS 587 或隐式 TLS 465。'],
        'smtpTimeout' => [10, 1, 10, 'SMTP 连接超时（秒）', '建立 SMTP 连接最多等待的秒数。建议 5–10 秒，连接预算上限为 10 秒。'],
        'smtpParallel' => [2, 1, null, '评论验证邮件并发数', '最多同时发送多少封评论验证邮件。建议 1–4，避免占满 PHP-FPM worker。'],
        'pageSize' => [self::PAGE_SIZE, 1, null, '列表每页最大行数', '适用于邮箱管理、浏览器授权和日志。默认 50 行，建议 20–100 行。'],
    ];

    public const STRINGS = [
        'smtpHost' => ['', 'SMTP 服务器', '填写邮件服务商提供的主机名或 IP 地址。'],
        'smtpUser' => ['', 'SMTP 账户', '填写 SMTP 登录账号。密码在控制台的维护标签页设置。'],
        'fromAddress' => ['', '发件地址', '填写邮件服务商允许用于发信的邮箱地址。'],
        'fromName' => ['评论邮箱验证', '发件人名称', '填写收件人在发件人栏看到的名称。'],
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
            $result['logCount_' . $key] = [$count, 1, 10000, $label . '保留条数',
                "此类日志最多保留的条数。建议 {$count} 条，存储保护上限为 10,000 条。"];
            $result['logDays_' . $key] = [$days, 1, intdiv(PHP_INT_MAX, 86400), $label . '保留天数',
                "超过此天数的日志会分批清除。建议 {$days} 天。"];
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
                ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max ?? PHP_INT_MAX]]) : false;
            if ($value === false) {
                throw new InvalidArgumentException('Invalid integer setting');
            }
            $values[$key] = $value;
        }
        $cookieBudget = min(PHP_INT_MAX, self::LAST_COOKIE_TIMESTAMP) - time();
        if ($values['tokenHours'] > intdiv($cookieBudget - self::PENDING_GRACE, 3600)
            || $values['grantDays'] > intdiv($cookieBudget, 86400)) {
            throw new InvalidArgumentException('Duration exceeds the supported Cookie expiration date');
        }
        if ($values['renewDays'] >= $values['grantDays']) {
            throw new InvalidArgumentException('Invalid renewal interval');
        }
        foreach (self::STRINGS as $key => [$default]) {
            $value = $settings[$key] ?? $default;
            if (!is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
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

    public static function confirmationBackground(mixed $value): string
    {
        if (!is_string($value)) {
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
        if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Invalid background image URL');
        }
        return $url;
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
