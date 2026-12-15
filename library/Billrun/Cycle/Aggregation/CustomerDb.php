<?php

/*
 * To change this license header, choose License Headers in Project Properties.
 * To change this template file, choose Tools | Templates
 * and open the template in the editor.
 */

/**
 * Description of CycleAggregatePipeline
 *
 * @author eran
 */
class Billrun_Cycle_Aggregation_CustomerDb {
	use Billrun_Cycle_Aggregation_Common;

	/**
	 * Aggregate mongo with a query
	 * @param Billrun_DataTypes_MongoCycleTime $cycle - Current cycle time
	 * @param int $page - page
	 * @param int $size - size
	 * @param int $aids - Account ids, null by deafault
	 * @return array 
	 */
	public function getCustomerAggregationForPage($cycle, $page, $size, $aids = null, $invoicing_days = null) {
	if (is_null($page)) {
			$page = 0;
		}

		if (empty($size)) {
			$size = 100;
		}

		$result = Billrun_Factory::account()->getBillable($cycle, $page, $size, $aids, $invoicing_days);
		$billableResults = $this->filterConfirmedAccounts($result, $cycle, (array) $aids);
		usort($billableResults, function($a, $b){ return strcmp($a['from'],$b['from']);});
		$retResults = [];
		$customIDFields = $this->getCustomIDFields();
		foreach($billableResults as $revision) {
			$revision = $revision instanceof Mongodloid_Entity ? $revision->getRawData() : $revision;
			$fieldMapping = ['firstname' => 'first_name', 'lastname' => 'last_name'];
			foreach($fieldMapping as $srcField => $dstField) {
				if(isset($revision[$srcField])) {
					$revision[$dstField] = $revision[$srcField];
				}
			}
			if(!in_array($revision['aid'],$this->exclusionQuery)) {
				$revStamp = @Billrun_Util::generateArrayStamp($revision, $customIDFields);
				if(empty($retResults[$revStamp])) {
					$retResults[$revStamp] = ['from' => $revision['from']];
				} elseif (isset($revision['from']) && $revision['from'] < $retResults[$revStamp]['from']) {
					$retResults[$revStamp]['from'] = $revision['from'];
				}
				//If the invoice aggregation  is  not a onetime invoice  then  added  the required subscriber plan details
				if(empty($this->generalOptions['is_onetime_invoice'])) {

					if(!empty($revision['plan'])) {
						$planDate = [
							'from' => $revision['from'],
							'to' => $revision['to'],
						];

							$planDate['plan'] = $revision['plan'];
							$planDate['plan_activation'] = @$revision['plan_activation'];
							$planDate['plan_deactivation'] = @$revision['plan_deactivation'];
							foreach($customIDFields as $CIDF) {
								if(!empty($revision[$CIDF]) ) {
									$planDate[$CIDF] = $revision[$CIDF];
								}
							}

						$retResults[$revStamp]['plan_dates'][] = $planDate;
					} else {
						$retResults[$revStamp]['plan_dates'][] = [
							'from' => $revision['from'],
							'to' => $revision['to']
						];
					}
				}
				$retResults[$revStamp]['id'] = array_filter($revision, function ($key) use ($customIDFields) { return in_array($key, $customIDFields); }, ARRAY_FILTER_USE_KEY);
				$passthroughFields = ($revision['type'] == 'account') ? $this->passthroughFields : $this->subsPassthroughFields;
				foreach ($passthroughFields as $passthroughField) {
					if(!is_array($passthroughField) && isset($revision[$passthroughField])) {
						$retResults[$revStamp]['passthrough'][$passthroughField] = $revision[$passthroughField];
					}
				}
			}
		}

		return ["data" => array_map(function($item){ return new Mongodloid_Entity($item);}, array_values($retResults)), "options" => Billrun_Factory::config()->getConfigValue("customer.aggregator.options", [])];
	}

	//--------------------------------------------------------------------------------------------

	public function filterConfirmedAccounts($billableResults, $mongoCycle, $aids = array()) {
		$confirmedAids = $this->getConfirmedAids($mongoCycle, $aids);
		return array_filter($billableResults, function($billableAccount) use($confirmedAids) {
			return !in_array($billableAccount['aid'], $confirmedAids);
		});
	}


	protected function getCustomIDFields() {
		$customIDFields =Billrun_Factory::config()->getConfigValue('customer.aggregator.revision_identification_fields',[]);
		$idFields = array_merge($customIDFields, ['aid','sid','plan','play','first_name','last_name','type','email','address','services', 'overrides']);
		return $idFields;
	}
	
}
