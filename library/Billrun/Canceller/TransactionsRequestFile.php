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
 * Business validation (affects_bills, cancellation status, bank response counts) is the
 * responsibility of the cancel API (CustompaymentgatewayController::cancelTransactionsRequestFileAction),
 * which marks the file CANCELLATION_IN_PROGRESS before spawning this worker via the
 * jobs manager or the CLI command. run() refuses files not carrying that mark, so the
 * worker cannot be launched directly from the CLI on a file the API didn't validate.
 *
 * @package  Canceller
 * @since    5.16
 */
class Billrun_Canceller_TransactionsRequestFile {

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
		// Only the cancel API sets CANCELLATION_IN_PROGRESS (after validating), so this
		// blocks running the worker directly from the CLI on a file the API didn't claim
		$expectedStatus = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLATION_IN_PROGRESS_FILE_STATE;
		if (($logEntry['cancellation_status'] ?? '') !== $expectedStatus) {
			throw new Exception("File {$this->logStamp} is not marked for cancellation - cancellation must be requested through the cancel API");
		}

		Billrun_Factory::log("Starting cancellation for transactions_request file: {$this->logStamp}", Zend_Log::INFO);

		try {
			$this->deleteRemote();
			$this->cancelTransactions();
			$this->markTransactionsRequestCancelled();
		} catch (Throwable $th) {
			$this->handleError($th);
		} catch (Exception $ex) {
			$this->handleError($ex);
		}

