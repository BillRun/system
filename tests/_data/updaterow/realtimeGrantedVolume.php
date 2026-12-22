<?php

/**
 * Realtime granted volume by what is left in the group (BRCD-5547) - the data of
 * updateRowCest::realtimeGrantedVolumeOnMonetaryGroup and
 * updateRowCest::realtimeGrantedVolumeOnUsageGroup.
 *
 * On a postpaid realtime input processor that blocks over group, the realtime
 * response grants what is left in the group the line was charged from. On a
 * monetary group ("cost") the left is money, so the grant must be the volume this
 * money buys at the line price (rate, plan and services price override), up to
 * the granted volume cap of the input processor. On a usage group the left is
 * already volume, and it is granted as is (up to the cap).
 *
 * Keys:
 *  - fixtures: entities added on top of the updateRow fixtures (dates as in the fixtures files)
 *  - config: the input processor settings the realtime responder runs with
 *  - monetary_group_lines, usage_group_lines: the lines of each test, priced one
 *    after the other - the lines of a subscriber share its balance
 *     - row: the line to insert and price (see updateRowCest::fixRow for the defaults)
 *     - left: what is left in the group after the line (money on a monetary group)
 *     - granted: the expected granted volume by granted volume cap (cap => volume)
 *
 * @package         Tests
 * @copyright       Copyright (C) 2012-2026 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */
