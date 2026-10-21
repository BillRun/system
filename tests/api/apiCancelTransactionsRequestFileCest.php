<?php

/**
 * API tests for CustompaymentgatewayController::cancelTransactionsRequestFileAction.
 * Covers the validation layer that gates cancellation-job creation; the worker
 * itself is covered by tests/all/paymentGateways/CancelTransactionsRequestFileTest.php.
 */
class apiCancelTransactionsRequestFileCest
{

    private $logStamp;

    public function _before(ApiTester $I)
    {
        $this->logStamp = 'cancel_api_test_' . uniqid();
    }

    // ─── Parameter validation ─────────────────────────────────────────────────

    public function missingLogStampFails(ApiTester $I)
    {
        $this->sendCancel($I, ['log_stamp' => '']);
        $I->seeResponseContainsJson(['status' => 0]);
        $I->seeResponseContains('Missing log_stamp parameter');
    }

    public function missingPaymentGatewayFails(ApiTester $I)
    {
        $this->sendCancel($I, ['payment_gateway' => '']);
        $I->seeResponseContainsJson(['status' => 0]);
        $I->seeResponseContains('Missing payment_gateway parameter');
    }

    public function logEntryNotFoundFails(ApiTester $I)
    {
        $this->sendCancel($I);
        $I->seeResponseContainsJson(['status' => 0]);
        $I->seeResponseContains('Log entry not found');
    }

    // ─── Guard: affects_bills ─────────────────────────────────────────────────

    public function affectsBillsFalseBlocked(ApiTester $I)
    {
        $this->insertLogEntry($I, null, ['affects_bills' => false]);
        $this->sendCancel($I);
        $I->seeResponseContainsJson(['status' => 0]);
        $I->seeResponseContains('affects_bills');
        $this->seeFileNotClaimed($I);
    }

    // ─── Guard: payment gateway matches the file ─────────────────────────────

    public function paymentGatewayMismatchBlocked(ApiTester $I)
    {
        $this->insertLogEntry($I);
        $this->sendCancel($I, ['payment_gateway' => 'OtherGateway']);
        $I->seeResponseContainsJson(['status' => 0]);
        $I->seeResponseContains("does not match the file's payment gateway");
        $this->seeFileNotClaimed($I);
    }

    // ─── Guard: cancellation status ───────────────────────────────────────────

    public function alreadyCancelledBlocked(ApiTester $I)
    {
        $this->insertLogEntry($I, 'cancelled');
        $this->sendCancel($I);
        $I->seeResponseContainsJson(['status' => 0]);
        $I->seeResponseContains('already cancelled');
        // Existing status must not be overwritten
        $I->seeInCollection('log', [
            'stamp'               => $this->logStamp,
            'cancellation_status' => 'cancelled',
        ]);
    }

    public function cancellationInProgressBlocked(ApiTester $I)
    {
        $this->insertLogEntry($I, 'cancellation_in_progress');
        $this->sendCancel($I);
        $I->seeResponseContainsJson(['status' => 0]);
        $I->seeResponseContains('already in progress');
        $I->seeInCollection('log', [
            'stamp'               => $this->logStamp,
            'cancellation_status' => 'cancellation_in_progress',
        ]);
    }

    public function cancellationFailedIsRetryable(ApiTester $I)
    {
        $this->insertLogEntry($I, 'cancellation_failed');
        $this->sendCancel($I);
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['status' => 1]);
        $I->seeResponseContains('Cancellation initiated');
    }

    // ─── Guard: bank-processed transactions ──────────────────────────────────

    public function approvedTransactionBlocked(ApiTester $I)
    {
        $this->insertLogEntry($I);
        $this->insertPaymentBill($I, [
            'confirmation_time'        => new \MongoDB\BSON\UTCDateTime(time() * 1000),
            'waiting_for_confirmation' => false,
        ]);
        $this->sendCancel($I);
        $I->seeResponseContainsJson(['status' => 0]);
        $I->seeResponseContains('already approved or rejected by the bank');
        $this->seeFileNotClaimed($I);
        $this->seeBillsUntouched($I);
    }

    public function rejectedTransactionBlocked(ApiTester $I)
    {
        $this->insertLogEntry($I);
        $this->insertPaymentBill($I, ['rejected' => true]);
        $this->sendCancel($I);
        $I->seeResponseContainsJson(['status' => 0]);
        $I->seeResponseContains('already approved or rejected by the bank');
        $this->seeFileNotClaimed($I);
    }

    // ─── Happy path ───────────────────────────────────────────────────────────

    public function validRequestInitiatesCancellation(ApiTester $I)
    {
        $this->insertLogEntry($I);
        $this->insertPaymentBill($I);
        $this->sendCancel($I);
        $I->seeResponseCodeIs(200);
        $I->seeResponseContainsJson(['status' => 1]);
        $I->seeResponseContains('Cancellation initiated');
        // The file was claimed; the async worker moves it to cancelled/cancellation_failed
        $I->seeInCollection('log', [
            'stamp'               => $this->logStamp,
            'cancellation_status' => ['$exists' => true],
        ]);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    protected function insertLogEntry(ApiTester $I, $cancellationStatus = null, array $extra = [])
    {
        $entry = array_merge([
            'stamp'               => $this->logStamp,
            'type'                => 'custom_payment_gateway',
            'affects_bills'       => true,
            'cancellation_status' => $cancellationStatus,
            'payment_gateway'     => 'TestGateway',
            'file_name'           => 'api_cancel_test.txt',
            'payments_file_type'  => 'test_type',
            'process_time'        => Mongodloid_TypeConverter::fromMongodloid(new Mongodloid_Date()),
        ], $extra);
        if (is_null($cancellationStatus)) {
            unset($entry['cancellation_status']);
        }
        $I->haveInCollection('log', $entry);
    }

    protected function insertPaymentBill(ApiTester $I, array $extra = [])
    {
        $txid = 'api_cancel_txid_' . uniqid();
        $I->haveInCollection('bills', array_merge([
            'type'      => 'rec',
            'method'    => 'automatic',
            'txid'      => $txid,
            'log_stamp' => $this->logStamp,
            'paid'      => '2',
            'due'       => 100,
            'aid'       => 1001,
            'amount'    => 100,
        ], $extra));
        return $txid;
    }

    protected function sendCancel(ApiTester $I, array $overrides = [])
    {
        $I->amBearerAuthenticated($I->getAccessToken());
        $I->sendPOST('/custompaymentgateway/cancelTransactionsRequestFile', array_merge([
            'log_stamp'       => $this->logStamp,
            'payment_gateway' => 'TestGateway',
        ], $overrides));
    }

    protected function seeFileNotClaimed(ApiTester $I)
    {
        $I->dontSeeInCollection('log', [
            'stamp'               => $this->logStamp,
            'cancellation_status' => ['$exists' => true],
        ]);
    }

    protected function seeBillsUntouched(ApiTester $I)
    {
        $I->dontSeeInCollection('bills', [
            'log_stamp' => $this->logStamp,
            'cancelled' => true,
        ]);
    }
}
