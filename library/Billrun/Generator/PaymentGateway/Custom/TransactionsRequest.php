<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2019 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Generator for payment gateways transactions files.
 *
 * @package  Billing
 * @since    5.10
 */

class Billrun_Generator_PaymentGateway_Custom_TransactionsRequest extends Billrun_Generator_PaymentGateway_Custom {
	
	use Billrun_Traits_Api_OperationsLock;
	
	const INITIAL_FILE_STATE = "waiting_for_confirmation";
	const ASSUME_APPROVED_FILE_STATE = "assume_approved";
	const CANCELLATION_IN_PROGRESS_FILE_STATE = "cancellation_in_progress";
	const CANCELLATION_FAILED_FILE_STATE = "cancellation_failed";
	const CANCELLED_FILE_STATE = "cancelled";
	const LINKED_APPROVAL_FILES_FIELD = 'linked_approval_files';
	const LINKED_REJECTION_FILES_FIELD = 'linked_rejection_files';
	const PENDING_PAYMENTS_FIELD = 'waiting_for_confirmation';
	const APPROVE_PENDING_PAYMENTS = 'approve';
	const REJECT_PENDING_PAYMENTS = 'reject';
	use Billrun_Traits_ConditionsCheck;
	
	protected static $type = 'transactions_request';
	protected $filterParams = array('aids', 'invoices', 'exclude_accounts', 'billrun_key', 'min_invoice_date', 'mode', 'pay_mode');
	protected $tokenField = null;
	protected $amountField = null;
	protected $generatedLogFileStamp;
	protected $generatorFilters = array();
	protected $extraParamsDef = array();
	protected $options = array();
	protected $extraParamsNames = array();
	protected $fileNameStructure;
	protected $fileNameParams;
	protected $affects_bills = true;
	protected $backedTo = [];
	protected $locked_aid_bills_to_recharge = [];
	protected $locked_aids_to_recharge = [];
	public $customers;
	protected $defaultLocalDir;
	protected $parametersString = '';
	protected $hasPendingPayments = false;
	/**
	 * BRCD-785: aid => the aid whose payment details pay its bills. Resolved once per generated file.
	 * @var array
	 */
	protected $payerAidByAid = array();
	/**
	 * BRCD-785: raw account data of the payer of the bill currently being processed.
	 * @var array
	 */
	protected $payerAccountData = null;
	/**
	 * Multi-file (batch) continuation state: the keyset cursor of the bills
	 * aggregate, and the entities that were already pulled but not treated when
	 * the current file hit max_records - they open the next file of the batch.
	 */
	protected $afterGroupCursor = null;
	protected $pendingCustomers = [];
	const GENERATOR_MAX_RECORDS_PER_BATCH = 50000;

	public function __construct($options) {
		parent::__construct($options);
		$this->fileNameParams = isset($this->configByType['filename_params']) ? $this->configByType['filename_params'] : '';
		$this->fileNameStructure = isset($this->configByType['filename']) ? $this->configByType['filename'] : '';
		$this->initChargeOptions($options);
		$this->defaultLocalDir = Billrun_Util::getBillRunSharedFolderPath(Billrun_Factory::config()->getConfigValue($this->getType() . '.backup_path', './backups/' . $this->getType()));
		// Default local dir cannot be overridden by the user — it is always backed up to
		if (!empty($this->configByType['export']['export_directory'])) {
			$this->localDir = $this->configByType['export']['export_directory'];
			$this->backedTo[] = $this->defaultLocalDir;
		} else {
			$this->localDir = $this->defaultLocalDir;
		}
		// User may supply an additional backup path on top of the default
		$this->additionalBackupPath = !empty($options['backup_path'])
			? Billrun_Util::getBillRunSharedFolderPath($options['backup_path'])
			: null;
		$this->backedTo[] = $this->localDir;
		if (!empty($this->additionalBackupPath) && $this->additionalBackupPath !== $this->localDir) {
			$this->backedTo[] = $this->additionalBackupPath;
		}
		if (isset($this->configByType['filtration'])) {
			$this->generatorFilters = $this->configByType['filtration'];
		}
		$this->extraParamsDef = !empty($this->configByType['parameters']) ? $this->configByType['parameters'] : [];
		$parametersString = "";
		foreach ($this->extraParamsDef as $index => $param) { 
			$field_name = !empty($param['field_name']) ? $param['field_name'] : $param['name'];
			if (!empty($options[$field_name])) {
				if ($param['type'] === "string") {
					$value = !empty($param['regex']) ? (preg_match($param['regex'], $options[$field_name]) ? $options[$field_name] : "") : $options[$field_name];
					$parametersString .= $field_name . "=" . $options[$field_name] . ",";
		}
			}
		}
		$parametersString = trim($parametersString, ",");
		$this->options = $options;
		$this->parametersString = $parametersString;
		$this->initFileGenerationContext();
	}

	/**
	 * Build the per-file generation context: log record, its fields and the file
	 * generator. Called on construction and on every batch file rollover.
	 *
	 * @param bool $isBatchMember true when the file is part of a multi-file batch
	 */
	protected function initFileGenerationContext($isBatchMember = false) {
                $className = $this->getGeneratorClassName();
                $generatorOptions = $this->buildGeneratorOptions();
		$this->createLogFile();
		$this->updateLogCommonFields($this->logFile);
		try {
                $this->fileGenerator = new $className($generatorOptions);
		} catch (Exception $ex) {
                    $this->logFile->updateLogFileField('errors', $ex->getMessage());
			$this->logFile->save();
                    throw new Exception($ex->getMessage());
                }
                $this->initLogFile();
		// the file-only fields: workflow status, backup locations and the batch link
		$this->logFile->updateLogFileField('file_status', Billrun_Util::getFieldVal($this->options['file_status'], Billrun_Util::getFieldVal($this->configByType['file_status'], static::INITIAL_FILE_STATE)));
		$this->logFile->updateLogFileField('backed_to', $this->backedTo);
		if (static::$type === 'transactions_request') {
			$this->logFile->updateLogFileField(static::LINKED_APPROVAL_FILES_FIELD, 0);
			$this->logFile->updateLogFileField(static::LINKED_REJECTION_FILES_FIELD, 0);
		}
		if ($isBatchMember) {
			$this->logFile->updateLogFileField('batch_id', $this->batchId);
		}
	}

