<?php

/**
 * BRCD-5287 - bills index on log_stamp (Reversals CPF queries).
 */
return new class extends Billrun_Migration_Base {

	public function getTaskCode() {
		return 'BRCD-5287';
	}

	public function run() {
		$this->db->billsCollection()->createIndex(['log_stamp' => 1], ['unique' => false, 'sparse' => true, 'background' => true]);
		$this->log('BRCD-5287: created sparse log_stamp index on bills');
	}

};
