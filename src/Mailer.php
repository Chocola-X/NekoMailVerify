<?php

declare(strict_types=1);

namespace TypechoPlugin\NekoMailVerify;

use RuntimeException;
use Throwable;
use TypechoPlugin\NekoMailVerify\Vendor\PHPMailer\PHPMailer;
use TypechoPlugin\NekoMailVerify\Vendor\PHPMailer\SMTP;

require_once __DIR__ . '/../vendor/PHPMailer/Exception.php';
require_once __DIR__ . '/../vendor/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../vendor/PHPMailer/SMTP.php';

final class Mailer
{
    private const PROJECT_URL = 'https://github.com/Chocola-X/NekoMailVerify';

    public const WARNING = '仅在您本人刚刚于本站申请验证时确认。确认将授予发起申请的浏览器长期使用此邮箱发表评论的权限；若非本人申请，请勿点击或确认，否则他人可能冒用您的邮箱。';

    public static function send(Settings $settings, string $password, string $email, ?string $url, bool $nekoEcho = true): string
    {
        $options = $settings->values;
        $host = $options['smtpHost'];
        if ($host === '' || $password === '' || $options['smtpUser'] === '' || $options['fromAddress'] === '') {
            return 'failed';
        }

        $smtp = new DeadlineSmtp();
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->setSMTPInstance($smtp);
            $mail->Host = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $host . ']' : $host;
            $mail->Port = $options['smtpPort'];
            $mail->Timeout = $options['smtpTimeout'];
            $mail->SMTPAuth = true;
            $mail->Username = $options['smtpUser'];
            $mail->Password = $password;
            $fixture = Browser::isLoopbackFixture() && PHP_SAPI === 'cli-server'
                && in_array($host, ['127.0.0.1', '::1'], true);
            $mail->SMTPAutoTLS = false;
            $mail->SMTPSecure = $fixture ? '' : $options['smtpSecurity'];
            $mail->CharSet = 'UTF-8';
            $mail->Encoding = PHPMailer::ENCODING_BASE64;
            $mail->setFrom($options['fromAddress'], $options['fromName']);
            $mail->addAddress($email);
            $mail->isHTML(true);
            if ($url === null) {
                $mail->Subject = 'NekoMailVerify SMTP 测试';
                $mail->Body = '<p>这是一封由管理员申请的 SMTP 测试邮件。</p>';
                $mail->AltBody = '这是一封由管理员申请的 SMTP 测试邮件。';
            } else {
                $mail->Subject = '确认评论邮箱';
                $ttl = $options['tokenHours'];
                $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $template = $nekoEcho ? 'verification-mail.php' : 'verification-mail-native.php';
                $mail->Body = strtr(require __DIR__ . '/../templates/' . $template, [
                    '{{confirmationUrl}}' => $escape($url),
                    '{{warning}}' => $escape(self::WARNING),
                    '{{hours}}' => (string) $ttl,
                    '{{projectUrl}}' => self::PROJECT_URL,
                ]);
                $mail->AltBody = "确认评论邮箱\n\n" . self::WARNING . "\n\n"
                    . "请在 {$ttl} 小时内打开以下链接，并在确认页面点击按钮：\n" . $url
                    . "\n\n确认后回到发起申请的浏览器，再次手动发送评论。若已清除该浏览器的 Cookie，请重新申请。"
                    . "\n\nPowered By NekoMailVerify: " . self::PROJECT_URL;
            }
            $mail->send();
            return 'sent';
        } catch (Throwable) {
            return $smtp->accepted ? 'sent' : ($smtp->awaitingDelivery ? 'unknown' : 'failed');
        } finally {
            $smtp->close();
        }
    }
}

final class DeadlineSmtp extends SMTP
{
    public bool $awaitingDelivery = false;
    public bool $accepted = false;
    private readonly int $deadline;

    public function __construct()
    {
        $this->deadline = hrtime(true) + 14_000_000_000;
    }

    private function setDeadline(): void
    {
        $remaining = $this->deadline - hrtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('SMTP deadline expired');
        }
        stream_set_timeout($this->smtp_conn, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1000));
    }

    protected function sendCommand($command, $commandstring, $expect)
    {
        $result = parent::sendCommand($command, $commandstring, $expect);
        if ($command === 'DATA END') {
            $this->accepted = $result;
            $this->awaitingDelivery = !$result && !preg_match('/^[45][0-9]{2}(?:[ -]|\r?\n)/', $this->getLastReply());
        }
        // The final DATA reply already determines delivery. Do not wait on QUIT.
        if ($command === 'DATA END' && $result) {
            $this->close();
        }
        return $result;
    }

    public function client_send($data, $command = '')
    {
        $this->setDeadline();
        if ($command === 'DATA END') {
            $this->awaitingDelivery = true;
        }
        $written = parent::client_send($data, $command);
        if ($written !== strlen($data)) {
            throw new RuntimeException('Incomplete SMTP write');
        }
        return $written;
    }

    protected function get_lines()
    {
        $reply = '';
        do {
            $this->setDeadline();
            $line = fgets($this->smtp_conn, 1024);
            if ($line === false || !str_ends_with($line, "\n") || strlen($reply) + strlen($line) > 16384) {
                throw new RuntimeException('SMTP reply interrupted');
            }
            $reply .= $line;
        } while (($line[3] ?? '') === '-');
        return $reply;
    }
}
