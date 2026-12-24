<?php

/**
 * BRCD-5618 - Accept external identifiers into the aid / sid fields.
 *
 * With subscribers.accept_external_ids on (internal subscribers mode), a customer / subscriber
 * is created with the aid / sid of the request instead of a generated one.
 */
class billapiExternalIdsCest
{

    const FLAG = 'subscribers.accept_external_ids';

    protected $configSnapshot;

    /** ids handed to the running test by freeIds() */
    protected $handedIds = [];

    public function _before(ApiTester $I)
    {
        $this->configSnapshot = $I->snapshotConfig();
        $this->handedIds = [];
    }

    public function _after(ApiTester $I)
    {
        $I->restoreConfig($this->configSnapshot);
        // entities created with an external id sit above the aid / sid counter - remove them,
        // so an id generated later (by any test) will not meet one of them
        if ($this->handedIds) {
            Billrun_Factory::db()->subscribersCollection()->remove(['$or' => [
                ['aid' => ['$in' => $this->handedIds]],
                ['sid' => ['$in' => $this->handedIds]],
            ]]);
        }
    }

    // ---------------------------------------------------------------- account, flag on

    public function testCreateAccountWithoutAidFails(ApiTester $I)
    {
        $this->acceptExternalIds($I);
        $marker = $this->marker();

        $this->createAccount($I, $marker);
        $this->seeCreateFailed($I, 'Mandatory field: aid is missing');

        $this->createAccount($I, $marker, ['aid' => '']);
        $this->seeCreateFailed($I, 'Mandatory field: aid is missing');

        $I->dontSeeInCollection('subscribers', ['firstname' => $marker]);
    }

    public function testCreateAccountWithInvalidAidFails(ApiTester $I)
    {
        $this->acceptExternalIds($I);
        list($freeAid) = $this->freeIds(1);

        // the aid must be of an integer type - a numeric string is rejected as well
        foreach (['abc', (string) $freeAid] as $invalidAid) {
            $marker = $this->marker();

            $this->createAccount($I, $marker, ['aid' => $invalidAid]);

            $this->seeCreateFailed($I, 'Invalid aid: "' . $invalidAid . '", must be a positive integer');
            $I->dontSeeInCollection('subscribers', ['firstname' => $marker]);
        }
        $I->dontSeeInCollection('subscribers', ['aid' => ['$in' => [$freeAid, (string) $freeAid]]]);
    }

    public function testCreateAccountWithFloatAidFails(ApiTester $I)
    {
        $this->acceptExternalIds($I);
        $marker = $this->marker();

        $this->createAccount($I, $marker, ['aid' => 1.5]);

        $this->seeCreateFailed($I, 'Invalid aid: 1.5, must be a positive integer');
        $I->dontSeeInCollection('subscribers', ['firstname' => $marker]);
    }

        public function testCreateAccountWithNegativeAidFails(ApiTester $I)
    {
        $this->acceptExternalIds($I);
        $marker = $this->marker();

        $this->createAccount($I, $marker, ['aid' => -1]);

        $this->seeCreateFailed($I, 'Invalid aid: -1, must be a positive integer');
        $I->dontSeeInCollection('subscribers', ['firstname' => $marker]);
    }


    public function testCreateAccountWithExistingAidFails(ApiTester $I)
    {
        // an account that got its aid from the system, before external ids were accepted
        $this->rejectExternalIds($I, 'false');
        $generatedAid = $this->createAccount($I, $this->marker())['entity']['aid'];
        $I->seeResponseContainsJson(['status' => 1]);
        $this->acceptExternalIds($I);
        list($externalAid) = $this->freeIds(1);
        $this->createAccount($I, $this->marker(), ['aid' => $externalAid]);
        $I->seeResponseContainsJson(['status' => 1]);

        foreach ([$generatedAid, $externalAid] as $existingAid) {
            $marker = $this->marker();
            $this->createAccount($I, $marker, ['aid' => $existingAid]);

            $this->seeCreateFailed($I, 'Entity already exists');
            $I->dontSeeInCollection('subscribers', ['firstname' => $marker]);
            $I->seeNumElementsInCollection('subscribers', 1, ['type' => 'account', 'aid' => $existingAid]);
        }
    }

