<?php

class realtimeCommonCest
{
    public static $isIPSet = false;

    public function _before(ApiTester $I)
    {
        if (!self::$isIPSet) {
            $I->setSettings('file_types', $this->inputProcessor);
            self::$isIPSet = true;
        }
    }

    public function realtimeRequestEnqueuesLine(ApiTester $I): void
    {
        $request = [
            'sid'    => 1,
            'rate'   => 'rt_common_prod_key_1',
            'date'   => '09/09/2025',
            'volume' => '444',
        ];

        $I->sendRealTimeRequest('rt_common_example_realtime_1', $request);

        $I->verifyCollectionRecord('lines', [
            'uf.sid'   => $request['sid'],
            'uf.rate'  => $request['rate'],
            'in_queue' => true,
        ]);

        $I->verifyCollectionRecord('queue', [
            'uf.sid'  => $request['sid'],
            'uf.rate' => $request['rate'],
        ]);
    }

    /**
     * BRCD-5580 - the balance accumulates the rounded charges of the line (not the
     * charges before rounding): rounding after tax, rounding before tax and a usage
     * partly included in a plan group. A rebalance subtracts the rounded line
     * charges, so it brings the balance back to 0, and pricing the lines again
     * brings it back to the same charges.
     */
    public function realtimeBalanceAccumulatesRoundedCharges(ApiTester $I): void
    {
        $I->setSettings('usage_types', [[
            'usage_type' => 'call', 'label' => 'call', 'property_type' => 'time',
            'invoice_uom' => 'seconds', 'input_uom' => 'seconds',
        ]]);
        $uniq = time();
        $group = "RT_ROUND_GROUP_$uniq"; // the rate that the plan group includes 4 seconds of
        $rates = ["RT_ROUND_AFTER_$uniq" => 'after_tax', "RT_ROUND_BEFORE_$uniq" => 'before_tax', $group => 'after_tax'];
        foreach ($rates as $key => $stage) {
            $I->generateRate([
                'key' => $key,
                'rates' => ['call' => ['BASE' => ['rate' => [[
                    'from' => 0, 'to' => 'UNLIMITED', 'interval' => 1, 'price' => 0.1755,
                    'uom_display' => ['range' => 'seconds', 'interval' => 'seconds'],
                ]]]]],
                'rounding_rules' => ['rounding_type' => 'up', 'rounding_decimals' => 2, 'rounding_stage' => $stage],
            ]);
        }
        $I->generatePlan(['name' => "RT_ROUND_PLAN_$uniq", 'include' => ['groups' => [$group => [
            'usage_types' => ['call' => ['unit' => 'seconds']], 'value' => 4, 'rates' => [$group],
            'account_shared' => false, 'account_pool' => false, 'quantity_affected' => false,
        ]]]]);
        $I->createAccountWithAllMandatoryCustomFields();
        $aid = json_decode($I->grabResponse(), true)['entity']['aid'];
        $I->generateSubscriber(['aid' => $aid, 'plan' => "RT_ROUND_PLAN_$uniq", 'from' => '2025-01-01']);
        $sid = json_decode($I->grabResponse(), true)['entity']['sid'];

        $cost = $costWithTax = 0;
        foreach ($rates as $key => $stage) {
            $I->sendRealTimeRequest('rt_common_example_realtime_1', ['sid' => $sid, 'rate' => $key, 'date' => date(DATE_ATOM), 'volume' => 10]);
            $line = Billrun_Factory::db()->linesCollection()->query(['uf.rate' => $key])->cursor()->current()->getRawData();
            $I->assertArrayHasKey('before_rounding', $line, "$key - the line charges are rounded");
            $cost += $line['aprice'];
            $costWithTax += $line['final_charge'];
            $this->assertBalanceCharges($I, $sid, $cost, $costWithTax, "$key - rounded line charges");
        }
        $I->assertEquals(4, $line['in_group'], 'part of the last usage is included in the plan group');

        $I->resetLines($aid, $line['billrun']);
        // the rebalance request and the lines are from just now: shorten the offsets that hide them from the run
        $offsets = ['resetlines.offset' => '1 hour', 'resetlines.process_time_offset' => '15 minutes'];
        foreach ($offsets as $offset => $default) {
            $offsets[$offset] = Billrun_Factory::config()->getConfigValue($offset, $default);
            $I->overrideConfigValue($offset, '-1 second');
        }
        try {
            $I->runCalculate('rebalance');
        } finally {
            foreach ($offsets as $offset => $original) {
                $I->overrideConfigValue($offset, $original);
            }
        }
        $this->assertBalanceCharges($I, $sid, 0, 0, 'rebalance reset');
        $I->runCalculate(null, 'rt_common_example_realtime_1');
        $this->assertBalanceCharges($I, $sid, $cost, $costWithTax, 'lines priced again after the rebalance');
    }

