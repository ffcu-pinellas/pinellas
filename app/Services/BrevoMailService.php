<?php

namespace App\Services;

class BrevoMailService
{
    const VERIFIED_SENDER_EMAIL = 'devonbrown0122@gmail.com';

    /**
     * Send email using Resend REST API (primary) with fallback to Brevo REST API.
     * Both work over HTTPS port 443 with strict non-blocking timeouts.
     */
    public static function send($toEmail, $subject, $htmlContent, $senderName = 'Online Banking', $replyToEmail = null, array $attachments = [])
    {
        try {
            \Illuminate\Support\Facades\Mail::html($htmlContent, function ($message) use ($toEmail, $subject, $replyToEmail) {
                $message->to($toEmail)->subject($subject);
                if ($replyToEmail) $message->replyTo($replyToEmail);
            });
            return true;
        } catch (\Throwable $e) {
            \Log::warning("[BrevoMailService] Mail send failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Direct Brevo API call over HTTPS port 443
     */
    public static function sendBrevoDirect($toEmail, $subject, $htmlContent, $senderName = 'Online Banking', $replyToEmail = null, array $attachments = [])
    {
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
            \Log::info("[BrevoMailService] Brevo API: Email dispatched successfully to $toEmail (Subject: $subject).");
            return true;
        }

        \Log::warning("[BrevoMailService] Brevo API returned HTTP $httpCode: $response");
        return false;
    }

    /**
     * Send any Mailable or MailMessage instance via Resend then Brevo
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
                    $subject = $built->subject ?? ($mailable->subject ?? 'Official Banking Notification');
                } catch (\Throwable $be) {}
            }

            if (empty($html)) {
                return false;
            }

            \Illuminate\Support\Facades\Mail::html($html, function ($message) use ($toEmail, $subject) {
                $message->to($toEmail)->subject($subject);
            });
            return true;
        } catch (\Throwable $e) {
            \Log::warning("[BrevoMailService] Mail sendMailable failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Send email using $details array formatted for backend.mail.user-mail-send
     */
    public static function sendDetails($toEmail, array $details): bool
    {
        try {
            $subject = $details['subject'] ?? 'Official Account Notification';
            $replyTo = $details['support_email'] ?? $details['from_email'] ?? null;

            $html = view('backend.mail.user-mail-send', ['details' => $details])->render();

            \Illuminate\Support\Facades\Mail::html($html, function ($message) use ($toEmail, $subject, $replyTo) {
                $message->to($toEmail)->subject($subject);
                if ($replyTo) $message->replyTo($replyTo);
            });
            return true;
        } catch (\Throwable $e) {
            \Log::error("[BrevoMailService] sendDetails error: " . $e->getMessage());
            return false;
        }
    }
}
