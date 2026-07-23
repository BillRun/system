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

	public function load() {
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
		$originalTxids = $this->parseOriginalTxids(!empty($this->options['original_txid']) ? $this->options['original_txid'] : null);

		$this->assertSourceLogNotAssumeApproved($logStamp);

		Billrun_Factory::log()->log('Parameters are valid for reversals file type ' . $this->configByType['file_type'] . '. Starting to pull bills..', Zend_Log::INFO);

		$matched = $this->loadReversibleBills($logStamp, $originalTxids);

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

		$createdCancellations = array();
		$markedOriginalSnapshots = array();
		$acquiredAids = array();
		try {
			foreach ($matched as $raw) {
				if (!is_null($maxRecords) && count($this->data) == $maxRecords) {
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
				$acquiredAids[] = $raw['aid'];

				// TOCTOU re-read.
				$fresh = Billrun_Bill_Payment::getInstanceByid($raw['txid']);
				if (is_null($fresh) || !$this->isStillCancellable($fresh)) {
					$message = "Bill txid " . $raw['txid'] . " is no longer cancellable (state changed during reversal). Skipping this reversal..";
					Billrun_Factory::log($message, Zend_Log::ALERT);
					$this->logFile->updateLogFileField('errors', $message);
					if (!$this->release()) {
						Billrun_Factory::log("Problem in releasing operation charge_account for account " . $raw['aid'] . " in reversal generation", Zend_Log::ALERT);
					}
					array_pop($acquiredAids);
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
					array_pop($acquiredAids);
					$this->aid_to_lock = null;
					continue;
				}

				$cancellation->setExtraFields(array(
					'log_stamp' => $this->generatedLogFileStamp,
					'process_time' => new Mongodloid_Date($this->now),
					'file' => $this->getFilename(),
					'waiting_for_confirmation' => true,
				));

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
					// $raw is the pristine pre-mutation payment doc; markCancelled/detachPaidBills
					// also rewrite the bills it pays (paid_by, paid, total_paid, left_to_pay...),
					// so snapshot those linked docs too for a wholesale restore on abort.
					$markedOriginalSnapshots[$bill->getId()] = array(
						'original' => $raw,
						'linked_bills' => $this->getLinkedBillsSnapshots($raw),
					);
					$cancellation->setExtraFields(array_merge_recursive($extraFields, array('pg_request' => $this->billSavedFields)), $mergeToExistingArrayFields);
					$cancellation->save();
					$createdCancellations[] = $cancellation->getId();
					$bill->markCancelled();
					$bill->detachPaidBills();
					$bill->save();
					Billrun_Factory::dispatcher()->trigger('afterReversals', array($bill->getRawData()));

					
				}
				if (!empty($line)) {
					$this->data[] = $line;
				}

				if (!$this->release()) {
					Billrun_Factory::log("Problem in releasing operation charge_account for account " . $raw['aid'] . " in reversal generation", Zend_Log::ALERT);
				}
				array_pop($acquiredAids);
				$this->aid_to_lock = null;
			}
		} catch (Exception $ex) {
			$this->rollbackReversal($createdCancellations, $markedOriginalSnapshots);
			foreach ($acquiredAids as $aid) {
				$this->aid_to_lock = $aid;
				$this->release();
			}
			$this->aid_to_lock = null;
			$message = "Reversal aborted: " . $ex->getMessage();
			$this->logFile->updateLogFileField('errors', $message);
			$this->logFile->saveLogFileFields();
			throw new Exception($message);
		}

		$numberOfRecordsToTreat = count($this->data);
		$message = 'generator entities treated: ' . $numberOfRecordsToTreat;
		$this->file_transactions_counter = $numberOfRecordsToTreat;
		Billrun_Factory::log()->log($message, Zend_Log::INFO);
		$this->logFile->updateLogFileField('info', $message);
		$this->headers = !empty($header = $this->getHeaderLine()) ? array($header) : array();
		$this->trailers = !empty($trailer = $this->getTrailerLine()) ? array($trailer) : array();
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
	protected function parseOriginalTxids($raw) {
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
	 * Defensive check on the source log file (transactions_request) referenced by log_stamp.
	 * The bill-level assume_approved flag is the primary gate (already in loadReversibleBills query);
	 * this is the file-level gate that gives a clearer error.
	 */
	protected function assertSourceLogNotAssumeApproved($logStamp) {
		$sourceLog = Billrun_Factory::db()->logCollection()->query(array(
			'source' => 'custom_payment_files',
			'stamp' => $logStamp,
			'payments_file_type' => 'transactions_request',
		))->cursor()->current();
		if (is_null($sourceLog) || $sourceLog->isEmpty()) {
			throw new Exception("Source transactions_request log file with stamp $logStamp not found");
		}
		if ($sourceLog->get('file_status') === Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::ASSUME_APPROVED_FILE_STATE) {
			throw new Exception("Reversals are not applicable on assume_approved transactions_request file (log_stamp $logStamp)");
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
		$query = array(
			'type' => 'rec',
			'log_stamp' => $logStamp,
			'cpg_name' => $this->gatewayName,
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
		$cursor = $this->bills->query($query)->cursor();
		$cancellable = array();
		foreach ($cursor as $doc) {
			$cancellable[] = $doc->getRawData();
		}

		if (!empty($originalTxids)) {
			$cancellableTxids = array_map(function ($b) { return $b['txid']; }, $cancellable);
			$notReversible = array_values(array_diff($originalTxids, $cancellableTxids));
			if (!empty($notReversible)) {
				$message = "Reversals strict abort: the following original_txid value(s) cannot be reversed under log_stamp $logStamp - either not a confirmed payment record from this transactions_request file, or in a non-cancellable state (already cancelled / rejected / denied / assume_approved / waiting for confirmation): " . implode(', ', $notReversible) . ". Aborting with no mutations.";
				$this->logFile->updateLogFileField('errors', $message);
				$this->logFile->saveLogFileFields();
				throw new Exception($message);
			}
		}

		if (empty($cancellable)) {
			$message = "No cancellable bills under log_stamp $logStamp";
			$this->logFile->updateLogFileField('errors', $message);
			$this->logFile->saveLogFileFields();
			throw new Exception($message);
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

	/**
	 * Full pre-mutation copies of the bills the payment pays (invoices / debts referenced
	 * by its 'pays' links). detachPaidBills() rewrites those docs (paid_by, paid,
	 * total_paid, left_to_pay, pending/waiting_payments), so they must be captured
	 * before any mutation for the abort rollback to restore them.
	 */
	protected function getLinkedBillsSnapshots($paymentRaw) {
		$snapshots = array();
		$links = isset($paymentRaw['pays']) ? $paymentRaw['pays'] : array();
		foreach ($links as $link) {
			if (empty($link['type']) || empty($link['id'])) {
				continue;
			}
			try {
				$linked = Billrun_Bill::getInstanceByTypeAndid($link['type'], $link['id']);
			} catch (Exception $e) {
				$linked = null;
			}
			if (empty($linked)) {
				Billrun_Factory::log("Reversal snapshot: linked bill " . $link['type'] . " " . $link['id'] . " of payment " . $paymentRaw['txid'] . " not found", Zend_Log::WARN);
				continue;
			}
			$snapshots[] = $linked->getRawData();
		}
		return $snapshots;
	}

	/**
	 * Best-effort rollback of cancellation records and original-bill mutations already
	 * applied before an in-flight error. Snapshots hold the full pre-mutation documents
	 * of each original payment and of the bills it pays, so restoring them wholesale
	 * also restores the payment<->bill links (pays / paid_by) and the derived fields
	 * (paid, total_paid, left, left_to_pay, pending amounts) that markCancelled and
	 * detachPaidBills rewrite. Restored in reverse processing order so that if several
	 * payments touched the same linked bill, its pristine (earliest) snapshot wins.
	 */
	protected function rollbackReversal($createdCancellations, $markedOriginalSnapshots) {
		Billrun_Factory::log("Rolling back reversal: removing " . count($createdCancellations) . " cancellation bills and restoring " . count($markedOriginalSnapshots) . " originals", Zend_Log::ALERT);
		foreach ($createdCancellations as $cancellationTxid) {
			try {
				Billrun_Factory::log("Rollback: removing cancellation bill txid " . $cancellationTxid . " of log_stamp " . $this->generatedLogFileStamp, Zend_Log::DEBUG);
				$this->bills->remove(array('txid' => $cancellationTxid, 'cancel' => array('$exists' => true), 'log_stamp' => $this->generatedLogFileStamp));
			} catch (Exception $e) {
				Billrun_Factory::log("Rollback failed to remove cancellation txid $cancellationTxid: " . $e->getMessage(), Zend_Log::ALERT);
			}
		}
		foreach (array_reverse($markedOriginalSnapshots, true) as $originalTxid => $snapshot) {
			try {
				Billrun_Factory::log("Rollback: restoring original payment txid " . $originalTxid . " to its pre-reversal snapshot", Zend_Log::DEBUG);
				$this->bills->update(array('_id' => $snapshot['original']['_id']), $snapshot['original']);
			} catch (Exception $e) {
				Billrun_Factory::log("Rollback failed to restore original txid $originalTxid: " . $e->getMessage(), Zend_Log::ALERT);
			}
			foreach ($snapshot['linked_bills'] as $linkedRaw) {
				try {
					Billrun_Factory::log("Rollback: restoring bill " . (isset($linkedRaw['txid']) ? "txid " . $linkedRaw['txid'] : (isset($linkedRaw['invoice_id']) ? "invoice_id " . $linkedRaw['invoice_id'] : "_id " . $linkedRaw['_id'])) . " linked to payment txid " . $originalTxid, Zend_Log::DEBUG);
					$this->bills->update(array('_id' => $linkedRaw['_id']), $linkedRaw);
				} catch (Exception $e) {
					Billrun_Factory::log("Rollback failed to restore a bill linked to txid $originalTxid: " . $e->getMessage(), Zend_Log::ALERT);
				}
			}
		}
	}
}
