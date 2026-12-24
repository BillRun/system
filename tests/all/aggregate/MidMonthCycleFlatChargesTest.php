<?php

/**
 * BRCD-3404 - flat charges (plan / service) of a cycle that does not start on the 1st, when the
 * 2 months the cycle crosses have a different number of days. Before the fix each part of the
 * cycle was divided by the days of its own month: a full cycle was charged 0.985 / 1.015 of the price.
 *
 * billrun.charging_day = 15 in multi day cycle mode (also in this mode the flat charges are
 * calculated on the cycle of billrun.charging_day - the invoicing_day of the account sets only
 * the dates of the invoice):
 * 202610 = 15/09 - 14/10 (30 days), 202611 = 15/10 - 14/11 (31 days), 202612 = 15/11 - 14/12 (30 days).
 */
class MidMonthCycleFlatChargesTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    protected $epsilon = 0.00001;

    protected $previousChargingDay;

    protected $aid;

    protected function _before()
    {
        $this->tester->setTimezone('UTC');
        $this->tester->enableDBModeSettings();
        $this->tester->cleanDB();
        $this->previousChargingDay = $this->tester->setChargingDay(15, true);
        $this->tester->generatePlan(['name' => 'PLAN_3404']);
        $this->tester->generatePlan(['name' => 'PLAN_3404_NP', 'prorated_start' => false, 'prorated_end' => false, 'prorated_termination' => false]);
        $this->tester->generatePlan(['name' => 'PLAN_3404_UP', 'upfront' => true]);
        // 50 in the first 2 months of the subscriber, 100 after them
        $this->tester->generatePlan(['name' => 'PLAN_3404_TIER', 'price' => [
            ['price' => 50, 'from' => 0, 'to' => 2],
            ['price' => 100, 'from' => 2, 'to' => 'UNLIMITED'],
        ]]);
        $this->tester->generateService(['name' => 'SERVICE_3404', 'recurrence' => ['periodicity' => 'month']]);
        $this->createAccount('15');
    }

    protected function _after()
    {
        $this->tester->setChargingDay(...$this->previousChargingDay);
        $this->tester->restoreTimezone();
    }

    public function testFullCycleOfPlanAndService()
    {
        $sid = $this->createSubscriberWithService();
        $this->runCycles('202610', '202611', '202612');

        foreach (['202610', '202611', '202612'] as $stamp) {
            $this->assertCharge(100, $stamp, $sid);
            $this->assertCharge(10, $stamp, $sid, ['type' => 'service']);
        }
    }

    public function testSubscriberStartsOnTheFirstDayOfTheCycle()
    {
        $sid = $this->createSubscriber(['from' => '2026-09-15']);
        $this->runCycles('202610');

        $this->assertCharge(100, '202610', $sid);
    }

    public function testSubscriberStartsInTheMiddleOfTheCycle()
    {
        $sid = $this->createSubscriber(['from' => '2026-09-20']);
        $this->runCycles('202610', '202611');

        $this->assertCharge(100 * 25 / 30, '202610', $sid);
        $this->assertCharge(100, '202611', $sid);
    }

    public function testSubscriberEndsInTheMiddleOfTheCycle()
    {
        $sid = $this->createSubscriber(['to' => '2026-11-05']);
        $this->runCycles('202610', '202611');

        $this->assertCharge(100, '202610', $sid);
        $this->assertCharge(100 * 21 / 31, '202611', $sid);
    }

    public function testNotProratedPlan()
    {
        $sid = $this->createSubscriber(['plan' => 'PLAN_3404_NP', 'from' => '2026-09-20']);
        $this->runCycles('202610', '202611');

        $this->assertCharge(100, '202610', $sid);
        $this->assertCharge(100, '202611', $sid);
    }

    /**
     * the first cycle run has no upfront line of a previous run, so it charges the cycle itself as well
     */
    public function testUpfrontPlan()
    {
        $sid = $this->createSubscriber(['plan' => 'PLAN_3404_UP']);
        $this->runCycles('202610', '202611');

        $this->assertCharge(100, '202610', $sid, ['is_upfront' => false]);
        $this->assertCharge(100, '202610', $sid, ['is_upfront' => true]);
        $this->assertCharge(100, '202611', $sid);
    }

    public function testUpfrontPlanSubscriberStartsInTheMiddleOfTheCycle()
    {
        $sid = $this->createSubscriber(['plan' => 'PLAN_3404_UP', 'from' => '2026-09-20']);
        $this->runCycles('202610', '202611');

        $this->assertCharge(100 * 25 / 30, '202610', $sid, ['is_upfront' => false]);
        $this->assertCharge(100, '202610', $sid, ['is_upfront' => true]);
        $this->assertCharge(100, '202611', $sid);
    }

    public function testPriceTierBeforeTheTierChanges()
    {
        $sid = $this->createSubscriber(['plan' => 'PLAN_3404_TIER', 'from' => '2026-08-20']);
        $this->runCycles('202610');

        $this->assertCharge(50, '202610', $sid);
    }

    /**
     * the tier changes on 20/10: the 2 tiers together cover exactly one cycle
     */
    public function testPriceTierChangesInsideTheCycleCoversOneFullCycle()
    {
        $sid = $this->createSubscriber(['plan' => 'PLAN_3404_TIER', 'from' => '2026-08-20']);
        $this->runCycles('202611');

        $firstTier = $this->tester->grabFromCollection('lines', ['billrun' => '202611', 'sid' => $sid, 'cycle' => 0]);
        $secondTier = $this->tester->grabFromCollection('lines', ['billrun' => '202611', 'sid' => $sid, 'cycle' => 2]);
        $this->assertEqualsWithDelta(1, $firstTier['aprice'] / 50 + $secondTier['aprice'] / 100, $this->epsilon);
    }

    /**
     * the tier changes on 20/10: 5 days (15/10 - 19/10) of 50 and 26 days (20/10 - 14/11) of 100.
     * Fails until it is fixed - the charge is 5/30 + 25/30: the "HACK" in Billrun_Plan::getPriceByTariff
     * moves the tier change by the days of the calendar months (activation month / the month the cycle ends in).
     */
    public function testPriceTierChangesInsideTheCycleIsSplitByDays()
    {
        $sid = $this->createSubscriber(['plan' => 'PLAN_3404_TIER', 'from' => '2026-08-20']);
        $this->runCycles('202611');

        $this->assertCharge(50 * 5 / 31, '202611', $sid, ['cycle' => 0]);
        $this->assertCharge(100 * 26 / 31, '202611', $sid, ['cycle' => 2]);
    }

    public function testAccountWithoutInvoicingDay()
    {
        $this->createAccount(null);
        $sid = $this->createSubscriberWithService();
        $this->runCycles('202610', '202611');

        foreach (['202610', '202611'] as $stamp) {
            $this->assertCharge(100, $stamp, $sid);
            $this->assertCharge(10, $stamp, $sid, ['type' => 'service']);
        }
    }

    public function testAccountWithInvoicingDayOne()
    {
        $this->createAccount('1');
        $sid = $this->createSubscriberWithService();
        $this->runCycles('202610', '202611');

        foreach (['202610', '202611'] as $stamp) {
            $this->assertCharge(100, $stamp, $sid);
            $this->assertCharge(10, $stamp, $sid, ['type' => 'service']);
        }
    }

    /**
     * billrun.charging_day = 1 - the charges of a calendar cycle are not changed by the fix:
     * 202610 = 01/09 - 30/09 (30 days)
     */
    public function testCalendarCycleIsNotChanged()
    {
        $this->tester->setChargingDay(1, true);
        $full = $this->createSubscriberWithService();
        $middle = $this->createSubscriber(['from' => '2026-09-15']);
        $this->runCycles('202610');

        $this->assertCharge(100, '202610', $full);
        $this->assertCharge(10, '202610', $full, ['type' => 'service']);
        $this->assertCharge(100 * 16 / 30, '202610', $middle);
    }

    /**
     * the account the next subscribers are created in and the cycles run on
     * @param string|null $invoicingDay null = an account without invoicing_day
     */
    protected function createAccount($invoicingDay)
    {
        $this->tester->createAccountWithAllMandatoryCustomFields($invoicingDay ? ['invoicing_day' => $invoicingDay] : []);
        $this->aid = $this->tester->getLastEntity()['aid'];
    }

    /**
     * @param array $override by default the subscriber is on PLAN_3404 since 2025-01-01
     * @return int the sid
     */
    protected function createSubscriber(array $override = [])
    {
        $this->tester->generateSubscriber(array_merge(['aid' => $this->aid, 'plan' => 'PLAN_3404', 'from' => '2025-01-01'], $override));
        return $this->tester->getLastEntity()['sid'];
    }

    protected function createSubscriberWithService()
    {
        return $this->createSubscriber(['services' => [['name' => 'SERVICE_3404', 'from' => '2025-01-01', 'to' => '2126-01-01']]]);
    }

    protected function runCycles(...$stamps)
    {
        foreach ($stamps as $stamp) {
            $this->tester->runCycle(['stamp' => $stamp, 'force_accounts' => [$this->aid], 'invoicing_days' => ['15', '1']]);
        }
    }

    /**
     * the subscriber has one line of this kind in the cycle, with the expected charge
     * @param array $line more fields of the line (type is flat by default)
     */
    protected function assertCharge($expected, $stamp, $sid, array $line = [])
    {
        $query = array_merge(['billrun' => $stamp, 'sid' => $sid, 'type' => 'flat'], $line);
        $this->tester->seeNumElementsInCollection('lines', 1, $query);
        $this->assertEqualsWithDelta($expected, $this->tester->grabFromCollection('lines', $query)['aprice'], $this->epsilon, "cycle $stamp");
    }
}
