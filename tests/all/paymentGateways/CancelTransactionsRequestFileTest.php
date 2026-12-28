<?php

use Codeception\Lib\ModuleContainer;
use Codeception\Module\Cli;

class CancelTransactionsRequestFileTest extends \Codeception\Test\Unit
{
	/**
	 * @var \AcceptanceTester
	 */
	protected $tester;

	private $cli;
	private $logStamp;
	private $fileName = 'test_request_file.txt';
	private $backupDir;

	protected function _before() {
		$this->tester->cleanDB();
		$moduleContainer = new ModuleContainer(new \Codeception\Lib\Di(), []);
		$this->cli = new Cli($moduleContainer);
		$this->logStamp  = 'cancel_test_' . uniqid();
		$this->backupDir = sys_get_temp_dir() . '/billrun_cancel_test_' . uniqid();
		mkdir($this->backupDir, 0777, true);
		file_put_contents($this->backupDir . '/' . $this->fileName, 'test content');
	}

	protected function _after() {
		@unlink($this->backupDir . '/' . $this->fileName);
		@rmdir($this->backupDir);
		$this->tester->cleanDB();

	}

	// ─── Parameter validation ─────────────────────────────────────────────────

	public function testMissingLogStamp() {
		$this->cli->runShellCommand('php public/index.php --env container --cancel_transactions_request_file payment_gateway=TestGateway');
		$this->cli->seeInShellOutput('log_stamp parameter is required');
	}

	public function testMissingPaymentGateway() {
		$this->cli->runShellCommand("php public/index.php --env container --cancel_transactions_request_file log_stamp={$this->logStamp}");
		$this->cli->seeInShellOutput('payment_gateway parameter is required');
	}

	// ─── Guard checks ─────────────────────────────────────────────────────────

	public function testLogEntryNotFound() {
		$this->runCancelCommand('nonexistent_stamp_xyz');
		$this->cli->seeInShellOutput('Cancellation failed');
	}

	public function testWrongStatusBlocks() {
		$this->insertLogEntry('cancelled');
		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation failed');
	}

	// ─── Happy path ───────────────────────────────────────────────────────────

	public function testSuccessfulCancellation() {
		$this->insertLogEntry('cancellation_in_progress');
		$txid = $this->insertPaymentBill();

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		// Log entry should be marked cancelled and cancellation_steps cleaned up
		$this->tester->seeInCollection('log', [
			'stamp'               => $this->logStamp,
			'cancellation_status' => 'cancelled',
			'cancellation_steps'  => ['$exists' => false],
		]);

		// Original bill marked cancelled
		$this->tester->seeInCollection('bills', [
			'log_stamp' => $this->logStamp,
			'cancelled'             => true,
		]);

		// Cancellation payment created
		$this->tester->seeInCollection('bills', [
			'cancel' => $txid,
		]);

	}

	// ─── Resumability ─────────────────────────────────────────────────────────

	public function testResumeAfterFailure() {
		// Simulate a previous run that completed verify_backup + delete_remote but then crashed
		$this->insertLogEntry('cancellation_in_progress', [
			'cancellation_steps' => [
				'delete_remote' => true,
			],
		]);
		$txid = $this->insertPaymentBill();

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		// delete_remote was already done in the previous run — it must be skipped, not re-run
		$this->cli->seeInShellOutput('Step delete_remote already done, skipping');
		$this->cli->dontSeeInShellOutput('Starting step delete_remote');
		// The remaining steps must still run
		$this->cli->seeInShellOutput('Starting step cancel_transactions');
		$this->cli->seeInShellOutput('Starting step mark_cancelled');

		// Should complete: cancel_transactions + mark_cancelled ran
		$this->tester->seeInCollection('log', [
			'stamp'               => $this->logStamp,
			'cancellation_status' => 'cancelled',
		]);

		// Bill should be cancelled (cancel_transactions step ran)
		$this->tester->seeInCollection('bills', [
			'log_stamp' => $this->logStamp,
			'cancelled'             => true,
		]);
		// Cancellation payment created
		$this->tester->seeInCollection('bills', [
			'cancel' => $txid,
		]);
	}

