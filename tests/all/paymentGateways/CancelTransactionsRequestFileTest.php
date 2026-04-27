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
			'stamp'       => $this->logStamp,
			'file_status' => 'cancelled',
		]);
		$this->tester->dontSeeInCollection('log', [
			'stamp'              => $this->logStamp,
			'cancellation_steps' => ['$exists' => true],
		]);

		// Original bill marked cancelled
		$this->tester->seeInCollection('bills', [
			'generated_pg_file_log' => $this->logStamp,
			'cancelled'             => true,
		]);

		// Cancellation payment created
		$this->tester->seeInCollection('bills', [
			'cancel' => $txid,
		]);

		// Local backup file must still exist (verify_backup confirmed it; cancellation preserves it)
		$this->assertFileExists($this->backupDir . '/' . $this->fileName);
	}

	// ─── Resumability ─────────────────────────────────────────────────────────

	public function testResumeAfterFailure() {
		// Simulate a previous run that completed verify_backup + delete_remote but then crashed
		$this->insertLogEntry('cancellation_in_progress', [
			'cancellation_steps' => [
				'verify_backup' => true,
				'delete_remote' => true,
			],
		]);
		$txid = $this->insertPaymentBill();

		$this->runCancelCommand();
		$this->cli->seeInShellOutput('Cancellation worker finished');

		// Should complete: cancel_transactions + mark_cancelled ran
		$this->tester->seeInCollection('log', [
			'stamp'       => $this->logStamp,
			'file_status' => 'cancelled',
		]);

		// Bill should be cancelled (cancel_transactions step ran)
		$this->tester->seeInCollection('bills', [
			'generated_pg_file_log' => $this->logStamp,
			'cancelled'             => true,
		]);
		// Cancellation payment created
		$this->tester->seeInCollection('bills', [
			'cancel' => $txid,
		]);
	}

	// ─── Helpers ─────────────────────────────────────────────────────────────

	protected function insertLogEntry($fileStatus, array $extra = []) {
		$this->tester->haveInCollection('log', array_merge([
			'stamp'              => $this->logStamp,
			'type'               => 'custom_payment_gateway',
			'affects_bills'      => true,
			'file_status'        => $fileStatus,
			'file_name'          => $this->fileName,
			'backed_to'          => [$this->backupDir],
			'payments_file_type' => 'test_type',
		], $extra));
	}

	protected function insertPaymentBill() {
		$txid = 'test_txid_' . uniqid();
		$this->tester->haveInCollection('bills', [
			'type'                  => 'rec',
			'method'                => 'automatic',
			'txid'                  => $txid,
			'generated_pg_file_log' => $this->logStamp,
			'paid'                  => '2',
			'due'                   => 100,
			'aid'                   => 1001,
			'amount'                => 100,
		]);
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
