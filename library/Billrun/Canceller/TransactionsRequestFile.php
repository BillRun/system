<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2026 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Canceller for transactions_request files.
 * Asynchronous worker — resumes from where it stopped if restarted after a failure.
 *
 * @package  Canceller
 * @since    5.16
 */
class Billrun_Canceller_TransactionsRequestFile {

	const STEP_VERIFY_BACKUP        = 'verify_backup';
	const STEP_DELETE_REMOTE        = 'delete_remote';
	const STEP_CANCEL_TRANSACTIONS  = 'cancel_transactions';
	const STEP_MARK_CANCELLED       = 'mark_cancelled';

	protected $logStamp;
	protected $paymentGateway;
	protected $logEntry;
	protected $log;
	protected $bills;

	/** Steps completed in the current run (in-memory only). Written to DB only on failure. */
	protected $completedSteps = [];

	protected $cancelledCount = 0;

	public function __construct($options) {
		if (empty($options['log_stamp'])) {
			throw new Exception('Billrun_Canceller_TransactionsRequestFile: missing log_stamp');
		}
		if (empty($options['payment_gateway'])) {
			throw new Exception('Billrun_Canceller_TransactionsRequestFile: missing payment_gateway');
		}
		$this->logStamp       = $options['log_stamp'];
		$this->paymentGateway = $options['payment_gateway'];
		$this->log   = Billrun_Factory::db()->logCollection();
		$this->bills = Billrun_Factory::db()->billsCollection();
	}

	public function run() {
		$logEntry = $this->getLogEntry();
		if (empty($logEntry)) {
			throw new Exception("Log entry not found for stamp: {$this->logStamp}");
		}
		if (empty($logEntry['affects_bills'])) {
			throw new Exception("Cancellation is only applicable when affects_bills = true (stamp: {$this->logStamp})");
		}
		$expectedStatus = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLATION_IN_PROGRESS_FILE_STATE;
		if (($logEntry['file_status'] ?? '') !== $expectedStatus) {
			throw new Exception("Cannot cancel file with status '{$logEntry['file_status']}' (stamp: {$this->logStamp})");
		}

		Billrun_Factory::log("Starting cancellation for transactions_request file: {$this->logStamp}", Zend_Log::INFO);

		try {
			$this->verifyBackup();
			$this->deleteRemote();
			$this->cancelTransactions();
			$this->markTransactionsRequestCancelled();
		} catch (Exception $ex) {
			// Persist which steps completed so a re-run can resume from where we stopped
			if (!empty($this->completedSteps)) {
				$stepsSet = [];
				foreach ($this->completedSteps as $step) {
					$stepsSet["cancellation_steps.{$step}"] = true;
				}
				$this->log->update(['stamp' => $this->logStamp], ['$set' => $stepsSet]);
			}
			$message = "Cancellation failed for file {$this->logStamp}: " . $ex->getMessage();
			Billrun_Factory::log($message, Zend_Log::ALERT);
			$this->appendLogError($message);
			$this->log->update(
				['stamp' => $this->logStamp],
				['$set' => ['file_status' => Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLATION_FAILED_FILE_STATE]]
			);
			throw $ex;
		}

		Billrun_Factory::log("Cancellation complete for transactions_request file: {$this->logStamp}", Zend_Log::INFO);
	}

	// ─── Steps ───────────────────────────────────────────────────────────────

	protected function verifyBackup() {
		if ($this->isStepDone(self::STEP_VERIFY_BACKUP)) {
			Billrun_Factory::log("Step verify_backup already done, skipping", Zend_Log::DEBUG);
			return;
		}
		$logEntry = $this->getLogEntry();
		$backedTo = (array) ($logEntry['backed_to'] ?? []);
		$fileName = $logEntry['file_name'] ?? '';

		$foundBackup = false;
		foreach ($backedTo as $dir) {
			$filePath = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
			if (file_exists($filePath)) {
				Billrun_Factory::log("Backup verified at: {$filePath}", Zend_Log::INFO);
				$foundBackup = true;
				break;
			}
		}
		if (!$foundBackup) {
			$message = "Cannot cancel file {$this->logStamp}: no local backup found in: " . implode(', ', $backedTo);
			Billrun_Factory::log($message, Zend_Log::ALERT);
			$this->appendLogError($message);
			throw new Exception($message);
		}
		$this->markStepDone(self::STEP_VERIFY_BACKUP);
	}

	protected function deleteRemote() {
		if ($this->isStepDone(self::STEP_DELETE_REMOTE)) {
			Billrun_Factory::log("Step delete_remote already done, skipping", Zend_Log::DEBUG);
			return;
		}
		$logEntry = $this->getLogEntry();
		$fileName = $logEntry['file_name'] ?? '';

		$exportDetails = $this->getExportConfig();
		if (empty($exportDetails)) {
			$message = "No export configuration found for gateway '{$this->paymentGateway}', file type '{$logEntry['payments_file_type']}'. Skipping remote deletion.";
			Billrun_Factory::log($message, Zend_Log::WARN);
			$this->appendLogWarning($message);
			$this->markStepDone(self::STEP_DELETE_REMOTE);
			return;
		}

		$connection = Billrun_Factory::paymentGatewayConnection($exportDetails);
		$deleted    = $connection->deleteExportedFile($fileName);
		if ($deleted) {
			Billrun_Factory::log("Deleted remote file: {$fileName}", Zend_Log::INFO);
		} else {
			if ($connection->remoteFileExists($fileName)) {
				$message = "Failed to delete remote file '{$fileName}' — file still exists on remote.";
				Billrun_Factory::log($message, Zend_Log::ALERT);
				$this->appendLogError($message);
				throw new Exception($message);
			}
			$message = "Remote file '{$fileName}' not found on remote — already deleted, continuing.";
			Billrun_Factory::log($message, Zend_Log::WARN);
			$this->appendLogWarning($message);
		}
		$this->markStepDone(self::STEP_DELETE_REMOTE);
	}