	public function testResumeAfterCrashBeforeMarkCancelled() {
		// Simulate a previous run that crashed after cancelling the transactions
		// but before marking the file cancelled — that run already $inc'd the count
		// when the cancel_transactions step completed
		$this->insertLogEntry('cancellation_in_progress', [
			'cancellation_steps' => [
				'delete_remote'       => true,
				'cancel_transactions' => true,
			],
			'cancellation_cancelled_count' => 1,
		]);
		$txid = $this->insertPaymentBill(['cancelled' => true]);
		$this->insertCancellationPayment($txid);

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		// Both completed steps must be skipped, only mark_cancelled runs
		$this->cli->seeInShellOutput('Step delete_remote already done, skipping');
		$this->cli->seeInShellOutput('Step cancel_transactions already done, skipping');
		$this->cli->dontSeeInShellOutput('Starting step delete_remote');
		$this->cli->dontSeeInShellOutput('Starting step cancel_transactions');
		$this->cli->seeInShellOutput('Starting step mark_cancelled');

		// The count persisted by the crashed run must survive (skipped step must not $inc again),
		// and cancellation_steps must be cleaned up
		$this->tester->seeInCollection('log', [
			'stamp'                        => $this->logStamp,
			'cancellation_status'          => 'cancelled',
			'cancellation_cancelled_count' => 1,
			'cancellation_steps'           => ['$exists' => false],
		]);

		// The skipped cancel_transactions step must not duplicate the cancellation payment
		$this->tester->seeNumElementsInCollection('bills', 1, ['cancel' => $txid]);
	}

	public function testResumeAfterCrashDuringCancelTransactions() {
		// Simulate a previous run that crashed in the middle of cancel_transactions:
		// one bill already marked cancelled (its cancellation payment was not saved yet —
		// payments are bulk-saved at the end of the step), one untouched. The count was
		// not $inc'd since the step never completed.
		$this->insertLogEntry('cancellation_in_progress', [
			'cancellation_steps' => [
				'delete_remote' => true,
			],
		]);
		$txidDone    = $this->insertPaymentBill(['cancelled' => true]);
		$txidPending = $this->insertPaymentBill();

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		$this->cli->seeInShellOutput('Step delete_remote already done, skipping');
		$this->cli->dontSeeInShellOutput('Starting step delete_remote');
		$this->cli->seeInShellOutput('Starting step cancel_transactions');

		// The untouched bill gets cancelled now
		$this->tester->seeInCollection('bills', ['txid' => $txidPending, 'cancelled' => true]);
		$this->tester->seeInCollection('bills', ['cancel' => $txidPending]);
		// The half-processed bill gets exactly one cancellation payment via the repair path
		$this->tester->seeNumElementsInCollection('bills', 1, ['cancel' => $txidDone]);

		// The re-run counts both: the repaired bill and the pending one
		$this->tester->seeInCollection('log', [
			'stamp'                        => $this->logStamp,
			'cancellation_status'          => 'cancelled',
			'cancellation_cancelled_count' => 2,
		]);
	}

	public function testResumeAfterHardKillWithoutPersistedSteps() {
		// Recovery with no cancellation_steps persisted (hard kill): one bill was already
		// cancelled and counted by a previous run, another is still pending
		$this->insertLogEntry('cancellation_in_progress', [
			'cancellation_cancelled_count' => 1,
		]);
		$txidDone = $this->insertPaymentBill(['cancelled' => true]);
		$this->insertCancellationPayment($txidDone);
		$txidPending = $this->insertPaymentBill();

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		// The pending bill gets cancelled now
		$this->tester->seeInCollection('bills', ['txid' => $txidPending, 'cancelled' => true]);
		$this->tester->seeInCollection('bills', ['cancel' => $txidPending]);
		// The already-processed bill is skipped — no duplicate cancellation payment
		$this->tester->seeNumElementsInCollection('bills', 1, ['cancel' => $txidDone]);

		// The count accumulates: the previous run's 1 + this run's $inc of 1
		$this->tester->seeInCollection('log', [
			'stamp'                        => $this->logStamp,
			'cancellation_status'          => 'cancelled',
			'cancellation_cancelled_count' => 2,
			'cancellation_steps'           => ['$exists' => false],
		]);
	}

	public function testCancelledPaymentWithoutCancellationGetsRepaired() {
		// Simulate a run that crashed after marking the payment cancelled
		// but before saving its cancellation payment
		$this->insertLogEntry('cancellation_in_progress');
		$txid = $this->insertPaymentBill(['cancelled' => true]);

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		// The missing cancellation payment should be created, not flagged cancelled itself
		$this->tester->seeInCollection('bills', ['cancel' => $txid]);
		$this->tester->dontSeeInCollection('bills', ['cancel' => $txid, 'cancelled' => true]);
		$this->tester->seeInCollection('log', [
			'stamp'                        => $this->logStamp,
			'cancellation_status'          => 'cancelled',
			'cancellation_cancelled_count' => 1,
		]);
	}

