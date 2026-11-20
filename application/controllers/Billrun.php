<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2017 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

require_once APPLICATION_PATH . '/application/controllers/Action/Charge.php';

/**
 * This class manages billing cycle process.
 *
 * @package     Controllers
 * @subpackage  Action
 *
 */
class BillrunController extends ApiController {
	
	use Billrun_Traits_Api_UserPermissions;
		
	/**
	 * 
	 * @var int
	 */
	protected $size;
	
	protected $permissionReadAction = array('cycles', 'chargestatus', 'cycle');

	protected $config_model;

	public function init() {
		$this->size = (int) Billrun_Factory::config()->getConfigValue('customer.aggregator.size', 100);
		if (in_array($this->getRequest()->action, $this->permissionReadAction)) {
			$this->permissionLevel = Billrun_Traits_Api_IUserPermissions::PERMISSION_READ;
		}
		$this->initializeModel();
		$this->allowed();
		parent::init();
	}

	/**
	 * This method is for initializing controller's model.
	 */
	protected function initializeModel() {
		$this->config_model = new ConfigModel();
	}

	/**
	 * Runs billing cycle by billrun key.
	 * 
	 */
	public function completeCycleAction() {
		$request = $this->getRequest();
		$billrunKey = $request->get('stamp');
		$invoicingDay = !empty($request->get('invoicing_day')) ? ltrim($request->get('invoicing_day'), "0") : null;
		if (empty($billrunKey) || !Billrun_Util::isBillrunKey($billrunKey)) {
			throw new Exception('Need to pass correct billrun key');
		}
		if (empty($invoicingDay) && Billrun_Factory::config()->isMultiDayCycle()) {
			throw new Exception('Need to pass invoicing day when on multi day cycle mode.');
		}
		$rerun = $request->get('rerun');
		$generatedPdf = $request->get('generate_pdf');
		if (is_null($generatedPdf)) {
			$generatedPdf = Billrun_Factory::config()
				->getConfigValue('billrun.generate_pdf', true)
				? 'true'
				: 'false';
		}
		$currentBillrunKey = Billrun_Billingcycle::getBillrunKeyByTimestamp(null, $invoicingDay);
		if ($billrunKey >= $currentBillrunKey) {
			throw new Exception("Can't run billing cycle on active or future cycles");
		}
		$host = Billrun_Util::getHostName();
		if (Billrun_Billingcycle::isCycleRunningOnHost($billrunKey, $host, $this->size)) {
			throw new Exception("Billing cycle $billrunKey is already running on host $host");
		}
		$cycleStatus = Billrun_Billingcycle::getCycleStatus($billrunKey, null, $invoicingDay);
		if ($cycleStatus == 'finished' || $cycleStatus == 'to_rerun') {
			if (is_null($rerun) || !$rerun) {
				throw new Exception("For rerun pass rerun value as true");
			}
			Billrun_Factory::log("Rerunning cycle " . $billrunKey, Zend_Log::DEBUG);
			Billrun_Billingcycle::removeBeforeRerun($billrunKey, $invoicingDay);
		}
		if (Billrun_Jobsmanager::getInstance()->isWorkerEnabled()) {
			$jobSettings = [
				'billrun_key' => $billrunKey,
				'generate_pdf' => filter_var($generatedPdf, FILTER_VALIDATE_BOOLEAN)
			];
			if ($invoicingDay) {
				$jobSettings['invoicing_day'] = $invoicingDay;
			}
			$schedule = $request->get('schedule');
			$message = Billrun_Jobsmanager::getInstance()->push('Cycle', $jobSettings, null, $schedule);
			$output = array (
				'status' => 1,
				'desc' => 'success',
				'details' => $message,
			);
		} else {
			$success = self::processCycle($billrunKey, $generatedPdf, $invoicingDay);
			Billrun_Factory::log("Finished running cycle " . $billrunKey, Zend_Log::DEBUG);
			$output = array (
				'status' => $success ? 1 : 0,
				'desc' => $success ? 'success' : 'error',
				'details' => array(),
			);
		}
		$this->setOutput(array($output));
	}
	
