<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2019 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Generator for payment gateways files
 */
abstract class Billrun_Generator_PaymentGateway_Custom {

    /**
     * Safety cap on the files one run may generate (overridable per file type via
     * the generator's max_files setting) - a run can never loop into generating
     * files endlessly, whatever the max_records configuration or data state is.
     */
    const GENERATOR_MAX_FILES_PER_RUN = 1000;

    use Billrun_Traits_Api_FlexibleOperationsLock {
        // Alias to flexibleLock/flexibleRelease and demote the originals to private so the
        // subclass Billrun_Generator_PaymentGateway_Custom_TransactionsRequest can declare its
        // own lock()/release() via Billrun_Traits_Api_OperationsLock without PHP 8 signature-
        // compatibility errors against the inherited methods.
        lock as flexibleLock;
        release as flexibleRelease;
        lock as private;
        release as private;
    }
	public $now;
    protected $configByType;
    protected $exportDefinitions;
    protected $generatorDefinitions;
    protected $gatewayName;
    protected $chargeOptions = array();
    protected $data = array();
    protected $headers = array();
    protected $trailers = array();
    protected $localDir;
    protected $logFile;
    protected $fileName;
    protected $transactionsTotalAmount = 0;
	protected $file_transactions_counter = 0;
    protected $file_record_counter = 0;
    protected $gatewayLogName;
    protected $fileGenerator;
	protected $billSavedFields = array();
	protected $mandatory_fields_per_entity = [];
    public $aid_to_lock = null;
	public $bills;
    /**
     * Batch (multi-file) generation context - one command run = one batch (BRCD-5456).
     * When the run rolls past max_records into a second file, a separate
     * batch/parent log record ($batchLogFile) is created through the same creation
     * path as any file log: $batchId is its own stamp, every file log (the first
     * one retroactively) and all the run's bills carry it, and the parent is
     * flagged is_batch_log and accumulates the run's totals (saved once, at the end).
     */
    protected $batchId;
    protected $batchLogFile;
    protected $batchFinalized = false;
    protected $hasMoreRecords = false;
    protected $generatedFiles = array();
    protected $fileEntitiesLoaded = 0;
    public function __construct($options) {
        if (!isset($options['file_type'])) {
            throw new Exception('Missing file type');
        }
        $fileType = $options['file_type'];
        $configByType = !empty($options[$options['type']]) ? $options[$options['type']] : array();
        $this->configByType = current(array_filter($configByType, function($settingsByType) use ($fileType) {
                    return $settingsByType['file_type'] === $fileType;
                }));
        $this->gatewayLogName = str_replace('_', '', ucwords($options['name'], '_'));
        $this->gatewayName = $options['name'];
        $this->bills = Billrun_Factory::db()->billsCollection();
		$this->now = time();
    }

    /**
     * The per-file data loading, implemented by the concrete generators.
     * Must fill $this->data with up to max_records entries, and set
     * $this->hasMoreRecords when the run should continue to another file.
     */
    abstract public function load();

    /**
     * Generate all the files of the run: the file whose data was already loaded,
     * and, as long as the loader reports more records (max_records reached), roll
     * to a new file (new log record, new file generator) and load/generate again.
     * Each file's stats are accumulated into the batch/parent log record (BRCD-5456).
     */
    public function generate() {
        $maxFiles = !empty($this->configByType['generator']['max_files']) ? (int) $this->configByType['generator']['max_files'] : self::GENERATOR_MAX_FILES_PER_RUN;
        try {
            $this->generateCurrentFile();
            while ($this->hasMoreRecords) {
                if (count($this->generatedFiles) >= $maxFiles) {
                    $message = 'Reached the maximum of ' . $maxFiles . ' generated files per run for file type ' . $this->configByType['file_type'] . '. Stopping with records left to export - the next run will continue with the remaining records.';
                    Billrun_Factory::log()->log($message, Zend_Log::ALERT);
                    if (!empty($this->batchLogFile)) {
                        $this->finalizeBatchLog($message);
                    } else {
                        $this->logFile->updateLogFileField('errors', $message);
                        $this->logFile->saveLogFileFields();
                    }
                    break;
                }
                $this->prepareNextFile();
                $this->load();
                $this->generateCurrentFile();
            }
        } catch (Exception $ex) {
            if (!empty($this->batchLogFile)) {
                $message = 'Batch ' . $this->batchId . ' stopped after ' . count($this->generatedFiles) . ' file(s): ' . $ex->getMessage();
                Billrun_Factory::log()->log($message, Zend_Log::ALERT);
                $this->finalizeBatchLog($message);
            }
            throw $ex;
        }
        $this->finalizeBatchLog();
    }