    /** BRCD-5483 - the response is stored also on lines that unify moved to the archive */
    public function realtimeResponseIsStoredOnUnifiedLines(ApiTester $I): void
    {
        $I->setSettings('usage_types', [[
            'usage_type' => 'call', 'label' => 'call', 'property_type' => 'time',
            'invoice_uom' => 'seconds', 'input_uom' => 'seconds',
        ]]);
        $fileType = 'rt_common_unify';
        $I->setSettings('file_types', array_merge($this->inputProcessor, ['file_type' => $fileType, 'unify' => ['unification_fields' => [
            'required' => ['fields' => ['urt', 'type', 'aid'], 'match' => []],
            'stamp' => ['value' => ['sid', 'arate_key'], 'field' => []],
            'fields' => [['match' => ['type' => "/^$fileType$/"], 'update' => [
                ['operation' => '$setOnInsert', 'data' => ['arate_key', 'usaget', 'urt', 'aid', 'sid']],
                ['operation' => '$inc', 'data' => ['usagev', 'aprice', 'final_charge']],
            ]]],
        ]]]));
        $uniq = time();
        $I->generateRate(['key' => "RT_UNIFY_$uniq"]);
        $I->generatePlan(['name' => "RT_UNIFY_PLAN_$uniq"]);
        $I->createAccountWithAllMandatoryCustomFields();
        $aid = json_decode($I->grabResponse(), true)['entity']['aid'];
        $I->generateSubscriber(['aid' => $aid, 'plan' => "RT_UNIFY_PLAN_$uniq", 'from' => '2025-01-01']);
        $sid = json_decode($I->grabResponse(), true)['entity']['sid'];

        foreach ([10, 20] as $volume) { // the second request is unified with the line of the first
            $I->sendRealTimeRequest($fileType, ['sid' => $sid, 'rate' => "RT_UNIFY_$uniq", 'date' => date(DATE_ATOM), 'volume' => $volume]);
            $I->verifyCollectionRecord('archive', ['sid' => $sid, 'usagev' => $volume, 'u_s' => ['$exists' => true], 'response.grantedVolume' => $volume]);
        }
        $I->verifyCollectionRecord('lines', ['sid' => $sid, 'source' => 'unify', 'lcount' => 2]);
    }

    /** the subscriber balance holds the given charges, in total and under the usage type */
    protected function assertBalanceCharges(ApiTester $I, $sid, $cost, $costWithTax, $message)
    {
        $balance = Billrun_Factory::db()->balancesCollection()->query(['sid' => $sid])->cursor()->current()->getRawData()['balance'] ?? [];
        foreach (['cost' => $cost, 'cost_with_tax' => $costWithTax] as $field => $expected) {
            $I->assertEqualsWithDelta($expected, $balance[$field] ?? null, 0.000001, "$message - balance.$field");
            $I->assertEqualsWithDelta($expected, $balance['totals']['call'][$field] ?? null, 0.000001, "$message - balance.totals.call.$field");
        }
    }