	/**
	 * The display/query fields every custom payment files log record carries -
	 * the per-file logs and the batch/parent log get them through the same call.
	 *
	 * @param Billrun_LogFile_CustomPaymentGateway $logFile the log record to update
	 */
	protected function updateLogCommonFields($logFile) {
		$logFile->updateLogFileField(null, null, $this->getCustomPaymentGatewayFields());
		if (!empty($this->options['created_by'])) {
			$logFile->updateLogFileField('created_by', $this->options['created_by']);
		}
		$logFile->updateLogFileField('payment_gateway', $this->options['payment_gateway']);
		$logFile->updateLogFileField('type', 'custom_payment_gateway');
		$logFile->updateLogFileField('payments_file_type', $this->options['type']);
		$logFile->updateLogFileField('parameters_string', $this->parametersString);
		$this->affects_bills = Billrun_Util::getIn($this->configByType, 'affects_bills', true);
		$logFile->updateLogFileField('affects_bills', $this->affects_bills);
	}

	protected function buildGeneratorOptions() {
		$options = parent::buildGeneratorOptions();
		$options['backed_to'] = $this->backedTo;
		return $options;
	}

	public function load() {
		if (!is_dir($this->defaultLocalDir)) {
			mkdir($this->defaultLocalDir, 0755, true);
		}
		if (!is_writable($this->defaultLocalDir)) {
			$message = "Local Directory : " . $this->defaultLocalDir . " is not writable";
			Billrun_Factory::log($message, Zend_Log::ALERT);
			$this->logFile->updateLogFileField('errors', $message);
			$this->logFile->saveLogFileFields();
			throw new Exception($message);
		}
		if (!$this->validateExtraParams()) {
			$message = "Parameters not validated for file type " . $this->configByType['file_type'] . '. No file was generated.';
			$this->logFile->updateLogFileField('errors', $message);
			$this->logFile->saveLogFileFields();
			throw new Exception($message);
			return;
		}
		$this->logFile->setStartProcessTime();
		$this->hasMoreRecords = false;
		$this->fileEntitiesLoaded = 0;
		$this->hasPendingPayments = false;
		Billrun_Factory::log()->log('Parameters are valid for file type ' . $this->configByType['file_type'] . '. Starting to pull entities..', Zend_Log::INFO);
		$filtersQuery = Billrun_Bill_Payment::buildFilterQuery($this->chargeOptions);
		$payMode = isset($this->chargeOptions['pay_mode']) ? $this->chargeOptions['pay_mode'] : 'one_payment';
		$numberOfRecordsToTreat = 0;
		$maxRecords = !empty($this->configByType['generator']['max_records']) ? $this->configByType['generator']['max_records'] : INF;
		$maxRecordsPerTransaction = !empty($this->configByType['generator']['max_records_per_batch']) ? $this->configByType['generator']['max_records_per_batch'] : self::GENERATOR_MAX_RECORDS_PER_BATCH;
		$maxRecordsPerTransaction = min($maxRecords, $maxRecordsPerTransaction);
		// counter scopes: $chunkLoadedEntities counts ONE chunk (a single DB pull, or
		// the pending set carried over from the previous file of the batch);
		// $this->fileEntitiesLoaded sums the chunks of the CURRENT file (reset on
		// every file rollover); $numberOfRecordsToTreat counts the CURRENT file's
		// data lines; the totals across ALL the files of the batch are accumulated
		// onto the batch/parent log record (see updateLogGenerationSummary)
		$chunkLoadedEntities = 0;
		$mayHaveMoreEntitiesInDb = false;
		$maxRecordsReached = false;
		$this->data = array();
		do{
			$customersAidsPerTransaction = [];
			$consumedPendingCustomers = false;
			if (!empty($this->pendingCustomers)) {
				// entities left over from the previous file of the batch (max_records
				// reached) - they came from an already-advanced pull, so the cursor
				// must not be recomputed from them
				$this->customers = $this->pendingCustomers;
				$this->pendingCustomers = [];
				$consumedPendingCustomers = true;
			} else {
				$this->customers = $this->pullNextCustomersChunk($filtersQuery, $payMode, $maxRecordsPerTransaction);
			}
			$chunkLoadedEntities = count($this->customers);
			// only a short DB pull proves the DB is exhausted: a full pull may leave
			// more entities behind it, and a chunk consumed from memory (pending)
			// proves nothing about the DB either way
			$mayHaveMoreEntitiesInDb = $consumedPendingCustomers || ($chunkLoadedEntities == $maxRecordsPerTransaction);
			$this->fileEntitiesLoaded += $chunkLoadedEntities;
			// the log record gets the summed entities_loaded/entities_treated fields
			// once, at file close (updateLogGenerationSummary); per chunk it is only
			// console-logged
			Billrun_Factory::log()->log('generator entities loaded: ' . $chunkLoadedEntities, Zend_Log::INFO);
			if($chunkLoadedEntities == 0 ){
				break;
			}
			Billrun_Factory::dispatcher()->trigger('afterGeneratorLoadData', array('generator' => $this));
			$customersAids = array_unique(array_map(function($ele) {
				return $ele['aid'];
			}, $this->customers));
			Billrun_Factory::log()->log("Pulling $chunkLoadedEntities accounts", Zend_Log::INFO);
			$accountsInArray = [];
			$account = Billrun_Factory::account();
			$accounts = $account->loadAccountsByAidsWithBatches($customersAids);
			$accountsInArray = array();
			if (is_array($accounts)) {
				foreach ($accounts as $account) {
					$accountsInArray[$account['aid']] = $account;
				}
			}
			$this->resolvePayerAccounts($accountsInArray);
		    Billrun_Factory::dispatcher()->trigger('beforeGeneratingCustomPaymentGatewayFile', array(static::$type, $this->configByType['file_type'], $this->options, &$this->customers, $accountsInArray));
			Billrun_Factory::log()->log("Processing the pulled entities..", Zend_Log::DEBUG);
			$this->setFileMandatoryFields();
			// normalize to sequential keys: the cursor's iterator_to_array keys the
			// entities by _id, and $billIndex must be positional for the array_slice
			// below (the untreated tail of the pull) to be correct
			$current_loop_bills = array_values($this->customers);
			$loop_counter = 0;
			do {
				$loop_counter++;
				$this->locked_aid_bills_to_recharge = [];
				$this->locked_aids_to_recharge = [];
				Billrun_Factory::log()->log("Starting transactions request file charging loop number " . $loop_counter . " with " . count($current_loop_bills) . " bills", Zend_Log::DEBUG);
				foreach ($current_loop_bills as $billIndex => $customer) {
					$this->aid_to_lock = null;
					$this->payerAccountData = null;
					if (!is_null($maxRecords) && count($this->data) == $maxRecords) {
						Billrun_Factory::log()->log("Reached max records limit of " . $maxRecords . " for file type " . $this->configByType['file_type'] . ". Stopping the charging loop", Zend_Log::INFO);
						$maxRecordsReached = true;
						// keep the untreated entities (and the locked ones) for the next file of the batch
						$this->pendingCustomers = array_merge(
							array_slice($current_loop_bills, $billIndex),
							$this->locked_aid_bills_to_recharge
						);
						break;
					}
					$paymentParams = array();
					if (isset($accountsInArray[$customer['aid']])) {
						$account = $accountsInArray[$customer['aid']];
						// BRCD-785: the account paying this bill - itself, or its nearest is_payer ancestor
						$payerAid = isset($this->payerAidByAid[$customer['aid']]) ? $this->payerAidByAid[$customer['aid']] : $customer['aid'];
						$payerAccount = isset($accountsInArray[$payerAid]) ? $accountsInArray[$payerAid] : $account;
						$this->payerAccountData = $payerAccount->getRawData();
						if (!$this->handleMandatoryFields($account, 'account', "account with aid: " . $customer['aid'])) {
							continue;
						}
						if (!$this->handleMandatoryFields($payerAccount, 'payer', "payer account with aid: " . $payerAid . ", paying for account with aid: " . $customer['aid'])) {
							continue;
						}
					} else {
						$message = "The aid in one of the payments is : " . $customer['aid'] . " - didn't find account with this aid. Skipping this payment process";
						Billrun_Factory::log($message, Zend_Log::ALERT);
						$this->logFile->updateLogFileField('errors', $message);
						continue;
					}
					$accountConditions = !empty($this->generatorFilters) && isset($this->generatorFilters['accounts']) ? $this->generatorFilters['accounts'] : array();
					if (!$this->isAccountUpholdConditions($account->getRawData(), $accountConditions)) {
						continue;
					}
					// BRCD-785: conditions on the account paying the bill
					$payerConditions = !empty($this->generatorFilters) && isset($this->generatorFilters['payers']) ? $this->generatorFilters['payers'] : array();
					if (!$this->isAccountUpholdConditions($this->payerAccountData, $payerConditions)) {
						continue;
					}
					// the per-file links every payment of this file is created with; bills of a
					// split run also carry the shared batch_id (file #1's bills get it
					// retroactively when the run splits)
					$options = array('collect' => false, 'file_based_charge' => true, 'log_stamp' => $this->generatedLogFileStamp, 'process_time' => new Mongodloid_Date($this->now), 'file' => $this->getFilename());
					if (!empty($this->batchLogFile)) {
						$options['batch_id'] = $this->batchId;
					}
					if (!Billrun_Util::isEqual($customer['left_to_pay'], 0, Billrun_Bill::precision) && !Billrun_Util::isEqual($customer['left'], 0, Billrun_Bill::precision)) {
						$message = "Wrong payment! left and left_to_pay fields are both set, Account id: " . $customer['aid'];
						Billrun_Factory::log($message, Zend_Log::ALERT);
						$this->logFile->updateLogFileField('errors', $message);
						continue;
					}
					if (Billrun_Util::isEqual($customer['left_to_pay'], 0, Billrun_Bill::precision) && Billrun_Util::isEqual($customer['left'], 0, Billrun_Bill::precision)) {
						$message = "Can't pay! left and left_to_pay fields are missing, Account id: " . $customer['aid'];
						Billrun_Factory::log($message, Zend_Log::ALERT);
						$this->logFile->updateLogFileField('errors', $message);
						continue;
					} else if (!Billrun_Util::isEqual($customer['left_to_pay'], 0, Billrun_Bill::precision)) {
						$paymentParams['amount'] = $customer['left_to_pay'];
						$paymentParams['dir'] = 'fc';
					} else if (!Billrun_Util::isEqual($customer['left'], 0, Billrun_Bill::precision)) {
						$paymentParams['amount'] = $customer['left'];
						$paymentParams['dir'] = 'tc';
					}
					if (!empty($customer['invoices']) && is_array($customer['invoices'])) {
						foreach ($customer['invoices'] as $invoice) {
							$id = isset($invoice['invoice_id']) ? $invoice['invoice_id'] : $invoice['txid'];
							$amount = isset($invoice['left']) ? $invoice['left'] : $invoice['left_to_pay'];
							if (Billrun_Util::isEqual($amount, 0, Billrun_Bill::precision)) {
								continue;
							}
							$payDir = isset($invoice['left']) ? 'paid_by' : 'pays';
							$paymentParams[$payDir][$invoice['type']][$id] = $amount;
						}
					}
					if (Billrun_Util::isEqual($paymentParams['amount'], 0, Billrun_Bill::precision)) {
						continue;
					}
					if (($this->isChargeMode() && $paymentParams['amount'] < 0) || ($this->isRefundMode() && $paymentParams['amount'] > 0)) {
						continue;
					}
					$paymentParams['aid'] = $customer['aid'];
					$paymentParams['billrun_key'] = $customer['billrun_key'];
					$paymentParams['source'] = $customer['source'];
					$placeHoldersConditions = !empty($this->generatorFilters) && isset($this->generatorFilters['placeholders']) ? $this->generatorFilters['placeholders'] : array();
					if (!$this->isPaymentUpholdPlaceholders($paymentParams, $placeHoldersConditions)) {
						continue;
					}
					$currentPayment = $this->handlePayment($account, $paymentParams, $customer, $options);
					
					if ($currentPayment == FALSE) {
						continue;
					}
					//If payment is pre-approved don't wait for confirmation and lfag it as such
					if ($this->isAssumeApproved()) {
						$currentPayment->setExtraFields([static::ASSUME_APPROVED_FILE_STATE => true]);
					}
					$params = is_array($currentPayment)? $currentPayment : $currentPayment->getRawData();
					$params = array_merge($params, $this->getPaymentDetailsFields());
					$params['payer_aid'] = $payerAid;
					if (!empty($this->validateMandatoryFieldsExistence($params, 'payment_request'))) {
						$message = "One or more of the file's mandatory fields is missing for the payment request that was created for aid: " . $customer['aid'] . ". The payment was created anyway.";
						Billrun_Factory::log($message, Zend_Log::WARN);
						$this->logFile->updateLogFileField('warnings', $message);
					}
					$extraFields = $this->getCustomPaymentGatewayFields();
					$mergeToExistingArrayFields = ['cpg_name', 'cpg_type', 'cpg_file_type'];
					Billrun_Factory::dispatcher()->trigger('beforeGettingRequestFilePaymentDataLine', array(static::$type, $currentPayment, &$params, &$extraFields, &$mergeToExistingArrayFields, $account, $this));
					$params['_account'] = is_array($account) ? $account : $account->getRawData();
					if (!empty($this->payerAccountData)) {
						$params['_payer_account'] = $this->payerAccountData;
					}
					$line = $this->getDataLine($params);
					if ($this->affects_bills) {
					$currentPayment->setExtraFields(array_merge_recursive($extraFields, ['pg_request' => $this->billSavedFields]), $mergeToExistingArrayFields);
					$currentPayment->save();
					$this->hasPendingPayments = $this->hasPendingPayments || $currentPayment->isWaiting();
					}
					if (!empty($line)) {
						$this->data[] = $line;
						$numberOfRecordsToTreat++;
					}
				}
				if ($maxRecordsReached) {
					break;
				}
				Billrun_Factory::log()->log("Finishing transactions request file charging loop number " . $loop_counter . " with " . (count($current_loop_bills) - count($this->locked_aid_bills_to_recharge)) . " charged bills. Checking if need to start a new one", Zend_Log::DEBUG);
				$current_loop_bills = $this->locked_aid_bills_to_recharge;
				if (count($current_loop_bills) > 0) {
					Billrun_Factory::log()->log("There are " . count($current_loop_bills) . " skipped bills in charging loop number " . $loop_counter . ". Starting a new one", Zend_Log::DEBUG);
				}
			} while ((!empty($current_loop_bills)) &&  ($loop_counter < 3));
			if ($loop_counter == 3) {
				Billrun_Factory::log()->log("Stopped waiting for the skipped accounts to be released after " . $loop_counter . " charging attempts. Failed to load data to the request file, of aids " . implode(",", array_unique(array_keys($this->locked_aids_to_recharge))), Zend_Log::ALERT);
			}
		} while (!$maxRecordsReached && $numberOfRecordsToTreat < $maxRecords && $mayHaveMoreEntitiesInDb);
		if ($numberOfRecordsToTreat == $maxRecords) {
			Billrun_Factory::log()->log("Transactions request number of records to treat in file got to the limit of max records: $maxRecords" , Zend_Log::DEBUG);
		}
		if (empty($this->pendingCustomers) && $numberOfRecordsToTreat >= $maxRecords && $mayHaveMoreEntitiesInDb) {
			// the file filled up exactly at a chunk boundary - eagerly pull the next
			// chunk so the batch knows whether another file is needed (the pull is
			// not wasted: the next file's load consumes it as pending entities)
			$this->pendingCustomers = $this->pullNextCustomersChunk($filtersQuery, $payMode, $maxRecordsPerTransaction);
		}
		$this->hasMoreRecords = !empty($this->pendingCustomers);
		$numberOfRecordsToTreat = count($this->data);
		$this->file_transactions_counter = $numberOfRecordsToTreat;
		Billrun_Factory::log()->log('generator entities treated: ' . $numberOfRecordsToTreat, Zend_Log::INFO);
		$this->logFile->updateLogFileField(static::PENDING_PAYMENTS_FIELD, $this->hasPendingPayments);
		$this->headers = !empty($header = $this->getHeaderLine()) ? [$header] : [];
		$this->trailers = !empty($trailer = $this->getTrailerLine()) ? [$trailer] : [];
	}

