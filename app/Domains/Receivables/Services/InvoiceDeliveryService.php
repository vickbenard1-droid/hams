<?php

declare(strict_types=1);

namespace App\Domains\Receivables\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

final class InvoiceDeliveryService
{
    public function deliver(
        int $orgId,
        int $invoiceId,
        string $channel,
        string $recipient,
        ?string $customMessage = null
    ): array {
        $invoice = DB::table('sales_invoices')
            ->where('organisation_id', $orgId)
            ->where('id', $invoiceId)
            ->first();

        if (!$invoice) {
            throw new RuntimeException('Invoice not found for this organisation.');
        }

        $org = DB::table('organisations')->where('id', $orgId)->first();
        $customer = DB::table('customers')->where('id', $invoice->customer_id)->first();

        $orgName = $org->legal_name ?? "Organisation #{$orgId}";
        $customerName = $customer->name ?? 'Valued Customer';
        $invNo = $invoice->invoice_number;
        $currency = $invoice->currency_code;
        $total = $invoice->grand_total;
        $dueDate = $invoice->due_date ?? $invoice->invoice_date;

        $body = "Hello {$customerName},\n\n"
            . "Please find your invoice details from {$orgName}:\n"
            . "Invoice Number: {$invNo}\n"
            . "Invoice Date: {$invoice->invoice_date}\n"
            . "Due Date: {$dueDate}\n"
            . "Total Amount: {$currency} {$total}\n";

        if ($customMessage) {
            $body .= "\nNote: {$customMessage}\n";
        }
        $body .= "\nThank you for your business.\n— {$orgName} (via HAMS Enterprise)";

        if ($channel === 'email') {
            Mail::raw($body, function ($message) use ($recipient, $orgName, $invNo): void {
                $message->to($recipient)->subject("Invoice {$invNo} from {$orgName}");
            });

            return [
                'channel' => 'email',
                'mode' => 'smtp',
                'recipient' => $recipient,
                'invoice_number' => $invNo,
                'status' => 'sent',
            ];
        }

        if ($channel === 'whatsapp') {
            $cleanPhone = preg_replace('/[^0-9]/', '', $recipient);
            if (empty($cleanPhone)) {
                throw new RuntimeException('A valid WhatsApp phone number (with country code, e.g. 2348012345678) is required.');
            }

            $tokenRow = DB::table('system_settings')->where('setting_key', 'whatsapp.access_token')->first();
            $phoneIdRow = DB::table('system_settings')->where('setting_key', 'whatsapp.phone_number_id')->first();

            if ($tokenRow && !empty($tokenRow->setting_value) && $phoneIdRow && !empty($phoneIdRow->setting_value)) {
                $token = $tokenRow->is_encrypted ? Crypt::decryptString($tokenRow->setting_value) : $tokenRow->setting_value;
                $phoneId = $phoneIdRow->setting_value;

                $resp = Http::withToken($token)
                    ->timeout(20)
                    ->post("https://graph.facebook.com/v20.0/{$phoneId}/messages", [
                        'messaging_product' => 'whatsapp',
                        'to' => $cleanPhone,
                        'type' => 'text',
                        'text' => ['body' => $body],
                    ]);

                if (!$resp->successful()) {
                    throw new RuntimeException("WhatsApp Cloud API error ({$resp->status()}): " . $resp->body());
                }

                return [
                    'channel' => 'whatsapp',
                    'mode' => 'cloud_api',
                    'recipient' => $cleanPhone,
                    'invoice_number' => $invNo,
                    'status' => 'sent',
                    'message_id' => $resp->json('messages.0.id'),
                ];
            }

            $waUrl = 'https://wa.me/' . $cleanPhone . '?text=' . rawurlencode($body);

            return [
                'channel' => 'whatsapp',
                'mode' => 'wa_link',
                'recipient' => $cleanPhone,
                'invoice_number' => $invNo,
                'status' => 'ready',
                'whatsapp_url' => $waUrl,
            ];
        }

        throw new RuntimeException('Unsupported delivery channel. Allowed: email, whatsapp.');
    }
}