    public function testCreateAccountWithNewAid(ApiTester $I)
    {
        $this->acceptExternalIds($I);
        $generatedIds = $this->generatedIdsCount($I);
        list($aid, $aidAsString) = $this->freeIds(2);

        foreach ([$aid => $aid] as $expectedAid => $sentAid) {
            $marker = $this->marker();
            $response = $this->createAccount($I, $marker, ['aid' => $sentAid]);

            $I->seeResponseContainsJson(['status' => 1]);
            $I->assertSame($expectedAid, $response['entity']['aid'], 'the account is created with the aid of the request');
            // an int criteria does not match an aid saved as a string
            $I->seeInCollection('subscribers', ['type' => 'account', 'aid' => $expectedAid, 'firstname' => $marker]);
        }
        $I->assertEquals($generatedIds, $this->generatedIdsCount($I), 'an external aid does not move the aid / sid counter');
    }

    // ---------------------------------------------------------------- subscriber, flag on

    public function testCreateSubscriberWithoutSidFails(ApiTester $I)
    {
        list($aid, $plan) = $this->acceptExternalIdsWithAccountAndPlan($I);
        $marker = $this->marker();

        $this->createSubscriber($I, $marker, ['aid' => $aid, 'plan' => $plan]);
        $this->seeCreateFailed($I, 'Mandatory field: sid is missing');

        $this->createSubscriber($I, $marker, ['aid' => $aid, 'plan' => $plan, 'sid' => '']);
        $this->seeCreateFailed($I, 'Mandatory field: sid is missing');

        $I->dontSeeInCollection('subscribers', ['firstname' => $marker]);
    }

    public function testCreateSubscriberWithInvalidSidFails(ApiTester $I)
    {
        list($aid, $plan) = $this->acceptExternalIdsWithAccountAndPlan($I);
        list($freeSid) = $this->freeIds(1);

        // the sid must be of an integer type - a numeric string is rejected as well
        foreach (['abc', (string) $freeSid] as $invalidSid) {
            $marker = $this->marker();

            $this->createSubscriber($I, $marker, ['aid' => $aid, 'plan' => $plan, 'sid' => $invalidSid]);

            $this->seeCreateFailed($I, 'Invalid sid: "' . $invalidSid . '", must be a positive integer');
            $I->dontSeeInCollection('subscribers', ['firstname' => $marker]);
        }
        $I->dontSeeInCollection('subscribers', ['sid' => ['$in' => [$freeSid, (string) $freeSid]]]);
    }

    public function testCreateSubscriberWithExistingSidFails(ApiTester $I)
    {
        list($aid, $plan) = $this->acceptExternalIdsWithAccountAndPlan($I);
        list($sid) = $this->freeIds(1);
        $this->createSubscriber($I, $this->marker(), ['aid' => $aid, 'plan' => $plan, 'sid' => $sid]);
        $I->seeResponseContainsJson(['status' => 1]);
        $marker = $this->marker();

        $this->createSubscriber($I, $marker, ['aid' => $aid, 'plan' => $plan, 'sid' => $sid]);

        $this->seeCreateFailed($I, 'Entity already exists');
        $I->dontSeeInCollection('subscribers', ['firstname' => $marker]);
        $I->seeNumElementsInCollection('subscribers', 1, ['sid' => $sid]);
    }

    public function testCreateSubscriberWithNewSid(ApiTester $I)
    {
        list($aid, $plan) = $this->acceptExternalIdsWithAccountAndPlan($I);
        $generatedIds = $this->generatedIdsCount($I);
        list($sid, $sidAsString) = $this->freeIds(2);

        foreach ([$sid => $sid] as $expectedSid => $sentSid) {
            $marker = $this->marker();
            $response = $this->createSubscriber($I, $marker, ['aid' => $aid, 'plan' => $plan, 'sid' => $sentSid]);

            $I->seeResponseContainsJson(['status' => 1]);
            $I->assertSame($expectedSid, $response['entity']['sid'], 'the subscriber is created with the sid of the request');
            $I->assertSame($aid, $response['entity']['aid'], 'the subscriber is created under the aid of the request');
            // an int criteria does not match a sid saved as a string
            $I->seeInCollection('subscribers', ['type' => 'subscriber', 'sid' => $expectedSid, 'aid' => $aid, 'firstname' => $marker]);
        }
        $I->assertEquals($generatedIds, $this->generatedIdsCount($I), 'an external sid does not move the aid / sid counter');
    }

