<?php

function sw_send_reset_email(
    string $recipientEmail,
    string $recipientName,
    string $resetLink,
    string &$errorDetail = ''
): bool {
    $envPath = dirname(__DIR__) . '/login-regist/.env';
    if (!isset($_ENV['BREVO_API_KEY']) && is_file($envPath)) {
        foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $_ENV[trim($k)] = trim($v, " \t\"'");
        }
    }

    $apiKey = trim($_ENV['BREVO_API_KEY'] ?? getenv('BREVO_API_KEY') ?: '');
    if ($apiKey === '') {
        $errorDetail = 'BREVO_API_KEY belum terbaca. Pastikan sudah diisi di Environment Render.';
        error_log('MAILER ERROR: ' . $errorDetail);
        return false;
    }

    $fromEmail = trim(
        $_ENV['BREVO_SENDER_EMAIL']
        ?? getenv('BREVO_SENDER_EMAIL')
        ?: ($_ENV['SMTP_FROM_EMAIL'] ?? getenv('SMTP_FROM_EMAIL') ?: ($_ENV['SMTP_USER'] ?? getenv('SMTP_USER') ?: ''))
    );

    if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        $errorDetail = 'Email pengirim belum diatur. Tambahkan BREVO_SENDER_EMAIL di Environment Render (isi dengan email yang berstatus Verified di Brevo).';
        error_log('MAILER ERROR: ' . $errorDetail);
        return false;
    }

    $fromName = trim(
        $_ENV['BREVO_SENDER_NAME']
        ?? getenv('BREVO_SENDER_NAME')
        ?: ($_ENV['SMTP_FROM_NAME'] ?? getenv('SMTP_FROM_NAME') ?: 'Sooma Wellness')
    );

    $appUrl = rtrim(trim($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), '/');
    $logoRelativePaths = [
        'assets/images/sooma-logo-black.png',
        'assets/img/sooma-logo-black.png',
        'assets/sooma-logo-black.png',
    ];

    $publicLogoUrl = '';
    if ($appUrl !== '' && !str_contains($appUrl, 'localhost') && !str_contains($appUrl, '127.0.0.1')) {
        foreach ($logoRelativePaths as $relPath) {
            if (is_file(dirname(__DIR__) . '/' . $relPath)) {
                $publicLogoUrl = $appUrl . '/' . $relPath;
                break;
            }
        }
    }

    $logoMarkup = $publicLogoUrl !== ''
        ? '<img src="' . htmlspecialchars($publicLogoUrl, ENT_QUOTES, 'UTF-8') . '" alt="Sooma Wellness" width="150" style="display:block;width:150px;height:auto;border:0;margin:0;padding:0;">'
        : '<div style="font-family:Georgia,\'Times New Roman\',serif;font-size:32px;font-weight:700;color:#1b1715;letter-spacing:-1px;line-height:1;">Sooma<span style="display:block;font-family:Arial,sans-serif;font-size:9px;letter-spacing:3.5px;font-weight:400;margin-top:4px;color:#2e2622;">WELLNESS</span></div>';

    $subject  = 'Reset Your Sooma Wellness Password';
    $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8');

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password - Sooma Wellness</title>
</head>
<body style="margin:0;padding:0;background-color:#A3B2A1;font-family:'Helvetica Neue',Arial,Helvetica,sans-serif;color:#2e2622;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#A3B2A1;padding:36px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;background-color:#F6F4EE;border-radius:20px;padding:32px 36px;box-shadow:0 8px 24px rgba(0,0,0,0.08);">
                    <tr>
                        <td style="padding:0 0 18px 0;line-height:1;">
                            {$logoMarkup}
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:0;">
                            <h1 style="font-size:24px;font-weight:700;margin:0 0 14px;color:#2e2622;letter-spacing:-0.3px;">
                                Reset Your Password
                            </h1>

                            <p style="font-size:15px;line-height:1.6;margin:0 0 14px;color:#3d3531;">
                                Hi {$safeName},
                            </p>

                            <p style="font-size:15px;line-height:1.6;margin:0 0 26px;color:#3d3531;">
                                We received a request to reset the password for your Sooma Wellness account. Click the button below to choose a new password:
                            </p>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 26px;">
                                <tr>
                                    <td align="center">
                                        <a href="{$safeLink}" style="display:inline-block;background-color:#A3B2A1;color:#ffffff;text-decoration:none;font-weight:700;font-size:15px;padding:14px 36px;border-radius:999px;letter-spacing:0.2px;">
                                            Reset Password
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p style="font-size:13.5px;line-height:1.6;color:#5c534e;margin:0 0 20px;">
                                This link will expire in <strong>5 minutes</strong>. If you did not request a password reset, you can safely ignore this email.
                            </p>

                            <hr style="border:none;border-top:1px solid #dfd9ce;margin:0 0 18px;">

                            <p style="font-size:12px;line-height:1.6;color:#6e655f;margin:0;word-break:break-all;">
                                If the button does not work, copy and paste this link into your browser:<br>
                                <a href="{$safeLink}" style="color:#1a73e8;text-decoration:underline;">{$safeLink}</a>
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
HTML;

    $textBody = "Hi {$recipientName},\n\n"
        . "Open the following link to reset your Sooma Wellness password (valid for 5 minutes):\n"
        . "{$resetLink}\n\n"
        . "If you did not request this, please ignore this email.";

    $payload = [
        'sender' => [
            'name'  => $fromName,
            'email' => $fromEmail,
        ],
        'to' => [
            [
                'email' => $recipientEmail,
                'name'  => $recipientName !== '' ? $recipientName : $recipientEmail,
            ],
        ],
        'subject'     => $subject,
        'htmlContent' => $htmlBody,
        'textContent' => $textBody,
    ];

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'api-key: ' . $apiKey,
            'content-type: application/json',
        ],
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
    ]);

    $response = curl_exec($ch);
    $curlErr  = curl_error($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false) {
        $errorDetail = 'cURL Error: ' . $curlErr;
        error_log('MAILER ERROR: ' . $errorDetail);
        return false;
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $errorDetail = "Brevo API Error ({$httpCode}): " . $response;
        error_log('MAILER ERROR: ' . $errorDetail);
        return false;
    }

    return true;
}