	/**
	 * Runs billing cycle by billrun key on specific account id's.
	 * 
	 */
	public function specificCycleAction() {
		$request = $this->getRequest();
		$billrunKey = $request->get('stamp');
		if (empty($billrunKey) || !Billrun_Util::isBillrunKey($billrunKey)) {
			throw new Exception('Need to pass correct billrun key');
		}
		$accountArray = json_decode($request->get('aids'));
		if (empty($accountArray)) {
			throw new Exception('Need to supply at least one account id');
		}
		$aids = array_diff(Billrun_Util::verify_array($accountArray, 'int'), array(0));
		if (empty($aids)) {
			throw new Exception("Illgal account id's");
		}
		$status = Billrun_Billingcycle::getCycleStatus($billrunKey);
		if (!in_array($status, array('to_run', 'finished', 'to_rerun'))) {
			throw new Exception("Can't Run");
		}
		$customerAggregatorOptions = array(
			'force_accounts' => $aids,
		);
		$options = array(
			'type' =>  'customer',
			'stamp' =>  $billrunKey,
			'size' =>  $this->size,
			'aggregator' => $customerAggregatorOptions
		);
			
		$aggregator = Billrun_Aggregator::getInstance($options);
		if(!$aggregator) {
			throw new Exception("Can't Run");
		}
		$aggregator->load();
		$aggregator->aggregate();
		$output = array (
			'status' => 1,
			'desc' => 'success',
			'details' => array(),
		);
		$this->setOutput(array($output));
	}
	
	
	/**
	 * Generating bills by invoice id's.
	 * 
	 */
	public function confirmCycleAction() {
		$request = $this->getRequest();
		$invoices = $request->get('invoices');
		if (!empty($invoices)) {
			$invoicesId = explode(',', $invoices);
		}
		$billrunKey = $request->get('stamp');
		$invoicingDay = !empty($request->get('invoicing_day')) ? ltrim($request->get('invoicing_day'), "0") : null;
		if (empty($billrunKey) || !Billrun_Util::isBillrunKey($billrunKey)) {
			return $this->setError("stamp is in incorrect format or missing ", $request);
		}
		if (Billrun_Factory::config()->isMultiDayCycle() && (empty($invoicingDay) || (!empty($invoicingDay) && !is_numeric($invoicingDay)))) {
			return $this->setError('Need to pass numeric invoicing day when on multi day cycle mode.', $request);
		}
		if(!Billrun_Billingcycle::hasCycleEnded($billrunKey, $this->size, $invoicingDay)){
			return $this->setError("Can't confirm invoices while the billing cycle run is ongoing", $request);
		}
		if (empty(Billrun_Billingcycle::getConfirmedCycles(array($billrunKey), $invoicingDay)) || !empty($invoices)) {
			if (Billrun_Jobsmanager::getInstance()->isWorkerEnabled()) {
				$jobSettings = [
					'billrun_key' => $billrunKey,
				];
				if (!is_null($invoices)) {
					$jobSettings['include_invoices'] = array_diff(Billrun_util::verify_array($invoicesId, 'int'), array(0));
				}
				$schedule = $request->get('schedule');
				$message = Billrun_Jobsmanager::getInstance()->push('Confirm', $jobSettings, null, $schedule);
				$success = $message ? 1 : 0;
			} else {
				if (is_null($invoices)) {
					$success = self::processConfirmCycle($billrunKey, [], [$invoicingDay]);
				} else {
					$success = self::processConfirmCycle($billrunKey, $invoicesId, $invoicingDay);
				}
			}
		} else {
			return $this->setError("Cycle was confirmed already, or no invoices were found to confirm", $request);
		}

		$output = array (
			'status' => $success ? 1 : 0,
			'desc' => $success ? 'success' : 'error',
			'details' => array(),
		);
		$this->setOutput(array($output));
	}
	
	/**
	 * Checks if can charge and display the total amount owed.
	 * 
	 */
	public function chargeStatusAction() {
		$setting['status'] = $this->isChargeAllowed();

		$output = array(
			'status' => !empty($setting) ? 1 : 0,
			'desc' => !empty($setting) ? 'success' : 'error',
			'details' => empty($setting) ? array() : array($setting),
		);
		$this->setOutput(array($output));
	}