    public function testCreateSubscriberWithoutOrWithNonNumericAidFails(ApiTester $I)
    {
        list(, $plan) = $this->acceptExternalIdsWithAccountAndPlan($I);
        list($sid) = $this->freeIds(1);
        $marker = $this->marker();

        // null drops the default aid of generateSubscriber - the request arrives without an aid
        foreach ([null, 'abc'] as $aid) {
            $this->createSubscriber($I, $marker, ['aid' => $aid, 'plan' => $plan, 'sid' => $sid]);

            $I->seeResponseContainsJson(['status' => 0]);
        }
        $I->dontSeeInCollection('subscribers', ['firstname' => $marker]);
        $I->dontSeeInCollection('subscribers', ['sid' => $sid]);
    }

    public function testAidAndSidCanHaveTheSameValue(ApiTester $I)
    {
        list($aid, $plan) = $this->acceptExternalIdsWithAccountAndPlan($I);

        // a sid of an existing aid
        $response = $this->createSubscriber($I, $this->marker(), ['aid' => $aid, 'plan' => $plan, 'sid' => $aid]);
        $I->seeResponseContainsJson(['status' => 1]);
        $I->assertSame($aid, $response['entity']['sid']);
        $I->seeInCollection('subscribers', ['type' => 'subscriber', 'sid' => $aid, 'aid' => $aid]);

        // an aid of an existing sid
        list($id) = $this->freeIds(1);
        $this->createSubscriber($I, $this->marker(), ['aid' => $aid, 'plan' => $plan, 'sid' => $id]);
        $I->seeResponseContainsJson(['status' => 1]);
        $response = $this->createAccount($I, $this->marker(), ['aid' => $id]);
        $I->seeResponseContainsJson(['status' => 1]);
        $I->assertSame($id, $response['entity']['aid']);
        $I->seeInCollection('subscribers', ['type' => 'account', 'aid' => $id]);
        $I->seeInCollection('subscribers', ['type' => 'subscriber', 'sid' => $id, 'aid' => $aid]);
    }

    // ---------------------------------------------------------------- flag off / missing

    public function testAidOfRequestIsIgnoredWhenExternalIdsAreNotAccepted(ApiTester $I)
    {
        foreach (['false', 'missing'] as $flag) {
            $I->comment("accept_external_ids: $flag");
            $this->rejectExternalIds($I, $flag);
            $generatedIds = $this->generatedIdsCount($I);
            list($sentAid) = $this->freeIds(1);
            $marker = $this->marker();

            $response = $this->createAccount($I, $marker, ['aid' => $sentAid]);

            $I->seeResponseContainsJson(['status' => 1]);
            $aid = $response['entity']['aid'];
            $I->assertNotEquals($sentAid, $aid, 'the aid of the request is ignored');
            $this->seeIdWasGenerated($I, $aid, $generatedIds);
            $I->seeInCollection('subscribers', ['type' => 'account', 'aid' => $aid, 'firstname' => $marker]);
            $I->dontSeeInCollection('subscribers', ['aid' => $sentAid]);
        }
    }

    public function testSidOfRequestIsIgnoredWhenExternalIdsAreNotAccepted(ApiTester $I)
    {
        foreach (['false', 'missing'] as $flag) {
            $I->comment("accept_external_ids: $flag");
            $this->rejectExternalIds($I, $flag);
            $aid = $this->createAccount($I, $this->marker())['entity']['aid'];
            $plan = $this->createPlan($I);
            $generatedIds = $this->generatedIdsCount($I);
            list($sentSid) = $this->freeIds(1);
            $marker = $this->marker();

            $response = $this->createSubscriber($I, $marker, ['aid' => $aid, 'plan' => $plan, 'sid' => $sentSid]);

            $I->seeResponseContainsJson(['status' => 1]);
            $I->assertSame($aid, $response['entity']['aid'], 'the aid is the aid of the request');
            $sid = $response['entity']['sid'];
            $I->assertNotEquals($sentSid, $sid, 'the sid of the request is ignored');
            $this->seeIdWasGenerated($I, $sid, $generatedIds);
            $I->seeInCollection('subscribers', ['type' => 'subscriber', 'sid' => $sid, 'aid' => $aid, 'firstname' => $marker]);
            $I->dontSeeInCollection('subscribers', ['sid' => $sentSid]);
        }
    }

