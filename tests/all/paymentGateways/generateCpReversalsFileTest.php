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
        // Billrun_Base::getInstance caches instances by args - drop them so no
        // test leaks cached state (generator, config readers) into the next one
        $this->tester->resetBillrunInstances();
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
     * BRCD-5456 - a batch log is not a file: reversals requested with the stamp of a
     * batch (a transactions_request run that was split on max_records) are refused and
     * nothing is reversed. Reversals work per file - reversing one file of the batch
     * leaves the payment of the other file as it was.
     */
    public function testReversalsOnBatchLogStampIsRefused() {
        // transactions_request max_records = 1 with 2 debts => 2 files + their batch log
        $this->overrideTestGatewayGenerators(['max_records' => 1]);
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileApi();
        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs, 'the request run was expected to split to a batch');
        $batchStamp = current($batchLogs)['stamp'];
        $this->assertCount(2, $this->getCpfLogs(['batch_id' => $batchStamp]));
        // confirm the payments of both files, so they are reversible
        Billrun_Factory::db()->billsCollection()->update(
            ['batch_id' => $batchStamp],
            ['$set' => ['waiting_for_confirmation' => false, 'confirmation_time' => new Mongodloid_Date()]],
            ['multiple' => true]
        );

        $this->sendGenerateReversalsCommand($batchStamp);
        $this->cli->seeInShellOutput(Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::getBatchLogNotAllowedMessage($batchStamp));
        $this->tester->verifyCollectionCount('bills', 0, ['cancelled' => true]);
        $this->tester->verifyCollectionCount('bills', 0, ['cancel' => ['$exists' => true]]);

        // per file it works, and only on the requested file
        $this->captureGeneratedLogStamp();
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_account['aid'],
            'log_stamp' => $this->generated_log_stamp,
            'batch_id' => $batchStamp,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'dir' => 'fc',
            'log_stamp' => ['$ne' => $this->generated_log_stamp],
            'batch_id' => $batchStamp,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionCount('bills', 1, ['cancel' => ['$exists' => true]]);
    }

    /**
     * BRCD-5456 - the reversals file type splits on its own max_records as well: the run
     * continues to a new reversals file until every reversible payment is reversed. The
     * reversals files get their own batch log, every cancellation carries the batch_id
     * next to the log_stamp of its own file, and every payment is reversed exactly once.
     *
     * reversals max_records = 1 with 3 confirmed payments (of one request file) => 3 reversals files.
     */
    public function testReversalsBatchSplitsOnMaxRecords() {
        $this->overrideTestGatewayGenerators([], ['max_records' => 1]);
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill(20);
        $third = $this->seedAdditionalAccountWithBill(30);
        $this->sendGenerateRequestFileApi();
        $this->captureGeneratedLogStamp();
        $this->assertNotEmpty($this->generated_log_stamp, 'the request file was not generated');
        $this->confirmGeneratedBills();
        $this->assertCount(0, $this->getCpfLogs(['is_batch_log' => true]), 'the request run itself is a single file');
        $originalTxids = [
            $this->getRequestBillTxid(),
            $this->getRequestBillTxid($second['account']['aid']),
            $this->getRequestBillTxid($third['account']['aid']),
        ];

        $this->sendGenerateReversalsCommand($this->generated_log_stamp);

        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs, 'expected exactly one batch log, of the reversals run');
        $batchLog = current($batchLogs);
        $this->assertSame('reversals', $batchLog['payments_file_type']);
        $this->assertEquals(3, $batchLog['files_count']);
        $this->assertEquals(3, $batchLog['transactions']);
        $fileLogs = $this->getCpfLogs(['batch_id' => $batchLog['stamp']]);
        $this->assertCount(3, $fileLogs, 'every reversals file of the batch must have its own log record');
        $this->assertCount(3, array_unique(array_column($fileLogs, 'file_name')), 'every reversals file must have its own file name');
        foreach ($fileLogs as $fileLog) {
            $this->assertSame('reversals', $fileLog['payments_file_type']);
            $this->assertEquals(1, $fileLog['transactions']);
        }

        $cancellationLogStamps = [];
        foreach ($originalTxids as $originalTxid) {
            $this->tester->verifyCollectionRecord('bills', [
                'txid' => $originalTxid,
                'cancel' => ['$exists' => false],
                'cancelled' => true,
            ]);
            $cancellations = [];
            foreach (Billrun_Factory::db()->billsCollection()->query(['cancel' => $originalTxid])->cursor() as $cancellation) {
                $cancellations[] = $cancellation->getRawData();
            }
            $this->assertCount(1, $cancellations, 'payment ' . $originalTxid . ' must be reversed exactly once');
            $this->assertSame($batchLog['stamp'], $cancellations[0]['batch_id'], 'the cancellation must carry the batch_id of the reversals run');
            $this->assertContains($cancellations[0]['log_stamp'], array_column($fileLogs, 'stamp'), 'the cancellation must point to its own reversals file');
            $cancellationLogStamps[] = $cancellations[0]['log_stamp'];
        }
        $this->assertCount(3, array_unique($cancellationLogStamps), 'one cancellation in every reversals file');
    }

    /**
     * Generate the request file through the API the UI uses
     * (custompaymentgateway/generateTransactionsRequestFile). The API starts the
     * generation in the background - the helper waits for it to finish.
     */
    protected function sendGenerateRequestFileApi() {
        return $this->tester->sendGenerateRequestFileApi(self::TEST_GATEWAY, self::TEST_REQUEST_FILE_TYPE);
    }

    /**
     * Change generator settings (e.g. max_records) of the test gateway that
     * _before inserted, for the transactions_request and / or the reversals file type.
     */
    protected function overrideTestGatewayGenerators(array $requestGeneratorOverrides, array $reversalsGeneratorOverrides = []) {
        $test_conf = $this->getSampleConfiguration();
        $test_conf['transactions_request'][0]['generator'] = array_merge($test_conf['transactions_request'][0]['generator'], $requestGeneratorOverrides);
        $test_conf['reversals'][0]['generator'] = array_merge($test_conf['reversals'][0]['generator'], $reversalsGeneratorOverrides);
        Billrun_Config::getInstance()->loadDbConfig();
        // a fresh model: the one _before used still holds the config it read before it inserted the gateway
        $configModel = new ConfigModel();
        $current_conf = $configModel->getConfig();
        foreach ($current_conf['payment_gateways'] as $idx => $pg) {
            if (isset($pg['name']) && $pg['name'] === self::TEST_GATEWAY) {
                $current_conf['payment_gateways'][$idx] = $test_conf;
            }
        }
        $configModel->setConfig($current_conf);
        Billrun_Config::getInstance()->loadDbConfig();
        $this->tester->resetBillrunInstances();
    }

    /**
     * The custom_payment_files log records matching $query, as raw arrays.
     */
    protected function getCpfLogs(array $query) {
        $query['source'] = 'custom_payment_files';
        $logs = [];
        foreach (Billrun_Factory::db()->logCollection()->query($query)->cursor() as $log) {
            $logs[] = $log->getRawData();
        }
        return $logs;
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