	/**
	 * Pull the next entities chunk from the DB and advance the keyset cursor past
	 * it - the single place a pull happens, so every chunk is pulled exactly once
	 * and the cursor can never rewind.
	 *
	 * @return array the pulled entities
	 */
	protected function pullNextCustomersChunk($filtersQuery, $payMode, $maxRecordsPerTransaction) {
		$customers = iterator_to_array(Billrun_Bill::getBillsAggregateValues($filtersQuery, $payMode, $maxRecordsPerTransaction, $this->afterGroupCursor));
		if (!empty($customers)) {
			$this->afterGroupCursor = $this->getAlreadyLoadedQuery($payMode, end($customers));
		}
		return $customers;
	}

	/**
	 * Build the keyset (seek) cursor that resumes the aggregate right after the
	 * last entity of the previous batch. It mirrors the aggregate ordering
	 * (['unique_id_str' => -1], see Billrun_Bill::getBillsAggregateValues): a group
	 * belongs to the next batch when its max invoice_id / txid (unique_id_str) is
	 * lower than the last one loaded. unique_id_str is unique per group - invoice_id
	 * and txid are each unique auto-increment sequences, and internal txids are
	 * zero-padded so they never collide with invoice_ids - so a strict '<' is a
	 * total order with no skipped or duplicated group.
	 *
	 * Returned as a post-$group $match (it references the grouped fields), which
	 * keeps whole account atomicity for one_payment and, being a seek rather than
	 * an accumulated exclusion list, keeps memory and query size constant across
	 * batches.
	 *
	 * @param string $payMode
	 * @param array $lastBllAggregateValue the last (lowest ordered) entity loaded
	 * @return array|null a $match query, or null when there is nothing to resume from
	 */
	protected function getAlreadyLoadedQuery($payMode, $lastBllAggregateValue){
		if (empty($lastBllAggregateValue) || !isset($lastBllAggregateValue['unique_id_str'])) {
			return null;
		}
		return array('unique_id_str' => array('$lt' => (string)$lastBllAggregateValue['unique_id_str']));
	}