    // ---------------------------------------------------------------- helpers

    protected function acceptExternalIds(ApiTester $I)
    {
        $I->setSettings(self::FLAG, true);
        $I->seeResponseContainsJson(['status' => 1]);
    }

    /**
     * @param string $flag 'false' - the flag is saved as false, 'missing' - the config has no flag
     *                     (an installation that was never saved with it)
     */
    protected function rejectExternalIds(ApiTester $I, $flag)
    {
        $config = $I->snapshotConfig();
        if ($flag === 'missing') {
            unset($config['subscribers']['accept_external_ids']);
        } else {
            $config['subscribers']['accept_external_ids'] = false;
        }
        // saves the changed copy as the newest config revision
        $I->restoreConfig($config);
    }

    /**
     * @return array [aid of a new account, name of a new plan]
     */
    protected function acceptExternalIdsWithAccountAndPlan(ApiTester $I)
    {
        $this->acceptExternalIds($I);
        list($aid) = $this->freeIds(1);
        $this->createAccount($I, $this->marker(), ['aid' => $aid]);
        $I->seeResponseContainsJson(['status' => 1]);
        return [$aid, $this->createPlan($I)];
    }

    protected function createAccount(ApiTester $I, $marker, array $fields = [])
    {
        $I->createAccountWithAllMandatoryCustomFields(array_merge(['firstname' => $marker], $fields));
        return json_decode($I->grabResponse(), true);
    }

    protected function createSubscriber(ApiTester $I, $marker, array $fields)
    {
        $I->generateSubscriber(array_merge(['firstname' => $marker], $fields));
        return json_decode($I->grabResponse(), true);
    }

    protected function createPlan(ApiTester $I)
    {
        $I->generatePlan(['name' => 'BRCD5618_PLAN_' . round(microtime(true) * 10000)]);
        $I->seeResponseContainsJson(['status' => 1]);
        return json_decode($I->grabResponse(), true)['entity']['name'];
    }

    protected function seeCreateFailed(ApiTester $I, $message)
    {
        $I->seeResponseIsJson();
        $I->seeResponseContainsJson(['status' => 0, 'message' => $message]);
    }

    /** every aid / sid that the system generates adds one document to its counter */
    protected function generatedIdsCount(ApiTester $I)
    {
        return $I->grabCollectionCount('counters', ['coll' => 'subscribers']);
    }

    /**
     * @param int $id aid / sid of a created entity
     * @param int $generatedIdsBefore generatedIdsCount() before the create request
     */
    protected function seeIdWasGenerated(ApiTester $I, $id, $generatedIdsBefore)
    {
        $I->seeInCollection('counters', ['coll' => 'subscribers', 'seq' => $id]);
        $I->assertEquals($generatedIdsBefore + 1, $this->generatedIdsCount($I), 'the create request generated one id');
    }

    /** a firstname that finds the entity of one create request */
    protected function marker()
    {
        return uniqid('brcd5618_');
    }

    /**
     * ids that no account / subscriber uses, above the aid / sid counter - with a gap,
     * so the ids generated during the test do not reach them
     *
     * @param int $count
     * @return int[]
     */
    protected function freeIds($count)
    {
        $max = $this->lastSubscribersSeq();
        foreach (['aid', 'sid'] as $field) {
            $last = Billrun_Factory::db()->subscribersCollection()->query([$field => ['$gt' => 0]])
                ->cursor()->sort([$field => -1])->limit(1)->current();
            $max = max($max, intval($last->get($field)));
        }
        $max = max($max, $this->handedIds ? max($this->handedIds) : 0);
        $ids = range($max + 11, $max + 10 + $count);
        $this->handedIds = array_merge($this->handedIds, $ids);
        return $ids;
    }

    /**
     * the last value of the counter that generates the aid / sid
     * (the collection functions of the suite do not sort, so a max value is read with the db classes)
     */
    protected function lastSubscribersSeq()
    {
        $last = Billrun_Factory::db()->countersCollection()->query(['coll' => 'subscribers'])
            ->cursor()->sort(['seq' => -1])->limit(1)->current();
        return intval($last->get('seq'));
    }
}
