<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2020 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * This class manages custom payment gateway actions.
 *
 * @package     Controllers
 * @subpackage  Action
 *
 */
class CustompaymentgatewayController extends ApiController {

	use Billrun_Traits_Api_UserPermissions;

	public function generateTransactionsRequestFileAction() {
		$this->allowed();
		$request = $this->getRequest();
		Billrun_Factory::log()->log('Custom payment gateway API call with params: ' . print_r($request->getRequest(), 1), Zend_Log::INFO);
		$options['gateway_name'] = $request->get('payment_gateway');
		$options['file_type'] = $request->get('file_type');
		$options['cpg_type'] = "transactions_request";
		$options['params'] = [];
		if (!empty($request->get('parameters'))) {
			$options['params'] = json_decode($request->get('parameters'), true);
			if (is_null($options['params'])) {
				return $this->setError("Wrong parameters structure, no file was generated");
			}
			$system_params = ['aids', 'invoices', 'exclude_accounts', 'billrun_key', 'min_invoice_date', 'mode', 'pay_mode'];
			//Ignoring input empty system fields
			$options['params'] = array_filter(
				$options['params'],
				function ($value, $key) use ($system_params) {
					return !(in_array($key, $system_params, true) && $value === "");
				},
				ARRAY_FILTER_USE_BOTH
			);
		}
		$options['params']['created_by'] = Billrun_Factory::user() ? Billrun_Factory::user()->getUsername() : null;

		$options['pay_mode'] = !empty($request->get('pay_mode')) ? $request->get('pay_mode') : null;
		if (($res1 = $this->validateOptions($options)) !== true) {
			return $this->setError("Input validation didn't pass for custom params - " . $res1);
		}
		if ($res2 = Billrun_Bill_Payment::validateChargeFilters($options['params'])) {
			return $this->setError("Input validation didn't pass for system params - " . $res2);
		}
		$cmd = 'php ' . APPLICATION_PATH . '/public/index.php ' . Billrun_Util::getCmdEnvParams() . ' --generate --type ' . $options['cpg_type'] . ' payment_gateway=' . escapeshellarg($options['gateway_name']) . ' file_type=' . escapeshellarg($options['file_type']);
		if (!is_null($options['pay_mode'])) {
			$cmd .= ' pay_mode=' . escapeshellarg($options['pay_mode']);
		}
		foreach ($options['params'] as $name => $value) {
			$cmd .= ' ' . $name . '=' . escapeshellarg(is_array($value) ? implode(",", $value) : $value);
		}
		try {
			$success = Billrun_Util::forkProcessCli($cmd);
		} catch (Exception $ex) {
			return $this->setError("Error: " . $ex->getMessage());
		}
		Billrun_Factory::log("Finished " . $options['cpg_type'] . " custom payment gateway request.", Zend_Log::DEBUG);
		$output = array(
			'status' => "Done",
			'details' => array(),
		);
		$this->setSuccess($output, $options);
	}