	protected function render(string $tpl, ?array $parameters = null): string {
		return parent::render('index', $parameters);
	}
	
	/**
	 * Charge accounts.
	 * 
	 */
	public function chargeAccountAction() {
		$request = $this->getRequest();
		$params = array();
		$mode = $request->get('mode');
		$params['date'] = $request->get('date');
		$params['aids'] = $request->get('aids');
		$params['invoices'] = $request->get('invoices');
		$params['billrun_key'] = $request->get('billrun_key');
		$params['pay_mode']= $request->get('pay_mode');
		$params['mode'] = $request->get('charge_mode');
		$params['min_invoice_date'] = $request->get('min_invoice_date');
		$params['exclude_accounts'] = $request->get('exclude_accounts');
		$params['uf'] = json_decode($request->get('uf') ?? '', true);
		if (!$this->validateParams($params)) {
			throw new Exception("One or more of the parameters of the 'charge' command is not valid");
		}
		if ((!is_null($mode) && ($mode != 'pending')) || (is_null($mode))) {
			$mode = '';
		}
		
		if ($this->canSyncCharge($request)) {
			return $this->chargeSync($mode, $params, $request);
		}
		
		return $this->chargeAsync($mode, $params);
	}
	
	/**
	 * make an asynchronous charge request 
	 * 
	 * @param string $mode
	 * @param array $params
	 */
	protected function chargeAsync($mode, $params) {
		$success = self::processCharge($mode, $params);
		$output = array (
			'status' => $success ? 1 : 0,
			'desc' => $success ? 'success' : 'error',
			'details' => array(),
		);
		$this->setOutput(array($output));
	}
	
	/**
	 * make a synchronous charge request 
	 * 
	 * @param string $mode
	 * @param array $params
	 * @param Yaf_Request_Abstract $request
	 */
	protected function chargeSync($mode, $params, $request) {
		$aid = intval($params['aids']);
		$paymentData = json_decode($request->get('payment_data') ?? '', JSON_OBJECT_AS_ARRAY);
		if (!empty($paymentData)) {
			$params['payment_data'] = [
				$aid => $paymentData,
			];
		}
		$amount = $request->get('amount');
		if ($amount) { // allow charge without existing bill
			$params['bills'] = [
				[
					'aid' => $aid,
					'left_to_pay' => $amount > 0 ? $amount : 0,
					'left' => $amount < 0 ? abs($amount) : 0,
					'payment_method' => $request->get('payment_method', 'automatic'),
					'billrun_key' => $request->get('billrun_key', Billrun_Billingcycle::getBillrunKeyByTimestamp()),
				],
			];
		}
		$chargeAction = new ChargeAction();
		$response = $chargeAction->charge($params);
		$this->setSuccess($response);
	}
	
	/**
	 * checks if the charge can be done synchronously (1 payment request)
	 * 
	 * @param Yaf_Request_Abstract $request
	 * @return boolean
	 */
	protected function canSyncCharge($request) {
		$aids = Billrun_Util::verify_array($request->get('aids', []), 'int');
		return count($aids) == 1;
	}

