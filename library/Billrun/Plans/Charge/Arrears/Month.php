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
			// mid-month cycle offsets are already in cycles - skip the month length fix of getPriceByTariff
			$price = $this->getTariffForMonthCover($tariff, $this->startOffset, $this->endOffset, $this->getCycleLength() ? FALSE : $this->activation);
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

		if ($this->getCycleLength()) {
			$this->setCyclesCover($formatActivation, $formatEnd);
			return;
		}
		$this->startOffset = Billrun_Utils_Time::getMonthsDiff($formatActivation, $formatStart);
		$this->endOffset = Billrun_Utils_Time::getMonthsDiff($formatActivation, $formatEnd);
	}

	/**
	 * Mid-month cycle: the offsets are in cycles - the fraction of the activation cycle + 1 for every cycle since then,
	 * only the current cycle is split by days
	 */
	protected function setCyclesCover($formatActivation, $formatEnd) {
		$activation = new DateTime($formatActivation);
		$cycleStart = new DateTime(date(Billrun_Base::base_dateformat, $this->cycle->start()));
		$activationCycleStart = $this->getCycleStartOf($activation);
		$activationCycleEnd = (clone $activationCycleStart)->modify('+1 month');
		if ($activationCycleEnd <= $cycleStart) {
			$this->startOffset = $activation->diff($activationCycleEnd)->days / $activationCycleStart->diff($activationCycleEnd)->days + $this->getCyclesDiff($activationCycleEnd, $cycleStart);
		} else { // activated in the current cycle
			$this->startOffset = - $cycleStart->diff($activation)->days / $this->getCycleLength();
		}
		$this->endOffset = $this->startOffset + ($cycleStart->diff(new DateTime($formatEnd))->format('%r%a') + 1) / $this->getCycleLength();
	}

	/**
	 * Mid-month cycle: the start of the cycle the date is in
	 */
	protected function getCycleStartOf(DateTime $date) {
		$cycleStartDay = (int) date('j', $this->cycle->start());
		$cycleStart = new DateTime($date->format('Y-m-01'));
		if ($date->format('j') < $cycleStartDay) {
			$cycleStart->modify('-1 month');
		}
		return $cycleStart->setDate($cycleStart->format('Y'), $cycleStart->format('n'), $cycleStartDay);
	}

	/**
	 * whole cycles between two cycle starts
	 */
	protected function getCyclesDiff(DateTime $from, DateTime $to) {
		return ($to->format('Y') - $from->format('Y')) * 12 + $to->format('n') - $from->format('n');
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
	 * Billrun_Plan::monthDiffToDate - on a mid-month cycle the offset is converted by the days of the current cycle
	 */
	protected function monthDiffToDate($cycleFraction, $activationTime, $isStart = TRUE, $deactivationTime = FALSE, $deactivated = FALSE, $cycleDuration = 1) {
		if (!$this->getCycleLength() || empty($cycleFraction)) {
			return Billrun_Plan::monthDiffToDate($cycleFraction, $activationTime, $isStart, $deactivationTime, $deactivated, $cycleDuration);
		}
		$date = new DateTime(date(Billrun_Base::base_dateformat, $this->cycle->start()));
		$date->modify(floor(round(($cycleFraction * $cycleDuration - $this->startOffset) * $this->getCycleLength(), 6)) . ' day');
		return $date->format('U') + ($isStart ? 0 : -1);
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