    /**
     * BRCD-5679 - on a postpay charge input processor that blocks over group, a request
     * that leaves nothing to grant returns the no available balances code and announcement.
     */
    public function realtimeBlockOverGroupReturnsNoAvailableBalances(ApiTester $I): void
    {
        $blocking = ['file_type' => 'rt_common_block_over_group'] + $this->inputProcessor;
        $blocking['realtime'] += ['block_over_group' => true, 'call' => ['default_values' => ['default' => 60]]];
        $blocking['response']['fields'] = [
            ['response_field_name' => 'returnCode', 'row_field_name' => 'granted_return_code'],
            ['response_field_name' => 'grantedVolume', 'row_field_name' => ['classMethod' => 'getGrantedUnit']],
            ['response_field_name' => 'announcement', 'row_field_name' => ['classMethod' => 'getAnnouncement']],
        ];
        $I->setSettings('file_types', $blocking);
        $I->overrideConfigValue('realtime.announcement', ['default_language' => 'eng', 'languages' => ['eng' => ['CREDIT_LIMIT_REACHED' => 7201]]]);
        $inGroup = $I->generateRate([], 'call');
        $outOfGroup = $I->generateRate([], 'call');
        $plan = $I->uniqueEntityKey('RT_BLOCK');
        $I->generatePlan(['name' => $plan, 'include' => ['groups' => [$plan => [
            'usage_types' => ['call' => ['unit' => 'seconds']], 'value' => 100, 'rates' => [$inGroup],
            'account_shared' => false, 'account_pool' => false, 'quantity_affected' => false,
        ]]]]);
        $I->createAccountWithAllMandatoryCustomFields();
        $aid = json_decode($I->grabResponse(), true)['entity']['aid'];
        $I->generateSubscriber(['aid' => $aid, 'plan' => $plan, 'from' => '2025-01-01']);
        $sid = json_decode($I->grabResponse(), true)['entity']['sid'];

        $blocked = ['returnCode' => -1, 'grantedVolume' => 0, 'announcement' => ['announcement_number' => 7201]];
        // rate, volume => the response (the group is 100 seconds, 60 are granted at most)
        $cases = [
            'the group has seconds left' => [$inGroup, 40, ['returnCode' => 1, 'grantedVolume' => 60]],
            'less than the default grant is left' => [$inGroup, 50, ['returnCode' => 1, 'grantedVolume' => 10]],
            'the request uses up the group' => [$inGroup, 20, $blocked],
            'the group is used up' => [$inGroup, 5, $blocked],
            'rate out of any group' => [$outOfGroup, 5, $blocked],
        ];
        foreach ($cases as $case => [$rate, $volume, $response]) {
            $request = ['sid' => $sid, 'rate' => $rate, 'date' => date(DATE_ATOM), 'volume' => $volume];
            $I->assertEquals($response, $I->sendRealTimeRequest($blocking['file_type'], $request), $case);
        }
        $I->sendRealTimeRequest($this->inputProcessor['file_type'], ['rate' => $inGroup, 'volume' => 6] + $request);
        $I->assertReturnCode(1); // block over group is off
    }

    public $inputProcessor = [
        "file_type" => "rt_common_example_realtime_1",
        "type" => "realtime",
        "parser" => [
            "type" => "json",
            "separator" => "",
            "structure" => [
                ["name" => "sid", "checked" => true],
                ["name" => "date", "checked" => true],
                ["name" => "rate", "checked" => true],
                ["name" => "volume", "checked" => true],
            ],
            "csv_has_header" => false,
            "csv_has_footer" => false,
            "custom_keys" => ["sid", "date", "rate", "volume"],
            "line_types" => [
                "H" => "/^none$/",
                "D" => "//",
                "T" => "/^none$/",
            ],
        ],
        "processor" => [
            "type" => "Realtime",
            "date_field" => "date",
            "default_usaget" => "call",
            "default_unit" => "seconds",
            "default_volume_src" => ["volume"],
            "orphan_files_time" => "6 hours",
        ],
        "customer_identification_fields" => [
            "call" => [
                [
                    "target_key" => "sid",
                    "src_key" => "sid",
                    "conditions" => [
                        ["field" => "usaget", "regex" => "/.*/"],
                    ],
                    "clear_regex" => "//",
                ],
            ],
        ],
        "rate_calculators" => [
            "retail" => [
                "call" => [
                    "priorities" => [
                        [
                            "filters" => [
                                ["type" => "match", "rate_key" => "key", "line_key" => "rate"],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        "pricing" => [
            "call" => [],
        ],
        "realtime" => [
            "postpay_charge" => true,
        ],
        "response" => [
            "encode" => "json",
            "fields" => [
                ["response_field_name" => "requestNum",    "row_field_name" => "request_num"],
                ["response_field_name" => "requestType",   "row_field_name" => "request_type"],
                ["response_field_name" => "sessionId",     "row_field_name" => "session_id"],
                ["response_field_name" => "returnCode",    "row_field_name" => "granted_return_code"],
                ["response_field_name" => "sid",           "row_field_name" => "sid"],
                ["response_field_name" => "grantedVolume", "row_field_name" => "usagev"],
            ],
        ],
        "unify" => [],
        "enabled" => true,
    ];
}
