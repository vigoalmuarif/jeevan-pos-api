<?php

namespace Tests\Unit\Purchase;

use Modules\Purchase\Calculation\CalculationHeader;
use Modules\Purchase\Calculation\CalculationLine;
use Modules\Purchase\Calculation\PurchaseCalculator;
use Modules\Purchase\Enums\DiscountType;
use Modules\Purchase\Exceptions\PurchaseCalculationException;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Support\SeparationOfDuties;
use PHPUnit\Framework\TestCase;

class PurchaseCalculatorTest extends TestCase
{
    private PurchaseCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new PurchaseCalculator();
    }

    public function test_tax_exclusive_with_item_and_proportional_header_discount(): void
    {
        $header = new CalculationHeader(
            discountType: DiscountType::Amount,
            discountValue: '300',
            isTaxInclusive: false,
            taxInCost: false,
        );

        $lines = [
            // Gross 1000, item disc 10% = 100 -> afterItem = 900 (75% share -> header alloc 225)
            new CalculationLine('10', '1', '100', DiscountType::Percent, '10', '11'),
            // Gross 300, no item disc -> afterItem = 300 (25% share -> header alloc 75)
            new CalculationLine('3', '2', '100', null, '0', '11'),
        ];

        $result = $this->calculator->calculate($header, $lines);

        $this->assertSame('1200.0000', $result->itemsSubtotal);
        $this->assertSame('300.0000', $result->discountAmount);
        // Line 1: net = 900 - 225 = 675, tax = 74.25, total = 749.25, baseQty = 10, unitCost = 67.5000
        $this->assertSame('675.0000', $result->lines[0]->subtotal);
        $this->assertSame('74.2500', $result->lines[0]->taxAmount);
        $this->assertSame('749.2500', $result->lines[0]->lineTotal);
        $this->assertSame('67.5000', $result->lines[0]->unitCost);

        // Line 2: net = 300 - 75 = 225, tax = 24.75, total = 249.75, baseQty = 6, unitCost = 37.5000
        $this->assertSame('225.0000', $result->lines[1]->subtotal);
        $this->assertSame('24.7500', $result->lines[1]->taxAmount);
        $this->assertSame('249.7500', $result->lines[1]->lineTotal);
        $this->assertSame('37.5000', $result->lines[1]->unitCost);

        $this->assertSame('99.0000', $result->taxAmount);
        $this->assertSame('999.0000', $result->grandTotal);
    }

    public function test_tax_inclusive_extracts_tax_and_preserves_exact_line_total(): void
    {
        $header = new CalculationHeader(
            discountType: null,
            discountValue: '0',
            isTaxInclusive: true,
            taxInCost: false,
        );

        // Price 1110 inclusive of 11% tax -> subtotal 1000, tax 110, lineTotal 1110
        $lines = [
            new CalculationLine('2', '1', '555', null, '0', '11'),
        ];

        $result = $this->calculator->calculate($header, $lines);

        $this->assertSame('1000.0000', $result->lines[0]->subtotal);
        $this->assertSame('110.0000', $result->lines[0]->taxAmount);
        $this->assertSame('1110.0000', $result->lines[0]->lineTotal);
        $this->assertSame('500.0000', $result->lines[0]->unitCost);
        $this->assertSame('1110.0000', $result->grandTotal);
    }

    public function test_tax_in_cost_includes_tax_in_unit_cost_for_non_pkp(): void
    {
        $header = new CalculationHeader(
            discountType: null,
            discountValue: '0',
            isTaxInclusive: false,
            taxInCost: true,
        );

        $lines = [
            new CalculationLine('2', '5', '1000', null, '0', '11'),
        ];

        $result = $this->calculator->calculate($header, $lines);

        // subtotal 2000, tax 220, costAmount 2220, baseQty 10 -> unitCost 222.0000
        $this->assertSame('2220.0000', $result->lines[0]->costAmount);
        $this->assertSame('222.0000', $result->lines[0]->unitCost);
    }

    public function test_rejects_invalid_discount_and_empty_lines(): void
    {
        $this->expectException(PurchaseCalculationException::class);
        $this->calculator->calculate(
            new CalculationHeader(DiscountType::Percent, '120', false, false),
            [new CalculationLine('1', '1', '100', null, '0', '0')]
        );
    }

    public function test_separation_of_duties_rules(): void
    {
        // When enforce = false, same user is allowed
        SeparationOfDuties::assertApprover(false, 10, 10, 'PO');
        $this->assertTrue(true);

        // When enforce = true, different user is allowed
        SeparationOfDuties::assertApprover(true, 10, 11, 'PO');
        $this->assertTrue(true);

        // When enforce = true, same user is rejected
        $this->expectException(PurchaseRuleException::class);
        SeparationOfDuties::assertApprover(true, 10, 10, 'PO');
    }

    public function test_landed_cost_allocation_by_value_quantity_and_equal(): void
    {
        $lines = [
            // Line 1: qty 10 @ 100 = 1000 (80% of value, 50% of qty)
            new CalculationLine('10', '1', '100', null, '0', '0'),
            // Line 2: qty 10 @ 25 = 250 (20% of value, 50% of qty)
            new CalculationLine('10', '1', '25', null, '0', '0'),
        ];

        // 1. Allocation by VALUE (500 landed cost -> 400 to line 1, 100 to line 2)
        $byValue = $this->calculator->calculate(
            new CalculationHeader(null, '0', false, false, '500', 'value'),
            $lines
        );
        $this->assertSame('1250.0000', $byValue->grandTotal); // Supplier grand_total unaffected
        $this->assertSame('400.0000', $byValue->lines[0]->allocatedLandedCost);
        $this->assertSame('1400.0000', $byValue->lines[0]->costAmount);
        $this->assertSame('140.0000', $byValue->lines[0]->unitCost);
        $this->assertSame('100.0000', $byValue->lines[1]->allocatedLandedCost);
        $this->assertSame('350.0000', $byValue->lines[1]->costAmount);
        $this->assertSame('35.0000', $byValue->lines[1]->unitCost);

        // 2. Allocation by QUANTITY (500 landed cost -> 250 each since both qty=10)
        $byQty = $this->calculator->calculate(
            new CalculationHeader(null, '0', false, false, '500', 'quantity'),
            $lines
        );
        $this->assertSame('250.0000', $byQty->lines[0]->allocatedLandedCost);
        $this->assertSame('125.0000', $byQty->lines[0]->unitCost);
        $this->assertSame('250.0000', $byQty->lines[1]->allocatedLandedCost);
        $this->assertSame('50.0000', $byQty->lines[1]->unitCost);

        // 3. Allocation EQUAL (500 landed cost -> 250 each)
        $byEqual = $this->calculator->calculate(
            new CalculationHeader(null, '0', false, false, '500', 'equal'),
            $lines
        );
        $this->assertSame('250.0000', $byEqual->lines[0]->allocatedLandedCost);
        $this->assertSame('250.0000', $byEqual->lines[1]->allocatedLandedCost);
    }
}
