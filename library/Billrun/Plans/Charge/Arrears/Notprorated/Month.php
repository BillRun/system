<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Calculates a monthly charge
 *
 * @package  Plans
 * @since    5.2
 */
class Billrun_Plans_Charge_Arrears_Notprorated_Month extends Billrun_Plans_Charge_Arrears_Month {
	
	/**
	 * Get the price of the current plan.
	 */
	public function getPrice($quantity = 1) {
		$charges = array();
		if ($this->endOffset > 0 && ($this->deactivation >= $this->cycle->start() || empty($this->deactivation ))) {
			foreach ($this->price as $tariff) {
				$price = $this->getTariffForMonthCover($tariff, $this->startOffset, $this->endOffset );
				if (!empty($price)) {
					$charges[] = array('value' => $price['price'] * $quantity, 'cycle' => $tariff['from'], 'full_price' => floatval($tariff['price']) ,'prorated_start' =>false,'prorated_end' =>false,"start"=>$this->cycle->start(),'end'=> $this->cycle->end(),
					'deactivation_date'=>  $this->deactivation,
					'activation_date'=>  $this->activation,
					'start_date' => new Mongodloid_Date($this->monthDiffToDate($price['start'], $this->activation)),
					'end_date'   => new Mongodloid_Date($this->monthDiffToDate($price['end'], $this->activation, FALSE, $this->deactivation, $this->deactivation && $this->cycle->end() > $this->deactivation))
					);
				}
			}
		} else if ($this->deactivation < $this->cycle->start() && empty($this->deactivation )) {
			Billrun_Factory::log(Billrun_Utils_Dev::colorText("Got none prorated plan/service ended before the  cycle start","Yellow"),Zend_Log::INFO);
		}

		return $charges;
	}
	
	/**
	 * Get the price of the current plan.
	 */
	protected function setMonthlyCover() {
		if ($this->getCycleLength()) {
			// mid-month cycle: whole cycles since the cycle the activation is in (activation before the cycle start day is in the previous month cycle)
			$cycleStart = $this->cycle->start();
			$this->startOffset = (date('Y', $cycleStart) - date('Y', $this->activation)) * 12 + date('n', $cycleStart) - date('n', $this->activation) + (date('j', $this->activation) < date('j', $cycleStart) ? 1 : 0);
			$this->endOffset = $this->startOffset + 1;
			return;
		}
		$formatActivation = date('Y-m-01', $this->activation);
		$formatStart = date(Billrun_Base::base_dateformat, strtotime('-1 day', $this->cycle->start()));
		$formatEnd = date(Billrun_Base::base_dateformat,  $this->cycle->end() - 1 );
		$this->startOffset = Billrun_Utils_Time::getMonthsDiff($formatActivation, $formatStart);
		$this->endOffset = Billrun_Utils_Time::getMonthsDiff($formatActivation, $formatEnd);
	}
}
