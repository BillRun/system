<?php

use Codeception\Lib\ModuleContainer;
use Codeception\Module\Cli;

/**
 * BRCD-5287 - Reversals CPF type end-to-end tests.
 */
class generateCpReversalsFileTest extends \Codeception\Test\Unit
{
    /** @var \UnitTester */
    protected $tester;
    private $cli;
    protected $configModel;
    protected $tested_account;
    protected $tested_bill;
    protected $generated_log_stamp;

    const TEST_GATEWAY = 'reversals_test_gw';
    const TEST_REQUEST_FILE_TYPE = 'reversals_test_request';
    const TEST_REVERSALS_FILE_TYPE = 'reversals_test_reversals';

    protected function _before() {
        $this->tester->cleanDB();
        $moduleContainer = new ModuleContainer(new \Codeception\Lib\Di(), []);
        $this->cli = new Cli($moduleContainer);
        $this->configModel = new ConfigModel();
        $this->insertTestGatewaySettings();
    }

    protected function _after() {
    }

    /**
     * Happy path: seed → request → confirm → reverse → assert.
     */
    public function testReversalsHappyPath() {
        $this->setUpAccountAndConfirmedBill();
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->getRequestBillTxid(),
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'cancel' => $this->getRequestBillTxid(),
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->tested_bill['txid'],
            'dir' => $this->tested_bill['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);
    }

    /**
     * Subset filter: only the specified original_txid is reversed; others stay confirmed.
     */
    public function testReversalsSubsetFilter() {
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills();
        $targetTxid = $this->getRequestBillTxid();
        $otherTxid = $this->getRequestBillTxid($second['account']['aid']);
        $this->sendGenerateReversalsCommand($this->generated_log_stamp, $targetTxid);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $targetTxid,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $otherTxid,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'cancel' => $targetTxid,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->tested_bill['txid'],
            'dir' => $this->tested_bill['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);
    }

    /**
     * Two-stage cleanup (BRCD-5287 comment #105061): three accounts produce three request
     * bills under the same log_stamp; first call reverses one by original_txid, second
     * call reverses the remainder via log_stamp alone. All three must end up cancelled.
     */
    public function testReversalsSubsetThenFullLogStamp() {
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill(20);
        $third = $this->seedAdditionalAccountWithBill(30);
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills();
        $txidA = $this->getRequestBillTxid();
        $txidB = $this->getRequestBillTxid($second['account']['aid']);
        $txidC = $this->getRequestBillTxid($third['account']['aid']);

        // Stage 1: reverse only account A.
        $this->sendGenerateReversalsCommand($this->generated_log_stamp, $txidA);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $third['account']['aid'],
            'txid' => $txidC,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'cancel' => $txidA,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->tested_bill['txid'],
            'dir' => $this->tested_bill['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);

        // Stage 2: reverse the remainder via log_stamp only.
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $third['account']['aid'],
            'txid' => $txidC,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'cancel' => $txidB,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $second['bill']['txid'],
            'dir' => $second['bill']['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $third['account']['aid'],
            'cancel' => $txidC,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $third['account']['aid'],
            'txid' => $third['bill']['txid'],
            'dir' => $third['bill']['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);
    }

    /**
     * Abort when the source request bill is still waiting_for_confirmation (not confirmed).
     */
    public function testReversalsAbortsWhenNotConfirmed() {
        $this->setRelevantData();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        // intentionally do NOT confirm the bill
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->cli->seeInShellOutput('No cancellable bills under log_stamp ' . $this->generated_log_stamp);
        $bill = $this->tester->getFromCollection('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->getRequestBillTxid(),
        ]);
        $cancelled = is_array($bill) && isset($bill['cancelled']) ? $bill['cancelled'] : null;
        $this->assertNotTrue($cancelled, 'Bill must not be cancelled when source bill is still waiting_for_confirmation');
    }

    /**
     * Abort when no log match the given log_stamp.
     */
    public function testReversalsAbortsWhenNoBillsMatch() {
        $this->setRelevantData();
        $bogusLogStamp = str_repeat('0', 32);
        $this->sendGenerateReversalsCommand($bogusLogStamp);
        $this->cli->seeInShellOutput('Source transactions_request log file with stamp ' . $bogusLogStamp);
    }

    /**
     * Abort when the source transactions_request log file is in the `assume_approved` state —
     * reversals are not applicable for that file_status.
     */
    public function testReversalsAbortsWhenSourceFileIsAssumeApproved() {
        $this->setUpAccountAndConfirmedBill();
        // Flip the source log record's file_status to assume_approved.
        Billrun_Factory::db()->logCollection()->update(
            [
                'source' => 'custom_payment_files',
                'stamp' => $this->generated_log_stamp,
                'payments_file_type' => 'transactions_request',
            ],
            ['$set' => ['file_status' => Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::ASSUME_APPROVED_FILE_STATE]]
        );
        $txidA = $this->getRequestBillTxid();
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->cli->seeInShellOutput('Reversals are not applicable on assume_approved transactions_request file');
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => ['$ne' => true],
        ]);
    }

    /**
     * Two bills under the same log_stamp where one is not confirmed; reversal with log_stamp only
     * must silently skip the unconfirmed one and reverse just the confirmed one.
     */
    public function testReversalsLogStampOnlySkipsUnconfirmed() {
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        // Confirm only account A's request bill; B stays waiting_for_confirmation.
        $this->confirmGeneratedBills($this->tested_account['aid']);
        $txidA = $this->getRequestBillTxid();
        $txidB = $this->getRequestBillTxid($second['account']['aid']);
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => ['$ne' => true],
        ]);
    }