    /**
     * Generate the file from the currently loaded data - the pre-batch generate() body.
     */
    protected function generateCurrentFile() {
        $fileName = $this->getFilename();
        $this->fileGenerator->setFileName($fileName);
        $this->fileGenerator->setFilePath($this->localDir);
        $this->fileGenerator->setHeaderRows($this->headers);
        $this->fileGenerator->setDataRows($this->data);
        $this->fileGenerator->setTrailerRows($this->trailers);
        $this->fileGenerator->generate();
        $this->updateLogGenerationSummary($this->logFile);
        $this->updateLogSummaryInfo($this->logFile);
		$this->logFile->setProcessTime();
        if (method_exists($this->fileGenerator, 'getXSDValidationErrors')) {
            foreach ($this->fileGenerator->getXSDValidationErrors() as $validationError) {
                Billrun_Factory::log($validationError, Zend_Log::ERR);
                $this->logFile->updateLogFileField('errors', $validationError);
            }
            if ($this->fileGenerator->isXSDValidationFailed()) {
                // critical error of this file only - its log is closed and flagged, and
                // the invalid file stays in the local directory: it is never moved to
                // the remote directory, by this run or by send_file. The run goes on
                // with the next files of the batch
                $message = 'File ' . $fileName . ' failed the XSD validation - the file will not be sent';
                Billrun_Factory::log($message, Zend_Log::ALERT);
                $this->logFile->updateLogFileField('errors', $message);
                $this->logFile->updateLogFileField('xsd_validation_failed', true);
            }
        }
        $this->logFile->saveLogFileFields();
        $this->generatedFiles[] = array('file_name' => $fileName, 'log_file' => $this->logFile);
        if (!empty($this->batchLogFile)) {
            // the batch/parent log accumulates every member file's stats through the
            // same call (in memory - it is saved once, at finalizeBatchLog)
            $this->updateLogGenerationSummary($this->batchLogFile);
        }
    }

    /**
     * Reset the per-file state and open the next file of the batch (new log
     * record, new file generator). Called between files when max_records was hit.
     */
    protected function prepareNextFile() {
        $this->createBatchLogIfNeeded();
        Billrun_Factory::log()->log('Batch ' . $this->batchId . ': max records reached, rolling to file #' . (count($this->generatedFiles) + 1), Zend_Log::INFO);
        $this->fileName = null;
        $this->data = array();
        $this->headers = array();
        $this->trailers = array();
        $this->transactionsTotalAmount = 0;
        $this->file_transactions_counter = 0;
        $this->file_record_counter = 0;
        $this->billSavedFields = array();
        $this->fileEntitiesLoaded = 0;
        $this->initFileGenerationContext(true);
    }

    /**
     * Build the per-file generation context: per-file log record, its fields and
     * the file generator. Implemented by the concrete generators; called both on
     * construction (first file) and on every batch file rollover.
     *
     * @param bool $isBatchMember true when the file is part of a multi-file batch -
     * only then the per-file log record carries the batch_id
     */
    abstract protected function initFileGenerationContext($isBatchMember = false);

    /**
     * The display/query fields every custom payment files log record carries -
     * the per-file logs and the batch/parent log get them through the same call.
     *
     * @param Billrun_LogFile_CustomPaymentGateway $logFile the log record to update
     */
    abstract protected function updateLogCommonFields($logFile);

    /**
     * Create the batch/parent log record, once the run rolls into a second file -
     * through the same creation path as any file log, so its own natural stamp is
     * the run's batch_id. The batch log carries no batch_id field itself: batch_id
     * marks the member file logs and the run's bills, so its presence alone
     * identifies a batch member, while the parent is identified by the
     * is_batch_log flag. The first file's log and bills, created before the split
     * was known, get the batch_id retroactively, and the batch log is seeded with
     * the first file's counters (the per-file state is still the first file's here).
     */
    protected function createBatchLogIfNeeded() {
        if (!empty($this->batchLogFile)) {
            return;
        }
        $this->batchLogFile = $this->createCpgLogFile();
        $this->batchId = $this->batchLogFile->getStamp();
        Billrun_Factory::log('Run splits on max_records: created the batch parent log, its stamp is the batch_id: ' . $this->batchId, Zend_Log::INFO);
        $this->updateLogCommonFields($this->batchLogFile);
        $this->batchLogFile->updateLogFileField('start_process_time', $this->logFile->getLogFileFieldValue('start_process_time'));
        $this->updateLogGenerationSummary($this->batchLogFile);
        // the first file's log and its bills were created before the split was
        // known - link them to the batch retroactively (every bill's log_stamp is
        // its own file's stamp)
        $this->logFile->updateLogFileField('batch_id', $this->batchId);
        $this->logFile->saveLogFileFields();
        $this->bills->update(array('log_stamp' => $this->logFile->getStamp()), array('$set' => array('batch_id' => $this->batchId)), array('multiple' => true));
    }

