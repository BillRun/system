<?php

/**
 * BRCD-5672: a failed realtime request returns an announcement in the response,
 * with the announcement number configured per subscriber language and result code.
 */
class RealtimeAnnouncementTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    protected function _before()
    {
        Billrun_Factory::config()->setConfigValue('realtime.announcement', [
            'default_language' => 'eng',
            'languages' => [
                'heb' => ['CREDIT_LIMIT_REACHED' => 7101, 'USER_UNKNOWN' => 7102, 'RATING_FAILED' => 7104],
                'eng' => ['CREDIT_LIMIT_REACHED' => 7201, 'USER_UNKNOWN' => 7202, 'RATING_FAILED' => 7204],
            ],
        ]);
    }

    /** the realtime response for a line with the given return code and subscriber language */
    protected function respond($returnCodeName, $language = null)
    {
        $row = [
            'usaget' => 'call',
            'granted_return_code' => Billrun_Factory::config()->getConfigValue('realtime.granted_code.' . $returnCodeName),
        ];
        if (!is_null($language)) {
            $row['foreign']['subscriber']['language'] = $language;
        }
        $responder = new Billrun_ActionManagers_Realtime_Responder_Realtime_Base([
            'row' => $row,
            'config' => [
                'response' => [
                    'fields' => [
                        ['response_field_name' => 'announcement', 'row_field_name' => ['classMethod' => 'getAnnouncement']],
                    ],
                ],
            ],
        ]);
        return $responder->getResponse();
    }

    public function testRatingFailureReturnsCodeOfSubscriberLanguage()
    {
        $response = $this->respond('failed_calculator.rate', 'heb');

        $this->assertSame(['announcement_number' => 7104], $response['announcement']);
    }

    public function testAnotherLanguageReturnsItsOwnCode()
    {
        $response = $this->respond('failed_calculator.rate', 'eng');

        $this->assertSame(['announcement_number' => 7204], $response['announcement']);
    }

    public function testNoAvailableBalancesIsCreditLimitReached()
    {
        $response = $this->respond('no_available_balances', 'heb');

        $this->assertSame(['announcement_number' => 7101], $response['announcement']);
    }

    public function testUnknownSubscriberIsUserUnknownInDefaultLanguage()
    {
        $response = $this->respond('failed_calculator.customer');

        $this->assertSame(['announcement_number' => 7202], $response['announcement']);
    }

    public function testSuccessHasNoAnnouncement()
    {
        $response = $this->respond('ok', 'heb');

        $this->assertArrayNotHasKey('announcement', $response);
    }
}
