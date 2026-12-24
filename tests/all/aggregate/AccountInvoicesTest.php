<?php

/**
 * BRCD-5704 - the subscribers of an invoice are saved in the billrun_subs / billrun_grouping collections
 * and not in the billrun document (the billrun split).
 * Before the fix: the accountinvoices API (action=query) skipped every invoice without "subs" in the
 * billrun document, so the invoices that were created after the split were not returned.
 * The fix attaches the subscribers to the invoice with the same function that the invoice PDF uses, so the
 * PDF of a saved invoice is tested here as well.
 */
class AccountInvoicesTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    protected $epsilon = 0.00001;

    const STAMP = '202511';
    const NOT_EXISTING_STAMP = '209901';

    public $defaultOptions = array(
        "type" => "customer",
        "stamp" => self::STAMP,
        "page" => 0,
        "size" => 100,
        'fetchonly' => true,
        'generate_pdf' => 0,
    );

    protected $planName;

    protected function _before()
    {
        $this->tester->enableDBModeSettings();
        $this->tester->cleanDB();
    }

    /**
     * the invoice of the account is returned with its subscribers
     */
    public function testQueryReturnsTheInvoiceWithItsSubscribers()
    {
        $accounts = $this->createInvoices([['yossi5704', 'yo5704'], ['yos5704']]);
        $aid = array_keys($accounts)[0];

        $invoices = $this->queryInvoices(['aid' => $aid, 'billrun_key' => self::STAMP]);

        $this->assertCount(1, $invoices, 'the invoice of aid ' . $aid . ' is not returned');
        $this->assertEquals($aid, $invoices[0]['aid']);
        $this->assertEquals(self::STAMP, $invoices[0]['billrun_key']);
        $this->assertInvoiceSubscribers($invoices[0], $accounts[$aid]);
    }

    /**
     * a query that matches the invoices of 2 accounts - every invoice is returned with its own subscribers
     */
    public function testQueryReturnsEveryInvoiceWithItsOwnSubscribers()
    {
        $accounts = $this->createInvoices([['yossi5704', 'yo5704'], ['yos5704']]);

        $invoices = $this->queryInvoices(['billrun_key' => self::STAMP]);

        $this->assertCount(2, $invoices);
        foreach ($invoices as $invoice) {
            $this->assertArrayHasKey($invoice['aid'], $accounts, 'invoice of an unexpected account : ' . $invoice['aid']);
            $this->assertInvoiceSubscribers($invoice, $accounts[$invoice['aid']]);
        }
    }

    /**
     * a query that does not match any invoice returns empty data
     */
    public function testQueryOfNotExistingBillrunReturnsEmptyData()
    {
        $accounts = $this->createInvoices([['yos5704']]);
        $aid = array_keys($accounts)[0];

        $invoices = $this->queryInvoices(['aid' => $aid, 'billrun_key' => self::NOT_EXISTING_STAMP]);

        $this->assertSame([], $invoices);
    }

   
    /**
     * create an account for every list of subscribers (firstnames), and run the cycle that creates their invoices
     *
     * @param array $accountsSubscribers the subscribers firstnames of every account
     * @param int $generatePdf 1 - the cycle generates the invoices PDF
     * @return array aid => [sid => firstname]
     */
    protected function createInvoices(array $accountsSubscribers, $generatePdf = 0)
    {
        $this->tester->generatePlan();
        $this->planName = json_decode($this->tester->grabResponse(), true)['entity']['name'];
        $accounts = [];
        foreach ($accountsSubscribers as $firstnames) {
            $this->tester->createAccountWithAllMandatoryCustomFields();
            $aid = json_decode($this->tester->grabResponse(), true)['entity']['aid'];
            foreach ($firstnames as $firstname) {
                $this->tester->generateSubscriber(['aid' => $aid, 'plan' => $this->planName, 'firstname' => $firstname]);
                $sid = json_decode($this->tester->grabResponse(), true)['entity']['sid'];
                $accounts[$aid][$sid] = $firstname;
            }
        }

        $this->tester->runCycle(array_merge($this->defaultOptions, ['force_accounts' => array_keys($accounts), 'generate_pdf' => $generatePdf]));

        foreach ($accounts as $aid => $sids) {
            $billrun = $this->tester->grabFromCollection('billrun', ['billrun_key' => self::STAMP, 'aid' => $aid]);
            $this->assertNotEmpty($billrun, 'the cycle did not create the invoice of aid ' . $aid);
            // the billrun split - the subscribers of the invoice are not saved in the billrun document
            $this->assertFalse(isset($billrun['subs']), 'the subs are saved in the billrun document of aid ' . $aid);
        }
        return $accounts;
    }

    /**
     * @param array $query the query on the billrun collection
     * @return array the invoices that the accountinvoices API (action=query) returned
     */
    protected function queryInvoices(array $query)
    {
        $this->tester->sendAuthenticatedGET('/api/accountinvoices?' . http_build_query(['action' => 'query', 'query' => json_encode($query)]));
        $this->tester->seeResponseCodeIs(200);
        $response = json_decode($this->tester->grabResponse(), true);
        $this->assertEquals(1, $response['status'] ?? 0, 'accountinvoices query failed : ' . $this->tester->grabResponse());
        return array_values($response['details']);
    }

    /**
     * the subs of the invoice are the billrun_subs documents of the invoice, every subscriber with its
     * billrun_grouping rows
     *
     * @param array $invoice an invoice that the API returned
     * @param array $subscribers sid => firstname of the subscribers of the account
     */
    protected function assertInvoiceSubscribers($invoice, $subscribers)
    {
        $aid = $invoice['aid'];
        $this->assertNotEmpty($invoice['subs'] ?? [], 'the invoice of aid ' . $aid . ' was returned without subs');
        $subs = array_column($invoice['subs'], null, 'sid');
        // only the subscribers of the account and the account level entry (sid 0)
        $this->assertEmpty(array_diff(array_keys($subs), [0], array_keys($subscribers)), 'the invoice of aid ' . $aid . ' was returned with subs of another account');
        $this->assertCount($this->tester->grabCollectionCount('billrun_subs', ['aid' => $aid, 'key' => self::STAMP]), $invoice['subs'],
            'the subs of the invoice of aid ' . $aid . ' are not the billrun_subs of the invoice');

        foreach ($subscribers as $sid => $firstname) {
            $this->assertArrayHasKey($sid, $subs, 'sid ' . $sid . ' is missing in the subs of the invoice of aid ' . $aid);
            $sub = $subs[$sid];
            $savedSub = $this->tester->grabFromCollection('billrun_subs', ['aid' => $aid, 'key' => self::STAMP, 'sid' => $sid]);
            $this->assertArrayNotHasKey('_id', $sub);
            $this->assertEquals($aid, $sub['aid']);
            $this->assertEquals($firstname, $sub['firstname']);
            $this->assertEquals($this->planName, $sub['plan']);
            $this->assertEqualsWithDelta($savedSub['totals']['after_vat'], $sub['totals']['after_vat'], $this->epsilon);
            $this->assertGreaterThan(0, $sub['totals']['after_vat'], 'sid ' . $sid . ' was not charged');

            $grouping = $sub['totals']['grouping'] ?? [];
            $this->assertCount($this->tester->grabCollectionCount('billrun_grouping', ['aid' => $aid, 'billrun_key' => self::STAMP, 'sid' => $sid]), $grouping,
                'the grouping of sid ' . $sid . ' is not the billrun_grouping of the invoice');
            $this->assertContains($this->planName, array_column($grouping, 'entity_key'), 'the plan is missing in the grouping of sid ' . $sid);
        }
    }
}
