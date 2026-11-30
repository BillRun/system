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
class Billrun_Plans_Charge_Arrears_Month extends Billrun_Plans_Charge_Base {
	
	public $startOffset;
	public $endOffset;


	public function __construct($plan) {
		parent::__construct($plan);
		$this->setMonthlyCover();
	}
	
	/**
	 * Get the price of the current plan.
	 */
	public function getPrice($quantity = 1) {

		$charges = array();
		foreach ($this->price as $tariff) {
			$price = $this->getTariffForMonthCover($tariff, $this->startOffset, $this->endOffset ,$this->shiftTime($this->activation));
			if (!empty($price)) {
				$prorationData = $this->getProrationData($price);
				$charges[] = array_merge( [	'value' => $price['price'] * $quantity,

					'cycle' => $tariff['from'],
											'full_price' => floatval($tariff['price']) ],
										$prorationData);
					
			}
		}
		return $charges;
	}

	/**
	 * Get the price of the current plan.
	 */
	protected function setMonthlyCover() {
		$activation = $this->proratedStart  ?
										$this->activation :
										Billrun_Billingcycle::getBillrunStartTimeByDate(date(Billrun_Base::base_dateformat,$this->activation));
		$formatActivation = date(Billrun_Base::base_dateformat, $this->shiftTime($activation));

		$formatStart = date(Billrun_Base::base_dateformat, $this->shiftTime(strtotime('-1 day', $this->cycle->start())));
		$adjustedDeactivation = (empty($this->deactivation) || (!$this->proratedEnd && !$this->isTerminated() || !$this->proratedTermination && $this->isTerminated() ) ? $this->cycle->end() : $this->deactivation - 1);
		$formatEnd = date(Billrun_Base::base_dateformat, $this->shiftTime(min( $adjustedDeactivation, $this->cycle->end() - 1)) );
		
		$this->startOffset = Billrun_Utils_Time::getMonthsDiff($formatActivation, $formatStart);
		$this->endOffset = Billrun_Utils_Time::getMonthsDiff($formatActivation, $formatEnd);
	}

	/**
	 * Days between the 1st of the month and the cycle start (invoicing day - 1).
	 * Shifting dates back by it turns a cycle (e.g. 15th to 14th) into an exact calendar month,
	 * so the calendar month calculations charge a full cycle as exactly 1 month.
	 */
	protected function getShiftDays() {
		return (int) date('j', $this->cycle->start()) - 1;
	}

	/**
	 * Shift a time from the real calendar to the cycle-aligned calendar ($direction = -1) or back ($direction = 1)
	 */
	protected function shiftTime($time, $direction = -1) {
		$days = $this->getShiftDays() * $direction;
		return $days ? strtotime("{$days} day", $time) : $time;
	}

	/**
	 * Billrun_Plan::monthDiffToDate on the cycle-aligned calendar
	 */
	protected function monthDiffToDate($cycleFraction, $activationTime, $isStart = TRUE, $deactivationTime = FALSE, $deactivated = FALSE, $cycleDuration = 1) {
		if (empty($cycleFraction)) {
			return Billrun_Plan::monthDiffToDate($cycleFraction, $activationTime, $isStart, $deactivationTime, $deactivated, $cycleDuration);
		}
		return $this->shiftTime(Billrun_Plan::monthDiffToDate($cycleFraction, $this->shiftTime($activationTime), $isStart, $deactivationTime, $deactivated, $cycleDuration), 1);
	}

	/**
	 *
	 */
	protected function getTariffForMonthCover($tariff, $startOffset, $endOffset ,$activation = FALSE) {
		return Billrun_Plan::getPriceByTariff($tariff, $startOffset, $endOffset ,$activation);
	}

	protected function getProrationData($price, $cycle = false) {
		$endProration =  $this->proratedEnd && !$this->isTerminated() || ($this->proratedTermination && $this->isTerminated());
		$proratedActivation =  $this->proratedStart  ? $this->activation :Billrun_Billingcycle::getBillrunStartTimeByDate(date(Billrun_Base::base_dateformat,$this->activation));
		$proratedEnding =  $this->cycle->end() >= $this->deactivation ? $this->deactivation : FALSE  ;
		return [	'start_date' => new Mongodloid_Date($this->monthDiffToDate($price['start'],  $this->activation )),
					'start' => $this->proratedStart ? $this->monthDiffToDate($price['start'], $proratedActivation) : $this->cycle->start(),
					'prorated_start_date' => new Mongodloid_Date($this->proratedStart &&  $this->activation >  $this->cycle->start() ? $this->monthDiffToDate($price['start'], $proratedActivation) : $this->cycle->start()),
					'prorated_start' =>  $this->proratedStart ,
					'end' => $endProration ? $this->monthDiffToDate($price['end'], $proratedActivation, FALSE, $proratedEnding, $this->deactivation && $this->cycle->end() > $this->deactivation) : $this->cycle->end(),
					'prorated_end_date' => new Mongodloid_Date($endProration  && $this->cycle->end() > $this->deactivation ? $this->monthDiffToDate($price['end'], $proratedActivation, FALSE, $proratedEnding, $this->deactivation && $this->cycle->end() > $this->deactivation) : $this->cycle->end()),
					'end_date' => new Mongodloid_Date($this->monthDiffToDate($price['end'],  $this->activation , FALSE, $this->deactivation ,$this->deactivation && $this->cycle->end() > $this->deactivation)),
					'prorated_end' =>  $endProration,
					'deactivation_date'=>  $this->deactivation,
					'activation_date'=>  $this->activation,
				];

	}
	
	/**
	 * Is the the subscriber hold  the plan  has terminated it subscription or is it just a plan change?
	 */
	protected function isTerminated($cycle = false) {

		$fakeSubDeactivation = (empty($this->subscriberDeactivation) ? PHP_INT_MAX : $this->subscriberDeactivation);
	
		return (	$fakeSubDeactivation <= $this->deactivation || empty($this->deactivation) &&
					$fakeSubDeactivation < ($cycle ? $cycle->end(): $this->cycle->end() )	);
	}
	
}