    /**
     * Add the just-generated file's counters onto a log record (in memory -
     * saving is the caller's concern). The file's own log gets its stats this
     * way, and the batch/parent log accumulates every member file's stats through
     * the very same call - a new stat field is added here once. The batch-only
     * fields (is_batch_log, files_count) stay in finalizeBatchLog.
     *
     * @param Billrun_LogFile_CustomPaymentGateway $logFile the log record to update
     */
    protected function updateLogGenerationSummary($logFile) {
        $logFile->updateLogFileField(null, null, array(
            'entities_loaded' => $logFile->getLogFileFieldValue('entities_loaded', 0) + $this->fileEntitiesLoaded,
            'entities_treated' => $logFile->getLogFileFieldValue('entities_treated', 0) + count($this->data),
            'transactions' => $logFile->getLogFileFieldValue('transactions', 0) + $this->fileGenerator->getTransactionsCounter(),
            'total_amount' => $logFile->getLogFileFieldValue('total_amount', 0) + $this->transactionsTotalAmount,
        ));
    }

    /**
     * Compose the human readable info lines from the log record's own accumulated
     * counters - called exactly once per log record, at its close (a file log at
     * file close, the batch/parent log at finalize), so every log carries a
     * single loaded/treated pair.
     *
     * @param Billrun_LogFile_CustomPaymentGateway $logFile the log record to update
     */
    protected function updateLogSummaryInfo($logFile) {
        $logFile->updateLogFileField('info', 'generator entities loaded: ' . $logFile->getLogFileFieldValue('entities_loaded', 0));
        $logFile->updateLogFileField('info', 'generator entities treated: ' . $logFile->getLogFileFieldValue('entities_treated', 0));
    }

    /**
     * Close the batch/parent log record: the is_batch_log flag, the files count
     * and its generation end time - and the single field-updates DB save of the
     * run (the stats were already accumulated onto it, in memory, by
     * updateLogGenerationSummary as each file closed). Every member file's errors
     * stay on its own log record only - the batch log carries only the run-level
     * (abort) errors, plus one line per member file that failed the XSD validation
     * and was not sent. No-op for a single-file run (no batch log was created).
     * Safe to call more than once - later calls only append the extra error.
     */
    protected function finalizeBatchLog($errorMessage = null) {
        if (empty($this->batchLogFile)) {
            return;
        }
        if (!empty($errorMessage)) {
            $this->batchLogFile->updateLogFileField('errors', $errorMessage);
        }
        if ($this->batchFinalized) {
            $this->batchLogFile->saveLogFileFields();
            return;
        }
        $this->batchFinalized = true;
        foreach ($this->generatedFiles as $generatedFile) {
            if ($this->isXsdValidationFailedFile($generatedFile['log_file'])) {
                $this->batchLogFile->updateLogFileField('errors', 'File ' . $generatedFile['file_name'] . ' failed the XSD validation - the file was not sent');
            }
        }
        $this->batchLogFile->updateLogFileField('is_batch_log', true);
        $this->batchLogFile->updateLogFileField('files_count', count($this->generatedFiles));
        $this->updateLogSummaryInfo($this->batchLogFile);
        // the batch generation window is the first file's start (copied at creation)
        // to the last file's end; on an abort the failing file never closed, so
        // fall back to the abort time
        $this->batchLogFile->updateLogFileField('process_time', $this->logFile->getLogFileFieldValue('process_time', new Mongodloid_Date()));
        $this->batchLogFile->saveLogFileFields();
    }

	protected function setFileMandatoryFields() {
		$dataStructure = $this->configByType['generator']['data_structure'];
		foreach($dataStructure as $dataField) {
			if (isset($dataField['linked_entity'])) {
				$this->mandatory_fields_per_entity[$dataField['linked_entity']['entity']][] = $dataField['linked_entity']['field_name'];
            }
		}
	}
	