	/**
	 * Update the file status  this will afffect the state of the transactions generated to it (i.e. waiting_for_confirmation / assume_approved)
	 */
	public function setFileStatus($newStatus) {
		$this->logFile->updateLogFileField('file_status',$newStatus);
	}

	public function getGeneratorFilters() {
		return $this->generatorFilters;
	}

	public function setGeneratorFilters($generatorFilters) {
		$this->generatorFilters = $generatorFilters;
	}
	protected function isGatewayActive($account) {
		return $account['payment_gateway']['active']['name'] == $this->gatewayName;
	}
	
	protected function initChargeOptions($options) {
		foreach ($options as $paramName => $option) {
			if (in_array($paramName, $this->filterParams)) {
				$this->chargeOptions[$paramName] = $option;
			}
		}
	}
	
	protected function isAssumeApproved() {
		return $this->logFile && $this->logFile->getLogFileFieldValue('file_status') == static::ASSUME_APPROVED_FILE_STATE;
	}
	protected function isRefundMode() {
		return isset($this->chargeOptions['mode']) && $this->chargeOptions['mode'] == 'refund';
	}

	protected function isChargeMode() {
		return isset($this->chargeOptions['mode']) && $this->chargeOptions['mode'] == 'charge';
	}
	
	protected function isPaymentUpholdPlaceholders($paymentDetails, $placeHoldersConditions) {
		$res = true;
		foreach ($placeHoldersConditions as $condition) {
			switch ($condition['field']) {
				case 'amount':
					$newCondition = array(
						'field' => 'amount',
						'op' => $condition['op'],
						'value' => $condition['value']
					);
					if (!$this->isConditionsMeet($paymentDetails, array($newCondition))) {
						$res = false;
					}
					break;

				case 'payment_direction':
					$newCondition = array(
						'field' => 'dir',
						'op' => $condition['op'],
						'value' => $condition['value']
					);
					if (!$this->isConditionsMeet($paymentDetails, array($newCondition))) {
						$res = false;
					}
					break;
				default:
					Billrun_Factory::log()->log("Unknown placeholder for file type " . $this->configByType['file_type'], Zend_Log::INFO);
					break;
			}
		}
		
		return $res;
	}
	
