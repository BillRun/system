<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2026 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Billing Job Manager of approving / rejecting the pending payments of a transactions_request file
 *
 * @package  Job Manager
 * @since    5.16
 */
class Billrun_Job_HandlePendingPayments extends Billrun_Job_Abstract {

	protected $method = 'HandlePendingPayments';

	/**
	 * job main execution method
	 */
	protected function run() {
		$logStamp = $this->config['log_stamp'] ?? '';
		$operation = $this->config['operation'] ?? '';
		Billrun_Factory::log("Starting to {$operation} pending payments of transactions_request file {$logStamp}", Zend_Log::INFO);

		try {
			$details = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::handlePendingPayments($logStamp, $operation, $this->config['created_by'] ?? null);
		} catch (Throwable $th) {
			// swallow so the job completes and is not re-pulled from the queue
			Billrun_Factory::log()->log($th->getTraceAsString(), Zend_Log::ERR);
			Billrun_Factory::log()->log("Pending payments job failed for file {$logStamp}: " . $th->getMessage(), Zend_Log::ALERT);
			return;
		}

		Billrun_Factory::log("Finished to {$operation} pending payments of transactions_request file {$logStamp}: {$details['handled']} handled, {$details['skipped']} skipped, {$details['failed']} failed", Zend_Log::INFO);
	}

}
