<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2026 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Generator for payment gateways reversals files.
 *
 * Cancels confirmed transactions from a prior transactions_request file
 * identified by log_stamp (optionally narrowed by original_txid). Writes the
 * cancelled transactions to a file and ships it to the provider.
 *
 * BRCD-5287
 */
class Billrun_Generator_PaymentGateway_Custom_Reversals extends Billrun_Generator_PaymentGateway_Custom_TransactionsRequest {

	protected static $type = 'reversals';
	protected $filterParams = array('log_stamp', 'original_txid');

	/**
	 * Multi-file (batch) continuation state: the reversible bills that were already
	 * pulled but not treated when the current file hit max_records.
	 */
	protected $pendingReversals = null;

	/**
	 * Reverse while holding the source transactions request file's lock - no approve / reject / cancel / other reversals on it meanwhile
	 */
	public function load() {
		$logStamp = !empty($this->options['log_stamp']) ? $this->options['log_stamp'] : null;
		if (empty($logStamp)) {
			// reports the missing log_stamp
			return $this->loadReversals();
		}
		$fileLock = new Billrun_Generator_PaymentGateway_Custom_TransactionsRequestFileOperationsLock($logStamp);
		if (!$fileLock->lock()) {
			$message = $fileLock->getLockedMessage();
			$this->logFile->updateLogFileField('errors', $message);
			$this->logFile->saveLogFileFields();
			throw new Exception($message);
		}
		try {
			$this->loadReversals();
		} finally {
			if (!$fileLock->release()) {
				Billrun_Factory::log("Problem in releasing the lock of transactions request file " . $logStamp, Zend_Log::ALERT);
			}
		}
	}

