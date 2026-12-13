<?php

/**
 * Unit tests for Billrun_Calculator_Row_Customerpricing::updateBalance() - the
 * balance is updated during pricing, before the line itself is taxed and rounded
 * (CustomerPricing::applyTaxToRow), so updateBalance() taxes and rounds a copy of
 * the line and the balance must accumulate the rounded charges:
 * balance.cost / balance.totals.<usaget>.cost get the rounded aprice and
 * balance.cost_with_tax / balance.totals.<usaget>.cost_with_tax the rounded final_charge.
 * The line pricing data gets the same rounded final_charge as the balance.
 *
 * The real Billrun_Calculator_Tax::updateRow (rounding included) and
 * Billrun_Balance_Postpaid::buildBalanceUpdateQuery run; the line pricing data,
 * the rate taxes and the balance write are stubbed, so the test does not touch the DB.
 */
class UpdateBalanceRoundingTest extends \Codeception\Test\Unit {

	const USAGET = 'call';

	/**
	 * @var \UnitTester
	 */
	protected $tester;

	protected $epsilon = 0.000001;

	/**
	 * label => [line fields, rounding rules (null - none), tax factors (false - taxing information not found),
	 *           expected balance cost, expected balance cost_with_tax (null - not updated)]
	 * The line is priced 1.755 (aprice) before tax and rounding.
	 */
	protected function getUpdateBalanceTests() {
		$vat = array(0.17); // 1.755 * 1.17 = 2.05335
		$multipleTaxes = array(0.17, 0.05); // 1.755 * 1.22 = 2.1411
		$preTaxed = array('pre_taxed_price' => 2.1411); // the CDR price with the taxes included (aprice = 2.1411 / 1.22)
		$notTaxable = array('not_taxable' => true);
		return array(
			'no rounding rules' => array(array(), null, $vat, 1.755, 2.05335),
			'rounding type None' => array(array(), self::rounding('after_tax', 'None', 2), $vat, 1.755, 2.05335),
			// after tax - final_charge is rounded, aprice is scaled to final_charge / (1 + taxes)
			'after tax up 2 decimals' => array(array(), self::rounding('after_tax', 'up', 2), $vat, 2.06 / 1.17, 2.06),
			'after tax down 1 decimal' => array(array(), self::rounding('after_tax', 'down', 1), $vat, 2 / 1.17, 2),
			'after tax nearest 2 decimals' => array(array(), self::rounding('after_tax', 'nearest', 2), $vat, 2.05 / 1.17, 2.05),
			'empty stage is after tax' => array(array(), array('rounding_type' => 'up', 'rounding_decimals' => 2), $vat, 2.06 / 1.17, 2.06),
			// before tax - aprice is rounded, the tax is calculated on the rounded aprice
			'before tax up 2 decimals' => array(array(), self::rounding('before_tax', 'up', 2), $vat, 1.76, 1.76 * 1.17),
			'before tax down 0 decimals' => array(array(), self::rounding('before_tax', 'down', 0), $vat, 1, 1.17),
			'before tax nearest 1 decimal' => array(array(), self::rounding('before_tax', 'nearest', 1), $vat, 1.8, 1.8 * 1.17),
			// multiple taxes
			'multiple taxes - no rounding rules' => array(array(), null, $multipleTaxes, 1.755, 2.1411),
			'multiple taxes - after tax up 2 decimals' => array(array(), self::rounding('after_tax', 'up', 2), $multipleTaxes, 2.15 / 1.22, 2.15),
			'multiple taxes - after tax nearest 1 decimal' => array(array(), self::rounding('after_tax', 'nearest', 1), $multipleTaxes, 2.1 / 1.22, 2.1),
			'multiple taxes - before tax up 2 decimals' => array(array(), self::rounding('before_tax', 'up', 2), $multipleTaxes, 1.76, 1.76 * 1.22),
			'multiple taxes - before tax down 1 decimal' => array(array(), self::rounding('before_tax', 'down', 1), $multipleTaxes, 1.7, 1.7 * 1.22),
			// pre-priced with the taxes included - final_charge is the CDR price, before tax rounding changes only aprice
			'tax included - no rounding rules' => array($preTaxed, null, $multipleTaxes, 1.755, 2.1411),
			'tax included - after tax up 2 decimals' => array($preTaxed, self::rounding('after_tax', 'up', 2), $multipleTaxes, 2.15 / 1.22, 2.15),
			'tax included - after tax down 1 decimal' => array($preTaxed, self::rounding('after_tax', 'down', 1), $multipleTaxes, 2.1 / 1.22, 2.1),
			'tax included - before tax up 2 decimals' => array($preTaxed, self::rounding('before_tax', 'up', 2), $multipleTaxes, 1.76, 2.1411),
			// not taxable - no tax, aprice is not rounded before tax, final charge is still rounded after tax
			'not taxable - no rounding rules' => array($notTaxable, null, $vat, 1.755, 1.755),
			'not taxable - before tax up 2 decimals' => array($notTaxable, self::rounding('before_tax', 'up', 2), $vat, 1.755, 1.755),
			'not taxable - after tax up 2 decimals' => array($notTaxable, self::rounding('after_tax', 'up', 2), $vat, 1.76, 1.76),
			
		);
	}

