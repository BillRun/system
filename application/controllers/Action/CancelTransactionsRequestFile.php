<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2026 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * CLI action: cancel a transactions_request file (asynchronous worker).
 * Invoked via: php index.php --cancel_transactions_request_file log_stamp=<stamp> payment_gateway=<name>
 *
 * @package     Controllers
 * @subpackage  Action
 */
class Cancel_transactions_request_fileAction extends Action_Base {

	public function execute() {
		$params = $this->getController()->getParameters();

		if (empty($params['log_stamp'])) {
			$this->getController()->addOutput("Error: log_stamp parameter is required");
			return;
		}
		if (empty($params['payment_gateway'])) {
			$this->getController()->addOutput("Error: payment_gateway parameter is required");
			return;
		}

		$this->getController()->addOutput("Starting cancellation worker for log_stamp: " . $params['log_stamp']);

		try {
			$canceller = new Billrun_Canceller_TransactionsRequestFile($params);
			$canceller->run();
		} catch (Exception $ex) {
			Billrun_Factory::log()->log($ex->getTraceAsString(), Zend_Log::ERR);
			Billrun_Factory::log()->log('Cancellation worker failed: ' . $ex->getMessage(), Zend_Log::ALERT);
			$this->getController()->addOutput("Cancellation failed: " . $ex->getMessage());
			return;
		}

		$this->getController()->addOutput("Cancellation worker finished for log_stamp: " . $params['log_stamp']);
	}
}