	protected function loadReversals() {
		$continuation = is_array($this->pendingReversals);
		$this->hasMoreRecords = false;
		if ($continuation) {
			$this->logFile->setStartProcessTime();
			$matched = $this->pendingReversals;
			$this->pendingReversals = null;
			Billrun_Factory::log()->log('Batch continuation: processing ' . count($matched) . ' remaining reversals for file type ' . $this->configByType['file_type'], Zend_Log::INFO);
		} else {
			if (!$this->validateExtraParams()) {
				$message = "Parameters not validated for file type " . $this->configByType['file_type'] . '. No file was generated.';
				$this->logFile->updateLogFileField('errors', $message);
				$this->logFile->saveLogFileFields();
				throw new Exception($message);
			}
			$this->logFile->setStartProcessTime();

			$logStamp = !empty($this->options['log_stamp']) ? $this->options['log_stamp'] : null;
			if (empty($logStamp)) {
				$message = "Missing mandatory log_stamp parameter for reversals file type " . $this->configByType['file_type'];
				$this->logFile->updateLogFileField('errors', $message);
				$this->logFile->saveLogFileFields();
				throw new Exception($message);
			}
			$originalTxids = static::parseOriginalTxids(!empty($this->options['original_txid']) ? $this->options['original_txid'] : null);

			static::validateReversalsRequest($logStamp);

			Billrun_Factory::log()->log('Parameters are valid for reversals file type ' . $this->configByType['file_type'] . '. Starting to pull bills..', Zend_Log::INFO);

			$matched = $this->loadReversibleBills($logStamp, $originalTxids);
		}
		$this->fileEntitiesLoaded += count($matched);
		// the log record gets the summed entities_loaded/entities_treated fields
		// once, at file close (updateLogGenerationSummary)
		Billrun_Factory::log()->log('generator entities loaded: ' . count($matched), Zend_Log::INFO);

		Billrun_Factory::dispatcher()->trigger('afterGeneratorLoadData', array('generator' => $this));
		$this->data = array();

		$customersAids = array_unique(array_map(function ($b) { return $b['aid']; }, $matched));
		$account = Billrun_Factory::account();
		$accountQuery = array('aid' => array('$in' => array_values($customersAids)));
		$accounts = $account->loadAccountsForQuery($accountQuery);//should be loadAccountsByAidsWithBatches (after BRCD-5167 merged)
		$accountsInArray = array();
		if (is_array($accounts)) {
			foreach ($accounts as $a) {
				$accountsInArray[$a['aid']] = $a;
			}
		}
		$maxRecords = !empty($this->configByType['generator']['max_records']) ? $this->configByType['generator']['max_records'] : null;
		Billrun_Factory::dispatcher()->trigger('beforeGeneratingCustomPaymentGatewayFile', array(static::$type, $this->configByType['file_type'], $this->options, &$matched));

		Billrun_Factory::log()->log("Processing the pulled bills..", Zend_Log::INFO);
		$this->setFileMandatoryFields();

		foreach ($matched as $matchedIndex => $raw) {
			if (!is_null($maxRecords) && count($this->data) == $maxRecords) {
				Billrun_Factory::log()->log("Reached max records limit of " . $maxRecords . " for reversals file type " . $this->configByType['file_type'] . ". The remaining reversals continue in the next file of the batch", Zend_Log::INFO);
				// keep the untreated reversals for the next file of the batch ($matched
				// is always sequentially keyed - built by appends or a prior slice)
				$this->pendingReversals = array_slice($matched, $matchedIndex);
				break;
			}
			if (!isset($accountsInArray[$raw['aid']])) {
				$message = "Account not found for aid " . $raw['aid'] . " when generating reversal for txid " . $raw['txid'] . ". Skipping this reversal..";
				Billrun_Factory::log($message, Zend_Log::ALERT);
				$this->logFile->updateLogFileField('errors', $message);
				continue;
			}
			$accountObj = $accountsInArray[$raw['aid']];
			$mandatoryAccountFields = $this->validateMandatoryFieldsExistence($accountObj, 'account');
			if (!empty($mandatoryAccountFields)) {
				$message = implode(",", $mandatoryAccountFields) . " account fields are missing for aid " . $raw['aid'] . ". Skipping this reversal..";
				Billrun_Factory::log($message, Zend_Log::ALERT);
				$this->logFile->updateLogFileField('errors', $message);
				continue;
			}
			$accountConditions = !empty($this->generatorFilters) && isset($this->generatorFilters['accounts']) ? $this->generatorFilters['accounts'] : array();
			if (!$this->isAccountUpholdConditions($accountObj->getRawData(), $accountConditions)) {
				continue;
			}
			$mandatoryOriginal = $this->validateMandatoryFieldsExistence($raw, 'original_payment_request');
			if (!empty($mandatoryOriginal)) {
				$message = implode(",", $mandatoryOriginal) . " original_payment_request fields are missing for txid " . $raw['txid'] . ". Skipping this reversal..";
				Billrun_Factory::log($message, Zend_Log::ALERT);
				$this->logFile->updateLogFileField('errors', $message);
				continue;
			}

			// Per-aid lock for safety against parallel charge_account.
			$this->aid_to_lock = $raw['aid'];
			Billrun_Factory::log("Trying to lock charge_account operation in order to generate reversal for account " . $raw['aid'], Zend_Log::DEBUG);
			if (!$this->lock()) {
				$message = "Charging is already running for account " . $raw['aid'] . ". Skipping reversal for txid " . $raw['txid'];
				Billrun_Factory::log($message, Zend_Log::NOTICE);
				$this->logFile->updateLogFileField('errors', $message);
				$this->aid_to_lock = null;
				continue;
			}

			// TOCTOU re-read.
			$fresh = Billrun_Bill_Payment::getInstanceByid($raw['txid']);
			if (is_null($fresh) || !$this->isStillCancellable($fresh)) {
				$message = "Bill txid " . $raw['txid'] . " is no longer cancellable (state changed during reversal). Skipping this reversal..";
				Billrun_Factory::log($message, Zend_Log::ALERT);
				$this->logFile->updateLogFileField('errors', $message);
				if (!$this->release()) {
					Billrun_Factory::log("Problem in releasing operation charge_account for account " . $raw['aid'] . " in reversal generation", Zend_Log::ALERT);
				}
				$this->aid_to_lock = null;
				continue;
			}

			$bill = Billrun_Bill_Payment::getInstanceByData($raw);
			$cancellation = $bill->getCancellationPayment();

			$paymentParams = array(
				'amount' => -1 * floatval(Billrun_Util::getIn($raw, 'amount', $raw['due'])),
				'aid'    => $raw['aid'],
				'txid'   => $cancellation->getId(),
			);
			if (isset($accountObj['payment_gateway']['active']['card_token'])) {
				$paymentParams['card_token'] = $accountObj['payment_gateway']['active']['card_token'];
			}
			if (isset($accountObj['payment_gateway']['active']['card_expiration'])) {
				$paymentParams['card_expiration'] = $accountObj['payment_gateway']['active']['card_expiration'];
			}
			$placeHoldersConditions = !empty($this->generatorFilters) && isset($this->generatorFilters['placeholders']) ? $this->generatorFilters['placeholders'] : array();
			$paymentParams['dir'] = isset($raw['dir']) ? $raw['dir'] : 'fc';
			if (!$this->isPaymentUpholdPlaceholders($paymentParams, $placeHoldersConditions)) {
				if (!$this->release()) {
					Billrun_Factory::log("Problem in releasing operation charge_account for account " . $raw['aid'] . " in reversal generation", Zend_Log::ALERT);
				}
				$this->aid_to_lock = null;
				continue;
			}

			$cancellationExtraFields = array(
				'log_stamp' => $this->generatedLogFileStamp,
				'process_time' => new Mongodloid_Date($this->now),
				'file' => $this->getFilename(),
				'waiting_for_confirmation' => true,
			);
			if (!empty($this->batchLogFile)) {
				// bills of a split run carry the shared batch_id (file #1's bills get it retroactively when the run splits)
				$cancellationExtraFields['batch_id'] = $this->batchId;
			}
			$cancellation->setExtraFields($cancellationExtraFields);

			$lineParams = $cancellation->getRawData();
			if (isset($paymentParams['card_token'])) {
				$lineParams['card_token'] = $paymentParams['card_token'];
			}
			if (isset($paymentParams['card_expiration'])) {
				$lineParams['card_expiration'] = $paymentParams['card_expiration'];
			}
			$lineParams['amount'] = $paymentParams['amount'];
			$lineParams['_original_payment_request'] = $raw;

			$extraFields = $this->getCustomPaymentGatewayFields();
			$mergeToExistingArrayFields = array('cpg_name', 'cpg_type', 'cpg_file_type');
			Billrun_Factory::dispatcher()->trigger('beforeGettingRequestFilePaymentDataLine', array(static::$type, $cancellation, &$lineParams, &$extraFields, &$mergeToExistingArrayFields, $accountObj, $this));

			$line = $this->getDataLine($lineParams);

			if ($this->affects_bills) {
				$billStamp = isset($raw['stamp']) ? $raw['stamp'] : '';
				try {
					Billrun_Factory::log("Reversing bill txid " . $raw['txid'] . " (stamp " . $billStamp . ", aid " . $raw['aid'] . "): creating cancellation txid " . $cancellation->getId() . " under log_stamp " . $this->generatedLogFileStamp, Zend_Log::INFO);
					$cancellation->setExtraFields(array_merge_recursive($extraFields, array('pg_request' => $this->billSavedFields)), $mergeToExistingArrayFields);
					$cancellation->save();
					$bill->markCancelled();
					$bill->detachPaidBills();
					$bill->save();
					Billrun_Factory::log("Reversed bill txid " . $raw['txid'] . " (stamp " . $billStamp . "): cancellation txid " . $cancellation->getId() . " created and original marked cancelled", Zend_Log::INFO);
					Billrun_Factory::dispatcher()->trigger('afterReversals', array($bill->getRawData()));
				} catch (Exception $ex) {
					$message = "Error reversing bill txid " . $raw['txid'] . " (stamp " . $billStamp . ", aid " . $raw['aid'] . ") when generating reversals file, " . $ex->getMessage();
					Billrun_Factory::log()->log($message, Zend_Log::ALERT);
					$this->logFile->updateLogFileField('errors', $message);
					if (!$this->release()) {
						Billrun_Factory::log("Problem in releasing operation charge_account for account " . $raw['aid'] . " in reversal generation", Zend_Log::ALERT);
					}
					$this->aid_to_lock = null;
					continue;
				}
			}
			if (!empty($line)) {
				$this->data[] = $line;
			}

			if (!$this->release()) {
				Billrun_Factory::log("Problem in releasing operation charge_account for account " . $raw['aid'] . " in reversal generation", Zend_Log::ALERT);
			}
			$this->aid_to_lock = null;
		}

		$numberOfRecordsToTreat = count($this->data);
		$this->file_transactions_counter = $numberOfRecordsToTreat;
		Billrun_Factory::log()->log('generator entities treated: ' . $numberOfRecordsToTreat, Zend_Log::INFO);
		$this->headers = !empty($header = $this->getHeaderLine()) ? array($header) : array();
		$this->trailers = !empty($trailer = $this->getTrailerLine()) ? array($trailer) : array();
		$this->hasMoreRecords = !empty($this->pendingReversals);
	}