	protected function validateMandatoryFieldsExistence($entity, $entity_type = 'account') {
		$data = is_array($entity)? $entity : $entity->getRawData();
		$missing_fields = [];
		if(isset($this->mandatory_fields_per_entity[$entity_type])) {
			foreach($this->mandatory_fields_per_entity[$entity_type] as $field_name) {
				if(!is_null(Billrun_Util::getIn($data, $field_name))) {
				continue;
				} else {
					$missing_fields[] = $field_name;
			}
			}
		}
		return $missing_fields;
	}

	protected function getDataLine($params) {
        $dataLine = array();
        $this->transactionsTotalAmount += $params['amount'];
        $dataStructure = $this->configByType['generator']['data_structure'];
		$this->billSavedFields = array();
        if(!empty($dataStructure)) {
                $this->file_record_counter++;
        }
        foreach ($dataStructure as $dataField) {
            try{
            if (!isset($dataField['path'])) {
                $message = "Exporter " . $this->configByType['file_type'] . " data structure is missing a path";
                Billrun_Factory::log($message, Zend_Log::ERR);
                $this->logFile->updateLogFileField('warnings', $message);
                continue;
            }
            if (isset($dataField['predefined_values']) && $dataField['predefined_values'] == 'now') {
                $dataLine[$dataField['path']] = $this->now;
            }
            if (isset($dataField['hard_coded_value'])) {
                $dataLine[$dataField['path']] = $dataField['hard_coded_value'];
            }
            if (isset($dataField['linked_entity'])) {
                $dataLine[$dataField['path']] = $this->getLinkedEntityData($dataField['linked_entity']['entity'], $params, $dataField['linked_entity']['field_name']);
            }
            if (isset($dataField['parameter_name']) && in_array($dataField['parameter_name'], $this->extraParamsNames) && isset($this->options[$dataField['parameter_name']])) {
                $dataLine[$dataField['path']] = $this->options[$dataField['parameter_name']];
            }
            if ((isset($dataField['type']) && $dataField['type'] == 'autoinc')) {
                    $dataLine[$dataField['path']] = $this->getAutoincValue($dataField, 'cpf_generator_' . $this->getFilename());
                }
	    if ((isset($dataField['type']) && $dataField['type'] == 'record_autoinc')) {
		$dataLine[$dataField['path']] = $this->file_record_counter;
            }
            $warningMessages = [];
            $dataLine[$dataField['path']] = Billrun_Util::formattingValue($dataField, $dataLine[$dataField['path']], $warningMessages);
            foreach ($warningMessages as $warningMessage){
                $this->logFile->updateLogFileField('warnings', $warningMessage);
            }
            $attributes = $this->getLineAttributes($dataField);
            if (!isset($dataLine[$dataField['path']])) {
                $configObj = $dataField['name'];
                $message = "Field name " . $configObj . " config was defined incorrectly when generating file type " . $this->configByType['file_type'];
                $this->logFile->updateLogFileField('errors', $message);
                throw new Exception($message);
            }
			$dataLine[$dataField['path']] = $this->prepareLineForGenerate($dataLine[$dataField['path']], $dataField, $attributes);
            Billrun_Factory::dispatcher()->trigger('afterPreparingCpfDataField', array(static::$type, $dataField, &$dataLine, &$attributes, $this, $params));
			if (!empty($dataField['save_to_bill'])) {
				$this->billSavedFields[$dataField['name']] = $dataLine[$dataField['path']]['value'];
			}
            } catch(Exception $ex){
                Billrun_Factory::log()->log($ex->getMessage(), Zend_Log::ERR);
                continue;
            }  
        }
        if ($this->configByType['generator']['type'] == 'fixed' || $this->configByType['generator']['type'] == 'separator') {
            ksort($dataLine);
        }
        return $dataLine;
    }

	protected function getHeaderLine() {
        $headerStructure = $this->configByType['generator']['header_structure'];
        return $this->buildLineFromStructure($headerStructure);
    }

    protected function getTrailerLine() {
        $trailerStructure = $this->configByType['generator']['trailer_structure'];
        return $this->buildLineFromStructure($trailerStructure);
    }