	public function generateReversalsFileAction() {
		$this->allowed();
		$request = $this->getRequest();
		Billrun_Factory::log()->log('Custom payment gateway reversals API call with params: ' . print_r($request->getRequest(), 1), Zend_Log::INFO);
		$options['gateway_name']  = $request->get('payment_gateway');
		$options['file_type']     = $request->get('file_type');
		$options['cpg_type']      = 'reversals';
		$options['log_stamp']     = $request->get('log_stamp');
		$options['original_txid'] = $request->get('original_txid');

		try {
			Billrun_Generator_PaymentGateway_Custom_Reversals::validateReversalsRequest($options['log_stamp']);
		} catch (Exception $ex) {
			return $this->setError("Cannot reverse file " . $options['log_stamp'] . ": " . $ex->getMessage());
		}
		// needed for the API status - the API only dispatches the request, so it reports a busy file right away
		// instead of returning success for a run that will fail on the lock (the lock itself is taken in Reversals::load)
		$fileLock = new Billrun_Generator_PaymentGateway_Custom_TransactionsRequestFileOperationsLock($options['log_stamp']);
		if ($fileLock->isLocked()) {
			return $this->setError($fileLock->getLockedMessage());
		}

		// params / parameters are not supported for reversals yet - log a notice and ignore.
		if (!empty($request->get('parameters'))) {
			Billrun_Factory::log()->log("Reversals API call included 'parameters' which are not supported for reversals - ignoring.", Zend_Log::NOTICE);
		}
		$options['params'] = [];
		$options['params']['created_by'] = Billrun_Factory::user() ? Billrun_Factory::user()->getUsername() : null;

		if (($res1 = $this->validateOptions($options)) !== true) {
			return $this->setError("Input validation didn't pass for custom params - " . $res1);
		}

		// report "no cancellable bills" / a non reversible original_txid right away (the run loads the bills again under the file lock)
		try {
			Billrun_Generator_PaymentGateway_Custom_Reversals::validateReversibleBills($options['gateway_name'], $options['log_stamp'], $options['original_txid']);
		} catch (Exception $ex) {
			return $this->setError("Cannot reverse file " . $options['log_stamp'] . ": " . $ex->getMessage());
		}

		try {
			if (Billrun_Jobsmanager::getInstance()->isWorkerEnabled()) {
				$jobConfig = [
					'type' => $options['cpg_type'],
					'payment_gateway' => $options['gateway_name'],
					'file_type' => $options['file_type'],
					'log_stamp' => $options['log_stamp'],
				];
				if (!empty($options['original_txid'])) {
					$jobConfig['original_txid'] = $options['original_txid'];
				}
				if (Billrun_Jobsmanager::getInstance()->push('Generate', $jobConfig) === false) {
					return $this->setError('Error: ' . Billrun_Jobsmanager::getInstance()->getLastError());
				}
			} else {
				$cmd = 'php ' . APPLICATION_PATH . '/public/index.php ' . Billrun_Util::getCmdEnvParams()
					 . ' --generate --type ' . $options['cpg_type']
					 . ' payment_gateway=' . $options['gateway_name']
					 . ' file_type=' . $options['file_type']
					 . ' log_stamp=' . $options['log_stamp'];
				if (!empty($options['original_txid'])) {
					$cmd .= ' original_txid=' . $options['original_txid'];
				}
				Billrun_Util::forkProcessCli($cmd);
			}
		} catch (Exception $ex) {
			return $this->setError('Error: ' . $ex->getMessage());
		}
		Billrun_Factory::log('Finished ' . $options['cpg_type'] . ' custom payment gateway request.', Zend_Log::DEBUG);
		$output = array(
			'status' => "Done",
			'details' => array(),
		);
		$this->setSuccess($output, $options);
	}

