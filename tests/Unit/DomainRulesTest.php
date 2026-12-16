<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Fee;
use App\Domain\Flow;
use App\Domain\PostgresConcurrencyErrorDetector;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DomainRulesTest extends TestCase
{
    #[DataProvider('fees')]
    public function test_integer_fee(int $amount, int $fee): void
    {
        $this->assertSame($fee, Fee::forAmount($amount));
    }

    public static function fees(): array
    {
        return [[1,0],[19,0],[20,1],[39,1],[40,1],[59,1],[60,2],[1020,26],[10000000000000,250000000000]];
    }

    #[DataProvider('invalidAmounts')]
    public function test_fee_outside_bounds(int $amount): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Fee::forAmount($amount);
    }

    public static function invalidAmounts(): array
    {
        return [[0],[-1],[10000000000001],[PHP_INT_MAX]];
    }

    #[DataProvider('transitions')]
    public function test_allowed_state_transitions(string $from, string $event, string $to): void
    {
        $this->assertSame($to, Flow::next($from,$event));
    }

    public static function transitions(): array
    {
        return [
            ['Pending','lock','Escrow_Locked'], ['Escrow_Locked','deliver','Delivered'],
            ['Escrow_Locked','cancel','Cancelled'], ['Escrow_Locked','dispute','Disputed'],
            ['Delivered','complete','Completed'], ['Delivered','dispute','Disputed'],
            ['Disputed','refund','Refunded'], ['Disputed','release','Completed'],
        ];
    }

    #[DataProvider('invalidTransitions')]
    public function test_forbidden_state_transitions(string $state,string $event): void
    {
        $this->expectException(ConflictHttpException::class);
        Flow::next($state,$event);
    }

    public static function invalidTransitions(): array
    {
        return [['Pending','deliver'],['Escrow_Locked','complete'],['Delivered','cancel'],['Completed','complete'],['Cancelled','deliver'],['Refunded','release'],['Bad','lock']];
    }

    public function test_sqlstate_recognition_independent_of_message(): void
    {
        $detector = new PostgresConcurrencyErrorDetector();
        $deadlock = new class('other language') extends PDOException {
            public function __construct(string $message) { parent::__construct($message); $this->code='40P01'; }
        };
        $this->assertTrue($detector->causedByConcurrencyError(new \RuntimeException('wrapper',0,$deadlock)));
        $this->assertTrue($detector->causedByConcurrencyError(new PDOException('other language',40001)));
        $this->assertFalse($detector->causedByConcurrencyError(new PDOException('constraint violation',23514)));
    }
}
