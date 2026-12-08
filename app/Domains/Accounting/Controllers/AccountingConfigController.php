<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Controllers;

use App\Domains\Accounting\Models\ChartOfAccount;
use App\Domains\Accounting\Models\ExchangeRate;
use App\Domains\Accounting\Services\NigeriaIfrsCoaTemplateService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AccountingConfigController extends Controller
{
    public function seedNigeriaIfrsCoa(NigeriaIfrsCoaTemplateService $seeder): JsonResponse
    {
        $count = $seeder->seedForCurrentOrganisation();

        return response()->json(['seeded_accounts' => $count], 201);
    }

    public function listAccounts(): JsonResponse
    {
        return response()->json([
            'data' => ChartOfAccount::query()->orderBy('code')->get(),
        ]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer'],
            'code' => ['required', 'string', 'max:30'],
            'name' => ['required', 'string', 'max:200'],
            'account_type' => ['required', 'in:asset,liability,equity,revenue,expense'],
            'normal_balance' => ['required', 'in:debit,credit'],
            'ifrs_classification' => ['required', 'string', 'max:80'],
            'cash_flow_category' => ['sometimes', 'in:operating,investing,financing,cash_equivalent,none'],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'is_control_account' => ['sometimes', 'boolean'],
            'allow_manual_posting' => ['sometimes', 'boolean'],
        ]);

        $account = ChartOfAccount::query()->create($validated);

        return response()->json(['data' => $account], 201);
    }

    public function listExchangeRates(): JsonResponse
    {
        return response()->json([
            'data' => ExchangeRate::query()->orderByDesc('rate_date')->get(),
        ]);
    }

    public function storeExchangeRate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from_currency' => ['required', 'string', 'size:3'],
            'to_currency' => ['required', 'string', 'size:3', 'different:from_currency'],
            'rate' => ['required', 'numeric', 'gt:0'],
            'rate_type' => ['sometimes', 'in:spot,closing,average'],
            'rate_date' => ['required', 'date'],
            'source' => ['sometimes', 'string', 'max:50'],
        ]);

        $fx = ExchangeRate::query()->create([
            'from_currency' => strtoupper($validated['from_currency']),
            'to_currency' => strtoupper($validated['to_currency']),
            'rate' => $validated['rate'],
            'rate_type' => $validated['rate_type'] ?? 'spot',
            'rate_date' => $validated['rate_date'],
            'source' => $validated['source'] ?? 'manual',
        ]);

        return response()->json(['data' => $fx], 201);
    }
}
