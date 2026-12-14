<?php

namespace App\Services;

class BrevoMailService
{
    const VERIFIED_SENDER_EMAIL = 'sandra.tankersley009@gmail.com';

    /**
     * Send email using Resend REST API (primary) with fallback to Brevo REST API.
     * Both work over HTTPS port 443 with strict non-blocking timeouts.
     */
    public static function send($toEmail, $subject, $htmlContent, $senderName = 'Online Banking', $replyToEmail = null, array $attachments = [])
    {
        return self::sendBrevoDirect($toEmail, $subject, $htmlContent, $senderName, $replyToEmail, $attachments);
    }

    /**
     * Direct Brevo API call over HTTPS port 443
     */
    public static function sendBrevoDirect($toEmail, $subject, $htmlContent, $senderName = 'Online Banking', $replyToEmail = null, array $attachments = [], &$messageId = null)
    {
        // Provider switch: MAIL_PROVIDER=sendpulse tries SendPulse first, Brevo remains the fallback.
        if (strtolower((string) env('MAIL_PROVIDER', 'brevo')) === 'sendpulse') {
            if (self::sendSendPulseDirect($toEmail, $subject, $htmlContent, $senderName, $replyToEmail, $attachments, $messageId)) {
                return true;
            }
            \Log::warning("[BrevoMailService] SendPulse failed for $toEmail; falling back to Brevo.");
        }

        // Provider switch: MAIL_PROVIDER=gmail tries Gmail SMTP first, then Zoho backup, then Brevo.
        if (strtolower((string) env('MAIL_PROVIDER', 'brevo')) === 'gmail') {
            if (self::sendGmailDirect($toEmail, $subject, $htmlContent, $senderName, $replyToEmail, $attachments, $messageId)) {
                return true;
            }
            \Log::warning("[BrevoMailService] Gmail SMTP failed for $toEmail; trying Zoho backup.");
            if (self::sendZohoDirect($toEmail, $subject, $htmlContent, $senderName, $replyToEmail, $attachments, $messageId)) {
                return true;
            }
            \Log::warning("[BrevoMailService] Zoho backup failed for $toEmail; falling back to Brevo.");
        }

        // Provider switch: MAIL_PROVIDER=zoho tries Zoho SMTP first, Brevo remains the fallback.
        if (strtolower((string) env('MAIL_PROVIDER', 'brevo')) === 'zoho') {
            if (self::sendZohoDirect($toEmail, $subject, $htmlContent, $senderName, $replyToEmail, $attachments, $messageId)) {
                return true;
            }
            \Log::warning("[BrevoMailService] Zoho SMTP failed for $toEmail; falling back to Brevo.");
        }

        $apiKey = env('BREVO_API_KEY') ?: (function_exists('setting') ? setting('brevo_api_key') : null);

        if (empty($apiKey)) {
            \Log::info("[BrevoMailService] Brevo API key is not configured; skipping Brevo.");
            return false;
        }

        $senderEmail = self::VERIFIED_SENDER_EMAIL;
        $senderName = $senderName ?: (function_exists('setting') ? setting('email_from_name', 'mail') : 'Online Banking') ?: 'Online Banking';

        $payload = [
            'sender' => [
                'name' => $senderName,
                'email' => $senderEmail,
            ],
            'to' => [
                [
                    'email' => trim($toEmail),
                ]
            ],
            'subject' => $subject,
            'htmlContent' => $htmlContent,
        ];

        if (!empty($replyToEmail)) {
            $payload['replyTo'] = [
                'email' => trim($replyToEmail),
                'name' => $senderName,
            ];
        }

        if (!empty($attachments)) {
            $payload['attachment'] = $attachments;
        }

        $url = 'https://api.brevo.com/v3/smtp/email';

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'accept: application/json',
            'api-key: ' . $apiKey,
            'content-type: application/json'
        ]);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($httpCode === 201 || $httpCode === 200) {
            $parsedId = null;
            try {
                $decoded = json_decode((string) $response, true);
                if (is_array($decoded) && !empty($decoded['messageId'])) {
                    $parsedId = $decoded['messageId'];
                }
            } catch (\Throwable $e) {}
            if ($parsedId) {
                $messageId = $parsedId;
            }
            \Log::info("[BrevoMailService] Brevo API: Email dispatched successfully to $toEmail (Subject: $subject)"
                . ($parsedId ? " messageId={$parsedId}" : " messageId=<none>"));
            return true;
        }

        \Log::warning("[BrevoMailService] Brevo API returned HTTP $httpCode: $response");
        return false;
    }

    /**
     * Zoho Mail SMTP via Laravel's smtp mailer (app-password auth).
     * Backup transport behind Gmail (and usable as primary via MAIL_PROVIDER=zoho).
     * Env: ZOHO_USERNAME (default frontfieldcu@zohomail.com), ZOHO_PASSWORD;
     * optional ZOHO_HOST (default smtp.zoho.com), ZOHO_PORT (587), ZOHO_ENCRYPTION (tls),
     * ZOHO_FROM_EMAIL (default = username). Envelope-from = authenticated Zoho account.
     */
    public static function sendZohoDirect($toEmail, $subject, $htmlContent, $senderName = 'Online Banking', $replyToEmail = null, array $attachments = [], &$messageId = null)
    {
        $username = trim((string) (env('ZOHO_USERNAME') ?: env('ZOHO_MAIL_USERNAME') ?: 'frontfieldcu@zohomail.com'));
        $password = str_replace(' ', '', (string) (env('ZOHO_PASSWORD') ?: env('ZOHO_MAIL_PASSWORD') ?: ''));

        if ($username === '' || $password === '') {
            \Log::info("[BrevoMailService] Zoho SMTP not configured (ZOHO_USERNAME/ZOHO_PASSWORD missing); skipping Zoho.");
            return false;
        }

        $fromEmail = trim((string) (env('ZOHO_FROM_EMAIL') ?: $username));
        $senderName = $senderName ?: (function_exists('setting') ? setting('email_from_name', 'mail') : 'Online Banking') ?: 'Online Banking';

        config([
            'mail.mailers.smtp.host' => env('ZOHO_HOST') ?: 'smtp.zoho.com',
            'mail.mailers.smtp.port' => (int) (env('ZOHO_PORT') ?: 587),
            'mail.mailers.smtp.encryption' => env('ZOHO_ENCRYPTION') ?: 'tls',
            'mail.mailers.smtp.username' => $username,
            'mail.mailers.smtp.password' => $password,
            'mail.mailers.smtp.timeout' => 10,
            'mail.mailers.smtp.local_domain' => env('MAIL_EHLO_DOMAIN'),
        ]);

        try {
            \Illuminate\Support\Facades\Mail::purge('smtp');
            \Illuminate\Support\Facades\Mail::mailer('smtp')->send([], [], function ($message) use ($toEmail, $subject, $htmlContent, $fromEmail, $senderName, $replyToEmail, $attachments) {
                $message->from($fromEmail, $senderName)
                    ->to(trim($toEmail))
                    ->subject($subject)
                    ->html((string) $htmlContent);

                if (!empty($replyToEmail)) {
                    $message->replyTo(trim($replyToEmail), $senderName);
                }

                foreach ((array) $attachments as $att) {
                    if (isset($att['content']) && isset($att['name'])) {
                        $data = base64_decode((string) $att['content'], true);
                        if ($data !== false) {
                            $message->attachData($data, (string) $att['name']);
                        }
                    }
                }
            });

            \Log::info("[BrevoMailService] Zoho SMTP: Email dispatched successfully to $toEmail (Subject: $subject) from $fromEmail");
            return true;
        } catch (\Throwable $e) {
            \Log::warning("[BrevoMailService] Zoho SMTP failed for $toEmail: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Gmail SMTP via Laravel's smtp mailer (app-password auth).
     * Used only when MAIL_PROVIDER=gmail. Envelope-from must be the authenticated
     * Gmail account (MAIL_USERNAME); the display name stays the institution name.
     * App passwords are shown by Google with spaces — auth expects them stripped.
     */
    public static function sendGmailDirect($toEmail, $subject, $htmlContent, $senderName = 'Online Banking', $replyToEmail = null, array $attachments = [], &$messageId = null)
    {
        $username = trim((string) (env('MAIL_USERNAME') ?: ''));
        $password = str_replace(' ', '', (string) (env('MAIL_PASSWORD') ?: ''));

        if ($username === '' || $password === '') {
            \Log::info("[BrevoMailService] Gmail SMTP not configured (MAIL_USERNAME/MAIL_PASSWORD missing); skipping Gmail.");
            return false;
        }

        $fromEmail = $username;
        $senderName = $senderName ?: (function_exists('setting') ? setting('email_from_name', 'mail') : 'Online Banking') ?: 'Online Banking';

        $host = (string) env('MAIL_HOST', '');
        if (!str_contains($host, 'gmail') && !str_contains($host, 'google')) {
            $host = 'smtp.gmail.com';
        }

        config([
            'mail.mailers.smtp.host' => $host,
            'mail.mailers.smtp.port' => (int) (env('MAIL_PORT') ?: 587),
            'mail.mailers.smtp.encryption' => env('MAIL_ENCRYPTION') ?: 'tls',
            'mail.mailers.smtp.username' => $username,
            'mail.mailers.smtp.password' => $password,
            'mail.mailers.smtp.timeout' => 10,
            'mail.mailers.smtp.local_domain' => env('MAIL_EHLO_DOMAIN'),
        ]);

        try {
            \Illuminate\Support\Facades\Mail::purge('smtp');
            \Illuminate\Support\Facades\Mail::mailer('smtp')->send([], [], function ($message) use ($toEmail, $subject, $htmlContent, $fromEmail, $senderName, $replyToEmail, $attachments) {
                $message->from($fromEmail, $senderName)
                    ->to(trim($toEmail))
                    ->subject($subject)
                    ->html((string) $htmlContent);

                if (!empty($replyToEmail)) {
                    $message->replyTo(trim($replyToEmail), $senderName);
                }

                foreach ((array) $attachments as $att) {
                    if (isset($att['content']) && isset($att['name'])) {
                        $data = base64_decode((string) $att['content'], true);
                        if ($data !== false) {
                            $message->attachData($data, (string) $att['name']);
                        }
                    }
                }
            });

            \Log::info("[BrevoMailService] Gmail SMTP: Email dispatched successfully to $toEmail (Subject: $subject) from $fromEmail");
            return true;
        } catch (\Throwable $e) {
            \Log::warning("[BrevoMailService] Gmail SMTP failed for $toEmail: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Direct SendPulse SMTP API call over HTTPS.
     * Used only when MAIL_PROVIDER=sendpulse. Key: SENDPULSE_API_KEY (env) or sendpulse_api_key setting.
     * Sender: SENDPULSE_FROM_EMAIL (env) — must be a verified/sender-allowed address on the SendPulse account.
     */
    public static function sendSendPulseDirect($toEmail, $subject, $htmlContent, $senderName = 'Online Banking', $replyToEmail = null, array $attachments = [], &$messageId = null)
    {
        $apiKey = env('SENDPULSE_API_KEY') ?: (function_exists('setting') ? setting('sendpulse_api_key') : null);
        if (empty($apiKey)) {
            \Log::info("[BrevoMailService] SendPulse API key is not configured; skipping SendPulse.");
            return false;
        }

        $senderEmail = env('SENDPULSE_FROM_EMAIL') ?: self::VERIFIED_SENDER_EMAIL;
        $senderName = $senderName ?: (function_exists('setting') ? setting('email_from_name', 'mail') : 'Online Banking') ?: 'Online Banking';

        $plainText = trim(html_entity_decode(strip_tags((string) $htmlContent), ENT_QUOTES, 'UTF-8'));

        $emailPayload = [
            'subject' => $subject,
            'from' => [
                'name' => $senderName,
                'email' => $senderEmail,
            ],
            'to' => [
                ['email' => trim($toEmail)],
            ],
            'html' => base64_encode((string) $htmlContent),
        ];

        if ($plainText !== '') {
            $emailPayload['text'] = base64_encode($plainText);
        }

        if (!empty($replyToEmail)) {
            $emailPayload['reply_to'] = [
                'name' => $senderName,
                'email' => trim($replyToEmail),
            ];
        }

        if (!empty($attachments)) {
            $spAttachments = [];
            foreach ($attachments as $att) {
                if (isset($att['content']) && isset($att['name'])) {
                    $spAttachments[$att['name']] = $att['content'];
                }
            }
            if (!empty($spAttachments)) {
                $emailPayload['attachments'] = $spAttachments;
            }
        }

        $ch = curl_init('https://api.sendpulse.com/smtp/emails');
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'accept: application/json',
            'Authorization: Bearer ' . $apiKey,
            'content-type: application/json',
        ]);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['email' => $emailPayload]));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($httpCode === 200 && $response !== false) {
            $decoded = json_decode((string) $response, true);
            if (is_array($decoded) && ($decoded['result'] ?? false) === true) {
                if (!empty($decoded['id'])) {
                    $messageId = $decoded['id'];
                }
                \Log::info("[BrevoMailService] SendPulse API: Email dispatched successfully to $toEmail (Subject: $subject)"
                    . (!empty($decoded['id']) ? " messageId={$decoded['id']}" : " messageId=<none>"));
                return true;
            }
        }

        \Log::warning("[BrevoMailService] SendPulse API returned HTTP $httpCode: $response" . ($err ? " curl: $err" : ""));
        return false;
    }

    /**
     * Send any Mailable or MailMessage instance via Resend then Brevo
     */
    public static function sendMailable($toEmail, $mailable): bool
    {
        try {
            $apiKey = env('BREVO_API_KEY') ?: (function_exists('setting') ? setting('brevo_api_key') : null);
            $sendPulseKey = env('SENDPULSE_API_KEY') ?: (function_exists('setting') ? setting('sendpulse_api_key') : null);
            $gmailConfigured = strtolower((string) env('MAIL_PROVIDER', 'brevo')) === 'gmail'
                && !empty(env('MAIL_USERNAME')) && !empty(env('MAIL_PASSWORD'));
            $zohoConfigured = !empty(env('ZOHO_PASSWORD') ?: env('ZOHO_MAIL_PASSWORD'));
            if (empty($apiKey) && empty($sendPulseKey) && !$gmailConfigured && !$zohoConfigured) {
                return false;
            }

            $html = '';
            $subject = 'Official Banking Notification';

            if (method_exists($mailable, 'render')) {
                $html = (string) $mailable->render();
            }

            if (property_exists($mailable, 'subject') && !empty($mailable->subject)) {
                $subject = $mailable->subject;
            } elseif (method_exists($mailable, 'build')) {
                try {
                    $built = $mailable->build();
                    $subject = $built->subject ?? ($mailable->subject ?? 'Official Banking Notification');
                } catch (\Throwable $be) {}
            }

            if (empty($html)) {
                return false;
            }

            return self::sendBrevoDirect($toEmail, $subject, $html);
        } catch (\Throwable $e) {
            \Log::warning("[BrevoMailService] Brevo sendMailable warning: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Send email using $details array formatted for backend.mail.user-mail-send
     */
    public static function sendDetails($toEmail, array $details, &$messageId = null): bool
    {
        try {
            $subject = $details['subject'] ?? 'Official Account Notification';
            $senderName = $details['from_name'] ?? $details['site_title'] ?? 'Online Banking';
            $replyTo = $details['support_email'] ?? $details['from_email'] ?? null;

            $html = view('backend.mail.user-mail-send', ['details' => $details])->render();

            $attachments = [];
            if (!empty($details['attachment']) && isset($details['attachment']['data']) && isset($details['attachment']['filename'])) {
                $attachments[] = [
                    'content' => base64_encode($details['attachment']['data']),
                    'name' => $details['attachment']['filename'],
                ];
            }

            return self::sendBrevoDirect($toEmail, $subject, $html, $senderName, $replyTo, $attachments, $messageId);
        } catch (\Throwable $e) {
            \Log::error("[BrevoMailService] sendDetails render error: " . $e->getMessage());
            return false;
        }
    }
}