    protected function getLinkedEntityData($entity, $params, $field) {
        switch ($entity) {
            case 'account':
            case 'payer':
                if (!isset($params['aid'])) {
                    throw new Exception('Missing account id');
                }
		// BRCD-785: the payer (the account itself, or its nearest is_payer ancestor) is preloaded separately
		$preloadedKey = ($entity == 'payer') ? '_payer_account' : '_account';
		if (!empty($params[$preloadedKey]) && is_array($params[$preloadedKey])) {
                    $accountData = $params[$preloadedKey];
                } else {
 			Billrun_Factory::log('Custom PG generator: preloaded ' . $entity . ' missing for aid ' . $params['aid'] . ', falling back to loadAccountForQuery', Zend_Log::DEBUG);
			$accountAid = $params['aid'];
			if ($entity == 'payer') {
			    // BRCD-785: the account paying the bill - itself, or its nearest is_payer ancestor
			    if (isset($params['payer_aid'])) {
				$accountAid = $params['payer_aid'];
			    } else {
				$message = 'Field "' . $field . '" is configured as a "payer" field, but no payer was found for aid "' . $params['aid'] . '" - using aid "' . $params['aid'] . '" own "' . $field . '" field';
				Billrun_Factory::log($message, Zend_Log::ERR);
				$this->logFile->updateLogFileField('errors', $message);
			    }
			}
			$account = Billrun_Factory::account();
                	$account->loadAccountForQuery(array('aid' => $accountAid));
			$accountData = $account->getCustomerData();
		}
                return $this->getAccountField($field, $accountData);

            case 'payment_request':
                if (!isset($params[$field])) {
                    $message = 'Unknown field in payment_request';
                    $this->logFile->updateLogFileField('errors', $message);
                    throw new Exception($message);
                }

                return $params[$field];

            case 'original_payment_request':
                if (static::$type !== 'reversals') {
                    $message = "linked_entity 'original_payment_request' is only allowed for reversals file type (current type: " . static::$type . ")";
                    $this->logFile->updateLogFileField('errors', $message);
                    throw new Exception($message);
                }
                if (empty($params['_original_payment_request']) || !is_array($params['_original_payment_request'])) {
                    $message = "Missing _original_payment_request context on cancelling bill - cannot resolve original_payment_request";
                    $this->logFile->updateLogFileField('errors', $message);
                    throw new Exception($message);
                }
                $value = Billrun_Util::getIn($params['_original_payment_request'], $field);
                if (is_null($value)) {
                    $message = "Field name $field does not exist under entity original_payment_request";
                    Billrun_Factory::log($message, Zend_Log::ERR);
                    $this->logFile->updateLogFileField('errors', $message);
                }
                return $value;
            default:
                $message = "Unknown entity: " . $entity . ", as 'linked entity' in the config.";
                $this->logFile->updateLogFileField('errors', $message);
                Billrun_Factory::log($message, Zend_Log::ERR);
        }
    }

    /**
     * Value of a field on an account revision, for the account and payer linked entities.
     *
     * @param string $field full path of the field
     * @param array $accountData the account revision to read from
     * @return mixed the field value, null when the revision does not carry it
     */
    protected function getAccountField($field, $accountData) {
        $value = Billrun_Util::getIn($accountData, $field);
        if (is_null($value)) {
            $message = "Field name " . $field . " does not exist for account " . Billrun_Util::getIn($accountData, 'aid');
            Billrun_Factory::log($message, Zend_Log::ERR);
            $this->logFile->updateLogFileField('errors', $message);
        }
        return $value;
    }

    protected function buildGeneratorOptions() {
        $options['data'] = $this->data;
        $options['headers'] = $this->headers;
        $options['trailers'] = $this->trailers;
        $options['type'] = $this->configByType['generator']['type'];
        $options['configByType'] = $this->configByType;
        if (isset($this->configByType['generator']['separator'])) {
            $options['delimiter'] = $this->configByType['generator']['separator'];
        }
        $options['file_type'] = $this->configByType['file_type'];
        $options['local_dir'] = $this->localDir;
		$options['row_separator'] = Billrun_Util::getIn($this->configByType['generator'], 'row_separator', 'line_break');
        $options['gateway_name'] = $this->gatewayName;
        $options['cpf_type'] = static::$type;
        return $options;
    }

    protected function getGeneratorClassName() {
        if (!isset($this->configByType['generator']['type'])) {
            $message = 'Missing generator type for ' . $this->configByType['file_type'];
            $this->logFile->updateLogFileField('errors', $message);
            throw new Exception($message);
        }
        switch ($this->configByType['generator']['type']) {
            case 'fixed':
            case 'separator':
                $generatorType = 'Csv';
                break;
            case 'xml':
                $generatorType = 'Xml';
                break;
            default:
                $message = 'Unknown generator type for ' . $this->configByType['file_type'];
                $this->logFile->updateLogFileField('errors', $message);
                throw new Exception($message);
        }

        $className = "Billrun_Generator_PaymentGateway_" . $generatorType;
        return $className;
    }