	public function testCancelledPaymentWithExistingCancellationIsSkipped() {
		$this->insertLogEntry('cancellation_in_progress');
		$txid = $this->insertPaymentBill(['cancelled' => true]);
		// The cancellation payment already exists from a previous run
		$this->insertCancellationPayment($txid);

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		// No duplicate cancellation payment should be created
		$this->tester->seeNumElementsInCollection('bills', 1, ['cancel' => $txid]);
		// The skipped bill is not counted by this run ($inc 0 still creates the field)
		$this->tester->seeInCollection('log', [
			'stamp'                        => $this->logStamp,
			'cancellation_status'          => 'cancelled',
			'cancellation_cancelled_count' => 0,
		]);
	}

	// ─── Edge cases ───────────────────────────────────────────────────────────

	public function testNoPaymentBillsSucceeds() {
		$this->insertLogEntry('cancellation_in_progress');
		// No bills inserted — cancellation should still complete cleanly
		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');
		$this->tester->seeInCollection('log', [
			'stamp'                        => $this->logStamp,
			'cancellation_status'          => 'cancelled',
			'cancellation_cancelled_count' => 0,
		]);
	}

	public function testMultiplePaymentBillsCancelled() {
		$this->insertLogEntry('cancellation_in_progress');
		$txid1 = $this->insertPaymentBill();
		$txid2 = $this->insertPaymentBill();
		$txid3 = $this->insertPaymentBill();
		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');
		$this->tester->seeInCollection('log', [
			'stamp'                        => $this->logStamp,
			'cancellation_status'          => 'cancelled',
			'cancellation_cancelled_count' => 3,
		]);
		foreach ([$txid1, $txid2, $txid3] as $txid) {
			$this->tester->seeInCollection('bills', ['cancel' => $txid]);
			$this->tester->seeInCollection('bills', ['txid' => $txid, 'cancelled' => true]);
		}
	}

	// ─── Batch (BRCD-5456) ────────────────────────────────────────────────────

	/**
	 * Cancelling one file of a batch cancels only the payments of this file:
	 * the other file of the batch (its log record and its payments) and the
	 * batch log itself stay as they were.
	 */
	public function testCancelOneFileOfBatchLeavesOtherFilesUntouched() {
		$batchStamp = 'cancel_test_batch_' . uniqid();
		$otherFileStamp = 'cancel_test_other_' . uniqid();
		$this->insertBatchLogEntry($batchStamp);
		$this->insertLogEntry('cancellation_in_progress', ['batch_id' => $batchStamp]);
		$this->insertLogEntry(null, ['stamp' => $otherFileStamp, 'batch_id' => $batchStamp, 'file_name' => 'other_' . $this->fileName]);
		$cancelledTxid = $this->insertPaymentBill(['batch_id' => $batchStamp]);
		$otherTxid = $this->insertPaymentBill(['batch_id' => $batchStamp, 'log_stamp' => $otherFileStamp]);

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		// the requested file and its payment are cancelled
		$this->tester->seeInCollection('log', [
			'stamp'                        => $this->logStamp,
			'cancellation_status'          => 'cancelled',
			'cancellation_cancelled_count' => 1,
		]);
		$this->tester->seeInCollection('bills', ['txid' => $cancelledTxid, 'cancelled' => true]);
		$this->tester->seeInCollection('bills', ['cancel' => $cancelledTxid]);

		// the other file of the batch is not touched
		$this->tester->seeInCollection('log', [
			'stamp'               => $otherFileStamp,
			'batch_id'            => $batchStamp,
			'cancellation_status' => ['$exists' => false],
		]);
		$this->tester->seeInCollection('bills', [
			'txid'      => $otherTxid,
			'log_stamp' => $otherFileStamp,
			'cancelled' => ['$ne' => true],
		]);
		$this->tester->dontSeeInCollection('bills', ['cancel' => $otherTxid]);

		// the batch log keeps the totals of the run and gets no cancellation status
		$this->tester->seeInCollection('log', [
			'stamp'               => $batchStamp,
			'is_batch_log'        => true,
			'files_count'         => 2,
			'transactions'        => 2,
			'total_amount'        => 200,
			'cancellation_status' => ['$exists' => false],
		]);
	}