	/**
	 * Returning info regarding billing cycle.
	 * 
	 */
	public function cyclesAction() {
		$request = $this->getRequest();
		$params['from'] = $request->get('from');
		$params['to'] = $request->get('to');
		$params['billrun_key'] = $request->get('stamp');
		$params['newestFirst'] = $request->get('newestFirst');
		$params['timeStatus'] = $request->get('timeStatus');
		$invoicing_day = $request->get('invoicing_day');
		if ($this->config_model->isMultiDayCycleMode()) {
			if (empty($invoicing_day)) {
				$params['invoicing_day'] = Billrun_Factory::config()->getConfigChargingDay();
				Billrun_Factory::log('No invoicing day was passed, the default one was taken', Zend_Log::DEBUG);
			} else {
				$params['invoicing_day'] = ltrim($invoicing_day, "0");
			}
		}
		$billrunKeys = $this->getCyclesKeys($params);
		foreach ($billrunKeys as $billrunKey) {
			$setting['billrun_key'] = $billrunKey;
			$setting['start_date'] = date(Billrun_Base::base_datetimeformat, Billrun_Billingcycle::getStartTime($billrunKey, $invoicing_day));
			$setting['end_date'] = date(Billrun_Base::base_datetimeformat, Billrun_Billingcycle::getEndTime($billrunKey, $invoicing_day));	
			if (empty($params['timeStatus'])) {
				$setting['cycle_status'] = Billrun_Billingcycle::getCycleStatus($billrunKey, $invoicing_day);
			} else {
				$setting['cycle_time_status'] = Billrun_Billingcycle::getCycleTimeStatus($billrunKey, $invoicing_day);
			}	
			if (!empty($invoicing_day)) {
				$setting['invoicing_day'] = $invoicing_day;
			}	
			$settings[] = $setting;
		}

		$output = array(
			'status' => !empty($settings) ? 1 : 0,
			'desc' => !empty($settings) ? 'success' : 'error',
			'details' => empty($settings) ? array() : $settings,
		);
		$this->setOutput(array($output));
	}

	/**
	 * Returns billing cycle statistics by billrun key.
	 * 
	 */
	public function cycleAction() {
		$config = Billrun_Factory::config();
		$request = $this->getRequest();
		$billrunKey = $request->get('stamp');
		$invoicingDay = !empty($request->get('invoicing_day')) ? ltrim($request->get('invoicing_day'), "0") : null;
		if (empty($billrunKey) || !Billrun_Util::isBillrunKey($billrunKey)) {
			throw new Exception('Need to pass stamp of the wanted cycle info');
		}
		if (empty($invoicingDay) && $config->isMultiDayCycle()) {
			throw new Exception('Need to pass invoicing day when on multi day cycle mode.');
		}
		$setting['billrun_key'] = $billrunKey;
		$setting['start_date'] = date(Billrun_Base::base_datetimeformat, Billrun_Billingcycle::getStartTime($billrunKey, $invoicingDay));
		$setting['end_date'] = date(Billrun_Base::base_datetimeformat, Billrun_Billingcycle::getEndTime($billrunKey, $invoicingDay));
		$setting['cycle_status'] = Billrun_Billingcycle::getCycleStatus($billrunKey, null, $invoicingDay);
		$setting['completion_percentage'] = Billrun_Billingcycle::getCycleCompletionPercentage($billrunKey, $this->size, $invoicingDay);
		$setting['generated_invoices'] = Billrun_Billingcycle::getNumberOfGeneratedInvoices($billrunKey, $invoicingDay);
		$setting['generated_bills'] = Billrun_Billingcycle::getNumberOfGeneratedBills($billrunKey, $invoicingDay);
		if (Billrun_Billingcycle::hasCycleEnded($billrunKey, $this->size, $invoicingDay)) {
			$setting['confirmation_percentage'] = Billrun_Billingcycle::getCycleConfirmationPercentage($billrunKey, $invoicingDay);
		}
		$setting['generate_pdf'] = Billrun_Factory::config()->getConfigValue('billrun.generate_pdf');
		if (!empty($invoicingDay)) {
			$setting['invoicing_day'] = $invoicingDay;
		}
		$entry = Billrun_Billingcycle::getCycleDetails($billrunKey, $invoicingDay);
		if (!empty($entry['job_md5'])) {
			$setting['job_md5'] = $entry['job_md5'];
			$setting['entry'] = $entry->getRawData();
			if ($entry['count'] > 0) {
				$setting['completion_percentage'] = round(min($entry['completed'] / $entry['count'], 1) * 100, 2); // min in case complete is more than count
			} else if (isset($entry['zero_pages']) && $entry['zero_pages'] > 0) {
				$setting['completion_percentage'] = 100;
			} else {
				$setting['completion_percentage'] = 0;
			}
		}
		$output = array(
			'status' => !empty($setting) ? 1 : 0,
			'desc' => !empty($setting) ? 'success' : 'error',
			'details' => empty($setting) ? array() : array($setting),
		);
		$this->setOutput(array($output));
	}