    protected function getFilename() {
        if (!empty($this->fileName)) {
            return $this->fileName;
        }
        $translations = array();
        if(is_array($this->fileNameParams)){
            foreach ($this->fileNameParams as $paramObj) {
                $warningMessages = [];
                $translations[$paramObj['param']] = Billrun_util::formattingValue($paramObj, $this->getTranslationValue($paramObj), $warningMessages);
                foreach ($warningMessages as $warningMessage){
                    $this->logFile->updateLogFileField('warnings', $warningMessage);
            }
        }
        }
        $this->fileName = Billrun_Util::translateTemplateValue($this->fileNameStructure, $translations, null, true);
        return $this->fileName;
    }

    protected function prepareLineForGenerate($lineValue, $addedData, $attributes) {
        $newLine = array();
		$newLine['value'] = $lineValue;
        $newLine['name'] = $addedData['name'];
        if (count($attributes) > 0) {
            for ($i = 0; $i < count($attributes); $i++) {
                $newLine['attributes'][] = $attributes[$i];
            }
        }
        if (isset($addedData['padding'])) {
            $newLine['padding'] = $addedData['padding'];
        }
        return $newLine;
    }

    public function shouldFileBeMoved() {
        $shouldMove = false;
        foreach ($this->getGeneratedFilesForMove() as $generatedFile) {
            if ($this->isXsdValidationFailedFile($generatedFile['log_file'])) {
                continue;
            }
            $localPath = $this->localDir . '/' . $generatedFile['file_name'];
            if (file_exists($localPath) && !empty(file_get_contents($localPath))) {
                $shouldMove = true;
                continue;
            }
            if (file_exists($localPath)) {
                Billrun_Factory::log("Removing empty generated file", Zend_Log::DEBUG);
                $this->removeEmptyFile($localPath);
            }
        }
        return $shouldMove;
    }

    /**
     * Whether the file of the given log record failed the XSD validation - such a
     * file is kept in the local directory and is never moved to the remote one.
     *
     * @param Billrun_LogFile_CustomPaymentGateway $logFile the file's log record
     * @return bool
     */
    protected function isXsdValidationFailedFile($logFile) {
        return !empty($logFile) && $logFile->getLogFileFieldValue('xsd_validation_failed', false);
    }

    /**
     * The files generated by this run, for the move/empty-check loops. Falls back
     * to the current file name, in case generate() was never reached.
     */
    protected function getGeneratedFilesForMove() {
        if (!empty($this->generatedFiles)) {
            return $this->generatedFiles;
        }
        return array(array('file_name' => $this->getFilename(), 'log_file' => $this->logFile));
    }

    protected function removeEmptyFile($localPath = null) {
        if (is_null($localPath)) {
            $localPath = $this->localDir . '/' . $this->getFilename();
        }
        $ret = unlink($localPath);
        if ($ret) {
            Billrun_Factory::log()->log('Empty file ' . $localPath . ' was removed successfully', Zend_Log::INFO);
            return;
        }
        Billrun_Factory::log()->log('Failed removing empty file ' . $localPath, Zend_Log::WARN);
    }