return [

    'fixtures' => [
        'rates' => [
            // 3 per second
            [
                'key' => 'RT-GRANT-RATE', 'code' => 'RT-GRANT-RATE', 'description' => 'rate for realtime granted volume', 'vatable' => true,
                'from' => 'time*2016-10-15T18:11:43Z', 'to' => 'time*2116-10-15T18:11:43Z',
                'rates' => ['call' => ['BASE' => ['rate' => [['from' => 0, 'to' => 999999999, 'interval' => 1, 'price' => 3]]]]],
            ],
        ],
        'services' => [
            // monetary group
            [
                'name' => 'RT-GRANT-MONEY', 'description' => 'RT-GRANT-MONEY', 'price' => 33,
                'from' => 'time*2016-09-05T08:08:36Z', 'to' => 'time*2116-10-05T08:08:36Z',
                'include' => ['groups' => ['RT_MONEY' => ['cost' => 100, 'rates' => ['RT-GRANT-RATE']]]],
            ],
            // monetary group + price override of the rate (5 per second)
            [
                'name' => 'RT-GRANT-MONEY-OVERRIDE', 'description' => 'RT-GRANT-MONEY-OVERRIDE', 'price' => 33,
                'from' => 'time*2016-09-05T08:08:36Z', 'to' => 'time*2116-10-05T08:08:36Z',
                'include' => ['groups' => ['RT_MONEY_OVERRIDE' => ['cost' => 100, 'rates' => ['RT-GRANT-RATE']]]],
                'rates' => ['RT-GRANT-RATE' => ['call' => ['rate' => [['from' => 0, 'to' => 999999999, 'interval' => 1, 'price' => 5]]]]],
            ],
            // usage group of 100 seconds
            [
                'name' => 'RT-GRANT-USAGE', 'description' => 'RT-GRANT-USAGE', 'price' => 33,
                'from' => 'time*2016-09-05T08:08:36Z', 'to' => 'time*2116-10-05T08:08:36Z',
                'include' => ['groups' => ['RT_USAGE' => [
                    'account_shared' => false, 'account_pool' => false, 'quantity_affected' => false, 'rates' => ['RT-GRANT-RATE'],
                    'value' => 100, 'usage_types' => ['call' => ['unit' => 'seconds']],
                ]]],
            ],
            // usage group of 100 seconds, legacy format
            [
                'name' => 'RT-GRANT-USAGE-LEGACY', 'description' => 'RT-GRANT-USAGE-LEGACY', 'price' => 33,
                'from' => 'time*2016-09-05T08:08:36Z', 'to' => 'time*2116-10-05T08:08:36Z',
                'include' => ['groups' => ['RT_USAGE_LEGACY' => ['call' => 100, 'rates' => ['RT-GRANT-RATE']]]],
            ],
        ],
    ],

    'config' => [
        'realtime' => [
            'postpay_charge' => true,
            'block_over_group' => true,
        ],
        'response' => [
            'encode' => 'json',
            'fields' => [
                ['response_field_name' => 'grantedVolume', 'row_field_name' => ['classMethod' => 'getGrantedUnit']],
            ],
        ],
    ],

    'monetary_group_lines' => [

        // monetary group, 3 per second: 5 seconds cost 15 of the 100 - the 85 left buy 28 seconds (not 85)
        [
            'row' => ['stamp' => 'rtg1', 'aid' => 554701, 'sid' => 5547011, 'rates' => ['RT-GRANT-RATE' => 'retail'], 'plan' => 'WITH_NOTHING', 'usaget' => 'call', 'usagev' => 5, 'services_data' => ['RT-GRANT-MONEY']],
            'left' => 85,
            'granted' => [300 => 28, 20 => 20],
        ],
        // 25 seconds cost 75 - the 10 left buy 3 seconds
        [
            'row' => ['stamp' => 'rtg2', 'aid' => 554701, 'sid' => 5547011, 'rates' => ['RT-GRANT-RATE' => 'retail'], 'plan' => 'WITH_NOTHING', 'usaget' => 'call', 'usagev' => 25, 'services_data' => ['RT-GRANT-MONEY']],
            'left' => 10,
            'granted' => [300 => 3],
        ],
        // 3 seconds cost 9 - the 1 left does not buy a second
        [
            'row' => ['stamp' => 'rtg3', 'aid' => 554701, 'sid' => 5547011, 'rates' => ['RT-GRANT-RATE' => 'retail'], 'plan' => 'WITH_NOTHING', 'usaget' => 'call', 'usagev' => 3, 'services_data' => ['RT-GRANT-MONEY']],
            'left' => 1,
            'granted' => [300 => 0],
        ],

        // monetary group, the service overrides the price to 5 per second: 4 seconds cost 20 - the 80 left buy 16 seconds (26 by the rate price)
        [
            'row' => ['stamp' => 'rtg4', 'aid' => 554701, 'sid' => 5547012, 'rates' => ['RT-GRANT-RATE' => 'retail'], 'plan' => 'WITH_NOTHING', 'usaget' => 'call', 'usagev' => 4, 'services_data' => ['RT-GRANT-MONEY-OVERRIDE']],
            'left' => 80,
            'granted' => [300 => 16],
        ],
    ],

    'usage_group_lines' => [

        // usage group of 100 seconds: 5 seconds used - the 95 seconds left are granted as is (not divided by the price)
        [
            'row' => ['stamp' => 'rtg5', 'aid' => 554701, 'sid' => 5547013, 'rates' => ['RT-GRANT-RATE' => 'retail'], 'plan' => 'WITH_NOTHING', 'usaget' => 'call', 'usagev' => 5, 'services_data' => ['RT-GRANT-USAGE']],
            'left' => 95,
            'granted' => [300 => 95, 20 => 20],
        ],
        // 90 seconds used - 5 seconds left
        [
            'row' => ['stamp' => 'rtg6', 'aid' => 554701, 'sid' => 5547013, 'rates' => ['RT-GRANT-RATE' => 'retail'], 'plan' => 'WITH_NOTHING', 'usaget' => 'call', 'usagev' => 90, 'services_data' => ['RT-GRANT-USAGE']],
            'left' => 5,
            'granted' => [300 => 5],
        ],
        // 10 seconds used, 5 of them over the group - nothing left
        [
            'row' => ['stamp' => 'rtg7', 'aid' => 554701, 'sid' => 5547013, 'rates' => ['RT-GRANT-RATE' => 'retail'], 'plan' => 'WITH_NOTHING', 'usaget' => 'call', 'usagev' => 10, 'services_data' => ['RT-GRANT-USAGE']],
            'left' => 0,
            'granted' => [300 => 0],
        ],

        // usage group in the legacy format: 40 seconds used - 60 seconds left
        [
            'row' => ['stamp' => 'rtg8', 'aid' => 554701, 'sid' => 5547014, 'rates' => ['RT-GRANT-RATE' => 'retail'], 'plan' => 'WITH_NOTHING', 'usaget' => 'call', 'usagev' => 40, 'services_data' => ['RT-GRANT-USAGE-LEGACY']],
            'left' => 60,
            'granted' => [300 => 60, 20 => 20],
        ],
    ],
];
