<?php

/**
 * Flat charges of a cycle that does not start on the 1st (e.g. 15th to 14th)
 * must charge a full cycle as exactly one month, even when the two months it crosses have different day counts.
 */
class FlatMidMonthProrationTest extends \Codeception\Test\Unit {

	/**
	 * @var \UnitTester
	 */
	protected $tester;

	const PRICE = 22.9915;

	public function testFullCycleSeptemberToOctober() {
		$charge = $this->getCharge('2021-04-01', '2021-09-15', '2021-10-15');
		$this->assertEqualsWithDelta(self::PRICE, $charge['value'], 0.000001);
	}

	public function testFullCycleJanuaryToFebruary() {
		$charge = $this->getCharge('2021-04-01', '2022-01-15', '2022-02-15');
		$this->assertEqualsWithDelta(self::PRICE, $charge['value'], 0.000001);
	}

	public function testActivationInTheMiddleOfTheCycle() {
		$charge = $this->getCharge('2021-09-20', '2021-09-15', '2021-10-15');
		$this->assertEqualsWithDelta(self::PRICE * 25 / 30, $charge['value'], 0.000001);
		$this->assertEquals(strtotime('2021-09-20'), $charge['start_date']->sec);
		$this->assertEquals(strtotime('2021-10-15') - 1, $charge['end_date']->sec);
	}

	public function testCalendarCycleIsNotChanged() {
		$charge = $this->getCharge('2021-10-11', '2021-10-01', '2021-11-01');
		$this->assertEqualsWithDelta(self::PRICE * 21 / 31, $charge['value'], 0.000001);
		$this->assertEquals(strtotime('2021-10-11'), $charge['start_date']->sec);
		$this->assertEquals(strtotime('2021-11-01') - 1, $charge['end_date']->sec);
	}

	public function testNotProratedActivationInTheMiddleOfTheCycle() {
		$charge = $this->getCharge('2021-09-20', '2021-09-15', '2021-10-15', 'Billrun_Plans_Charge_Arrears_Notprorated_Month');
		$this->assertEqualsWithDelta(self::PRICE, $charge['value'], 0.000001);
	}

	public function testNotProratedFullCycleJanuaryToFebruary() {
		$charge = $this->getCharge('2021-04-01', '2022-01-15', '2022-02-15', 'Billrun_Plans_Charge_Arrears_Notprorated_Month');
		$this->assertEqualsWithDelta(self::PRICE, $charge['value'], 0.000001);
	}

	public function testNotProratedCalendarCycleIsNotChanged() {
		$charge = $this->getCharge('2021-10-11', '2021-10-01', '2021-11-01', 'Billrun_Plans_Charge_Arrears_Notprorated_Month');
		$this->assertEqualsWithDelta(self::PRICE, $charge['value'], 0.000001);
	}

	public function testPriceTierBeforeTheChange() {
		$charges = $this->getTierCharges('2026-08-20', '2026-09-15', '2026-10-15');
		$this->assertCount(1, $charges);
		$this->assertEqualsWithDelta(50, $charges[0]['value'], 0.000001);
	}

	/**
	 * the tier changes on 20/10: 5 days (15/10 - 19/10) of 50 and 26 days (20/10 - 14/11) of 100
	 */
	public function testPriceTierChangesInsideTheCycle() {
		$charges = $this->getTierCharges('2026-08-20', '2026-10-15', '2026-11-15');
		$this->assertCount(2, $charges);
		$this->assertEqualsWithDelta(50 * 5 / 31, $charges[0]['value'], 0.000001);
		$this->assertEqualsWithDelta(100 * 26 / 31, $charges[1]['value'], 0.000001);
	}

	public function testPriceTierAfterTheChange() {
		$charges = $this->getTierCharges('2026-08-20', '2026-11-15', '2026-12-15');
		$this->assertCount(1, $charges);
		$this->assertEqualsWithDelta(100, $charges[0]['value'], 0.000001);
	}

	/**
	 * calendar cycle keeps the month length fix of Billrun_Plan::getPriceByTariff
	 */
	public function testPriceTierCalendarCycleIsNotChanged() {
		$charges = $this->getTierCharges('2021-08-20', '2021-10-01', '2021-11-01');
		$this->assertCount(2, $charges);
		$this->assertEqualsWithDelta(50 * 19 / 31, $charges[0]['value'], 0.000001);
		$this->assertEqualsWithDelta(100 * 12 / 31, $charges[1]['value'], 0.000001);
	}

	/**
	 * the tariff months are cycles: 25/30 of the activation cycle (20/11 - 14/12) + 1 cycle (15/12 - 14/01) = 1.8333,
	 * so 2 cycles end after 1/6 of the 15/01 - 14/02 cycle
	 */
	public function testPriceTierCountsCycles() {
		$charges = $this->getTierCharges('2025-11-20', '2026-01-15', '2026-02-15');
		$this->assertCount(2, $charges);
		$this->assertEqualsWithDelta(50 / 6, $charges[0]['value'], 0.000001);
		$this->assertEqualsWithDelta(100 * 5 / 6, $charges[1]['value'], 0.000001);
	}