    public function move() {
        $exportDetails = $this->configByType['export'];
        $connection = Billrun_Factory::paymentGatewayConnection($exportDetails);

        $exportLockId = [
            'action'     => 'send_file',
            'filtration' => 'send_' . $this->gatewayName,
        ];
        $lockAcquiredByThisProcess = false;
        if ($this->flexibleLock($exportLockId, 6)) {
            $lockAcquiredByThisProcess = true;
        } else {
            Billrun_Factory::log()->log('Failed to acquire lock, sending file is already in progress for: ' . $this->gatewayName, Zend_Log::NOTICE);
            return;
        }
        try {
        foreach ($this->getGeneratedFilesForMove() as $generatedFile) {
            $fileName = $generatedFile['file_name'];
            $logFile = $generatedFile['log_file'];
            $localPath = $this->localDir . '/' . $fileName;
            if ($this->isXsdValidationFailedFile($logFile) || !file_exists($localPath) || empty(file_get_contents($localPath))) {
                continue;
            }
            $filePath = rtrim($exportDetails['export_directory'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
            $logFile->updateLogFileField('path', $filePath);
            $logFile->updateLogFileField('start_upload_time', new Mongodloid_Date());
            $logFile->saveLogFileFields();
            $exportError = '';
            try {
                $res = $connection->export($fileName);
            } catch (Throwable $ex) {
                // one file's upload failure must not abort the upload of the
                // batch's remaining files
                $res = false;
                $exportError = ': ' . $ex->getMessage();
            }
            if (!$res) {
                $message = 'Failed moving file ' . $fileName . $exportError;
                Billrun_Factory::log()->log($message, Zend_Log::ALERT);
                $logFile->updateLogFileField('errors', $message);
                $logFile->saveLogFileFields();
                if (!empty($this->batchLogFile)) {
                    $this->batchLogFile->updateLogFileField('errors', $message);
                }
            } else {
                $logFile->updateLogFileField('end_upload_time', new Mongodloid_Date());
                $logFile->saveLogFileFields();
            }
        }
        } finally {
            $this->updateBatchUploadWindow();
            if ($lockAcquiredByThisProcess && !$this->flexibleRelease($exportLockId)) {
                Billrun_Factory::log("Problem in releasing operation lock for gateway: " . $this->gatewayName, Zend_Log::ALERT);
            }
        }
	}

    /**
     * Mirror the run's upload window onto the batch/parent log: its
     * start_upload_time is the first member's and its end_upload_time is the last
     * member's (the batch log itself is never exported). The save also persists
     * any upload errors collected on it during the move loop.
     */
    protected function updateBatchUploadWindow() {
        if (empty($this->batchLogFile)) {
            return;
        }
        foreach ($this->generatedFiles as $generatedFile) {
            $startUploadTime = $generatedFile['log_file']->getLogFileFieldValue('start_upload_time');
            if (!is_null($startUploadTime)) {
                $this->batchLogFile->updateLogFileField('start_upload_time', $startUploadTime);
                break;
            }
        }
        foreach (array_reverse($this->generatedFiles) as $generatedFile) {
            $endUploadTime = $generatedFile['log_file']->getLogFileFieldValue('end_upload_time');
            if (!is_null($endUploadTime)) {
                $this->batchLogFile->updateLogFileField('end_upload_time', $endUploadTime);
                break;
            }
        }
        $this->batchLogFile->saveLogFileFields();
    }

    protected function getTranslationValue($paramObj) {
        if (!isset($paramObj['type']) || !isset($paramObj['value'])) {
            $message = "Missing filename params definitions for file type " . $this->configByType['file_type'];
            Billrun_Factory::log($message, Zend_Log::ERR);
            $this->logFile->updateLogFileField('errors', $message);
        }
        switch ($paramObj['type']) {
            case 'date':
                return ($paramObj['value'] == 'now') ? $this->now : strtotime($paramObj['value']);
            case 'autoinc':
		return $this->getAutoincValue($paramObj, 'transactions_request');
            default:
                $message = "Unsupported filename_params type for file type " . $this->configByType['file_type'];
                Billrun_Factory::log($message, Zend_Log::ERR);
                $this->logFile->updateLogFileField('errors', $message);
                break;
        }
    }

    protected function buildLineFromStructure($structure) {
        $line = array();
        if(!empty($structure)) {
                $this->file_record_counter++;
        }
        foreach ($structure as $field) {
            if (!isset($field['path'])) {
                $message = "Exporter " . $this->configByType['file_type'] . " header/trailer structure is missing a path";
                $this->logFile->updateLogFileField('errors', $message);
                Billrun_Factory::log($message, Zend_Log::ERR);
                continue;
            }
            if (isset($field['predefined_values']) && $field['predefined_values'] == 'transactions_num') {
                $line[$field['path']] = $this->file_transactions_counter;
            }
            if (isset($field['predefined_values']) && $field['predefined_values'] == 'now') {
                $line[$field['path']] = $this->now;
            }
            if (isset($field['predefined_values']) && $field['predefined_values'] == 'transactions_amount') {
                $line[$field['path']] = $this->transactionsTotalAmount;
            }
            if (isset($field['predefined_values']) && $field['predefined_values'] == 'log_stamp') {
                $line[$field['path']] = $this->generatedLogFileStamp;
            }
            if (isset($field['hard_coded_value'])) {
                $line[$field['path']] = $field['hard_coded_value'];
            }
            if (isset($field['parameter_name']) && in_array($field['parameter_name'], $this->extraParamsNames) && isset($this->options[$field['parameter_name']])) {
                $line[$field['path']] = $this->options[$field['parameter_name']];
            }
            $warningMessages = [];
            $line[$field['path']] = Billrun_Util::formattingValue($field, $line[$field['path']], $warningMessages);
            foreach ($warningMessages as $warningMessage){
                $this->logFile->updateLogFileField('warnings', $warningMessage);
                }
            if ((isset($field['type']) && $field['type'] == 'record_autoinc')) {
                    $line[$field['path']] = $this->file_record_counter;
            }
            $attributes = $this->getLineAttributes($field);
            if (!isset($line[$field['path']])) {
                $configObj = $field['name'];
                $message = "Field name " . $configObj . " config was defined incorrectly when generating file type " . $this->configByType['file_type'];
                $this->logFile->updateLogFileField('errors', $message);
                throw new Exception($message);
            }
            $line[$field['path']] = $this->prepareLineForGenerate($line[$field['path']], $field, $attributes);
        }
        if ($this->configByType['generator']['type'] == 'fixed' || $this->configByType['generator']['type'] == 'separator') {
            ksort($line);
        }
        return $line;
    }

	/**
	 * Function to create the cpg log file
	 */
	protected function createLogFile() {
		$this->logFile = $this->createCpgLogFile();
	}

	/**
	 * Create a custom payment files log record - the single creation path shared
	 * by the per-file logs and the batch/parent log.
	 *
	 * @return Billrun_LogFile_CustomPaymentGateway
	 */
	protected function createCpgLogFile() {
        $logOptions = $this->chargeOptions;
		$logOptions['source'] = "custom_payment_files";
		Billrun_Factory::log("Creating log file object", Zend_Log::DEBUG);
        $logFile = new Billrun_LogFile_CustomPaymentGateway($logOptions);
		$logFile->save();
		return $logFile;
	}
	
	/**
	 * Function to initialize the created log file, only if it was created successfully.
	 */
	protected function initLogFile() {
        $this->logFile->setSequenceNumber();
        $this->logFile->setFileName($this->getFilename());
        $this->generatedLogFileStamp = $this->logFile->getStamp();
		Billrun_Factory::log("Generated log file stamp that was saved: " . $this->generatedLogFileStamp, Zend_Log::DEBUG);
		Billrun_Factory::log("Saving initialized log object to db", Zend_Log::DEBUG);
        $this->logFile->save();
    }
    
    /**
     * Function returns line's attributes, if exists
     * @param type $field
     * @return array $attributes.
     */
    protected function getLineAttributes($field){
        if(isset($field['attributes'])){
            return $field['attributes'];
        } else {
            return [];
        }
    }
    
	protected function getAutoincValue($params, $action = 'transactions_request') {
		if (!isset($params['min_value']) || !isset($params['max_value'])) {
			$message = "Missing min/max values in " . $params['name'] . " params definitions for file type " . $this->configByType['file_type'];
			Billrun_Factory::log($message, Zend_Log::ERR);
			$this->logFile->updateLogFileField('errors', $message);
			return false;
        }
		$minValue = $params['min_value'];
		$maxValue = $params['max_value'];
		$dateGroup = isset($params['date_group']) ? $params['date_group'] : Billrun_Base::base_datetimeformat;
		$dateValue = ($params['value'] == 'now') ? time() : strtotime($params['value']);
		$date = date($dateGroup, $dateValue);
		$fakeCollectionName = '$pgf' . $this->gatewayName . '_' . $action . '_' . $this->configByType['file_type'] . '_' . $date;
		$seq = Billrun_Factory::db()->countersCollection()->createAutoInc(array(), $minValue, $fakeCollectionName);
		if ($seq > $maxValue) {
			$message = "Sequence exceeded max value when generating file for file type " . $this->configByType['file_type'];
			$this->logFile->updateLogFileField('errors', $message);
			return false;
            }
		return $seq;
    }

    public function getPgConfig() {
        return $this->configByType;
    }

    public function setPgConfig($pg_config) {
        return $this->configByType = $pg_config;
    }

    public function getGatewayName() {
        return $this->gatewayName;
    }

    protected function getConflictingQuery() {
		if (!empty($this->aid_to_lock)) {
			return array(
				'$or' => array(
					array('filtration' => 'all'),
					array('filtration' => array('$in' => [$this->aid_to_lock]))
				),
			);
		}

		return array();
	}

	protected function getInsertData() {
		return array(
			'action' => 'charge_account',
			'filtration' => $this->aid_to_lock
    	);
	}

	protected function getReleaseQuery() {
		return array(
			'action' => 'charge_account',
			'filtration' => $this->aid_to_lock,
			'end_time' => array('$exists' => false)
		);

    }
}