	public function testUpdateBalance() {
		foreach ($this->getUpdateBalanceTests() as $label => $test) {
			list($lineFields, $roundingRules, $taxFactors, $expectedCost, $expectedCostWithTax) = $test;
			$balance = $this->getBalance();
			$row = $this->getRow($lineFields, $roundingRules, $taxFactors, $balance);

			$pricingData = $row->updateBalance(null, null, self::USAGET, 10);

			$this->assertCount(1, $balance->updates, "$label - the balance is updated once");
			$inc = $balance->updates[0]['$inc'];
			$this->assertEqualsWithDelta($expectedCost, $inc['balance.cost'] ?? null, $this->epsilon, "$label - balance.cost");
			$this->assertEqualsWithDelta($expectedCost, $inc['balance.totals.' . self::USAGET . '.cost'] ?? null, $this->epsilon, "$label - balance.totals cost");
			if (is_null($expectedCostWithTax)) {
				$this->assertArrayNotHasKey('final_charge', $pricingData, "$label - pricing data final_charge");
				$this->assertArrayNotHasKey('balance.cost_with_tax', $inc, "$label - balance.cost_with_tax");
				$this->assertArrayNotHasKey('balance.totals.' . self::USAGET . '.cost_with_tax', $inc, "$label - balance.totals cost_with_tax");
			} else {
				// the same rounded final_charge goes to the pricing data (realtime rebalance reads it) and to the balance
				$this->assertEqualsWithDelta($expectedCostWithTax, $pricingData['final_charge'] ?? null, $this->epsilon, "$label - pricing data final_charge");
				$this->assertEqualsWithDelta($expectedCostWithTax, $inc['balance.cost_with_tax'] ?? null, $this->epsilon, "$label - balance.cost_with_tax");
				$this->assertEqualsWithDelta($expectedCostWithTax, $inc['balance.totals.' . self::USAGET . '.cost_with_tax'] ?? null, $this->epsilon, "$label - balance.totals cost_with_tax");
			}
		}
	}

	/**
	 * a billrun_pretend line (realtime price quote / rebalance re-pricing) does not update the balance,
	 * its pricing data still gets the rounded final_charge
	 */
	public function testPretendLineDoesNotUpdateBalance() {
		$balance = $this->getBalance();
		$row = $this->getRow(array('billrun_pretend' => true), self::rounding('after_tax', 'up', 2), array(0.17), $balance);

		$pricingData = $row->updateBalance(null, null, self::USAGET, 10);

		$this->assertEmpty($balance->updates, 'a pretend line must not update the balance');
		$this->assertEqualsWithDelta(2.06, $pricingData['final_charge'] ?? null, $this->epsilon, 'final_charge');
	}