	protected function isAccountUpholdConditions($account, $conditions) {
		if (empty($conditions)) {
			return true;
		}
		if ($this->isConditionsMeet($account, $conditions)) {
			return true;
		}
		return false;
	}
	
	protected function validateExtraParams() {
		$validated = true;
		if (empty($this->extraParamsDef)) {
			return $validated;
		}
		foreach ($this->extraParamsDef as $paramObj) {
			$field_name = !empty($paramObj['field_name']) ? $paramObj['field_name'] : $paramObj['name'];
			Billrun_Factory::dispatcher()->trigger('beforeTransactionsRequestParamValidation', array($field_name, &$this->options[$field_name], &$validated));
			if (empty($field_name)) {
				$validated = false;
				break;
			}
			if ((!isset($paramObj['type']) || $paramObj['type'] == 'string') && isset($this->options[$field_name])) {
				if (!is_string($this->options[$field_name])) {
					$validated = false;
					break;
				}
			}
			if (!isset($paramObj['mandatory']) || !empty($paramObj['mandatory'])) {
				if (!isset($this->options[$field_name])) {
					$validated = false;
					break;
				}
			}
			if (isset($paramObj['regex']) && isset($this->options[$field_name])) {
				if (!preg_match($paramObj['regex'], $this->options[$field_name])) {
					$validated = false;
					break;
				}
			}         
			$this->extraParamsNames[] = $field_name;
			Billrun_Factory::dispatcher()->trigger('afterTransactionsRequestParamValidation', array($field_name, &$this->options[$field_name], &$validated));
			if($validated === false){
				break;
			}
		}
		return $validated;
	}

