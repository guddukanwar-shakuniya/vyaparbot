<?php

namespace App\Services;

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Config;
use Exception;

class EmailService
{
    /**
     * Send an email using custom SMTP configuration
     * 
     * @param array $config Email configuration including host, port, credentials, etc.
     * @return array Result with success status and message
     */
    public function send(array $config): array
    {
        try {
            // Validate required fields
            $required = ['to', 'subject', 'html'];
            foreach ($required as $field) {
                if (empty($config[$field])) {
                    return [
                        'success' => false,
                        'message' => "Missing required field: {$field}"
                    ];
                }
            }

            // Prepare email data
            $to = $config['to'];
            $subject = $config['subject'];
            $html = $config['html'];
            
            // Optional fields
            $fromEmail = $config['from'] ?? $config['email'] ?? env('MAIL_FROM_ADDRESS');
            $fromName = $config['username'] ?? $config['name'] ?? env('MAIL_FROM_NAME');
            
            // SMTP Configuration
            $smtpConfig = [
                'transport' => 'smtp',
                'host' => $config['host'] ?? env('MAIL_HOST'),
                'port' => $config['port'] ?? env('MAIL_PORT'),
                'encryption' => $this->getEncryption($config['security'] ?? env('MAIL_ENCRYPTION')),
                'username' => $config['email'] ?? $config['username'] ?? env('MAIL_USERNAME'),
                'password' => $config['pass'] ?? $config['password'] ?? env('MAIL_PASSWORD'),
                'timeout' => 30,
                'auth_mode' => null,
            ];

            // Add SSL options if needed
            if ($config['useSSL'] ?? false) {
                $smtpConfig['stream'] = [
                    'ssl' => [
                        'verify_peer' => false,
                        'verify_peer_name' => false,
                        'allow_self_signed' => true
                    ]
                ];
            }

            // Log SMTP config (without password)
            Log::info('📧 Sending email with config', [
                'host' => $smtpConfig['host'],
                'port' => $smtpConfig['port'],
                'encryption' => $smtpConfig['encryption'],
                'username' => $smtpConfig['username'],
                'from' => $fromEmail,
                'to' => $to,
                'subject' => $subject
            ]);

            // Create a unique mailer name for this instance
            $mailerName = 'custom_smtp_' . uniqid();
            
            // Temporarily add this mailer to config
            Config::set("mail.mailers.{$mailerName}", $smtpConfig);
            
            // Send email
            Mail::mailer($mailerName)
                ->send([], [], function ($message) use ($to, $subject, $html, $fromEmail, $fromName) {
                    $message->to($to)
                        ->subject($subject)
                        ->html($html)
                        ->from($fromEmail, $fromName);
                });

            // Clean up
            Config::set("mail.mailers.{$mailerName}", null);

            Log::info('✅ Email sent successfully', [
                'to' => $to,
                'subject' => $subject
            ]);

            return [
                'success' => true,
                'message' => 'Email sent successfully',
                'to' => $to,
                'subject' => $subject
            ];

        } catch (Exception $e) {
            Log::error('❌ Failed to send email', [
                'error' => $e->getMessage(),
                'to' => $config['to'] ?? 'unknown',
                'subject' => $config['subject'] ?? 'unknown'
            ]);

            return [
                'success' => false,
                'message' => 'Failed to send email: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Send a test email to verify configuration
     */
    public function testConnection(array $config): array
    {
        $config['subject'] = 'Test Email from Automation System';
        $config['html'] = '<h1>Test Email</h1><p>This is a test email to verify your SMTP configuration.</p><p>Sent at: ' . now() . '</p>';
        
        return $this->send($config);
    }

    /**
     * Convert security type to encryption
     */
    protected function getEncryption($security): ?string
    {
        $security = strtolower($security ?? '');
        
        switch ($security) {
            case 'ssl':
            case 'tls':
                return $security;
            case 'starttls':
                return 'tls';
            case 'none':
            case 'false':
            case 'no':
                return null;
            default:
                // Try to detect from port
                return null;
        }
    }

    /**
     * Validate email configuration
     */
    public function validateConfig(array $config): array
    {
        $errors = [];
        
        // Required fields
        if (empty($config['host'])) {
            $errors[] = 'SMTP host is required';
        }
        
        if (empty($config['port'])) {
            $errors[] = 'SMTP port is required';
        }
        
        if (empty($config['email']) && empty($config['username'])) {
            $errors[] = 'Email username is required';
        }
        
        if (empty($config['pass']) && empty($config['password'])) {
            $errors[] = 'Email password is required';
        }
        
        // Validate email format
        if (!empty($config['from']) && !filter_var($config['from'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Invalid from email address';
        }
        
        return [
            'valid' => empty($errors),
            'errors' => $errors
        ];
    }

    /**
     * Send HTML email with attachments (future enhancement)
     */
    public function sendWithAttachments(array $config, array $attachments = []): array
    {
        // This would be implemented when needed
        return $this->send($config);
    }
}