	protected function cancelTransactions() {
		if ($this->isStepDone(self::STEP_CANCEL_TRANSACTIONS)) {
			Billrun_Factory::log("Step cancel_transactions already done, skipping", Zend_Log::DEBUG);
			return;
		}

		$query    = array_merge(
			['generated_pg_file_log' => $this->logStamp],
			Billrun_Bill::getNotRejectedOrCancelledQuery()
		);
		$payments = $this->bills->query($query)->cursor();

		$cancelledCount    = 0;
		$nonCancellable    = [];
		$cancellationsSave = [];

		foreach ($payments as $rawPayment) {
			$payment = Billrun_Bill_Payment::getInstanceByData($rawPayment->getRawData());
			if ($payment->isCancellation() || $payment->isCancelled() || $payment->isRejected() || $payment->isRejection()) {
				$message = "Transaction {$payment->getId()} is not cancellable (already a cancellation, cancelled, or rejection). Skipping.";
				Billrun_Factory::log($message, Zend_Log::ALERT);
				$nonCancellable[] = $payment->getId();
				continue;
			}
			$cancellationPayment = $payment->getCancellationPayment();
			$cancellationsSave[] = $cancellationPayment;
			$payment->markCancelled();
			$payment->detachPaidBills();
			$payment->detachPayingBills();
			$payment->save();
			$cancelledCount++;
		}

		if (!empty($cancellationsSave)) {
			Billrun_Bill_Payment::savePayments($cancellationsSave);
		}

		if (!empty($nonCancellable)) {
			$message = "The following transactions could not be cancelled: " . implode(', ', $nonCancellable);
			Billrun_Factory::log($message, Zend_Log::ALERT);
			$this->appendLogWarning($message);
		}

		Billrun_Factory::log("Cancelled {$cancelledCount} transactions for file {$this->logStamp}", Zend_Log::INFO);
		$this->cancelledCount = $cancelledCount;
		$this->markStepDone(self::STEP_CANCEL_TRANSACTIONS);
	}

	protected function markTransactionsRequestCancelled() {
		if ($this->isStepDone(self::STEP_MARK_CANCELLED)) {
			Billrun_Factory::log("Step mark_cancelled already done, skipping", Zend_Log::DEBUG);
			return;
		}
		$logEntry = $this->getLogEntry();
		$update = [
			'$set' => [
				'cancellation_cancelled_count' => $this->cancelledCount,
				'file_status'                  => Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLED_FILE_STATE,
				'cancellation_completed_at'    => new Mongodloid_Date(),
			],
		];
		if (!empty($logEntry['cancellation_steps'])) {
			$update['$unset'] = ['cancellation_steps' => ''];
		}
		$this->log->update(['stamp' => $this->logStamp], $update);
		$this->logEntry = null;
	}

	// ─── Progress tracking ────────────────────────────────────────────────────

	protected function isStepDone($step) {
		// Check in-memory first (steps done earlier in this same run)
		if (in_array($step, $this->completedSteps, true)) {
			return true;
		}
		// Check DB (steps persisted from a previous failed run)
		$logEntry = $this->getLogEntry();
		return !empty($logEntry['cancellation_steps'][$step]);
	}

	protected function markStepDone($step) {
		// Track in memory only — written to DB only if we later hit an exception
		$this->completedSteps[] = $step;
	}

	// ─── Helpers ──────────────────────────────────────────────────────────────

	protected function getLogEntry() {
		if (empty($this->logEntry)) {
			$cursor = $this->log->query(['stamp' => $this->logStamp, 'type' => 'custom_payment_gateway'])->cursor();
			$entry  = $cursor->current();
			if (!empty($entry)) {
				$this->logEntry = $entry->getRawData();
			}
		}
		return $this->logEntry;
	}

	protected function getExportConfig() {
		$pgConfig = Billrun_Factory::config()->getConfigValue('payment_gateways', []);
		foreach ($pgConfig as $gateway) {
			if (($gateway['name'] ?? '') !== $this->paymentGateway) {
				continue;
			}
			$fileType = $this->logEntry['payments_file_type'] ?? '';
			foreach ($gateway['transactions_request'] ?? [] as $fileTypeDef) {
				if (($fileTypeDef['file_type'] ?? '') === $fileType) {
					return $fileTypeDef['export'] ?? null;
				}
			}
			// Fallback: first transactions_request export config
			if (!empty($gateway['transactions_request'][0]['export'])) {
				return $gateway['transactions_request'][0]['export'];
			}
		}
		return null;
	}

	protected function appendLogError($message) {
		$this->log->update(
			['stamp' => $this->logStamp],
			['$push' => ['errors' => $message]]
		);
	}

	protected function appendLogWarning($message) {
		$this->log->update(
			['stamp' => $this->logStamp],
			['$push' => ['warnings' => $message]]
		);
	}
}