	public function getType() {
		return "payment_gateways";
	}
	
	public function getCustomPaymentGatewayFields () {
		return [
				'cpg_name' => [!empty($this->gatewayName) ? $this->gatewayName : ""],
				'cpg_type' => [!empty($this->options['type']) ? $this->options['type'] : ""], 
				'cpg_file_type' => [!empty($this->options['file_type']) ? $this->options['file_type'] : ""]
			];
        }
	/**
	 * Validate the file's mandatory fields on an account, logging the missing ones.
	 *
	 * @param Mongodloid_Entity $account the account to validate
	 * @param string $entity the linked entity the mandatory fields were configured under
	 * @param string $subject how the account is named in the error message
	 * @return bool false when a mandatory field is missing and the bill should be skipped
	 */
	protected function handleMandatoryFields($account, $entity, $subject) {
		$mandatory_fields_res = $this->validateMandatoryFieldsExistence($account, $entity);
		if (empty($mandatory_fields_res)) {
			return true;
		}
		$message = implode(",", $mandatory_fields_res) . " fields are missing for " . $subject . ". No payment was created. Skipping this account..";
		Billrun_Factory::log($message, Zend_Log::ALERT);
		$this->logFile->updateLogFileField('errors', $message);
		return false;
		}

	/**
	 * BRCD-785: resolve which account pays each loaded account's bills, loading the payers that have no bills.
	 *
	 * @param array $accountsInArray aid => account entity, by reference
	 */
	protected function resolvePayerAccounts(&$accountsInArray) {
		$this->payerAidByAid = array();
		if (!Billrun_Cycle_Hierarchy::isInUse()) {
			return;
		}
		$missingPayers = array();
		foreach (array_keys($accountsInArray) as $aid) {
			$payerAid = Billrun_Account::getPayerAid($aid);
			$this->payerAidByAid[$aid] = $payerAid;
			if (!isset($accountsInArray[$payerAid])) {
				$missingPayers[$payerAid] = true;
			}
		}
		if (empty($missingPayers)) {
			return;
		}
		$payers = Billrun_Factory::account()->loadAccountsForQuery(array('aid' => array('$in' => array_keys($missingPayers))));
		foreach ((is_array($payers) ? $payers : array()) as $payerAccount) {
			$accountsInArray[$payerAccount['aid']] = $payerAccount;
		}
	}

	/**
	 * BRCD-785: the payment details the request is built with, taken from the account paying the bill.
	 *
	 * @return array
	 */
	protected function getPaymentDetailsFields() {
		$fields = array();
		foreach (array('card_token', 'card_expiration') as $fieldName) {
			$value = Billrun_Util::getIn($this->payerAccountData, array('payment_gateway', 'active', $fieldName));
			if (!is_null($value)) {
				$fields[$fieldName] = $value;
			}
		}
		return $fields;
	}

	public function handlePayment($account, $paymentParams, $customer, $options) {
		$res_params = array_merge(
			['amount' => $paymentParams['amount'], 'aid' => $paymentParams['aid']],
			$this->getPaymentDetailsFields()
		);
		if ($this->affects_bills) {
			try {
				$options['account'] = $account->getRawData();
				if ($this->isAssumeApproved()) {
					$options['waiting_for_confirmation'] = false;
				}
					$this->aid_to_lock = $customer['aid'];
					Billrun_Factory::log("Trying to lock charge_account operation in order to generate cpf request payment for account " . $customer['aid'], Zend_Log::DEBUG);
					if (!$this->lock()) {
						Billrun_Factory::log("Charging is already running for account " . $customer['aid'] . ". Moving on to the next account", Zend_Log::NOTICE);
						$this->locked_aids_to_recharge[$this->aid_to_lock] = true;
						$this->locked_aid_bills_to_recharge[] = $customer;
						return false;
					}
				$paymentReseponse = Billrun_PaymentManager::getInstance()->pay($customer['payment_method'], array($paymentParams), $options);
					if (!$this->release()) {
						Billrun_Factory::log("Problem in releasing operation charge_account for account " . $customer['aid'] . " in cpf request file generation", Zend_Log::ALERT);
						return false;
					}
				$payment = $paymentReseponse['payment'];
				Billrun_Factory::log()->log('Updated debt payment details - aid: ' . $paymentParams['aid'] . ' ,amount: ' . $paymentParams['amount'] . '. This payment is wating for approval.', Zend_Log::INFO);
			} catch (Exception $e) {
				$message = 'Error paying debt for account ' . $paymentParams['aid'] . ' when generating transactions request file, ' . $e->getMessage();
				Billrun_Factory::log()->log($message, Zend_Log::ALERT);
				$this->logFile->updateLogFileField('errors', $message);
				if (!$this->release()) {
					Billrun_Factory::log("Problem in releasing operation charge_account for account " . $customer['aid'] . " in cpf request file generation", Zend_Log::ALERT);
				}
				return false;
			}
			$currentPayment = $payment[0];
			//If payment is pre-approved don't wait for confirmation and lfag it as such
			if ($this->isAssumeApproved()) {
				$currentPayment->setExtraFields([static::ASSUME_APPROVED_FILE_STATE => true]);
			}
			$res_params['txid'] = $currentPayment->getId();
			$mandatory_fields_res = $this->validateMandatoryFieldsExistence($currentPayment, 'payment_request');
			if (!empty($mandatory_fields_res)) {
				$message = implode(",", $mandatory_fields_res) . " fields are missing for the payment request that was created for aid: " . $customer['aid'] . ". The payment was creadted anyway..";
				Billrun_Factory::log($message, Zend_Log::WARN);
				$this->logFile->updateLogFileField('warnings', $message);
			}
			$extraFields = array_merge_recursive($this->getCustomPaymentGatewayFields(), ['pg_request' => $this->billSavedFields]);
			// BRCD-785: record which account's payment details paid this bill
			$payerAid = Billrun_Util::getIn($this->payerAccountData, 'aid');
			if (!is_null($payerAid)) {
				$extraFields['payer_aid'] = $payerAid;
			}
			$currentPayment->setExtraFields($extraFields, ['cpg_name', 'cpg_type', 'cpg_file_type']);
			Billrun_Factory::dispatcher()->trigger('beforeSavingRequestFilePayment', array(static::$type, &$currentPayment, &$res_params, $account, $this));
			$currentPayment->save();
			return $currentPayment;
		}
		else {
			return $res_params;
		}
        }

