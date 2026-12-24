<?php

/**
 * BRCD-3491 - rename bills.generated_pg_file_log -> bills.log_stamp.
 */
return new class extends Billrun_Migration_Base {

	public function getTaskCode() {
		return 'BRCD-3491';
	}

	public function run() {
		/**
		 * $rename:
		 * It creates the new field name (log_stamp) with the value of the old field
		 * (generated_pg_file_log). If the new field (log_stamp) already exists, it
		 * overwrites it completely. It automatically deletes (unsets) the old field.
		 */
		$this->db->billsCollection()->update(
			['generated_pg_file_log' => ['$exists' => true]],
			['$rename' => ['generated_pg_file_log' => 'log_stamp']],
			['multiple' => true]
		);
		$this->log('BRCD-3491: renamed bills.generated_pg_file_log to bills.log_stamp');
	}

};
