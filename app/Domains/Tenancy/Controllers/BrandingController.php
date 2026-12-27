<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BrandingController extends Controller
{
    public function show(): JsonResponse
    {
        $keys = [
            'branding.app_name',
            'branding.tagline',
            'branding.logo_url',
            'branding.primary_color',
            'branding.invoice_footer',
        ];

        $rows = DB::table('system_settings')
            ->whereIn('setting_key', $keys)
            ->get()
            ->keyBy('setting_key');

        return response()->json([
            'data' => [
                'app_name' => $rows->get('branding.app_name')->setting_value ?? 'HAMS Enterprise',
                'tagline' => $rows->get('branding.tagline')->setting_value ?? 'Hybrid Accounting Management System',
                'logo_url' => $rows->get('branding.logo_url')->setting_value ?? '',
                'primary_color' => $rows->get('branding.primary_color')->setting_value ?? '#059669',
                'invoice_footer' => $rows->get('branding.invoice_footer')->setting_value ?? 'Thank you for your business.',
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_super_admin, 403, 'Super Administrator privileges required.');

        $validated = $request->validate([
            'app_name' => ['required', 'string', 'max:100'],
            'tagline' => ['nullable', 'string', 'max:160'],
            'logo_url' => ['nullable', 'string', 'max:500000'],
            'primary_color' => ['nullable', 'string', 'max:20'],
            'invoice_footer' => ['nullable', 'string', 'max:300'],
        ]);

        foreach ($validated as $field => $val) {
            DB::table('system_settings')->updateOrInsert(
                ['setting_key' => "branding.{$field}"],
                [
                    'setting_value' => (string) ($val ?? ''),
                    'is_encrypted' => false,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }

        return $this->show();
    }
}
