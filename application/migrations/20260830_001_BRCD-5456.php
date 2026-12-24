<?php

/**
 * BRCD-5456 - batch_id indexes: the bills and log records created by the same
 * CPF generation command (a multi-file batch) share a batch_id.
 */
return new class extends Billrun_Migration_Base {

	public function getTaskCode() {
		return 'BRCD-5456';
	}

	public function run() {
		$indexParams = ['unique' => false, 'sparse' => true, 'background' => true];
		$this->db->billsCollection()->createIndex(['batch_id' => 1], $indexParams);
		$this->db->logCollection()->createIndex(['batch_id' => 1], $indexParams);
		$this->log('BRCD-5456: created sparse batch_id indexes on bills and log');
	}

};
