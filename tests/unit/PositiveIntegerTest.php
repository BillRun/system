<?php

/**
 * Unit tests for the positive integer checks of Billrun_Util (BRCD-5618). Pure logic, no DB / config access.
 *   - isPositiveIntegerValue: checks the value only - an int or a digits-only string, greater than zero
 *   - isPositiveInteger: checks the type too - an int type greater than zero
 */
class PositiveIntegerTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    /**
     * label => [input, expected isPositiveIntegerValue, expected isPositiveInteger]
     */
    private function positiveIntegerCases()
    {
        return [
            'int'                      => [12, true, true],
            'int one'                  => [1, true, true],
            'digits-only string'       => ['12', true, false],
            'string with leading zero' => ['012', true, false],
            'max int'                  => [PHP_INT_MAX, true, true],
            'digits longer than int'   => ['99999999999999999999', true, false],
            'zero'                     => [0, false, false],
            'zero string'              => ['0', false, false],
            'negative int'             => [-1, false, false],
            'negative string'          => ['-1', false, false],
            'float'                    => [1.5, false, false],
            'whole float'              => [12.0, false, false],
            'fraction string'          => ['1.5', false, false],
            'whole fraction string'    => ['12.0', false, false],
            'exponent string'          => ['1e3', false, false],
            'string with spaces'       => [' 12 ', false, false],
            'string with letters'      => ['12a', false, false],
            'empty string'             => ['', false, false],
            'true'                     => [true, false, false],
            'false'                    => [false, false, false],
            'null'                     => [null, false, false],
            'array'                    => [[12], false, false],
        ];
    }

    public function testPositiveIntegerChecks()
    {
        foreach ($this->positiveIntegerCases() as $label => $case) {
            list($input, $expectedValue, $expectedInteger) = $case;
            $this->assertSame($expectedValue, Billrun_Util::isPositiveIntegerValue($input), "isPositiveIntegerValue - $label");
            $this->assertSame($expectedInteger, Billrun_Util::isPositiveInteger($input), "isPositiveInteger - $label");
        }
    }
}