	public function cancelTransactionsRequestFileAction() {
		$this->allowed();
		$request       = $this->getRequest();
		$logStamp      = $request->get('log_stamp');
		$paymentGateway = $request->get('payment_gateway');

		try {
			$logEntry = Billrun_Canceller_TransactionsRequestFile::validateCancellationRequest($logStamp, $paymentGateway);
		} catch (Exception $ex) {
			return $this->setError($ex->getMessage());
		}
		$log = Billrun_Factory::db()->logCollection();

		// Guarded update — a concurrent cancel request that passed the checks above
		// must not spawn a second job for the same file
		$result = $log->update(
			[
				'stamp' => $logStamp,
				'cancellation_status' => ['$nin' => [
					Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLATION_IN_PROGRESS_FILE_STATE,
					Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLED_FILE_STATE,
				]],
			],
			['$set' => [
				'cancellation_status'       => Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLATION_IN_PROGRESS_FILE_STATE,
				'cancellation_started_by'   => Billrun_Factory::user() ? Billrun_Factory::user()->getUsername() : null,
				'cancellation_started_at'   => new Mongodloid_Date(),
			]]
		);
		if ($result['ok'] != 1 || $result['n'] != 1) {
			Billrun_Factory::log("cancelTransactionsRequestFile - failed to mark file " . $logEntry['file_name'] . " (stamp: {$logStamp}) for cancellation", Zend_Log::NOTICE);
			return $this->setError('File could not be marked for cancellation - it may already be cancelled or in progress');
		}

		
		// Jobsmanager::push only returns false when the job class is missing - real
		// failures (mongo connection/write errors) throw, so catch Throwable to make
		// sure the in-progress marker is always released when dispatching fails
		try {
			if (Billrun_Jobsmanager::getInstance()->isWorkerEnabled()) {
				$jobConfig = [
					'log_stamp'       => $logStamp,
					'payment_gateway' => $paymentGateway,
				];
				if (Billrun_Jobsmanager::getInstance()->push('CancelTransactionsRequestFile', $jobConfig) === false) {
					$lastError = Billrun_Jobsmanager::getInstance()->getLastError();
					Billrun_Factory::log("cancelTransactionsRequestFile - failed to push cancellation job for stamp {$logStamp}: {$lastError}", Zend_Log::ERR);
					$this->revertCancellationStatus($log, $logStamp);
					return $this->setError('Error: ' . $lastError);
				}
			} else {
				$cmd = 'php ' . APPLICATION_PATH . '/public/index.php ' . Billrun_Util::getCmdEnvParams()
						. ' --cancel_transactions_request_file log_stamp=' . escapeshellarg($logStamp)
						. ' payment_gateway=' . escapeshellarg($paymentGateway);
				if (!Billrun_Util::forkProcessCli($cmd)) {
					Billrun_Factory::log("cancelTransactionsRequestFile - failed to spawn cancellation process for stamp {$logStamp}", Zend_Log::ERR);
					$this->revertCancellationStatus($log, $logStamp);
					return $this->setError('Error: failed to spawn cancellation process');
				}
			}
		} catch (Throwable $th) {
			Billrun_Factory::log($th->getTraceAsString(), Zend_Log::ERR);
			Billrun_Factory::log("cancelTransactionsRequestFile - failed to dispatch cancellation for stamp {$logStamp}: " . $th->getMessage(), Zend_Log::ERR);
			$this->revertCancellationStatus($log, $logStamp);
			return $this->setError('Error: failed to dispatch cancellation process');
		}

		Billrun_Factory::log("Cancellation initiated for transactions_request file {$logStamp}", Zend_Log::INFO);
		$this->setSuccess(['status' => 'Cancellation initiated'], []);
	}

	/**
	 * Revert the cancellation marker set by cancelTransactionsRequestFileAction when
	 * dispatching the cancellation job failed, releasing the in-progress lock so the
	 * file can be cancelled again.
	 * @param Mongodloid_Collection $log the log collection
	 * @param string $logStamp stamp of the transactions request file log entry
	 */
	protected function revertCancellationStatus($log, $logStamp) {
		try {
			$result = $log->update(
				['stamp' => $logStamp],
				['$unset' => [
					'cancellation_status'     => '',
					'cancellation_started_by' => '',
					'cancellation_started_at' => '',
				]]
			);
			$reverted = ($result['ok'] ?? 0) == 1 && ($result['n'] ?? 0) == 1;
		} catch (Throwable $th) {
			Billrun_Factory::log($th->getTraceAsString(), Zend_Log::ERR);
			Billrun_Factory::log("cancelTransactionsRequestFile - error while reverting cancellation status for stamp {$logStamp}: " . $th->getMessage(), Zend_Log::ERR);
			$reverted = false;
		}
		if (!$reverted) {
			Billrun_Factory::log("cancelTransactionsRequestFile - failed to revert cancellation status for stamp {$logStamp}, file may be stuck in '" . Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::CANCELLATION_IN_PROGRESS_FILE_STATE . "' and require manual cleanup", Zend_Log::ALERT);
		}
	}

	/**
	 * Approve all the pending payments of a transactions request file
	 * params: log_stamp - the transactions request file's stamp
	 */
	public function approvePendingPaymentsAction() {
		$this->handlePendingPayments(Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::APPROVE_PENDING_PAYMENTS);
	}

	/**
	 * Reject all the pending payments of a transactions request file
	 * params: log_stamp - the transactions request file's stamp
	 */
	public function rejectPendingPaymentsAction() {
		$this->handlePendingPayments(Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::REJECT_PENDING_PAYMENTS);
	}