	/**
	 * A batch log is not a file: cancelling it is refused - by the API validation
	 * and by the worker - and none of the payments of its files is cancelled.
	 */
	public function testCancelOnBatchLogIsRefused() {
		$batchStamp = 'cancel_test_batch_' . uniqid();
		$this->insertBatchLogEntry($batchStamp);
		$this->insertLogEntry(null, ['batch_id' => $batchStamp]);
		$txid = $this->insertPaymentBill(['batch_id' => $batchStamp]);
		$expectedError = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::getBatchLogNotAllowedMessage($batchStamp);

		// the API validation, before the request is dispatched
		try {
			Billrun_Canceller_TransactionsRequestFile::validateCancellationRequest($batchStamp, 'TestGateway');
			$this->fail('cancel request on a batch log: no exception');
		} catch (Exception $ex) {
			$this->assertStringContainsString($expectedError, $ex->getMessage());
		}

		// the worker itself
		$this->runCancelCommand($batchStamp);
		$this->cli->seeInShellOutput('Cancellation failed');
		$this->cli->seeInShellOutput($expectedError);

		$this->tester->seeInCollection('log', [
			'stamp'               => $batchStamp,
			'is_batch_log'        => true,
			'cancellation_status' => ['$exists' => false],
		]);
		$this->tester->seeInCollection('log', [
			'stamp'               => $this->logStamp,
			'cancellation_status' => ['$exists' => false],
		]);
		$this->tester->seeInCollection('bills', ['txid' => $txid, 'cancelled' => ['$ne' => true]]);
		$this->tester->dontSeeInCollection('bills', ['cancel' => $txid]);
	}

	// ─── Helpers ─────────────────────────────────────────────────────────────

	/**
	 * The batch/parent log of a run that was split to 2 files (BRCD-5456): flagged
	 * is_batch_log, its stamp is the batch_id of its files and bills, and it is
	 * not a file itself (no file name).
	 */
	protected function insertBatchLogEntry($batchStamp) {
		$this->tester->haveInCollection('log', [
			'stamp'              => $batchStamp,
			'source'             => 'custom_payment_files',
			'type'               => 'custom_payment_gateway',
			'payments_file_type' => 'transactions_request',
			'payment_gateway'    => 'TestGateway',
			'affects_bills'      => true,
			'is_batch_log'       => true,
			'files_count'        => 2,
			'transactions'       => 2,
			'total_amount'       => 200,
			'process_time'       => Mongodloid_TypeConverter::fromMongodloid(new Mongodloid_Date()),
		]);
	}

	protected function insertLogEntry($fileStatus, array $extra = []) {
		$entry = array_merge([
			'stamp'              => $this->logStamp,
			'type'               => 'custom_payment_gateway',
			'affects_bills'       => true,
			'cancellation_status' => $fileStatus,
			'file_name'           => $this->fileName,
			'backed_to'          => [$this->backupDir],
			'payments_file_type' => 'test_type',
			// checked by validateCancellation in the worker run - the file was generated by the gateway the cancellation was requested for
			'payment_gateway'    => 'TestGateway',
			// haveInCollection writes with the plain driver - convert the Mongodloid date to its BSON date
			'process_time'       => Mongodloid_TypeConverter::fromMongodloid(new Mongodloid_Date()),
		], $extra);
		if ($fileStatus === null) {
			unset($entry['cancellation_status']);
		}
		$this->tester->haveInCollection('log', $entry);
	}

	protected function insertPaymentBill(array $extra = []) {
		$txid = 'test_txid_' . uniqid();
		$this->tester->haveInCollection('bills', array_merge([
			'type'                  => 'rec',
			'method'                => 'automatic',
			'txid'                  => $txid,
			'log_stamp' => $this->logStamp,
			'paid'                  => '2',
			'due'                   => 100,
			'aid'                   => 1001,
			'amount'                => 100,
		], $extra));
		return $txid;
	}

	protected function insertCancellationPayment($txid) {
		$this->tester->haveInCollection('bills', [
			'type'      => 'rec',
			'method'    => 'automatic',
			'txid'      => 'cancellation_' . $txid,
			'cancel'    => $txid,
			'due'       => -100,
			'aid'       => 1001,
			'amount'    => 100,
		]);
	}

	protected function runCancelCommand($logStamp = null) {
		$stamp = $logStamp ?? $this->logStamp;
		$this->cli->runShellCommand(
			"php public/index.php --env container --cancel_transactions_request_file"
			. " log_stamp={$stamp} payment_gateway=TestGateway"
		);
	}
}
