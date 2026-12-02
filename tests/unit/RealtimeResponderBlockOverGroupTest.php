<?php

/**
 * BRCD-5679: on realtime postpay charge with block over group, a line that has nothing
 * to grant is returned with the no available balances return code.
 */
class RealtimeResponderBlockOverGroupTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    /** the configured realtime return code of the given name, as the number the response returns */
    protected function code($name)
    {
        return (int) Billrun_Factory::config()->getConfigValue('realtime.granted_code.' . $name);
    }

    /** the return code in the realtime response of a successful line, on a block over group processor unless given other settings */
    protected function returnCode($arategroups, $realtime = ['postpay_charge' => 1, 'block_over_group' => 1])
    {
        $responder = new Billrun_ActionManagers_Realtime_Responder_Realtime_Base([
            'row' => [
                'usaget' => 'call',
                'record_type' => 'postpay_charge_request',
                'granted_return_code' => $this->code('ok'),
                'arategroups' => $arategroups,
            ],
            'config' => [
                'realtime' => array_merge(['call' => ['default_values' => ['default' => 60]]], $realtime),
                'response' => [
                    'fields' => [
                        ['response_field_name' => 'returnCode', 'row_field_name' => 'granted_return_code'],
                    ],
                ],
            ],
        ]);
        return $responder->getResponse()['returnCode'];
    }

    public function testNothingLeftInGroupReturnsNoAvailableBalances()
    {
        $this->assertSame($this->code('no_available_balances'), $this->returnCode([['name' => 'VOICE', 'left' => 0]]));
    }

    public function testRateOutOfAnyGroupReturnsNoAvailableBalances()
    {
        $this->assertSame($this->code('no_available_balances'), $this->returnCode([]));
    }

    public function testGroupWithUnitsLeftReturnsOk()
    {
        $this->assertSame($this->code('ok'), $this->returnCode([['name' => 'VOICE', 'left' => 120]]));
    }

    public function testBlockOverGroupOffReturnsOk()
    {
        $this->assertSame($this->code('ok'), $this->returnCode([['name' => 'VOICE', 'left' => 0]], ['postpay_charge' => 1]));
    }
}
