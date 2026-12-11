<?php

/**
 * BRCD-2723 - Pass the account currency through the cycle so invoices are billed in the customer currency.
 */
return new class extends Billrun_Migration_Base {

	public function getTaskCode() {
		return 'BRCD-2723';
	}

	public function run() {
		$aggregator = &$this->lastConfig['customer']['aggregator'];
		if (!isset($aggregator['passthrough_data']['currency'])) {
			$aggregator['passthrough_data']['currency'] = 'currency';
		}
		if (!isset($aggregator['account']['passthrough_data']['currency'])) {
			$aggregator['account']['passthrough_data']['currency'] = 'currency';
		}
	}

};
