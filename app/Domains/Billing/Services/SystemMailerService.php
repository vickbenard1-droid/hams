<?php

declare(strict_types=1);

namespace App\Domains\Billing\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class SystemMailerService
{
    public function applyRuntimeSmtpConfig(): void
    {
        $smtpRows = DB::table('system_settings')
            ->whereIn('setting_key', [
                'smtp.host',
                'smtp.port',
                'smtp.username',
                'smtp.password',
                'smtp.encryption',
                'smtp.from_address',
                'smtp.from_name',
            ])
            ->get()
            ->keyBy('setting_key');

        if (!$smtpRows->has('smtp.host') || empty($smtpRows->get('smtp.host')->setting_value)) {
            return;
        }

        $enc = $smtpRows->get('smtp.encryption')->setting_value ?? 'tls';
        $passRow = $smtpRows->get('smtp.password');
        $pass = ($passRow && !empty($passRow->setting_value))
            ? ($passRow->is_encrypted ? Crypt::decryptString($passRow->setting_value) : $passRow->setting_value)
            : null;

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $smtpRows->get('smtp.host')->setting_value,
            'mail.mailers.smtp.port' => (int) ($smtpRows->get('smtp.port')->setting_value ?? 587),
            'mail.mailers.smtp.username' => $smtpRows->get('smtp.username')->setting_value ?: null,
            'mail.mailers.smtp.password' => $pass,
            'mail.mailers.smtp.encryption' => $enc === 'none' ? null : $enc,
            'mail.from.address' => $smtpRows->get('smtp.from_address')->setting_value ?: config('mail.from.address'),
            'mail.from.name' => $smtpRows->get('smtp.from_name')->setting_value ?: config('mail.from.name'),
        ]);
    }

    public function sendWelcomeEmail(string $toEmail, string $userName): void
    {
        $appName = DB::table('system_settings')->where('setting_key', 'branding.app_name')->value('setting_value') ?: 'HAMS Enterprise';
        $appUrl = (string) config('app.url', 'https://ham.solidschooldigitals.xyz');

        $body = "Hello {$userName},\n\n"
            . "Welcome to {$appName}!\n\n"
            . "Your account has been created successfully. You can sign in anytime at:\n"
            . "{$appUrl}\n\n"
            . "You can explore your executive dashboard and modules immediately. To unlock full accounting, invoicing, payroll, and reporting operations, open 'Subscription & Billing' from your sidebar to activate a plan.\n\n"
            . "Best regards,\nThe {$appName} Team";

        $this->safeSend($toEmail, "Welcome to {$appName}!", $body);
    }

    public function sendSubscriptionEncouragementEmail(string $toEmail, string $userName): void
    {
        $appName = DB::table('system_settings')->where('setting_key', 'branding.app_name')->value('setting_value') ?: 'HAMS Enterprise';
        $appUrl = (string) config('app.url', 'https://ham.solidschooldigitals.xyz');

        $plans = DB::table('subscription_plans')
            ->where('is_active', true)
            ->orderBy('price')
            ->get();

        $planLines = '';
        foreach ($plans as $p) {
            $price = number_format((float) $p->price, 2);
            $planLines .= "- {$p->name}: {$p->currency_code} {$price} / {$p->billing_cycle}\n";
        }

        $body = "Hello {$userName},\n\n"
            . "Ready to unlock the full power of {$appName}?\n\n"
            . "While you can explore your dashboard in Read-Only Preview Mode right now, activating a subscription unlocks:\n"
            . "• Full Double-Entry General Ledger & Automated Journal Posting\n"
            . "• Multi-Currency Sales Invoices, Email & WhatsApp Delivery\n"
            . "• Bank Reconciliation, Inventory (FIFO), Fixed Assets & Payroll\n"
            . "• IFRS Financial Reports (CSV/Excel & Statutory PDF) & AI Financial Advisor\n\n"
            . ($planLines !== '' ? "Available Plans:\n{$planLines}\n" : '')
            . "Sign in at {$appUrl}, click 'Subscription & Billing' in your sidebar, and pay securely via Paystack, Stripe, or Bank Transfer to get started today.\n\n"
            . "Best regards,\nThe {$appName} Team";

        $this->safeSend($toEmail, "Unlock Your {$appName} Workspace — Choose a Plan Today", $body);
    }

    public function sendSubscriptionActivatedEmail(
        string $toEmail,
        string $userName,
        string $planName,
        string $validUntil,
        string $paymentMethod,
        string $reference
    ): void {
        $appName = DB::table('system_settings')->where('setting_key', 'branding.app_name')->value('setting_value') ?: 'HAMS Enterprise';
        $methodLabel = strtoupper(str_replace('_', ' ', $paymentMethod));

        $body = "Hello {$userName},\n\n"
            . "Your {$appName} subscription is now ACTIVE!\n\n"
            . "Subscription Details:\n"
            . "- Plan: {$planName}\n"
            . "- Payment Method: {$methodLabel}\n"
            . "- Reference: {$reference}\n"
            . "- Valid Until: {$validUntil}\n\n"
            . "Your full workspace is now unlocked for accounting, invoicing, banking, payroll, tax, and AI advisory.\n\n"
            . "Thank you for choosing {$appName}!";

        $this->safeSend($toEmail, "Subscription Activated — {$planName} ({$appName})", $body);
    }

    public function sendPasswordResetEmail(string $toEmail, string $userName, string $resetToken): void
    {
        $appName = DB::table('system_settings')->where('setting_key', 'branding.app_name')->value('setting_value') ?: 'HAMS Enterprise';
        $appUrl = rtrim((string) config('app.url', 'https://ham.solidschooldigitals.xyz'), '/');
        $resetUrl = $appUrl . '/#hams_reset_token=' . urlencode($resetToken) . '&email=' . urlencode($toEmail);

        $body = "Hello {$userName},\n\n"
            . "We received a request to reset your {$appName} password.\n\n"
            . "Click the link below to create a new password (valid for 60 minutes):\n"
            . "{$resetUrl}\n\n"
            . "Or enter this reset token manually on the Reset Password screen:\n"
            . "{$resetToken}\n\n"
            . "If you did not request a password reset, you can safely ignore this email.\n\n"
            . "Best regards,\nThe {$appName} Team";

        $this->safeSend($toEmail, "Reset Your {$appName} Password", $body);
    }

    private function safeSend(string $toEmail, string $subject, string $body): void
    {
        try {
            $this->applyRuntimeSmtpConfig();
            Mail::raw($body, function ($message) use ($toEmail, $subject): void {
                $message->to($toEmail)->subject($subject);
            });
        } catch (Throwable $e) {
            Log::warning('SystemMailerService failed to send email', [
                'to' => $toEmail,
                'subject' => $subject,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