	/**
	 * Query of the payments generated by a transactions request file that are still waiting for confirmation
	 *
	 * @param string $fileStamp - the transactions request file's log stamp
	 * @return array
	 */
	public static function getPendingPaymentsQuery($fileStamp) {
		return array_merge(Billrun_Bill::getNotRejectedOrCancelledQuery(), [
			'log_stamp' => $fileStamp,
			'waiting_for_confirmation' => true,
		]);
	}

	/**
	 * Whether a transactions request file still has at least one payment waiting for confirmation (stops at the first one found)
	 */
	public static function pendingPaymentExists($fileStamp) {
		return Billrun_Factory::db()->billsCollection()->setReadPreference('RP_PRIMARY')->query(static::getPendingPaymentsQuery($fileStamp))->cursor()->limit(1)->count() > 0;
	}

	/**
	 * Mark whether a transactions request file still has payments waiting for confirmation
	 *
	 * @param string $fileStamp - the transactions request file's log stamp
	 * @return boolean true if the file still has pending payments
	 */
	public static function refreshPendingPaymentsFlag($fileStamp) {
		$hasPendingPayments = static::pendingPaymentExists($fileStamp);
		Billrun_Factory::db()->logCollection()->update(static::getRequestFileQuery($fileStamp), ['$set' => [static::PENDING_PAYMENTS_FIELD => $hasPendingPayments]]);
		return $hasPendingPayments;
	}

	/**
	 * Link one more response file to a transactions request file (a mixed response file can both approve and reject)
	 *
	 * @param string $fileStamp - the transactions request file's log stamp
	 * @param boolean $approved - the response file approved payments of this request file
	 * @param boolean $rejected - the response file rejected payments of this request file
	 */
	public static function linkResponseFile($fileStamp, $approved, $rejected) {
		$inc = [];
		if ($approved) {
			$inc[static::LINKED_APPROVAL_FILES_FIELD] = 1;
		}
		if ($rejected) {
			$inc[static::LINKED_REJECTION_FILES_FIELD] = 1;
		}
		if (!empty($inc)) {
			Billrun_Factory::log("Linking response file to transactions request file " . $fileStamp, Zend_Log::DEBUG);
			Billrun_Factory::db()->logCollection()->update(static::getRequestFileQuery($fileStamp), ['$inc' => $inc]);
		}
		static::refreshPendingPaymentsFlag($fileStamp);
	}

	protected static function getRequestFileQuery($fileStamp) {
		return [
			'stamp' => $fileStamp,
			'type' => 'custom_payment_gateway',
			'payments_file_type' => static::$type,
		];
	}

	/**
	 * Whether a transactions request file's generation finished (otherwise its payments may still be created).
	 * Approve / reject, cancel and reversals refuse working on a file that is not completed.
	 *
	 * @param array|Mongodloid_Entity $logEntry - the transactions request file's log entry
	 * @return boolean
	 */
	public static function isRequestFileCompleted($logEntry) {
		return !empty($logEntry['process_time']);
	}

	/**
	 * Whether a log entry is the batch/parent log of a multi-file run (BRCD-5456) and not a file.
	 * Approve / reject, cancel and reversals work per file - they refuse working on a batch log.
	 *
	 * @param array|Mongodloid_Entity $logEntry - the log entry
	 * @return boolean
	 */
	public static function isBatchLog($logEntry) {
		return !empty($logEntry['is_batch_log']);
	}

	public static function getBatchLogNotAllowedMessage($logStamp) {
		return "Stamp " . $logStamp . " is a batch of files and not a file - the operation must be requested for each of the batch files";
	}

	public static function getRequestFileNotCompletedMessage($fileStamp) {
		return "Transactions request file " . $fileStamp . " generation was not finished";
	}

	/**
	 * Validate a request to approve / reject the pending payments of a transactions request file.
	 * Used by the API before dispatching the request - the run (CLI / worker) checks the file again under the file lock (see handlePendingPayments).
	 *
	 * @param string $fileStamp - the transactions request file's log stamp
	 * @param string $operation - approve / reject
	 * @throws Exception with the reason the request cannot be handled
	 */
	public static function validatePendingPaymentsRequest($fileStamp, $operation) {
		static::validatePendingPaymentsParams($fileStamp, $operation);
		static::validatePendingPaymentsFile($fileStamp);
		// needed for the API status - the API only dispatches the request, so it reports a busy file right away
		// instead of returning success for a run that will fail on the lock (the lock itself is taken in handlePendingPayments)
		$fileLock = new Billrun_Generator_PaymentGateway_Custom_TransactionsRequestFileOperationsLock($fileStamp);
		if ($fileLock->isLocked()) {
			throw new Exception($fileLock->getLockedMessage());
		}
	}

	/**
	 * The request's own values - checked before any DB access
	 */
	protected static function validatePendingPaymentsParams($fileStamp, $operation) {
		if (!in_array($operation, [static::APPROVE_PENDING_PAYMENTS, static::REJECT_PENDING_PAYMENTS], true)) {
			throw new Exception("Unknown pending payments operation " . $operation);
		}
		if (empty($fileStamp) || !is_string($fileStamp)) {
			throw new Exception("Missing transactions request file stamp");
		}
	}

