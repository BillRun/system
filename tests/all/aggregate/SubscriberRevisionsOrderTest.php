<?php

/**
 *  cycle of subscribers that got a new revision in the middle of the cycle, the new
 * revision adds a service.
 * The cycle keeps the revisions of all the subscribers of the page in one list, and the sort of that
 * list does not keep the order of the revisions when the list has 17 revisions or more (PHP 7).
 * Before the fix: the revisions of a subscriber were not sorted again by their "from"
 * (Billrun_Cycle_Account::constructRecords), so the new revision was handled before the old one
 * and the service that it added was not charged.
 */
class SubscriberRevisionsOrderTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    protected $epsilon = 0.00001;

    // 1 account revision + 2 revisions for every subscriber = 21 revisions in the cycle
    const SUBSCRIBERS = 10;

    const PLAN = 'PLAN_NTPLS60';
    const OLD_SERVICE = 'SERVICE_NTPLS60_OLD';
    const ADDED_SERVICE = 'SERVICE_NTPLS60_ADDED';

    const FIRST_REVISION_FROM = '2025-08-17T13:54:20Z';
    const SECOND_REVISION_FROM = '2025-11-14T07:18:48Z';
    const SERVICES_TO = '2125-01-01T00:00:00Z';

    public $defaultOptions = array(
        "type" => "customer",
        "stamp" => "202512",
        "page" => 0,
        "size" => 100,
        'fetchonly' => true,
        'generate_pdf' => 0,
    );

    protected function _before()
    {
        $this->tester->setTimezone('UTC');
        $this->tester->enableDBModeSettings();
        $this->tester->cleanDB();
    }

    protected function _after()
    {
        $this->tester->restoreTimezone();
    }

    /**
     * every subscriber has the old service from before the cycle, and a second revision in the
     * middle of the cycle that adds another service - both services are charged for every subscriber
     */
    public function testServiceAddedInTheMiddleOfTheCycleIsCharged()
    {
        $this->tester->generatePlan(['name' => self::PLAN, 'prorated_start' => false, 'prorated_end' => false, 'prorated_termination' => false]);
        $this->tester->generateService(['name' => self::OLD_SERVICE, 'prorated' => false]);
        $this->tester->generateService(['name' => self::ADDED_SERVICE, 'prorated' => false, 'price' => [['from' => 0, 'to' => 'UNLIMITED', 'price' => 20]]]);
        $this->tester->createAccountWithAllMandatoryCustomFields();
        $aid = json_decode($this->tester->grabResponse(), true)['entity']['aid'];

        $sids = [];
        for ($i = 1; $i <= self::SUBSCRIBERS; $i++) {
            $oldService = ['name' => self::OLD_SERVICE, 'from' => self::FIRST_REVISION_FROM, 'to' => self::SERVICES_TO, 'service_id' => 6000 + $i];
            $addedService = ['name' => self::ADDED_SERVICE, 'from' => self::SECOND_REVISION_FROM, 'to' => self::SERVICES_TO, 'service_id' => 6100 + $i];
            $this->tester->generateSubscriber(['aid' => $aid, 'plan' => self::PLAN, 'from' => self::FIRST_REVISION_FROM, 'services' => [$oldService]]);
            $sid = json_decode($this->tester->grabResponse(), true)['entity']['sid'];
            $response = $this->tester->sendBillapiCloseandnew('subscribers',
                ['sid' => $sid, 'type' => 'subscriber', 'effective_date' => self::SECOND_REVISION_FROM],
                ['from' => self::SECOND_REVISION_FROM, 'services' => [$oldService, $addedService]]);
            $this->assertEquals(1, $response['status'] ?? 0, 'closeandnew of sid ' . $sid . ': ' . json_encode($response));
            $sids[] = $sid;
        }
        // both revisions of every subscriber are in the cycle
        $this->tester->seeNumElementsInCollection('subscribers', self::SUBSCRIBERS * 2, ['aid' => $aid, 'type' => 'subscriber']);

        $this->defaultOptions['force_accounts'] = [$aid];
        $this->tester->runCycle($this->defaultOptions);

        $this->assertServiceIsChargedOnce(self::OLD_SERVICE, 10, $sids);
        $this->assertServiceIsChargedOnce(self::ADDED_SERVICE, 20, $sids);
        $this->tester->seeNumElementsInCollection('lines', self::SUBSCRIBERS, ['aid' => $aid, 'billrun' => '202512', 'type' => 'flat', 'aprice' => 100]);
        // 10 subscribers : plan 100 + old service 10 + added service 20
        $billrun = $this->tester->grabFromCollection('billrun', ['billrun_key' => '202512', 'aid' => $aid]);
        $this->assertEqualsWithDelta(self::SUBSCRIBERS * 130, $billrun['totals']['before_vat'], $this->epsilon);
    }

    /**
     * every subscriber has exactly 1 line of the service, with the price of the service
     */
    protected function assertServiceIsChargedOnce($service, $price, $sids)
    {
        $wrongSids = [];
        foreach ($sids as $sid) {
            $query = ['sid' => $sid, 'billrun' => '202512', 'type' => 'service', 'name' => $service];
            $lines = $this->tester->grabCollectionCount('lines', $query);
            $pricedLines = $this->tester->grabCollectionCount('lines', $query + ['aprice' => $price]);
            if ($lines != 1 || $pricedLines != 1) {
                $wrongSids[] = $sid . ' (' . $lines . ' lines)';
            }
        }
        $this->assertEmpty($wrongSids, $service . ' is not charged once (' . $price . ') for sids: ' . implode(', ', $wrongSids));
    }
}
