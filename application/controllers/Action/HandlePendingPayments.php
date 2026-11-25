<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2026 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * CLI action: approve / reject the pending payments of a transactions_request file (asynchronous worker).
 * Invoked via: php index.php --handle_pending_payments log_stamp=<stamp> operation=<approve|reject> [created_by=<user>]
 *
 * @package     Controllers
 * @subpackage  Action
 */
class Handle_pending_paymentsAction extends Action_Base {

	public function execute() {
		$params = $this->getController()->getParameters();
		$logStamp = $params['log_stamp'] ?? null;
		$operation = $params['operation'] ?? null;
		Billrun_Factory::log("Starting to {$operation} pending payments of transactions_request file {$logStamp}", Zend_Log::INFO);
		try {
			Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::handlePendingPayments($logStamp, $operation, $params['created_by'] ?? null);
		} catch (Exception $ex) {
			Billrun_Factory::log()->log($ex->getTraceAsString(), Zend_Log::ERR);
			Billrun_Factory::log()->log('Pending payments worker failed: ' . $ex->getMessage(), Zend_Log::ALERT);
		}
		Billrun_Factory::log("Finished to {$operation} pending payments of transactions_request file {$logStamp}", Zend_Log::INFO);
	}
}
