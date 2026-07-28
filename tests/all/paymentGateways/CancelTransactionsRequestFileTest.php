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
		]);
		$this->tester->dontSeeInCollection('log', [
			'stamp'              => $this->logStamp,
			'cancellation_steps' => ['$exists' => true],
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
		$this->tester->haveInCollection('bills', [
			'type'      => 'rec',
			'method'    => 'automatic',
			'txid'      => 'cancellation_' . $txid,
			'cancel'    => $txid,
			'due'       => -100,
			'aid'       => 1001,
			'amount'    => 100,
		]);

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		// No duplicate cancellation payment should be created
		$this->tester->seeNumElementsInCollection('bills', 1, ['cancel' => $txid]);
		$this->tester->seeInCollection('log', [
			'stamp'                        => $this->logStamp,
			'cancellation_status'          => 'cancelled',
			'cancellation_cancelled_count' => 0,
		]);
	}

	// ─── Guard: affects_bills revert ─────────────────────────────────────────

	public function testAffectsBillsFalseReverts() {
		$this->insertLogEntry('cancellation_in_progress', ['affects_bills' => false]);
		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation failed');
		// cancellation_status must be unset so the UI shows the file's original state
		$this->tester->dontSeeInCollection('log', [
			'stamp'               => $this->logStamp,
			'cancellation_status' => ['$exists' => true],
		]);
	}

	// ─── Guard: bank-processed transactions ──────────────────────────────────

	public function testApprovedTransactionsBlockCancellation() {
		$this->insertLogEntry('cancellation_in_progress', ['response_approved_count' => 2]);
		$this->insertPaymentBill();
		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation failed');
		$this->tester->dontSeeInCollection('log', [
			'stamp'               => $this->logStamp,
			'cancellation_status' => ['$exists' => true],
		]);
		// No bill should have been touched
		$this->tester->dontSeeInCollection('bills', [
			'log_stamp' => $this->logStamp,
			'cancelled'             => true,
		]);
	}

	public function testRejectedTransactionsBlockCancellation() {
		$this->insertLogEntry('cancellation_in_progress', ['response_rejected_count' => 1]);
		$this->insertPaymentBill();
		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation failed');
		$this->tester->dontSeeInCollection('log', [
			'stamp'               => $this->logStamp,
			'cancellation_status' => ['$exists' => true],
		]);
		$this->tester->dontSeeInCollection('bills', [
			'log_stamp' => $this->logStamp,
			'cancelled'             => true,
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
		}
	}

	// ─── Helpers ─────────────────────────────────────────────────────────────

	protected function insertLogEntry($fileStatus, array $extra = []) {
		$this->tester->haveInCollection('log', array_merge([
			'stamp'              => $this->logStamp,
			'type'               => 'custom_payment_gateway',
			'affects_bills'       => true,
			'cancellation_status' => $fileStatus,
			'file_name'           => $this->fileName,
			'backed_to'          => [$this->backupDir],
			'payments_file_type' => 'test_type',
		], $extra));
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

	protected function runCancelCommand($logStamp = null) {
		$stamp = $logStamp ?? $this->logStamp;
		$this->cli->runShellCommand(
			"php public/index.php --env container --cancel_transactions_request_file"
			. " log_stamp={$stamp} payment_gateway=TestGateway"
		);
	}
}
