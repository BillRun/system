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
			// mid-month cycle offsets are already in cycle days
			$price = $this->getCycleLength() ?
				$this->getTariffForMonthCover($this->getTariffInCycleDays($tariff), $this->startOffset, $this->endOffset) :
				$this->getTariffForMonthCover($tariff, $this->startOffset, $this->endOffset, $this->activation);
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
		$formatActivation = $this->proratedStart  ?
										date(Billrun_Base::base_dateformat, $this->activation) :
										date(Billrun_Base::base_dateformat,Billrun_Billingcycle::getBillrunStartTimeByDate(date(Billrun_Base::base_dateformat,$this->activation)));

		$formatStart = date(Billrun_Base::base_dateformat, strtotime('-1 day', $this->cycle->start()));
		$adjustedDeactivation = (empty($this->deactivation) || (!$this->proratedEnd && !$this->isTerminated() || !$this->proratedTermination && $this->isTerminated() ) ? $this->cycle->end() : $this->deactivation - 1);
		$formatEnd = date(Billrun_Base::base_dateformat, min( $adjustedDeactivation, $this->cycle->end() - 1) );
		
		$this->startOffset = Billrun_Utils_Time::getMonthsDiff($formatActivation, $formatStart, $this->getCycleLength());
		$this->endOffset = Billrun_Utils_Time::getMonthsDiff($formatActivation, $formatEnd, $this->getCycleLength());
	}

	/**
	 * The cycle days count, or null for cycles that start on the 1st
	 */
	protected function getCycleLength() {
		$cycleStartDay = (int) date('j', $this->cycle->start());
		if ($cycleStartDay == 1) {
			return null;
		}
		return $this->cycle->days();
	}

	/**
	 * Mid-month cycle: move the tariff months to the offset of the day they start on
	 */
	protected function getTariffInCycleDays($tariff) {
		$activation = $this->proratedStart ? $this->activation : Billrun_Billingcycle::getBillrunStartTimeByDate(date(Billrun_Base::base_dateformat, $this->activation));
		$cycleStart = new DateTime(date(Billrun_Base::base_dateformat, $this->cycle->start()));
		foreach (['from', 'to'] as $edge) {
			if (empty($tariff[$edge]) || Billrun_Plan::isValueUnlimited($tariff[$edge]) || floor($tariff[$edge]) != $tariff[$edge]) {
				continue;
			}
			// activation + months, on the last day of the month if it is shorter (31/12 + 2 months = 28/02)
			$changeDate = new DateTime(date(Billrun_Base::base_dateformat, $activation));
			$day = $changeDate->format('j');
			$changeDate->modify('first day of +' . $tariff[$edge] . ' month');
			$changeDate->setDate($changeDate->format('Y'), $changeDate->format('n'), min($day, $changeDate->format('t')));
			$tariff[$edge] = $this->startOffset + $cycleStart->diff($changeDate)->format('%r%a') / $this->getCycleLength();
		}
		return $tariff;
	}

	/**
	 * Billrun_Plan::monthDiffToDate with the current cycle length
	 */
	protected function monthDiffToDate($cycleFraction, $activationTime, $isStart = TRUE, $deactivationTime = FALSE, $deactivated = FALSE, $cycleDuration = 1) {
		$cycleStartDay = (int) date('j', $this->cycle->start());
		return Billrun_Plan::monthDiffToDate($cycleFraction, $activationTime, $isStart, $deactivationTime, $deactivated, $cycleDuration, $this->getCycleLength(), $cycleStartDay);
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