	/**
	 * The transactions request file's state - the run checks it again while holding the file's lock, as it might have changed since the API checked it
	 */
	protected static function validatePendingPaymentsFile($fileStamp) {
		$file = Billrun_Factory::db()->logCollection()->setReadPreference('RP_PRIMARY')->query(static::getRequestFileQuery($fileStamp))->cursor()->current();
		if ($file->isEmpty()) {
			throw new Exception("Transactions request file " . $fileStamp . " was not found");
		}
		if (static::isBatchLog($file)) {
			throw new Exception(static::getBatchLogNotAllowedMessage($fileStamp));
		}
		if (!static::isRequestFileCompleted($file)) {
			throw new Exception(static::getRequestFileNotCompletedMessage($fileStamp));
		}
		if (isset($file['affects_bills']) && !$file['affects_bills']) {
			throw new Exception("Transactions request file " . $fileStamp . " doesn't generate payments");
		}
		if (!empty($file['cancellation_status'])) {
			throw new Exception("Transactions request file " . $fileStamp . " was cancelled or is being cancelled");
		}
		if (($file['file_status'] ?? null) === static::ASSUME_APPROVED_FILE_STATE) {
			throw new Exception("Approving / rejecting pending payments is not applicable on assume_approved transactions request file " . $fileStamp);
		}
		if (!static::pendingPaymentExists($fileStamp)) {
			throw new Exception("Transactions request file " . $fileStamp . " has no pending payments");
		}
	}

	/**
	 * Approve / reject all the payments of a transactions request file that are still waiting for confirmation
	 *
	 * @param string $fileStamp - the transactions request file's log stamp
	 * @param string $operation - approve / reject
	 * @param string $username - the user who asked for the operation
	 * @throws Exception when the request is not valid (see validatePendingPaymentsRequest)
	 */
	public static function handlePendingPayments($fileStamp, $operation, $username = null) {
		static::validatePendingPaymentsParams($fileStamp, $operation);
		// no cancel / reversals / other approve / reject on the same file meanwhile
		$fileLock = new Billrun_Generator_PaymentGateway_Custom_TransactionsRequestFileOperationsLock($fileStamp);
		if (!$fileLock->lock()) {
			throw new Exception($fileLock->getLockedMessage());
		}
		try {
			// under the lock, so the file can't change between the check and the run
			static::validatePendingPaymentsFile($fileStamp);
			static::runPendingPayments($fileStamp, $operation, $username);
		} finally {
			if (!$fileLock->release()) {
				Billrun_Factory::log("Problem in releasing the lock of transactions request file " . $fileStamp, Zend_Log::ALERT);
			}
		}
	}

	protected static function runPendingPayments($fileStamp, $operation, $username) {
		$startTime = new Mongodloid_Date();
		$handled = 0;
		$skipped = 0;
		$errors = [];
		$pendingPayments = Billrun_Factory::db()->billsCollection()->setReadPreference('RP_PRIMARY')->query(static::getPendingPaymentsQuery($fileStamp))->cursor();
		$paymentsToHandle = [];
		foreach ($pendingPayments as $paymentData) {
			$paymentsToHandle[] = ['txid' => $paymentData['txid'], 'aid' => $paymentData['aid']];
		}
		$paymentManager = Billrun_PaymentManager::getInstance();
		foreach ($paymentsToHandle as $paymentToHandle) {
			$txid = $paymentToHandle['txid'];
			// same account lock as charging / CPF generation, so the account's bills are not changed by both at once
			$lock = ['action' => 'charge_account', 'aid' => $paymentToHandle['aid']];
			if (!$paymentManager->lockPaymentAction($lock)) {
				$message = "Charging is already running for account " . $lock['aid'] . ", payment " . $txid . " of transactions request file " . $fileStamp . " was not handled";
				Billrun_Factory::log($message, Zend_Log::NOTICE);
				$errors[] = $message;
				continue;
			}
			try {
				// reload the payment under the account lock - it might have been changed meanwhile
				$payment = Billrun_Bill_Payment::getInstanceByid($txid, 'RP_PRIMARY');
				if (is_null($payment) || !$payment->isWaiting() || $payment->isRejected() || $payment->isCancelled()) {
					Billrun_Factory::log("Payment " . $txid . " of transactions request file " . $fileStamp . " is no longer pending, skipping it", Zend_Log::NOTICE);
					$skipped++;
					continue;
				}
				if ($operation == static::APPROVE_PENDING_PAYMENTS) {
					$payment->approve();
				} else {
					$payment->reject();
				}
				$handled++;
			} catch (Exception $ex) {
				$message = "Failed to " . $operation . " payment " . $txid . " of transactions request file " . $fileStamp . ". Error: " . $ex->getMessage();
				Billrun_Factory::log($message, Zend_Log::ALERT);
				$errors[] = $message;
			} finally {
				if (!$paymentManager->releasePaymentAction($lock)) {
					Billrun_Factory::log("Problem in releasing operation charge_account for account " . $lock['aid'] . " when handling pending payments of transactions request file " . $fileStamp, Zend_Log::ALERT);
				}
			}
		}
		static::refreshPendingPaymentsFlag($fileStamp);
		$summary = [
			'operation' => $operation,
			'created_by' => $username,
			'start_time' => date(Billrun_Base::base_datetimeformat, $startTime->sec),
			'end_time' => date(Billrun_Base::base_datetimeformat),
			'handled' => $handled,
			'skipped' => $skipped,
			'failed' => count($errors),
			'errors' => $errors,
		];
		Billrun_Factory::log("Pending payments handling summary of transactions request file " . $fileStamp . ": " . json_encode($summary), Zend_Log::DEBUG);
	}
}