	/**
	 * The generator handlePayment() path (PaymentManager::pay) is not applicable for reversals.
	 * Reversals create cancellation bills directly via Billrun_Bill_Payment::getCancellationPayment().
	 */
	public function handlePayment($account, $paymentParams, $customer, $options) {
		throw new Exception('handlePayment is not applicable to reversals generator');
	}

	/**
	 * Normalise the original_txid input into a list of padded txids.
	 * Accepts:
	 *   - null / empty -> empty list (means "reverse all cancellable bills under the log_stamp").
	 *   - string  -> comma/pipe-separated values (API path).
	 *   - array   -> already-split values (CLI path: Billrun_Controller_Cli auto-splits comma-separated args).
	 */
	protected static function parseOriginalTxids($raw) {
		if (empty($raw)) {
			return array();
		}
		$parts = is_array($raw) ? $raw : preg_split('/[,|]/', $raw);
		$result = array();
		foreach ($parts as $part) {
			$part = trim((string) $part);
			if ($part === '') {
				continue;
			}
			$result[] = Billrun_Bill_Payment::padTxId($part);
		}
		return $result;
	}

	/**
	 * Validate a request to reverse payments of a transactions request file:
	 * the log stamp, and the source transactions request file - it exists, it is not assume_approved,
	 * its generation finished and it was not cancelled / is not being cancelled.
	 * The bill-level assume_approved flag is the primary gate (already in loadReversibleBills query);
	 * this is the file-level gate that gives a clearer error.
	 * Used both before dispatching the request (API) and when running it (CLI / worker, under the file lock).
	 *
	 * @param string $logStamp - the source transactions request file's log stamp
	 * @throws Exception with the reason the request cannot be handled
	 */
	public static function validateReversalsRequest($logStamp) {
		if (empty($logStamp)) {
			throw new Exception("Missing mandatory log_stamp parameter");
		}
		$sourceLog = Billrun_Factory::db()->logCollection()->query(array(
			'source' => 'custom_payment_files',
			'stamp' => $logStamp,
			'payments_file_type' => 'transactions_request',
		))->cursor()->current();
		if (is_null($sourceLog) || $sourceLog->isEmpty()) {
			throw new Exception("Source transactions_request log file with stamp $logStamp not found");
		}
		if (static::isBatchLog($sourceLog)) {
			throw new Exception(static::getBatchLogNotAllowedMessage($logStamp));
		}
		if ($sourceLog->get('file_status') === Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::ASSUME_APPROVED_FILE_STATE) {
			throw new Exception("Reversals are not applicable on assume_approved transactions_request file (log_stamp $logStamp)");
		}
		// the source file must be fully generated and sent
		if (!static::isRequestFileCompleted($sourceLog)) {
			throw new Exception(static::getRequestFileNotCompletedMessage($logStamp));
		}
		if (!empty($sourceLog['cancellation_status'])) {
			throw new Exception("Reversals are not applicable on transactions_request file that was cancelled or is being cancelled (log_stamp $logStamp)");
		}
	}

