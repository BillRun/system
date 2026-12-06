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

	protected function getCharge($activation, $cycleStart, $cycleEnd, $chargeClass = 'Billrun_Plans_Charge_Arrears_Month') {
		$plan = [
			'cycle' => new FlatMidMonthProrationTestCycle($cycleStart, $cycleEnd),
			'price' => [['from' => 0, 'to' => 'UNLIMITED', 'price' => self::PRICE]],
			'start' => strtotime($activation),
		];
		$charger = new $chargeClass($plan);
		return $charger->getPrice()[0];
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