	protected function processCycle($billrunKey, $generatedPdf = true, $invoicing_day = null) {
		if (empty($billrunKey) || !Billrun_Util::isBillrunKey($billrunKey)) {
			throw new Exception('Need to pass correct billrun key');
		}
		//Prevent command line injection
		if ((!in_array($generatedPdf,['true', 'false'])) || !is_numeric($billrunKey) || (!is_null($invoicing_day) && !ctype_digit((string) $invoicing_day))) {
			throw new Exception("One or more of the parameters of the 'cycle' command is not valid");
		}
		$cmd = 'php ' . APPLICATION_PATH . '/public/index.php ' . Billrun_Util::getCmdEnvParams() . ' --cycle --type customer --stamp ' . escapeshellarg($billrunKey) . ' generate_pdf=' . $generatedPdf . (!is_null($invoicing_day) ? ' invoicing_days=' . escapeshellarg($invoicing_day) : "");
		return Billrun_Util::forkProcessCli($cmd);
	}

	protected function getCyclesKeys($params) {
		$invoicing_day = !empty($params['invoicing_day']) ? $params['invoicing_day'] : null;
		$newestFirst = !isset($params['newestFirst']) ? TRUE : boolval($params['newestFirst']);
		if (!empty($params['from']) && !empty($params['to'])) {
			return $this->getCyclesInRange($params['from'], $params['to'], $newestFirst, $invoicing_day);
		}
		if (!empty($params['billrun_key'])) {
			return array($params['billrun_key']);
		}
		$to = date('Y/m/d', time());
		$from = date('Y/m/d', strtotime('24 months ago'));		
		return $this->getCyclesInRange($from, $to, $newestFirst, $invoicing_day);
	}

	public function getCyclesInRange($from, $to, $newestFirst = TRUE, $invoicing_day = null) {
		$limit = 0;
		$startTime = Billrun_Billingcycle::getBillrunStartTimeByDate($from, null, $invoicing_day);
		$endTime = Billrun_Billingcycle::getBillrunEndTimeByDate($to, null, $invoicing_day);
		$currentBillrunKey = Billrun_Billingcycle::getBillrunKeyByTimestamp($endTime - 1, $invoicing_day);
		$lastBillrunKey = Billrun_Billingcycle::getOldestBillrunKey($startTime, $invoicing_day);

		while ($currentBillrunKey >= $lastBillrunKey && $limit < 100) {
			$billrunKeys[] = $currentBillrunKey;
			$currentBillrunKey = Billrun_Billingcycle::getPreviousBillrunKey($currentBillrunKey);
			$limit++;
		}
		if (!$newestFirst) {
			$billrunKeys = array_reverse($billrunKeys);
		}
		return $billrunKeys;
	}

	protected function processConfirmCycle($billrunKey, $invoicesId = array(), $invoicing_day = null) {
		if (empty($billrunKey) || !Billrun_Util::isBillrunKey($billrunKey)) {
			throw new Exception('Need to pass correct billrun key');
		}
		if (!empty($invoicesId)) {
			$invoicesArray = array_diff(Billrun_util::verify_array($invoicesId, 'int'), array(0));
			if (empty($invoicesArray) || count($invoicesArray) !== count(array_filter($invoicesArray,'is_numeric'))) {
				throw new Exception("Illgal invoices");
			}
			$invoicesId = implode(',', $invoicesArray);			
		}
		if (!empty($invoicesId)) {
			$cmd = 'php ' . APPLICATION_PATH . '/public/index.php ' . Billrun_Util::getCmdEnvParams() . ' --generate --type billrunToBill --stamp ' . escapeshellarg($billrunKey) . ' invoices=' . escapeshellarg($invoicesId);
		} else {
			$cmd = 'php ' . APPLICATION_PATH . '/public/index.php ' . Billrun_Util::getCmdEnvParams() . ' --generate --type billrunToBill --stamp ' . escapeshellarg($billrunKey);
		}
		if (!empty($invoicing_day)) {
			$cmd .= ' invoicing_days=' . escapeshellarg(is_array($invoicing_day) ? implode(",", $invoicing_day): $invoicing_day);
		}
		return Billrun_Util::forkProcessCli(escapeshellcmd($cmd));
	}
	