	/**
	 * Single DB query that returns raw cancellable bills under $logStamp. Throws on:
	 *   - explicit original_txid(s) that don't surface as cancellable payment records
	 *     under $logStamp (either non-existent, regular bill, invoice, different log_stamp,
	 *     or in a non-cancellable state).
	 *   - no cancellable bills at all under $logStamp.
	 *
	 * Cancellation records (same txid as their original) are excluded via cancel:{$exists:false}.
	 */
	protected function loadReversibleBills($logStamp, $originalTxids) {
		try {
			return static::queryReversibleBills($this->gatewayName, $logStamp, $originalTxids);
		} catch (Exception $ex) {
			$this->logFile->updateLogFileField('errors', $ex->getMessage());
			$this->logFile->saveLogFileFields();
			throw $ex;
		}
	}

	/**
	 * Validate that the request has bills to reverse, before dispatching it (API).
	 * The run (CLI / worker) loads the bills again under the file lock (loadReversibleBills).
	 *
	 * @param string $gatewayName - the payment gateway name
	 * @param string $logStamp - the source transactions request file's log stamp
	 * @param string|array $originalTxid - the requested original txids (empty = all the file's cancellable bills)
	 * @throws Exception when there are no cancellable bills / a requested txid cannot be reversed
	 */
	public static function validateReversibleBills($gatewayName, $logStamp, $originalTxid = null) {
		static::queryReversibleBills($gatewayName, $logStamp, static::parseOriginalTxids($originalTxid), true);
	}

