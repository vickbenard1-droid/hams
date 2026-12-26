<?php

declare(strict_types=1);

namespace Tests\Feature;

use Database\Seeders\HamsFoundationSeeder;
use Database\Seeders\HamsRbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class InvoiceDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_and_whatsapp_invoice_delivery(): void
    {
        $this->seed(HamsFoundationSeeder::class);
        $this->seed(HamsRbacSeeder::class);
        Mail::fake();

        $auth = $this->postJson('/api/v1/auth/register', [
            'name' => 'Billing Officer',
            'email' => 'billing_' . uniqid() . '@hams.test',
            'password' => 'StrongPass#2026!',
        ])->assertCreated();

        $token = $auth->json('token');
        $tenantId = (int) $auth->json('tenant.id');
        $orgId = (int) $this->withToken($token)
            ->postJson('/api/v1/organisations', ['legal_name' => 'Delivery Corp Ltd'])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)
            ->postJson("/api/v1/organisations/{$orgId}/accounting/coa/seed-nigeria-ifrs")
            ->assertCreated();

        $arAccId = DB::table('chart_of_accounts')->where('organisation_id', $orgId)->where('code', '1100')->value('id');
        $custId = DB::table('customers')->insertGetId([
            'tenant_id' => $tenantId,
            'organisation_id' => $orgId,
            'code' => 'CUST-DEL-1',
            'name' => 'Victoria Island Client Ltd',
            'currency_code' => 'NGN',
            'receivable_account_id' => $arAccId,
            'payment_terms_days' => 30,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $invoiceId = DB::table('sales_invoices')->insertGetId([
            'uuid' => (string) str()->uuid(),
            'tenant_id' => $tenantId,
            'organisation_id' => $orgId,
            'customer_id' => $custId,
            'invoice_number' => 'INV-2026-0001',
            'invoice_date' => '2026-12-26',
            'due_date' => '2027-01-25',
            'currency_code' => 'NGN',
            'exchange_rate' => '1.00000000',
            'subtotal' => '100000.0000',
            'tax_total' => '7500.0000',
            'grand_total' => '107500.0000',
            'amount_paid' => '0.0000',
            'balance_due' => '107500.0000',
            'status' => 'posted',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($token)
            ->getJson("/api/v1/organisations/{$orgId}/receivables/invoices")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withToken($token)
            ->postJson("/api/v1/organisations/{$orgId}/receivables/invoices/{$invoiceId}/deliver", [
                'channel' => 'email',
                'recipient' => 'client@example.com',
            ])
            ->assertOk()
            ->assertJsonPath('data.channel', 'email')
            ->assertJsonPath('data.status', 'sent');

        $wa = $this->withToken($token)
            ->postJson("/api/v1/organisations/{$orgId}/receivables/invoices/{$invoiceId}/deliver", [
                'channel' => 'whatsapp',
                'recipient' => '+234 801 234 5678',
            ])
            ->assertOk()
            ->assertJsonPath('data.channel', 'whatsapp')
            ->assertJsonPath('data.mode', 'wa_link');

        $this->assertStringContainsString('https://wa.me/2348012345678', (string) $wa->json('data.whatsapp_url'));
    }
}