	/**
	 * activated on the cycle start day - the tier changes exactly on the cycle start (15/01)
	 */
	public function testPriceTierChangesOnTheCycleStart() {
		$charges = $this->getTierCharges('2025-11-15', '2026-01-15', '2026-02-15');
		$this->assertEqualsWithDelta(100, array_sum(array_column($charges, 'value')), 0.000001);
	}

	/**
	 * the fraction of the activation cycle is by its own length (31 days), not by the current cycle (28 days):
	 * 1/31 (31/12) + 1 cycle (15/01 - 14/02), the remaining 30/31 is charged in the 15/02 - 14/03 cycle
	 */
	public function testPriceTierActivationCycleFractionByItsOwnLength() {
		$charges = $this->getTierCharges('2026-01-14', '2026-02-15', '2026-03-15');
		$this->assertCount(2, $charges);
		$this->assertEqualsWithDelta(50 * 30 / 31, $charges[0]['value'], 0.000001);
		$this->assertEqualsWithDelta(100 / 31, $charges[1]['value'], 0.000001);
	}

	/**
	 * the line dates of a tier change and of a deactivation inside a mid-month cycle
	 */
	public function testPriceTierAndDeactivationDates() {
		$plan = [
			'cycle' => new FlatMidMonthProrationTestCycle('2026-10-15', '2026-11-15'),
			'price' => [['from' => 0, 'to' => 2, 'price' => 50], ['from' => 2, 'to' => 'UNLIMITED', 'price' => 100]],
			'start' => strtotime('2026-08-20'),
			'end' => strtotime('2026-11-05'),
		];
		$charges = (new Billrun_Plans_Charge_Arrears_Month($plan))->getPrice();
		$this->assertEquals(strtotime('2026-10-20') - 1, $charges[0]['end_date']->sec);
		$this->assertEquals(strtotime('2026-10-20'), $charges[1]['start_date']->sec);
		$this->assertEqualsWithDelta(100 * 16 / 31, $charges[1]['value'], 0.000001);
	}

	/**
	 * activation between the 1st and the cycle start day of the month the cycle ends in
	 */
	public function testNotProratedActivationEarlyInTheMonth() {
		$charge = $this->getCharge('2026-02-01', '2026-01-15', '2026-02-15', 'Billrun_Plans_Charge_Arrears_Notprorated_Month');
		$this->assertEqualsWithDelta(self::PRICE, $charge['value'], 0.000001);
	}

	/**
	 * not prorated tiers change on whole cycles from the activation cycle (15/08 - 14/09)
	 * (a 0 charge of the next tier at the tier edge is returned also in calendar cycles - ignored)
	 */
	public function testNotProratedPriceTier() {
		$class = 'Billrun_Plans_Charge_Arrears_Notprorated_Month';
		foreach ([['2026-09-15', '2026-10-15', 50], ['2026-10-15', '2026-11-15', 100], ['2026-11-15', '2026-12-15', 100]] as [$cycleStart, $cycleEnd, $expected]) {
			$charges = $this->getNonZeroCharges($this->getTierCharges('2026-08-20', $cycleStart, $cycleEnd, $class));
			$this->assertCount(1, $charges, $cycleStart);
			$this->assertEqualsWithDelta($expected, $charges[0]['value'], 0.000001, $cycleStart);
		}
	}

	public function testNotProratedPriceTierActivationEarlyInTheMonth() {
		$charges = $this->getNonZeroCharges($this->getTierCharges('2026-09-05', '2026-10-15', '2026-11-15', 'Billrun_Plans_Charge_Arrears_Notprorated_Month'));
		$this->assertCount(1, $charges);
		$this->assertEqualsWithDelta(100, $charges[0]['value'], 0.000001);
	}

	protected function getNonZeroCharges($charges) {
		return array_values(array_filter($charges, function ($charge) {
			return $charge['value'] != 0;
		}));
	}

	protected function getCharge($activation, $cycleStart, $cycleEnd, $chargeClass = 'Billrun_Plans_Charge_Arrears_Month') {
		return $this->getCharges($activation, $cycleStart, $cycleEnd, [['from' => 0, 'to' => 'UNLIMITED', 'price' => self::PRICE]], $chargeClass)[0];
	}

	/**
	 * 50 for the first 2 months, 100 after them
	 */
	protected function getTierCharges($activation, $cycleStart, $cycleEnd, $chargeClass = 'Billrun_Plans_Charge_Arrears_Month') {
		return $this->getCharges($activation, $cycleStart, $cycleEnd, [['from' => 0, 'to' => 2, 'price' => 50], ['from' => 2, 'to' => 'UNLIMITED', 'price' => 100]], $chargeClass);
	}

	protected function getCharges($activation, $cycleStart, $cycleEnd, $price, $chargeClass = 'Billrun_Plans_Charge_Arrears_Month') {
		$plan = [
			'cycle' => new FlatMidMonthProrationTestCycle($cycleStart, $cycleEnd),
			'price' => $price,
			'start' => strtotime($activation),
		];
		$charger = new $chargeClass($plan);
		return $charger->getPrice();
	}
}

/**
 * Cycle with explicit start/end, independent of the charging day configuration
 */
class FlatMidMonthProrationTestCycle extends Billrun_DataTypes_CycleTime {

	public function __construct($start, $end) {
		$this->start = strtotime($start);
		$this->end = strtotime($end);
		$this->key = date('Ym', $this->end - 1);
	}
}