	/**
	 * @param boolean $validateOnly - only check the result, without loading the full bills:
	 *   txid only, and a single bill when no txids given (the strict txids check needs every requested txid)
	 */
	protected static function queryReversibleBills($gatewayName, $logStamp, $originalTxids, $validateOnly = false) {
		$query = array(
			'type' => 'rec',
			'log_stamp' => $logStamp,
			'cpg_name' => $gatewayName,
			'cancel' => array('$exists' => false),
			'waiting_for_confirmation' => array('$ne' => true),
			'cancelled' => array('$ne' => true),
			'rejected' => array('$ne' => true),
			'rejection' => array('$ne' => true),
			'denied_by' => array('$exists' => false),
			'is_denial' => array('$ne' => true),
			'assume_approved' => array('$ne' => true),
			'confirmation_time' => array('$exists' => true),
		);
		if (!empty($originalTxids)) {
			$query['txid'] = array('$in' => $originalTxids);
		}
		$billsQuery = Billrun_Factory::db()->billsCollection()->query($query);
		if ($validateOnly) {
			$billsQuery->project(array('txid' => 1));
		}
		$cursor = $billsQuery->cursor();
		if ($validateOnly && empty($originalTxids)) {
			$cursor->limit(1);
		}
		$cancellable = array();
		foreach ($cursor as $doc) {
			$cancellable[] = $doc->getRawData();
		}

		if (!empty($originalTxids)) {
			$cancellableTxids = array_map(function ($b) { return $b['txid']; }, $cancellable);
			$notReversible = array_values(array_diff($originalTxids, $cancellableTxids));
			if (!empty($notReversible)) {
				throw new Exception("Reversals strict abort: the following original_txid value(s) cannot be reversed under log_stamp $logStamp - either not a confirmed payment record from this transactions_request file, or in a non-cancellable state (already cancelled / rejected / denied / assume_approved / waiting for confirmation): " . implode(', ', $notReversible) . ". Aborting with no mutations.");
			}
		}

		if (empty($cancellable)) {
			throw new Exception("No cancellable bills under log_stamp $logStamp");
		}

		return $cancellable;
	}

	/**
	 * Re-check cancellability against a freshly-read bill (TOCTOU defense).
	 */
	protected function isStillCancellable($bill) {
		$d = $bill->getRawData();
		if (!empty($d['waiting_for_confirmation'])) return false;
		if (!empty($d['cancelled'])) return false;
		if (!empty($d['rejected'])) return false;
		if (isset($d['cancel'])) return false;
		if (!empty($d['rejection'])) return false;
		if (isset($d['denied_by'])) return false;
		if (!empty($d['is_denial'])) return false;
		if (!empty($d['assume_approved'])) return false;
		return true;
	}
}
