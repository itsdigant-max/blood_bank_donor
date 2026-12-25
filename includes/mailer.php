<?php
/**
 * Pure-PHP SMTP helper for sending verification OTP emails without external dependencies.
 * Falls back cleanly to 'demo' mode when SMTP_HOST / SMTP_USER / SMTP_PASS are not configured.
 */

function readSmtpEnv(string ...$keys): ?string
{
    foreach ($keys as $key) {
        $val = getenv($key);
        if ($val !== false && trim((string)$val) !== '') {
            return trim((string)$val);
        }
        if (isset($_ENV[$key]) && trim((string)$_ENV[$key]) !== '') {
            return trim((string)$_ENV[$key]);
        }
        if (isset($_SERVER[$key]) && trim((string)$_SERVER[$key]) !== '') {
            return trim((string)$_SERVER[$key]);
        }
    }
    return null;
}

function smtpReadResponse($socket): array
{
    $lines = '';
    $code  = 0;
    while (!feof($socket)) {
        $line = fgets($socket, 1024);
        if ($line === false) {
            break;
        }
        $lines .= $line;
        if (preg_match('/^(\d{3})([ -])/', $line, $m)) {
            $code = (int)$m[1];
            if ($m[2] === ' ') {
                break;
            }
        } else {
            break;
        }
    }
    return [$code, trim($lines)];
}

function smtpSendCommand($socket, string $command, array $expectedCodes): array
{
    fwrite($socket, $command . "\r\n");
    [$code, $msg] = smtpReadResponse($socket);
    return [in_array($code, $expectedCodes, true), $code, $msg];
}

function sendOtpEmail(string $toEmail, string $otpCode, string $role, string $recipientName): array
{
    $host = readSmtpEnv('SMTP_HOST');
    $user = readSmtpEnv('SMTP_USER');
    $pass = readSmtpEnv('SMTP_PASS');

    if ($host === null || $user === null || $pass === null) {
        return ['sent' => false, 'mode' => 'demo'];
    }

    $port       = (int)(readSmtpEnv('SMTP_PORT') ?? '587');
    $encryption = strtolower(readSmtpEnv('SMTP_ENCRYPTION') ?? ($port === 465 ? 'ssl' : 'tls'));
    $fromEmail  = readSmtpEnv('SMTP_FROM') ?? $user;
    $fromName   = readSmtpEnv('SMTP_FROM_NAME') ?? 'Life Line Blood Bank';

    $target = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $errno  = 0;
    $errstr = '';
    $socket = @stream_socket_client($target, $errno, $errstr, 8);
    if (!$socket) {
        return ['sent' => false, 'mode' => 'error', 'error' => "SMTP connection failed: $errstr ($errno)"];
    }

    stream_set_timeout($socket, 8);

    try {
        [$greetCode, $greetMsg] = smtpReadResponse($socket);
        if ($greetCode !== 220) {
            throw new RuntimeException("Unexpected SMTP greeting ($greetCode): $greetMsg");
        }

        $ehloHost = preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
        [$ok, $code, $msg] = smtpSendCommand($socket, "EHLO $ehloHost", [250]);
        if (!$ok) {
            throw new RuntimeException("EHLO failed ($code): $msg");
        }

        if ($encryption === 'tls') {
            [$ok, $code, $msg] = smtpSendCommand($socket, 'STARTTLS', [220]);
            if (!$ok) {
                throw new RuntimeException("STARTTLS failed ($code): $msg");
            }
            $crypto = defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')
                ? (STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)
                : STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (!@stream_socket_enable_crypto($socket, true, $crypto)) {
                throw new RuntimeException('Could not establish TLS encryption with SMTP server.');
            }
            [$ok, $code, $msg] = smtpSendCommand($socket, "EHLO $ehloHost", [250]);
            if (!$ok) {
                throw new RuntimeException("EHLO after TLS failed ($code): $msg");
            }
        }

        [$ok, $code, $msg] = smtpSendCommand($socket, 'AUTH LOGIN', [334]);
        if (!$ok) {
            throw new RuntimeException("AUTH LOGIN failed ($code): $msg");
        }
        [$ok, $code, $msg] = smtpSendCommand($socket, base64_encode($user), [334]);
        if (!$ok) {
            throw new RuntimeException("SMTP username rejected ($code): $msg");
        }
        [$ok, $code, $msg] = smtpSendCommand($socket, base64_encode($pass), [235]);
        if (!$ok) {
            throw new RuntimeException("SMTP authentication failed ($code): $msg");
        }

        [$ok, $code, $msg] = smtpSendCommand($socket, "MAIL FROM:<$fromEmail>", [250]);
        if (!$ok) {
            throw new RuntimeException("MAIL FROM rejected ($code): $msg");
        }
        [$ok, $code, $msg] = smtpSendCommand($socket, "RCPT TO:<$toEmail>", [250, 251]);
        if (!$ok) {
            throw new RuntimeException("RCPT TO rejected ($code): $msg");
        }
        [$ok, $code, $msg] = smtpSendCommand($socket, 'DATA', [354]);
        if (!$ok) {
            throw new RuntimeException("DATA rejected ($code): $msg");
        }

        $safeFromName = str_replace(["\r", "\n"], '', $fromName);
        $safeToEmail  = str_replace(["\r", "\n"], '', $toEmail);
        $roleLabel    = ucfirst($role);
        $subject      = "Life Line Blood Bank - Email Verification OTP ($otpCode)";
        $bodyText     = "Hello $recipientName,\r\n\r\n"
            . "Use this 6-digit OTP to verify your $roleLabel registration on Life Line Blood Bank:\r\n\r\n"
            . "    $otpCode\r\n\r\n"
            . "This code expires in 10 minutes. If you did not request this, ignore this email.\r\n";

        $headers = [
            "From: $safeFromName <$fromEmail>",
            "To: <$safeToEmail>",
            "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        $message = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n.", "\n..", $bodyText) . "\r\n.";

        [$ok, $code, $msg] = smtpSendCommand($socket, $message, [250]);
        if (!$ok) {
            throw new RuntimeException("Message body rejected ($code): $msg");
        }

        smtpSendCommand($socket, 'QUIT', [221]);
        fclose($socket);
        return ['sent' => true, 'mode' => 'smtp'];
    } catch (Throwable $e) {
        if (is_resource($socket)) {
            fclose($socket);
        }
        return ['sent' => false, 'mode' => 'error', 'error' => $e->getMessage()];
    }
}