	/**
	 * Validate the request and run it asynchronously - by the jobs worker when enabled, otherwise by a forked CLI process
	 */
	protected function handlePendingPayments($operation) {
		$this->allowed();
		$request = $this->getRequest();
		Billrun_Factory::log()->log('Custom payment gateway ' . $operation . ' pending payments API call with params: ' . print_r($request->getRequest(), 1), Zend_Log::INFO);
		$logStamp = $request->get('log_stamp');
		try {
			Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::validatePendingPaymentsRequest($logStamp, $operation);
		} catch (Exception $ex) {
			return $this->setError('Error: ' . $ex->getMessage());
		}
		$username = Billrun_Factory::user() ? Billrun_Factory::user()->getUsername() : null;
		// setError throws, so keep it out of the try block
		$dispatchError = null;
		try {
			if (Billrun_Jobsmanager::getInstance()->isWorkerEnabled()) {
				$jobConfig = [
					'log_stamp' => $logStamp,
					'operation' => $operation,
					'created_by' => $username,
				];
				if (Billrun_Jobsmanager::getInstance()->push('HandlePendingPayments', $jobConfig) === false) {
					$dispatchError = 'Error: ' . Billrun_Jobsmanager::getInstance()->getLastError();
				}
			} else {
				$cmd = 'php ' . APPLICATION_PATH . '/public/index.php ' . Billrun_Util::getCmdEnvParams()
					. ' --handle_pending_payments log_stamp=' . escapeshellarg($logStamp)
					. ' operation=' . escapeshellarg($operation);
				if (!empty($username)) {
					$cmd .= ' created_by=' . escapeshellarg($username);
				}
				if (!Billrun_Util::forkProcessCli($cmd)) {
					$dispatchError = 'Error: failed to spawn the pending payments process';
				}
			}
		} catch (Throwable $th) {
			Billrun_Factory::log($th->getTraceAsString(), Zend_Log::ERR);
			$dispatchError = 'Error: failed to dispatch the pending payments process - ' . $th->getMessage();
		}
		if (!is_null($dispatchError)) {
			return $this->setError($dispatchError);
		}
		Billrun_Factory::log("Pending payments " . $operation . " initiated for transactions_request file " . $logStamp, Zend_Log::INFO);
		$this->setSuccess(['status' => 'initiated'], ['log_stamp' => $logStamp, 'operation' => $operation]);
	}

	protected function getPermissionLevel() {
		return Billrun_Traits_Api_IUserPermissions::PERMISSION_WRITE;
	}

	protected function validateOptions($options) {
		$validation_excluded_params = ['aids', 'invoices', 'exclude_accounts', 'billrun_key', 'min_invoice_date', 'mode', 'pay_mode', 'log_stamp', 'original_txid'];
		if (isset($options['pay_mode']) && !in_array($options['pay_mode'], ['one_payment', 'multiple_payments'])) {
			return "pay_mode parameter's value isn't valid";
		}

		$paymentsGatewaysConfig = Billrun_Factory::config()->getConfigValue('payment_gateways', []);
		if (empty($paymentsGatewaysConfig)) {
			return "Payment gateways configuration is empty";
		} else {
			$gatewayConfig = current(array_filter($paymentsGatewaysConfig, function ($gateway) use ($options) {
				return isset($gateway['name']) && $gateway['name'] === $options['gateway_name'];
			}));
			if (empty($gatewayConfig)) {
				return "gateway_name parameter's value isn't valid";
			}
			$fileTypes = array_column($gatewayConfig[$options['cpg_type']] ?? [], 'file_type');
			if (!in_array($options['file_type'], $fileTypes, true)) {
				return "file_type parameter's value isn't valid";
			}
		}
		if (!empty($options['params'])) {
			$email_reg = "/^([a-z0-9\+_\-]+)(\.[a-z0-9\+_\-]+)*@([a-z0-9\-]+\.)+[a-z]{2,6}$/ix";
			$general_reg = "/^[\w\d_-]+$/";
			foreach ($options['params'] as $name => $value) {
				if (!preg_match('/^\w+$/D', $name)) {
					return $name;
				}
				if (!in_array($name, $validation_excluded_params)) {
					if (preg_match($email_reg, $value)) {
						continue;
					} elseif (!preg_match($general_reg, $value)) {
						return $name;
					}
				}
			}
		}

		return true;
	}

	protected function render(string $tpl, array $parameters = null): string {
		return parent::render('index', $parameters);
	}

}
