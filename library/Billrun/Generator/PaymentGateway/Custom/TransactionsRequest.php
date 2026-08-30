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
	protected $defaultLocalDir;
	protected $parametersString = '';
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
		// the per-file links every payment of this file is created with; bills of a
		// split run also carry the shared batch_id (file #1's bills get it
		// retroactively when the run splits)
		$options = array('collect' => false, 'file_based_charge' => true, 'log_stamp' => $this->generatedLogFileStamp, 'process_time' => new Mongodloid_Date($this->now), 'file' => $this->getFilename());
		if (!empty($this->batchLogFile)) {
			$options['batch_id'] = $this->batchId;
		}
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
			if (is_array($accounts)) {
				foreach ($accounts as $account) {
					$accountsInArray[$account['aid']] = $account;
				}
			}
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
						$mandatory_fields_res = $this->validateMandatoryFieldsExistence($account, 'account');
						if (!empty($mandatory_fields_res)) {
							$message = implode(",", $mandatory_fields_res) . " fields are missing for account with aid: " . $customer['aid'] . ". No payment was created. Skipping this account..";
							Billrun_Factory::log($message, Zend_Log::ALERT);
							$this->logFile->updateLogFileField('errors', $message);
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
					if (isset($account['payment_gateway']['active']['card_token'])) {
						$params['card_token'] = $account['payment_gateway']['active']['card_token'];
					}
					if (isset($account['payment_gateway']['active']['card_expiration'])) {
						$params['card_expiration'] = $account['payment_gateway']['active']['card_expiration'];
					}
					if (!empty($this->validateMandatoryFieldsExistence($params, 'payment_request'))) {
						$message = "One or more of the file's mandatory fields is missing for the payment request that was created for aid: " . $customer['aid'] . ". The payment was created anyway.";
						Billrun_Factory::log($message, Zend_Log::WARN);
						$this->logFile->updateLogFileField('warnings', $message);
					}
					$extraFields = $this->getCustomPaymentGatewayFields();
					$mergeToExistingArrayFields = ['cpg_name', 'cpg_type', 'cpg_file_type'];
					Billrun_Factory::dispatcher()->trigger('beforeGettingRequestFilePaymentDataLine', array(static::$type, $currentPayment, &$params, &$extraFields, &$mergeToExistingArrayFields, $account, $this));
					$params['_account'] = is_array($account) ? $account : $account->getRawData();
					$line = $this->getDataLine($params);
					if ($this->affects_bills) {
					$currentPayment->setExtraFields(array_merge_recursive($extraFields, ['pg_request' => $this->billSavedFields]), $mergeToExistingArrayFields);
					$currentPayment->save();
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
	public function handlePayment($account, $paymentParams, $customer, $options) {
		$res_params = ['amount' => $paymentParams['amount'], 'aid' => $paymentParams['aid']];
		if (isset($account['payment_gateway']['active']['card_token'])) {
			$res_params['card_token'] = $account['payment_gateway']['active']['card_token'];
		}
		if (isset($account['payment_gateway']['active']['card_expiration'])) {
			$res_params['card_expiration'] = $account['payment_gateway']['active']['card_expiration'];
		}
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
			$currentPayment->setExtraFields($extraFields, ['cpg_name', 'cpg_type', 'cpg_file_type']);
			Billrun_Factory::dispatcher()->trigger('beforeSavingRequestFilePayment', array(static::$type, &$currentPayment, &$res_params, $account, $this));
			$currentPayment->save();
			return $currentPayment;
		}
		else {
			return $res_params;
		}
        }
}
