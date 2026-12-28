<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2025 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Lock of a transactions request file (by its log stamp).
 * Approving / rejecting its pending payments, cancelling it and reversing its payments all take this lock,
 * so none of them runs at the same time as another one on the same file (other files are not blocked).
 */
class Billrun_Generator_PaymentGateway_Custom_TransactionsRequestFileOperationsLock {

	use Billrun_Traits_Api_OperationsLock;

	const ACTION = 'request_file_operation';

	/**
	 * @var string the transactions request file's log stamp
	 */
	protected $fileStamp;

	public function __construct($fileStamp) {
		$this->fileStamp = $fileStamp;
	}

	/**
	 * Whether an operation currently holds the file's lock (for refusing a request before dispatching it)
	 */
	public function isLocked() {
		$query = array(
			'action' => static::ACTION,
			'filtration' => $this->fileStamp,
			'end_time' => array('$exists' => false),
			'start_time' => array('$gt' => new Mongodloid_Date(strtotime(static::$orphanTime))),
		);
		return Billrun_Factory::db()->operationsCollection()->query($query)->cursor()->limit(1)->count() > 0;
	}

	public function getLockedMessage() {
		return "Another operation (approve / reject / cancel / reversals) is running on transactions request file " . $this->fileStamp . ", please try again later";
	}

	protected function getConflictingQuery() {
		return array('filtration' => $this->fileStamp);
	}

	protected function getInsertData() {
		return array(
			'action' => static::ACTION,
			'filtration' => $this->fileStamp,
		);
	}

	protected function getReleaseQuery() {
		return array(
			'action' => static::ACTION,
			'filtration' => $this->fileStamp,
			'end_time' => array('$exists' => false)
		);
	}

}