	protected function processCharge($mode, $params = array()) {
		$paramsString = $this->buildCommandByParams($params);
		$cmd = 'php ' . APPLICATION_PATH . '/public/index.php ' . Billrun_Util::getCmdEnvParams() . ' --charge ' . $paramsString . ' ' . $mode;
		return Billrun_Util::forkProcessCli($cmd);
	}

	protected function isChargeAllowed() {
		$operationsColl = Billrun_Factory::db()->operationsCollection();
		$query = array(
			'action' => array('$in' => array('confirm_cycle', 'charge_account')),
			'end_time' => array('$exists' => false),
		);
		
		$chargeAllowed = $operationsColl->query($query)->cursor()->current();
		if ($chargeAllowed->isEmpty()) {
			return true;
		}
		return false;
	}
	
	protected function getPermissionLevel() {
		return Billrun_Traits_Api_IUserPermissions::PERMISSION_ADMIN;
	}
	
	/**
	 * Resetting billing cycle by billrun key.
	 * 
	 */
	public function resetCycleAction() {
		$request = $this->getRequest();
		$billrunKey = $request->get('stamp');
		$invoicingDay = !empty($request->get('invoicing_day')) ? ltrim($request->get('invoicing_day'), "0") : null;
		if (empty($billrunKey) || !Billrun_Util::isBillrunKey($billrunKey)) {
			throw new Exception('Need to pass correct billrun key');
		}
		if (empty($invoicingDay) && Billrun_Factory::config()->isMultiDayCycle()) {
			throw new Exception('Need to pass invoicing day when on multi day cycle mode.');
		}
		$success = false;
		if (Billrun_Billingcycle::getCycleStatus($billrunKey, null, $invoicingDay) == 'finished') {
			Billrun_Factory::log("Starting reset cycle for " . $billrunKey, Zend_Log::DEBUG);
			Billrun_Billingcycle::removeBeforeRerun($billrunKey, $invoicingDay);
			Billrun_Factory::log("Finished reset cycle for " . $billrunKey, Zend_Log::DEBUG);
			$success = true;
		}

		$output = array (
			'status' => $success ? 1 : 0,
			'desc' => $success ? 'success' : 'error',
			'details' => array(),
		);
		$this->setOutput(array($output));
	}
	
	protected function buildCommandByParams($params) {
		$paramsString = '';
		foreach ($params as $key => $value) {
			if (is_null($value) || !is_scalar($value)) {
				continue;
			}
			
			// values are escaped as a whole argument - validation runs on a casted copy, not on the raw value
			$paramsString .= escapeshellarg($key . '=' . trim($value, '"')) . ' ';
		}
		
		return $paramsString;
	}
	
	public function validateParams($params) {
		foreach ($params as $name => $value) {
			switch ($name) {
				case 'date':
				case 'min_invoice_date':
					if (!is_null($value) && !strtotime(trim($value, '"'))) {
						return false;
					}
					break;
				case 'invoices':
				case 'aids':
				case 'exclude_accounts':
					$values_array = !is_null($value) ? Billrun_Util::verify_array(is_string($value) ? trim($value, '"') : $value) : [];
					if (!is_null($value) && (empty($values_array) || count(array_filter($values_array, 'is_numeric')) !== count($values_array))) {
						return false;
					}
					break;
				case 'billrun_key':
					if (!is_null($value) && !Billrun_Util::isBillrunKey(trim($value, '"'))) {
						return false;
					}
					break;
				case 'pay_mode':
				case 'mode':
					$array = $name === 'pay_mode' ? ['one_payment', 'multiple_payments'] : ['refund', 'charge'];	
					if (!is_null($value) && !in_array(trim($value, '"'), $array)) {
						return false;
					}
					break;
				case 'uf':
					break;
				default:
					return false;
			}
		}
		return true;
	}
	
	public function workerstatusAction() {
		$workerStatus = Billrun_Jobsmanager::getInstance()->isWorkerEnabled();
		$output = array (
			'status' => $workerStatus ? 1 : 0,
			'desc' => 'Worker status is ' . ($workerStatus ? 'enabled' : 'disabled'),
			'details' => array(),
		);
		$this->setOutput(array($output));
	}

}
