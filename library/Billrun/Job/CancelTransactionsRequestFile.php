<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2026 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Billing Job Manager of transactions_request file cancellation
 *
 * @package  Job Manager
 * @since    5.16
 */
class Billrun_Job_CancelTransactionsRequestFile extends Billrun_Job_Abstract {

	protected $method = 'CancelTransactionsRequestFile';

	/**
	 * job main execution method
	 */
	protected function run() {
		$logStamp = $this->config['log_stamp'] ?? '';
		Billrun_Factory::log("Starting cancellation of transactions_request file {$logStamp}", Zend_Log::INFO);

		try {
			$canceller = new Billrun_Canceller_TransactionsRequestFile((array) $this->config);
			$canceller->run();
		} catch (Throwable $th) {
			// the canceller already persisted the failure on the file log entry;
			// swallow so the job completes and is not re-pulled from the queue
			Billrun_Factory::log()->log($th->getTraceAsString(), Zend_Log::ERR);
			Billrun_Factory::log()->log("Cancellation job failed for file {$logStamp}: " . $th->getMessage(), Zend_Log::ALERT);
			return;
		}

		Billrun_Factory::log("Finished cancellation of transactions_request file {$logStamp}", Zend_Log::INFO);
	}

}
