<?php

declare(strict_types=1);

namespace App\Support\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Authoritative HAMS Decimal Arithmetic Engine (V3.2).
 *
 * Uses Brick\Math\BigDecimal backed by PHP 8.3 bcmath.
 * PHP float is strictly forbidden for monetary and exchange-rate calculations.
 */
final class DecimalMath
{
    public const MONETARY_SCALE = 4;
    public const INTERMEDIATE_SCALE = 10;
    public const EXCHANGE_RATE_SCALE = 8;

    public static function of(string|int|BigDecimal $value): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value;
        }

        return BigDecimal::of((string) $value);
    }

    public static function round4(string|int|BigDecimal $value): string
    {
        return self::of($value)
            ->toScale(self::MONETARY_SCALE, RoundingMode::HalfUp)
            ->__toString();
    }

    public static function add(string|int|BigDecimal $a, string|int|BigDecimal $b): string
    {
        return self::round4(self::of($a)->plus(self::of($b)));
    }

    public static function sub(string|int|BigDecimal $a, string|int|BigDecimal $b): string
    {
        return self::round4(self::of($a)->minus(self::of($b)));
    }

    public static function mul(string|int|BigDecimal $a, string|int|BigDecimal $b): string
    {
        return self::round4(self::of($a)->multipliedBy(self::of($b)));
    }

    public static function div(string|int|BigDecimal $a, string|int|BigDecimal $b): string
    {
        $divisor = self::of($b);

        if ($divisor->isZero()) {
            throw new InvalidArgumentException('Division by zero in DecimalMath::div().');
        }

        return self::of($a)
            ->dividedBy($divisor, self::MONETARY_SCALE, RoundingMode::HalfUp)
            ->__toString();
    }

    /**
     * Direct Quote Conversion: 1 transaction_currency = exchange_rate * functional_currency.
     */
    public static function convertToFunctional(
        string|int|BigDecimal $transactionAmount,
        string|int|BigDecimal $exchangeRate
    ): string {
        $rate = self::of($exchangeRate);

        if ($rate->isNegativeOrZero()) {
            throw new InvalidArgumentException('Exchange rate must be strictly greater than zero.');
        }

        $intermediate = self::of($transactionAmount)
            ->multipliedBy($rate)
            ->toScale(self::INTERMEDIATE_SCALE, RoundingMode::HalfUp);

        return self::round4($intermediate);
    }

    /**
     * Verifies exact functional-currency double-entry balance (0.0000 variance).
     *
     * @param  array<int, string|int|BigDecimal>  $debits
     * @param  array<int, string|int|BigDecimal>  $credits
     */
    public static function isBalanced(array $debits, array $credits): bool
    {
        $totalDebit = BigDecimal::zero();
        foreach ($debits as $debit) {
            $d = self::of($debit);
            if ($d->isNegative()) {
                throw new InvalidArgumentException('Negative debit amount is forbidden.');
            }
            $totalDebit = $totalDebit->plus($d);
        }

        $totalCredit = BigDecimal::zero();
        foreach ($credits as $credit) {
            $c = self::of($credit);
            if ($c->isNegative()) {
                throw new InvalidArgumentException('Negative credit amount is forbidden.');
            }
            $totalCredit = $totalCredit->plus($c);
        }

        return $totalDebit
            ->toScale(self::MONETARY_SCALE, RoundingMode::HalfUp)
            ->isEqualTo($totalCredit->toScale(self::MONETARY_SCALE, RoundingMode::HalfUp));
    }
}
