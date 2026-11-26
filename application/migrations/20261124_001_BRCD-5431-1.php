<?php

/**
 * BRCD-5431 - Products groups: a balance for each group of an account shared service and of a
 * service that is included in the plan.
 */
return new class extends Billrun_Migration_Base {

	public function getTaskCode() {
		return 'BRCD-5431-1';
	}

	public function run() {
		$balances = $this->db->balancesCollection();
		$balances->createIndex(['aid' => 1, 'sid' => 1, 'from' => 1, 'to' => 1, 'priority' => 1, 'service_name' => 1, 'group_name' => 1], ['unique' => true, 'background' => true]);
		$balances->dropIndexIfExists('aid_1_sid_1_from_1_to_1_priority_1');
		// such a balance is used from the first billing cycle that begins after the date of the migration, so the current cycle is not changed in the middle of it
		if (empty($this->lastConfig['customerPricing']['calculator']['serviceGroupBalanceFromDate'])) {
			$this->lastConfig['customerPricing']['calculator']['serviceGroupBalanceFromDate'] = date('Y-m-d H:i:s');
		}
	}

};