		Billrun_Factory::log("Cancellation complete for transactions_request file: {$this->logStamp}", Zend_Log::INFO);
	}

	protected function handleError($ex){
		$message = "Cancellation failed for file {$this->logStamp}: " . $ex->getMessage();
		Billrun_Factory::log($message, Zend_Log::ALERT);
		$update = [
			'$set' => [
				'cancellation_status' => Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLATION_FAILED_FILE_STATE,
			],
			'$push' => ['errors' => $message],
		];
		// Persist which steps completed so a re-run can resume from where we stopped
		foreach ($this->completedSteps as $step) {
			$update['$set']["cancellation_steps.{$step}"] = true;
		}
		$result = $this->log->update(['stamp' => $this->logStamp], $update);
		if (is_array($result) && (empty($result['ok']) || $result['n'] != 1)) {
			Billrun_Factory::log("Failed to persist cancellation failure state for file {$this->logStamp}: " . print_r($result, true), Zend_Log::ALERT);
		}
		throw $ex;
	}

	// ─── Steps ───────────────────────────────────────────────────────────────


	protected function deleteRemote() {
		if ($this->isStepDone(self::STEP_DELETE_REMOTE)) {
			Billrun_Factory::log("Step delete_remote already done, skipping", Zend_Log::DEBUG);
			return;
		}
		Billrun_Factory::log("Starting step delete_remote for file {$this->logStamp}", Zend_Log::DEBUG);
		$logEntry = $this->getLogEntry();
		$fileName = $logEntry['file_name'] ?? '';

		$exportDetails = $this->getExportConfig();
		if (empty($exportDetails)) {
			$message = "No export configuration found for gateway '{$this->paymentGateway}', file type '{$logEntry['payments_file_type']}'. Skipping remote deletion.";
			Billrun_Factory::log($message, Zend_Log::WARN);
			$this->appendLogWarning($message);
			$this->markStepDone(self::STEP_DELETE_REMOTE);
			Billrun_Factory::log("Finished step delete_remote for file {$this->logStamp}", Zend_Log::DEBUG);
			return;
		}

		$connection = Billrun_Factory::paymentGatewayConnection($exportDetails);
		$deleted = $connection->deleteExportedFile($fileName);
		if ($deleted) {
			Billrun_Factory::log("Deleted remote file: {$fileName}", Zend_Log::INFO);
		} else {
			$message = "Remote file '{$fileName}' not found on remote — already deleted, continuing.";
			Billrun_Factory::log($message, Zend_Log::NOTICE);
			$this->appendLogWarning($message);
		}
		$this->markStepDone(self::STEP_DELETE_REMOTE);
		Billrun_Factory::log("Finished step delete_remote for file {$this->logStamp}", Zend_Log::DEBUG);
	}

	protected function cancelTransactions() {
		if ($this->isStepDone(self::STEP_CANCEL_TRANSACTIONS)) {
			Billrun_Factory::log("Step cancel_transactions already done, skipping", Zend_Log::DEBUG);
			return;
		}
		Billrun_Factory::log("Starting step cancel_transactions for file {$this->logStamp}", Zend_Log::DEBUG);

		$notCancellableQuery = Billrun_Bill::getNotRejectedOrCancelledQuery();
		// Keep payments already marked cancelled in the scan — a previous run may have crashed
		// after marking them cancelled but before saving their cancellation payments
		unset($notCancellableQuery['cancelled']);
		$query    = array_merge(
			['log_stamp' => $this->logStamp],
			$notCancellableQuery
		);
		$payments = $this->bills->query($query)->cursor();

		$cancelledCount      = 0;
		$nonCancellable      = [];
		$repairCancellations = [];

		try {
			foreach ($payments as $rawPayment) {
				$payment = Billrun_Bill_Payment::getInstanceByData($rawPayment->getRawData());
				if ($payment->isCancellation() || $payment->isRejected() || $payment->isRejection()) {
					$message = "Transaction {$payment->getId()} is not cancellable (already a cancellation or rejection). Skipping.";
					Billrun_Factory::log($message, Zend_Log::DEBUG);
					$nonCancellable[] = $payment->getId();
					continue;
				}
				if ($payment->isCancelled()) {
					if ($this->cancellationPaymentExists($payment->getId())) {
						$message = "Transaction {$payment->getId()} is not cancellable (already cancelled). Skipping.";
						Billrun_Factory::log($message, Zend_Log::DEBUG);
						$nonCancellable[] = $payment->getId();
						continue;
					}
					// Marked cancelled by a previous run that crashed before saving the cancellation payment — create it now.
					// Counted only after the batch save below succeeds, so a failed save is recounted on resume, not double-counted
					Billrun_Factory::log("Transaction {$payment->getId()} is marked cancelled but has no cancellation payment. Creating one.", Zend_Log::WARN);
					$repairCancellations[] = $payment->getCancellationPayment();
					continue;
				}
				$payment->cancel();
				$cancelledCount++;
			}

			if (!empty($repairCancellations)) {
				$ret = Billrun_Bill_Payment::savePayments($repairCancellations);
				if (!isset($ret['ok']) || !$ret['ok']) {
					throw new Exception('An error occurred while saving the cancellation payments');
				}
				$cancelledCount += count($repairCancellations);
			}
		} catch (Throwable $th) {
			// Cancellations already persisted must be counted now — the resumed run will
			// skip them (their cancellation payment exists) and never count them again
			if ($cancelledCount > 0) {
				$this->incrementCancelledCount($cancelledCount);
			}
			throw new Exception("Cancellation step failed after {$cancelledCount} transactions were cancelled: " . $th->getMessage(), 0, $th);
		}

		if (!empty($nonCancellable)) {
			$message = "The following transactions could not be cancelled: " . implode(', ', $nonCancellable);
			Billrun_Factory::log($message, Zend_Log::ALERT);
			$this->appendLogWarning($message);
		}

		$this->incrementCancelledCount($cancelledCount);

		Billrun_Factory::log("Cancelled {$cancelledCount} transactions for file {$this->logStamp}", Zend_Log::INFO);
		$this->markStepDone(self::STEP_CANCEL_TRANSACTIONS);
	}

	protected function markTransactionsRequestCancelled() {
		if ($this->isStepDone(self::STEP_MARK_CANCELLED)) {
			Billrun_Factory::log("Step mark_cancelled already done, skipping", Zend_Log::DEBUG);
			return;
		}
		Billrun_Factory::log("Starting step mark_cancelled for file {$this->logStamp}", Zend_Log::DEBUG);
		$logEntry = $this->getLogEntry();
		$update = [
			'$set' => [
				'cancellation_status'       => Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLED_FILE_STATE,
				'cancellation_completed_at' => new Mongodloid_Date(),
			],
		];
		if (!empty($logEntry['cancellation_steps'])) {
			$update['$unset'] = ['cancellation_steps' => ''];
		}
		$result = $this->log->update(['stamp' => $this->logStamp], $update);
		if (is_array($result) && (empty($result['ok']) || $result['n'] != 1)) {
			Billrun_Factory::log("Failed to mark file {$this->logStamp} as cancelled: " . print_r($result, true), Zend_Log::ALERT);
		}
		$this->logEntry = null;
		Billrun_Factory::log("Finished step mark_cancelled for file {$this->logStamp}", Zend_Log::DEBUG);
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

	protected function cancellationPaymentExists($txid) {
		return $this->bills->query(['cancel' => $txid])->cursor()->limit(1)->count() > 0;
	}

	/**
	 * Persist the number of cancelled transactions on the log entry.
	 * $inc rather than $set — the count accumulates across resumed runs (a run that
	 * fails mid-step persists its partial count, and the resume adds only its own).
	 */
	protected function incrementCancelledCount($count) {
		$result = $this->log->update(
			['stamp' => $this->logStamp],
			['$inc' => ['cancellation_cancelled_count' => $count]]
		);
		if (is_array($result) && (empty($result['ok']) || $result['n'] != 1)) {
			Billrun_Factory::log("Failed to increment cancellation_cancelled_count for file {$this->logStamp}: " . print_r($result, true), Zend_Log::ALERT);
		}
	}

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

	protected function appendLogWarning($message) {
		$result = $this->log->update(
			['stamp' => $this->logStamp],
			['$push' => ['warnings' => $message]]
		);
		if (is_array($result) && (empty($result['ok']) || $result['n'] != 1)) {
			Billrun_Factory::log("Failed to append warning to log entry of file {$this->logStamp}: " . print_r($result, true), Zend_Log::ALERT);
		}
	}
}
