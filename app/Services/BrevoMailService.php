<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class BrevoMailService
{
    const DEFAULT_SENDER_EMAIL = 'sandra.tankersley009@gmail.com';

    /**
     * Send an email via the Brevo Transactional Email REST API (HTTPS port 443).
     *
     * This is the primary outbound mail path. No SMTP, no Resend, no Gmail.
     */
    public static function send($toEmail, $subject, $htmlContent, $senderName = 'Online Banking', $replyToEmail = null, array $attachments = [], array $cc = [], array $bcc = [])
    {
        return self::sendBrevoDirect($toEmail, $subject, $htmlContent, $senderName, $replyToEmail, $attachments, $cc, $bcc);
    }

    /**
     * Send an email using a $details array rendered with backend.mail.user-mail-send.
     *
     * Brevo REST is primary; if it fails, falls back to the Laravel SMTP mailer
     * so admin-portal SMTP settings keep working on non-Render hosts.
     */
    public static function sendDetails($toEmail, array $details): bool
    {
        try {
            $subject = $details['subject'] ?? 'Official Account Notification';
            $senderName = $details['from_name'] ?? $details['site_title'] ?? 'Online Banking';
            $replyTo = $details['support_email'] ?? $details['from_email'] ?? null;

            $html = view('backend.mail.user-mail-send', ['details' => $details])->render();

            $attachments = [];
            if (!empty($details['attachment']['data']) && !empty($details['attachment']['filename'])) {
                $attachments[] = [
                    'content' => base64_encode($details['attachment']['data']),
                    'name' => $details['attachment']['filename'],
                ];
            }

            $cc = self::normalizeRecipients($details['cc'] ?? []);
            $bcc = self::normalizeRecipients($details['bcc'] ?? []);

            if (self::sendBrevoDirect($toEmail, $subject, $html, $senderName, $replyTo, $attachments, $cc, $bcc)) {
                return true;
            }

            // Fallback to the Laravel SMTP mailer (admin portal SMTP settings).
            return self::fallbackToSmtpDetails($toEmail, $details);
        } catch (\Throwable $e) {
            Log::error("[BrevoMailService] sendDetails error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Send any Mailable instance. Brevo REST is primary; SMTP is the fallback.
     */
    public static function sendMailable($toEmail, $mailable): bool
    {
        try {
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
                    if (!empty($built->subject)) {
                        $subject = $built->subject;
                    }
                } catch (\Throwable $e) {
                }
            }

            if (!empty($html) && self::sendBrevoDirect($toEmail, $subject, $html)) {
                return true;
            }

            // Fallback to the Laravel SMTP mailer.
            try {
                Mail::to($toEmail)->send($mailable);
                return true;
            } catch (\Throwable $e) {
                Log::warning("[BrevoMailService] SMTP fallback failed for {$toEmail}: " . $e->getMessage());
                return false;
            }
        } catch (\Throwable $e) {
            Log::error("[BrevoMailService] sendMailable error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Fallback delivery through the Laravel SMTP mailer using the standard MailSend mailable.
     */
    protected static function fallbackToSmtpDetails($toEmail, array $details): bool
    {
        try {
            Mail::to($toEmail)->send(new \App\Mail\MailSend($details));
            return true;
        } catch (\Throwable $e) {
            Log::warning("[BrevoMailService] SMTP fallback failed for {$toEmail}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Normalize a comma-separated string or array of emails into Brevo recipient objects.
     */
    protected static function normalizeRecipients($emails): array
    {
        if (is_string($emails)) {
            $emails = array_map('trim', explode(',', $emails));
        }
        if (!is_array($emails)) {
            return [];
        }

        $out = [];
        foreach ($emails as $email) {
            $email = trim((string) $email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $out[] = ['email' => $email];
            }
        }

        return $out;
    }

    /**
     * Perform the actual Brevo /v3/smtp/email REST call.
     */
    protected static function sendBrevoDirect($toEmail, $subject, $htmlContent, $senderName = 'Online Banking', $replyToEmail = null, array $attachments = [], array $cc = [], array $bcc = []): bool
    {
        $apiKey = env('BREVO_API_KEY') ?: (function_exists('setting') ? setting('brevo_api_key') : null);

        if (empty($apiKey)) {
            Log::info("[BrevoMailService] Brevo API key is not configured; falling back to SMTP.");
            return false;
        }

        $senderEmail = env('BREVO_FROM_EMAIL') ?: self::DEFAULT_SENDER_EMAIL;
        $senderName = $senderName ?: 'Online Banking';

        $payload = [
            'sender' => [
                'name' => $senderName,
                'email' => $senderEmail,
            ],
            'to' => [
                ['email' => trim($toEmail)],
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

        if (!empty($cc)) {
            $payload['cc'] = $cc;
        }
        if (!empty($bcc)) {
            $payload['bcc'] = $bcc;
        }

        if (!empty($attachments)) {
            $normalized = [];
            foreach ($attachments as $att) {
                if (isset($att['content']) && isset($att['name'])) {
                    $normalized[] = [
                        'content' => $att['content'],
                        'name' => $att['name'],
                    ];
                }
            }
            if (!empty($normalized)) {
                $payload['attachment'] = $normalized;
            }
        }

        $url = 'https://api.brevo.com/v3/smtp/email';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'api-key: ' . $apiKey,
                'content-type: application/json',
            ],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            Log::info("[BrevoMailService] Sent to {$toEmail} (Subject: {$subject}). HTTP {$httpCode}");
            return true;
        }

        Log::warning("[BrevoMailService] Brevo returned HTTP {$httpCode} for {$toEmail}. Error: {$err}; Response: {$response}");
        return false;
    }
}