	protected static function rounding($stage, $type, $decimals) {
		return array('rounding_stage' => $stage, 'rounding_type' => $type, 'rounding_decimals' => $decimals);
	}

	/**
	 * subscriber balance that captures its update commands instead of writing them to the DB
	 */
	protected function getBalance() {
		return new class(array('aid' => 1, 'sid' => 2, 'usaget' => self::USAGET), array('_id' => new Mongodloid_Id(), 'aid' => 1, 'sid' => 2, 'balance' => array())) extends Billrun_Balance_Postpaid {

			public $updates = array();

			public function __construct($row, $data) {
				$this->row = $row;
				$this->setRawData($data);
			}

			public function update($query, $update) {
				$this->updates[] = $update;
				return true;
			}
		};
	}

	/**
	 * customer pricing row of a 10 seconds call out of any group, priced 1.755,
	 * with the given rounding rules and taxes (built without its constructor - no rate/plan loading)
	 */
	protected function getRow($lineFields, $roundingRules, $taxFactors, $balance) {
		$line = array_merge(array(
			'stamp' => 'unit_stamp',
			'type' => 'unit',
			'usaget' => self::USAGET,
			'usagev' => 10,
			'aid' => 1,
			'sid' => 2,
			'urt' => new Mongodloid_Date(),
			'billrun' => '202501',
			), array_diff_key($lineFields, array('pre_taxed_price' => 1, 'not_taxable' => 1)));
		if (!is_null($roundingRules)) {
			$line['rounding_rules'] = $roundingRules;
		}
		$taxCalc = $this->getTaxCalculator($taxFactors, empty($lineFields['not_taxable']), $lineFields['pre_taxed_price'] ?? null);
		$calculator = new class($taxCalc) {

			protected $taxCalc;

			public function __construct($taxCalc) {
				$this->taxCalc = $taxCalc;
			}

			public function getTaxCalculator() {
				return $this->taxCalc;
			}

		};
		return new class(new Mongodloid_Entity($line), $calculator, $balance) extends Billrun_Calculator_Row_Customerpricing {

			public function __construct($row, $calculator, $balance) {
				$this->row = $row;
				$this->calculator = $calculator;
				$this->balance = $balance;
			}

			protected function getLinePricingData($volume, $usageType, $rate, $plan) {
				return array('aprice' => 1.755, 'out_group' => $volume, 'out_plan' => $volume);
			}
		};
	}

	/**
	 * tax calculator with stubbed taxability and taxes, built without its constructor (no DB)
	 *
	 * @param mixed $taxFactors the factors of the line taxes, false if the taxing information is not found
	 * @param boolean $taxable
	 * @param float $preTaxedPrice the CDR price when it includes the taxes, null if not
	 */
	protected function getTaxCalculator($taxFactors, $taxable, $preTaxedPrice) {
		$calculator = new class extends Billrun_Calculator_Tax_Usage {

			public static $preTaxedPrice = null;
			public $taxFactors = array();
			public $taxable = true;

			public function __construct() {

			}

			protected function isLineTaxable($line) {
				return $this->taxable;
			}

			public static function isLinePreTaxed($line) {
				return !is_null(static::$preTaxedPrice);
			}

			protected function getLinePriceToTax($line) {
				return static::$preTaxedPrice;
			}

			public function getRowTaxData(&$line) {
				if ($this->taxFactors === false) {
					return false;
				}
				$taxes = array();
				$totalAmount = 0;
				foreach ($this->taxFactors as $index => $factor) {
					$amount = $line['aprice'] * $factor;
					$taxes[] = array('tax' => $factor, 'amount' => $amount, 'type' => 'tax' . $index, 'key' => 'TAX' . $index);
					$totalAmount += $amount;
				}
				return array('total_amount' => $totalAmount, 'total_tax' => array_sum($this->taxFactors), 'taxes' => $taxes);
			}
		};
		$calculator->taxFactors = $taxFactors;
		$calculator->taxable = $taxable;
		$calculator::$preTaxedPrice = $preTaxedPrice;
		return $calculator;
	}

}