    /**
     * Same setup (one unconfirmed) but original_txid explicitly includes the unconfirmed one:
     * strict abort — NEITHER bill must be cancelled, and the strict-abort message must appear.
     */
    public function testReversalsAbortsWhenOriginalTxidIncludesUnconfirmed() {
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills($this->tested_account['aid']);
        $txidA = $this->getRequestBillTxid();
        $txidB = $this->getRequestBillTxid($second['account']['aid']);
        $this->sendGenerateReversalsCommand($this->generated_log_stamp, $txidA . ',' . $txidB);
        $this->cli->seeInShellOutput('Reversals strict abort');
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => ['$ne' => true],
        ]);
    }

    /**
     * original_txid contains a txid from a DIFFERENT log_stamp (foreign to the supplied log_stamp):
     * strict abort — NEITHER bill must be cancelled.
     */
    public function testReversalsAbortsWhenOriginalTxidFromDifferentLogStamp() {
        // Batch 1: account A → log_stamp1, confirmed.
        $this->setRelevantData();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $logStamp1 = $this->generated_log_stamp;
        $this->confirmGeneratedBills();
        $txidA = $this->getRequestBillTxid();
        // Batch 2: account B → log_stamp2, confirmed.
        $second = $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp($second['account']['aid']);
        $this->confirmGeneratedBills();
        $txidB = $this->getRequestBillTxid($second['account']['aid']);
        $this->assertNotEquals($logStamp1, $this->generated_log_stamp, 'Second generate must produce a distinct log_stamp');
        // Reverse against log_stamp1 but include txidB (which belongs to log_stamp2).
        $this->sendGenerateReversalsCommand($logStamp1, $txidA . ',' . $txidB);
        $this->cli->seeInShellOutput('Reversals strict abort');
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => ['$ne' => true],
        ]);
    }

    /**
     * A locked account is SKIPPED, not aborted (same behavior as transactions_request):
     * an active charge_account operations lock on the first-processed account makes the
     * per-aid lock() fail; the run must record the error on the log file record, skip
     * that bill and still reverse the other account in the SAME run - no rollback.
     * After releasing the lock, a re-run reverses the remaining bill.
     */
    public function testReversalsSkipsLockedAccountAndLogsError() {
        $this->setRelevantData();
        $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills();

        // Block the FIRST-processed account - the loop must skip it and keep going.
        $orderedAids = $this->getReversibleAidsInNaturalOrder();
        $this->assertCount(2, $orderedAids, 'Expected exactly two reversible bills');
        $blockedAid = $orderedAids[0];
        $otherAid = $orderedAids[1];
        $blockedTxid = $this->getRequestBillTxid($blockedAid);
        $otherTxid = $this->getRequestBillTxid($otherAid);

        // Simulate a charge_account run in-flight for that account (active operations lock).
        $blockingLock = [
            'action' => 'charge_account',
            'filtration' => $blockedAid,
            'start_time' => new Mongodloid_Date(),
        ];
        Billrun_Factory::db()->operationsCollection()->insert($blockingLock);

        $this->sendGenerateReversalsCommand($this->generated_log_stamp);

        // No abort and no rollback - the locked account is skipped with a logged error.
        $this->cli->seeInShellOutput('Charging is already running for account ' . $blockedAid);
        $this->cli->dontSeeInShellOutput('Reversal aborted');
        $this->cli->dontSeeInShellOutput('Rolling back reversal');
        $this->tester->verifyCollectionRecord('log', [
            'source' => 'custom_payment_files',
            'payments_file_type' => 'reversals',
            'errors' => ['$regex' => 'Charging is already running for account ' . $blockedAid],
        ]);

        // The blocked bill is untouched, the other bill is reversed in the SAME run.
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $blockedAid,
            'txid' => $blockedTxid,
            'cancelled' => ['$ne' => true],
        ]);
        $blockedCancellation = $this->tester->getFromCollection('bills', [
            'aid' => $blockedAid,
            'cancel' => ['$exists' => true],
        ]);
        $this->assertEmpty($blockedCancellation, 'No cancellation bill may exist for the skipped account');
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $otherAid,
            'txid' => $otherTxid,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $otherAid,
            'cancel' => $otherTxid,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);

        // No active per-aid lock may be left behind (only the injected blocking lock stays active).
        $leftoverLock = $this->tester->getFromCollection('operations', [
            'action' => 'charge_account',
            'filtration' => $otherAid,
            'end_time' => ['$exists' => false],
        ]);
        $this->assertEmpty($leftoverLock, 'Reversal run must not leak an active charge_account lock for aid ' . $otherAid);

        // Release the blocking lock; the re-run must reverse the remaining bill too.
        Billrun_Factory::db()->operationsCollection()->update(
            ['action' => 'charge_account', 'filtration' => $blockedAid, 'end_time' => ['$exists' => false]],
            ['$set' => ['end_time' => new Mongodloid_Date()]]
        );
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $blockedAid,
            'txid' => $blockedTxid,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $blockedAid,
            'cancel' => $blockedTxid,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
    }

    /**
     * Deterministic rollback with real work to undo (createdCancellations and
     * markedOriginalSnapshots NON-empty when rollbackReversal runs): expected per-bill
     * problems are skipped, so the abort is triggered by an UNEXPECTED mid-mutation
     * failure - the LAST-processed account's paid (tc) bill is deleted, which makes
     * detachPaidBills blow up AFTER both accounts' cancellations were created.
     * rollbackReversal must remove both cancellation bills and restore the originals
     * to their exact pre-reversal snapshots.
     */
    public function testReversalsRollbackUndoesCreatedCancellations() {
        $this->setRelevantData();
        $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills();

        // Replicate loadReversibleBills' unsorted query to learn the processing order,
        // then break the last account so the first one is reversed before the abort.
        $orderedAids = $this->getReversibleAidsInNaturalOrder();
        $this->assertCount(2, $orderedAids, 'Expected exactly two reversible bills');
        $firstAid = $orderedAids[0];
        $failAid = $orderedAids[1];
        $this->assertNotEquals($firstAid, $failAid);
        $firstTxid = $this->getRequestBillTxid($firstAid);
        $beforeAbort = $this->tester->getFromCollection('bills', ['aid' => $firstAid, 'txid' => $firstTxid]);

        // The payment pays another bill (its 'pays' link); capture that linked bill too,
        // since detachPaidBills rewrites it (paid_by, paid, total_paid, left_to_pay).
        $this->assertNotEmpty($beforeAbort['pays'], 'Original payment must link to the bill it pays');
        $payLink = $beforeAbort['pays'][0];
        $linkedKeyField = $payLink['type'] === 'inv' ? 'invoice_id' : 'txid';
        $linkedBefore = $this->tester->getFromCollection('bills', [$linkedKeyField => $payLink['id']]);
        $this->assertNotEmpty($linkedBefore, 'The bill paid by the original payment must exist before the reversal');
        $this->assertNotEmpty($linkedBefore['paid_by'], 'The paid bill must link back to the original payment');

        // Delete the bill the LAST account's payment pays: its reversal fails mid-mutation
        // (detachPaidBills on a missing bill), after its cancellation was already created.
        $failTxid = $this->getRequestBillTxid($failAid);
        $failPaymentBefore = $this->tester->getFromCollection('bills', ['aid' => $failAid, 'txid' => $failTxid]);
        Billrun_Factory::db()->billsCollection()->remove(['aid' => $failAid, 'dir' => 'tc']);

        $this->sendGenerateReversalsCommand($this->generated_log_stamp);

        // The abort fired AFTER both cancellations were created: rollbackReversal had
        // two cancellations to remove and two original snapshots to restore.
        $this->cli->seeInShellOutput('Reversal aborted');
        $this->cli->seeInShellOutput('Rolling back reversal: removing 2 cancellation bills and restoring 2 originals');
        $this->tester->verifyCollectionRecord('log', [
            'source' => 'custom_payment_files',
            'payments_file_type' => 'reversals',
            'errors' => ['$regex' => 'Reversal aborted'],
        ]);

        // The already-created cancellation bills were removed for BOTH accounts...
        foreach ([$firstAid, $failAid] as $aid) {
            $cancellation = $this->tester->getFromCollection('bills', [
                'aid' => $aid,
                'cancel' => ['$exists' => true],
            ]);
            $this->assertEmpty($cancellation, 'The already-created cancellation bill of aid ' . $aid . ' must be removed by rollbackReversal');
        }

        // ...the failing account's payment is restored exactly (uncancelled, pays intact)...
        $failPaymentAfter = $this->tester->getFromCollection('bills', ['aid' => $failAid, 'txid' => $failTxid]);
        $this->assertEquals($failPaymentBefore, $failPaymentAfter, 'Rollback must restore the failing account\'s payment document exactly');

        // ...and every field on the original matches its pre-reversal value (markCancelled/
        // detachPaidBills had rewritten cancelled/pending/waiting_for_confirmation, cleared
        // 'pays' and reset 'left'; the restore must put ALL of them back, including
        // unsetting fields that did not exist before the run).
        $afterAbort = $this->tester->getFromCollection('bills', ['aid' => $firstAid, 'txid' => $firstTxid]);
        $this->assertNotEmpty($afterAbort, 'Original bill must still exist after rollback');
        foreach (['cancelled', 'pending', 'waiting_for_confirmation', 'pays', 'left'] as $field) {
            $beforeValue = is_array($beforeAbort) && array_key_exists($field, $beforeAbort) ? $beforeAbort[$field] : '<unset>';
            $afterValue = is_array($afterAbort) && array_key_exists($field, $afterAbort) ? $afterAbort[$field] : '<unset>';
            $this->assertEquals($beforeValue, $afterValue, "Rollback must restore '" . $field . "' to its pre-reversal snapshot");
        }
        $this->assertEquals($beforeAbort, $afterAbort, 'Rollback must restore the original payment document exactly');
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $firstAid,
            'txid' => $firstTxid,
            'cancelled' => ['$ne' => true],
            'confirmation_time' => ['$exists' => true],
        ]);

        // The bill paid by the original payment must keep its links in BOTH directions:
        // paid_by still references the payment and its derived payment fields are intact.
        $linkedAfter = $this->tester->getFromCollection('bills', [$linkedKeyField => $payLink['id']]);
        $this->assertNotEmpty($linkedAfter, 'The paid bill must still exist after rollback');
        foreach (['paid_by', 'paid', 'total_paid', 'left_to_pay', 'waiting_payments'] as $field) {
            $beforeValue = is_array($linkedBefore) && array_key_exists($field, $linkedBefore) ? $linkedBefore[$field] : '<unset>';
            $afterValue = is_array($linkedAfter) && array_key_exists($field, $linkedAfter) ? $linkedAfter[$field] : '<unset>';
            $this->assertEquals($beforeValue, $afterValue, "Rollback must restore '" . $field . "' on the paid bill");
        }
        $this->assertEquals($linkedBefore, $linkedAfter, 'Rollback must restore the paid bill document exactly');
    }

    /**
     * A debt rec partially covered by an earlier credit rec: first a credit payment
     * (fc 5), then a debt (tc 20) that links to the standing credit but keeps 15 of
     * open debt. The transactions_request must charge only the remainder (15), and
     * reversing it must detach ONLY the reversed payment link - the earlier
     * credit<->debt links (debt.paid_by / credit.pays) must survive in both directions
     * and the debt must fall back to its pre-request state (left_to_pay 15).
     */
    public function testReversalKeepsPriorCreditLinkOnPartiallyCoveredDebt() {
        $seeded = $this->seedAccountWithPartiallyCoveredDebt();
        $aid = $seeded['aid'];
        $this->tested_account = $seeded['account'];

        $credit = $this->tester->getFromCollection('bills', ['aid' => $aid, 'dir' => 'fc']);
        $debt = $this->tester->getFromCollection('bills', ['aid' => $aid, 'dir' => 'tc']);
        $this->assertNotEmpty($credit, 'Credit rec must exist');
        $this->assertNotEmpty($debt, 'Debt rec must exist');

        // Precondition: the debt is partially covered by the credit and still owes 15.
        $creditLink = $this->findRelatedLink($debt['paid_by'] ?? [], $credit['txid']);
        $this->assertNotNull($creditLink, 'Debt must be linked to the prior credit via paid_by');
        $this->assertEquals(5, $creditLink['amount']);
        $this->assertNotNull($this->findRelatedLink($credit['pays'] ?? [], $debt['txid']), 'Credit must link back to the debt via pays');
        $this->assertEquals(15, $debt['left_to_pay']);

        // Generate + confirm the transactions_request: it must charge only the remainder.
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp($aid);
        $this->assertNotEmpty($this->generated_log_stamp, 'Request file must produce a payment for the open debt');
        $this->confirmGeneratedBills();
        $requestTxid = $this->getRequestBillTxid($aid);
        $debtMid = $this->tester->getFromCollection('bills', ['aid' => $aid, 'txid' => $debt['txid']]);
        $requestLink = $this->findRelatedLink($debtMid['paid_by'] ?? [], $requestTxid);
        $this->assertNotNull($requestLink, 'Debt must be linked to the generated payment');
        $this->assertEquals(15, $requestLink['amount'], 'Generated payment must cover only the remaining debt');
        $this->assertNotNull($this->findRelatedLink($debtMid['paid_by'] ?? [], $credit['txid']), 'Credit link must survive the request generation');
        $this->assertEquals(0, $debtMid['left_to_pay']);

        $this->sendGenerateReversalsCommand($this->generated_log_stamp);

        // The generated payment is reversed...
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $aid,
            'txid' => $requestTxid,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $aid,
            'cancel' => $requestTxid,
        ]);

        // ...the debt keeps ONLY the credit link and owes 15 again...
        $debtAfter = $this->tester->getFromCollection('bills', ['aid' => $aid, 'txid' => $debt['txid']]);
        $this->assertNull($this->findRelatedLink($debtAfter['paid_by'] ?? [], $requestTxid), 'Reversed payment must be detached from the debt');
        $remainingLink = $this->findRelatedLink($debtAfter['paid_by'] ?? [], $credit['txid']);
        $this->assertNotNull($remainingLink, 'Credit link must survive the reversal');
        $this->assertEquals(5, $remainingLink['amount']);
        $this->assertCount(1, $debtAfter['paid_by'], 'Debt must keep exactly one paying link (the credit)');
        $this->assertEquals(5, $debtAfter['total_paid']);
        $this->assertEquals(15, $debtAfter['left_to_pay']);
        $this->assertNotTrue($debtAfter['paid'] ?? null, 'Debt must not be considered paid after the reversal');

        // ...and the credit rec itself is untouched, still paying the debt.
        $creditAfter = $this->tester->getFromCollection('bills', ['aid' => $aid, 'txid' => $credit['txid'], 'dir' => 'fc']);
        $creditLinkAfter = $this->findRelatedLink($creditAfter['pays'] ?? [], $debt['txid']);
        $this->assertNotNull($creditLinkAfter, 'Credit must still link to the debt via pays');
        $this->assertEquals(5, $creditLinkAfter['amount']);
        $this->assertEquals(0, $creditAfter['left']);
    }

    /**
     * Same partially-covered-debt scenario, but the reversal run ABORTS mid-loop and
     * rollbackReversal must restore the whole link web. Both accounts get a standing
     * credit (fc 5) plus a debt (tc 20, 15 open) so that whichever account is processed
     * first, its generated payment is reversed before the abort; deleting the LAST
     * account's debt makes its detachPaidBills fail mid-mutation and forces the
     * rollback. The first account's payment, debt (with BOTH paid_by links - credit
     * and payment), and credit docs must be restored exactly; after repairing the
     * broken account, a re-run must reverse both accounts cleanly.
     */
    public function testReversalsRollbackRestoresPriorCreditLinks() {
        $this->seedAccountWithPartiallyCoveredDebt();
        $this->seedAccountWithPartiallyCoveredDebt();
        $this->sendGenerateRequestFileCommand();
        $bill = Billrun_Factory::db()->billsCollection()->query([
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
        ])->cursor()->current();
        $this->generated_log_stamp = $bill->isEmpty() ? null : $bill->get('log_stamp');
        $this->assertNotEmpty($this->generated_log_stamp, 'Request file must produce payments for the open debts');
        $this->confirmGeneratedBills();

        $orderedAids = $this->getReversibleAidsInNaturalOrder();
        $this->assertCount(2, $orderedAids, 'Expected exactly two reversible bills');
        $targetAid = $orderedAids[0];
        $failAid = $orderedAids[1];

        // Pre-abort snapshots of the target account's three documents.
        $requestTxid = $this->getRequestBillTxid($targetAid);
        $paymentBefore = $this->tester->getFromCollection('bills', ['aid' => $targetAid, 'txid' => $requestTxid]);
        $debtBefore = $this->tester->getFromCollection('bills', ['aid' => $targetAid, 'dir' => 'tc']);
        $creditBefore = $this->tester->getFromCollection('bills', ['aid' => $targetAid, 'dir' => 'fc', 'log_stamp' => ['$exists' => false]]);
        $this->assertNotNull($this->findRelatedLink($debtBefore['paid_by'] ?? [], $creditBefore['txid']), 'Debt must carry the credit link before the reversal');
        $this->assertNotNull($this->findRelatedLink($debtBefore['paid_by'] ?? [], $requestTxid), 'Debt must carry the generated payment link before the reversal');
        $this->assertEquals(0, $debtBefore['left_to_pay']);

        // Break the LAST-processed account mid-mutation: deleting its debt makes
        // detachPaidBills fail after both accounts' cancellations were created.
        $failDebtDoc = $this->tester->getFromCollection('bills', ['aid' => $failAid, 'dir' => 'tc']);
        $this->assertNotEmpty($failDebtDoc, 'The failing account must have a debt rec');
        Billrun_Factory::db()->billsCollection()->remove(['aid' => $failAid, 'dir' => 'tc']);

        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->cli->seeInShellOutput('Reversal aborted');
        $this->cli->seeInShellOutput('Rolling back reversal: removing 2 cancellation bills and restoring 2 originals');

        // The created cancellation is gone and all three docs are restored exactly:
        // the payment still pays the debt, the debt still carries BOTH links.
        $cancellation = $this->tester->getFromCollection('bills', ['aid' => $targetAid, 'cancel' => ['$exists' => true]]);
        $this->assertEmpty($cancellation, 'The created cancellation bill must be removed by the rollback');
        $paymentAfter = $this->tester->getFromCollection('bills', ['aid' => $targetAid, 'txid' => $requestTxid]);
        $this->assertNotNull($this->findRelatedLink($paymentAfter['pays'] ?? [], $debtBefore['txid']), 'Rolled-back payment must still pay the debt');
        $this->assertEquals($paymentBefore, $paymentAfter, 'Rollback must restore the payment document exactly');
        $debtAfter = $this->tester->getFromCollection('bills', ['aid' => $targetAid, 'dir' => 'tc']);
        $this->assertNotNull($this->findRelatedLink($debtAfter['paid_by'] ?? [], $creditBefore['txid']), 'Credit link must survive the rollback');
        $this->assertNotNull($this->findRelatedLink($debtAfter['paid_by'] ?? [], $requestTxid), 'Payment link must be restored on the debt');
        $this->assertEquals($debtBefore, $debtAfter, 'Rollback must restore the debt document exactly');
        $creditAfter = $this->tester->getFromCollection('bills', ['aid' => $targetAid, 'dir' => 'fc', 'log_stamp' => ['$exists' => false]]);
        $this->assertEquals($creditBefore, $creditAfter, 'The credit document must stay untouched');

        // Repair the broken account by re-inserting its debt; the re-run must reverse
        // both accounts cleanly: payments cancelled, debts keep only their credit link
        // and owe 15 again.
        Billrun_Factory::db()->billsCollection()->insert($failDebtDoc);
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        foreach ($orderedAids as $aid) {
            $reversedTxid = $this->getRequestBillTxid($aid);
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $aid,
                'txid' => $reversedTxid,
                'cancelled' => true,
            ]);
            $debt = $this->tester->getFromCollection('bills', ['aid' => $aid, 'dir' => 'tc']);
            $credit = $this->tester->getFromCollection('bills', ['aid' => $aid, 'dir' => 'fc', 'log_stamp' => ['$exists' => false]]);
            $this->assertNull($this->findRelatedLink($debt['paid_by'] ?? [], $reversedTxid), 'Reversed payment must be detached from the debt of aid ' . $aid);
            $creditLink = $this->findRelatedLink($debt['paid_by'] ?? [], $credit['txid']);
            $this->assertNotNull($creditLink, 'Credit link must survive the re-run reversal for aid ' . $aid);
            $this->assertEquals(5, $creditLink['amount']);
            $this->assertEquals(15, $debt['left_to_pay']);
        }
    }

    /* ---------- helpers ---------- */

    /**
     * Account with a standing credit rec (fc) and a later debt rec (tc) partially
     * covered by it, leaving ($debtAmount - $creditAmount) of open debt.
     */
    protected function seedAccountWithPartiallyCoveredDebt($creditAmount = 5, $debtAmount = 20) {
        $account = $this->tester->createAccountWithAllMandatoryCustomFields([
            'payment_gateway' => [
                'active' => [
                    'name' => self::TEST_GATEWAY,
                    'bank_code' => 1,
                    'bank_branch_num' => 1,
                    'account_num' => 1,
                    'customer_id' => 1,
                ],
            ],
        ])['entity'];
        $aid = (int) $account['aid'];
        $this->tester->payApi(['aid' => $aid, 'amount' => $creditAmount, 'dir' => 'fc']);
        $this->tester->payApi(['aid' => $aid, 'amount' => $debtAmount, 'dir' => 'tc']);
        return ['account' => $account, 'aid' => $aid];
    }

    /**
     * Find a paid_by/pays link entry pointing at the given bill id, or null.
     */
    protected function findRelatedLink($links, $billId) {
        foreach ((array) $links as $link) {
            if (isset($link['id']) && $link['id'] == $billId) {
                return $link;
            }
        }
        return null;
    }

    /**
     * Aids of the reversible bills under the generated log_stamp, in the same natural
     * (unsorted) order the reversals generator will process them.
     */
    protected function getReversibleAidsInNaturalOrder() {
        $cursor = Billrun_Factory::db()->billsCollection()->query([
            'type' => 'rec',
            'log_stamp' => $this->generated_log_stamp,
            'cancel' => ['$exists' => false],
            'confirmation_time' => ['$exists' => true],
        ])->cursor();
        $aids = [];
        foreach ($cursor as $doc) {
            $aids[] = (int) $doc->get('aid');
        }
        return $aids;
    }

    protected function setUpAccountAndConfirmedBill() {
        $this->setRelevantData();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills();
    }

    protected function confirmGeneratedBills($aid = null) {
        $criteria = ['log_stamp' => $this->generated_log_stamp, 'cancel' => ['$exists' => false]];
        if (!is_null($aid)) {
            $criteria['aid'] = $aid;
        }
        $bills = Billrun_Factory::db()->billsCollection();
        $bills->update(
            $criteria,
            ['$set' => ['waiting_for_confirmation' => false, 'confirmation_time' => new Mongodloid_Date()]],
            ['multiple' => true]
        );
    }

    protected function seedAdditionalAccountWithBill($amount = 20) {
        $account = $this->tester->createAccountWithAllMandatoryCustomFields([
            'payment_gateway' => [
                'active' => [
                    'name' => self::TEST_GATEWAY,
                    'bank_code' => 1,
                    'bank_branch_num' => 1,
                    'account_num' => 1,
                    'customer_id' => 1,
                ],
            ],
        ])['entity'];
        $this->tester->payApi(['aid' => $account['aid'], 'amount' => $amount, 'dir' => 'tc']);
        $bill = current($this->tester->sendBillapiGet(['aid' => $account['aid']], 'bills')['details']);
        return ['account' => $account, 'bill' => $bill];
    }

    protected function setRelevantData() {
        $this->tested_account = $this->tester->createAccountWithAllMandatoryCustomFields([
            'payment_gateway' => [
                'active' => [
                    'name' => self::TEST_GATEWAY,
                    'bank_code' => 1,
                    'bank_branch_num' => 1,
                    'account_num' => 1,
                    'customer_id' => 1,
                ],
            ],
        ])['entity'];
        $this->tester->payApi(['aid' => $this->tested_account['aid'], 'amount' => 10, 'dir' => 'tc']);
        $this->tested_bill = current($this->tester->sendBillapiGet(['aid' => $this->tested_account['aid']], 'bills')['details']);
    }

    protected function sendGenerateRequestFileCommand() {
        return $this->tester->sendGenerateRequestFileCommand($this->cli, self::TEST_GATEWAY, self::TEST_REQUEST_FILE_TYPE);
    }

    protected function sendGenerateReversalsCommand($logStamp, $originalTxid = null) {
        return $this->tester->sendGenerateReversalsCommand($this->cli, self::TEST_GATEWAY, self::TEST_REVERSALS_FILE_TYPE, $logStamp, $originalTxid);
    }

    protected function captureGeneratedLogStamp($aid = null) {
        $bill = Billrun_Factory::db()->billsCollection()->query([
            'aid' => $aid ?: $this->tested_account['aid'],
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
        ])->cursor()->current();
        $this->generated_log_stamp = $bill->isEmpty() ? null : $bill->get('log_stamp');
    }

    protected function getRequestBillTxid($aid = null) {
        $bill = Billrun_Factory::db()->billsCollection()->query([
            'aid' => $aid ?: $this->tested_account['aid'],
            'dir' => 'fc',
            'log_stamp' => $this->generated_log_stamp,
            'cancel' => ['$exists' => false],
        ])->cursor()->current();
        return $bill->isEmpty() ? null : $bill->get('txid');
    }

    /**
     * Inject a synthetic gateway config that defines BOTH transactions_request and reversals.
     */
    public function insertTestGatewaySettings() {
        $test_conf = $this->getSampleConfiguration();
        Billrun_Config::getInstance()->loadDbConfig();
        $current_conf = $this->configModel->getConfig();
        $existing_idx = null;
        foreach ($current_conf['payment_gateways'] as $idx => $pg) {
            if (isset($pg['name']) && $pg['name'] === self::TEST_GATEWAY) {
                $existing_idx = $idx;
                break;
            }
        }
        if ($existing_idx === null) {
            $current_conf['payment_gateways'][] = $test_conf;
        } else {
            $current_conf['payment_gateways'][$existing_idx] = $test_conf;
        }
        $this->configModel->setConfig($current_conf);
        Billrun_Config::getInstance()->loadDbConfig();
        $instances = new ReflectionProperty('Billrun_Base', 'instance');
        $instances->setAccessible(true);
        $instances->setValue(null, []);
    }

    public function getSampleConfiguration() {
        return [
            'name' => self::TEST_GATEWAY,
            'custom' => true,
            'transactions_request' => [[
                'file_type' => self::TEST_REQUEST_FILE_TYPE,
                'export' => [
                    'connection_type' => '',
                    'host' => '',
                    'user' => '',
                    'password' => '',
                    'remote_directory' => '',
                    'export_directory' => '/tmp',
                ],
                'filename' => 'reqfile[[param2_seq]].csv',
                'filename_params' => [[
                    'param' => 'param2_seq',
                    'type' => 'autoinc',
                    'min_value' => 0,
                    'max_value' => 999,
                    'date_group' => '',
                    'padding' => ['character' => '0', 'length' => 3, 'direction' => 'left'],
                    'value' => 'now',
                ]],
                'filtration' => [
                    'placeholders' => [['field' => 'payment_direction', 'op' => '$eq', 'value' => 'fc']],
                    'accounts' => [['field' => 'payment_gateway.active.name', 'op' => '$eq', 'value' => self::TEST_GATEWAY]],
                ],
                'generator' => [
                    'type' => 'fixed',
                    'separator' => '',
                    'header_structure' => [['name' => 'record_id', 'path' => 1, 'type' => 'string', 'hard_coded_value' => 'K']],
                    'data_structure' => [
                        ['name' => 'customer_id', 'path' => 1, 'type' => 'string', 'padding' => ['character' => '0', 'length' => 9, 'direction' => 'left'],
                            'linked_entity' => ['field_name' => 'payment_gateway.active.customer_id', 'entity' => 'account']],
                        ['name' => 'transaction_amount', 'path' => 2, 'padding' => ['character' => '0', 'length' => 13, 'direction' => 'left'],
                            'number_format' => ['decimals' => 2, 'dec_point' => '', 'thousands_sep' => ''], 'type' => 'string',
                            'linked_entity' => ['field_name' => 'amount', 'entity' => 'payment_request']],
                        ['name' => 'transaction_id', 'path' => 3, 'padding' => ['character' => '0', 'length' => 20, 'direction' => 'left'], 'type' => 'string',
                            'linked_entity' => ['field_name' => 'txid', 'entity' => 'payment_request']],
                    ],
                    'trailer_structure' => [
                        ['name' => 'record_typ', 'path' => 1, 'hard_coded_value' => '5'],
                        ['name' => 'number_of_transactions', 'path' => '10', 'type' => 'string',
                            'padding' => ['character' => '0', 'length' => 7, 'direction' => 'left'], 'predefined_values' => 'transactions_num'],
                    ],
                ],
            ]],
            'reversals' => [[
                'file_type' => self::TEST_REVERSALS_FILE_TYPE,
                'export' => [
                    'connection_type' => '',
                    'host' => '',
                    'user' => '',
                    'password' => '',
                    'remote_directory' => '',
                    'export_directory' => '/tmp',
                ],
                'filename' => 'revfile[[param2_seq]].csv',
                'filename_params' => [[
                    'param' => 'param2_seq',
                    'type' => 'autoinc',
                    'min_value' => 0,
                    'max_value' => 999,
                    'date_group' => '',
                    'padding' => ['character' => '0', 'length' => 3, 'direction' => 'left'],
                    'value' => 'now',
                ]],
                'generator' => [
                    'type' => 'fixed',
                    'separator' => '',
                    'header_structure' => [['name' => 'record_id', 'path' => 1, 'type' => 'string', 'hard_coded_value' => 'R']],
                    'data_structure' => [
                        ['name' => 'customer_id', 'path' => 1, 'type' => 'string', 'padding' => ['character' => '0', 'length' => 9, 'direction' => 'left'],
                            'linked_entity' => ['field_name' => 'payment_gateway.active.customer_id', 'entity' => 'account']],
                        ['name' => 'original_txid', 'path' => 2, 'type' => 'string', 'padding' => ['character' => '0', 'length' => 20, 'direction' => 'left'],
                            'linked_entity' => ['field_name' => 'txid', 'entity' => 'original_payment_request']],
                        ['name' => 'original_aid', 'path' => 3, 'type' => 'string', 'padding' => ['character' => '0', 'length' => 9, 'direction' => 'left'],
                            'linked_entity' => ['field_name' => 'aid', 'entity' => 'original_payment_request']],
                        ['name' => 'cancel_amount', 'path' => 4, 'padding' => ['character' => '0', 'length' => 13, 'direction' => 'left'],
                            'number_format' => ['decimals' => 2, 'dec_point' => '', 'thousands_sep' => ''], 'type' => 'string',
                            'linked_entity' => ['field_name' => 'amount', 'entity' => 'payment_request']],
                    ],
                    'trailer_structure' => [
                        ['name' => 'record_typ', 'path' => 1, 'hard_coded_value' => '5'],
                        ['name' => 'number_of_transactions', 'path' => '10', 'type' => 'string',
                            'padding' => ['character' => '0', 'length' => 7, 'direction' => 'left'], 'predefined_values' => 'transactions_num'],
                    ],
                ],
            ]],
        ];
    }
}
