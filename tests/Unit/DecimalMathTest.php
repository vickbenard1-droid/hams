<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Money\DecimalMath;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DecimalMathTest extends TestCase
{
    public function test_prevents_floating_point_drift(): void
    {
        $this->assertSame('0.3000', DecimalMath::add('0.1', '0.2'));
        $this->assertSame('107500.0000', DecimalMath::add('100000', '7500'));
    }

    public function test_half_up_rounding_precision(): void
    {
        $this->assertSame('33333.3333', DecimalMath::div('100000', '3'));
        $this->assertSame('10.0005', DecimalMath::round4('10.00045'));
    }

    public function test_direct_quote_fx_conversion_to_functional_currency(): void
    {
        // USD 1,000 @ NGN 1,520.00000000 = NGN 1,520,000.0000
        $this->assertSame(
            '1520000.0000',
            DecimalMath::convertToFunctional('1000.0000', '1520.00000000')
        );
    }

    public function test_rejects_zero_or_negative_exchange_rate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DecimalMath::convertToFunctional('100', '0');
    }

    public function test_functional_currency_double_entry_balance_check(): void
    {
        $this->assertTrue(DecimalMath::isBalanced(['107500.0000'], ['100000.0000', '7500.0000']));
        $this->assertFalse(DecimalMath::isBalanced(['10000.0000'], ['9999.9900']));
    }

    public function test_rejects_negative_journal_amounts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DecimalMath::isBalanced(['-100.0000'], ['100.0000']);
    }
}
