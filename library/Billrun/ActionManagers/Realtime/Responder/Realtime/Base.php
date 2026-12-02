<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2016 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * This is a prototype for a Realtime response action.
 *
 */
class Billrun_ActionManagers_Realtime_Responder_Realtime_Base extends Billrun_ActionManagers_Realtime_Responder_Base {
	
	protected $config = array();

	public function __construct(array $options = array()) {
		parent::__construct($options);
		$this->config = $options['config'];
	}
	
	protected function getResponseFields() {
		return (isset($this->config['response']['fields']) ? $this->config['response']['fields'] : Billrun_Factory::config()->getConfigValue('realtimeevent.responseData.basic', array()));
	}

	public function getResponsApiName() {
		return 'realtime';
	}
	
	/**
	 * get service rating array for OpenAPI response
	 *
	 * @return array
	 */
	protected function getServiceRating() {
		$ret = [];
		$unitsField = in_array($this->row['usaget'], ['call', 'incoming_call']) ? 'time' : 'totalVolume';

		foreach ($this->row['service_rating'] ?? [] as $serviceRating) {
			$serviceRatingRes = [
				'resultCode' => $this->getResultCode($serviceRating),
			];

			if (isset($serviceRating['serviceContextId'])) {
				$serviceRatingRes['serviceContextId'] =  $serviceRating['serviceContextId'];
			}

			if (isset($serviceRating['serviceId'])) {
				$serviceRatingRes['serviceId'] =  $serviceRating['serviceId'];
			}

			if (isset($serviceRating['ratingGroup'])) {
				$serviceRatingRes['ratingGroup'] =  intval($serviceRating['ratingGroup']);
			}
			
			if ($serviceRating['reservation_required'] ?? false) {
				$serviceRatingRes['grantedUnit'] = [
					$unitsField => $this->getGrantedUnit($serviceRating),
				];
			}
			
			if ($serviceRating['rebalance_required'] ?? false) {
				$serviceRatingRes['consumedUnit'] = [
					$unitsField => $serviceRating['consumedUnit'][$unitsField] ?? $this->row['usagev'],
				];
			}
			
			$expirationTime = $this->getExpirationTime();
			if ($expirationTime) {
				$serviceRatingRes['expiryTime'] =  $expirationTime;
			}
			
			$ret[] = $serviceRatingRes;
		}

		return $ret;
	}
	
	protected function getExpirationTime() {
		if (isset($this->row['foreign']['rate']['ocsExpiryTime'])) {
			return $this->row['foreign']['rate']['ocsExpiryTime'];
		}
		return $this->config['realtime'][$this->row['usaget']]['expiryTime'] ?? 3600;
	}
	
	/**
	 * method to get the granted unit
	 * in postpaid this the leftover of the group
	 * in prepaid is the predefined volume stored in usagev field
	 * 
	 * @param array $serviceRating service rating container
	 * @return int the granted volume
	 */
	protected function getGrantedUnit($serviceRating = array()) {
		if ($this->requirePostpaidOverGroupBlock()) {
			$ret = $this->getRateGroupLeft();
		} else {
			$ret = $serviceRating['usagev'] ?? $this->getConfigGrantedVol();
		}
		Billrun_Factory::dispatcher()->trigger('afterGetGrantedUnit',[&$ret , &$this->row, $this->config]);
		return $ret;
	}
	
	/**
	 * method to check if we need postpaid block over group
	 * 
	 * @return boolean true if required to block over group on postpaid
	 */
	protected function requirePostpaidOverGroupBlock() {
		return Billrun_Utils_Realtime::getRealtimeConfigValue($this->config, 'postpay_charge') && 
				Billrun_Utils_Realtime::getRealtimeConfigValue($this->config, 'block_over_group');
	}
	
	/**
	 * method to retrieve how much left on postpaid group balance
	 * 
	 * @return int the volume left
	 */
	protected function getRateGroupLeft() {
		$arategroups = $this->row['arategroups'] ?? 0;
		
		if (empty($arategroups)) {
			return 0;
		}
		
		$lastGroup = $arategroups[count($arategroups)-1];
		$left = $lastGroup['left'] ?? 0;
		// require to support minimum
		if ($left <= 0) {
			return 0;
		}

		if (isset($lastGroup['cost'])) { // monetary group - left is money, convert it to volume
			$left = $this->getVolumeByCost($left);
			if ($left <= 0) {
				return 0;
			}
		}

		return $this->getConfigGrantedVol($left);
	}

	/**
	 * method to convert monetary value to volume by the row rate, plan & services
	 *
	 * @param float $cost the monetary value
	 *
	 * @return int the volume the cost can cover
	 */
	protected function getVolumeByCost($cost) {
		if (empty($this->row['arate'])) {
			return 0;
		}
		$rate = Billrun_Rates_Util::getRateByRef($this->row['arate']);
		if (empty($rate) || $rate->isEmpty()) {
			return 0;
		}
		$time = $this->row['urt']->sec ?? time();
		$services = $this->loadRowServices($time);
		$maxUsage = $this->getConfigGrantedVol();
		return Billrun_Rates_Util::getVolumeByRate($rate, $this->row['usaget'], $cost, $this->row['plan'] ?? null, $services, 0, 0, 0, $time, $maxUsage);
	}

	/**
	 * load the row subscriber services objects (used for rate override)
	 *
	 * @param int $time unix timestamp of effective datetime
	 *
	 * @return array of services objects
	 */
	protected function loadRowServices($time) {
		$ret = array();
		foreach ($this->row['services_data'] ?? [] as $service) {
			$serviceSettings = array(
				'name' => $service['name'] ?? $service,
				'time' => $time,
			);
			if (isset($service['from']->sec)) {
				$serviceSettings['service_start_date'] = $service['from']->sec;
			}
			if ($serviceObject = Billrun_Factory::service($serviceSettings)) {
				$ret[] = $serviceObject;
			}
		}
		return $ret;
	}
	
	protected function getConfigGrantedVol($left = null) {
		if (is_null($left)) {
			$left = PHP_INT_MAX;
		}
		$grantConfig = $this->config['realtime'][$this->row['usaget']]['default_values'] ?? 0;
		return min($left, $grantConfig[$this->row['record_type']] ?? ($grantConfig['default']));
	}

	/**
	 * get result code used by OpenAPI
	 * 
	 * @return string
	 */
	protected function getResultCode($serviceRating) {
		if (empty($serviceRating['reservation_required']) && !$this->requirePostpaidOverGroupBlock()) {
			return 'SUCCESS';
		}
		
		$returnCode = $serviceRating['return_code'];
		$returnCodes = Billrun_Factory::config()->getConfigValue('realtime.granted_code', []);

		if ($returnCode == $returnCodes['ok'] && $this->requirePostpaidOverGroupBlock() && $this->getRateGroupLeft() == 0) {
			$returnCode = $returnCodes['no_available_balances'];
		}
		
		switch ($returnCode) {
			case $returnCodes['no_available_balances']:
				return 'QUOTA_LIMIT_REACHED';
			case $returnCodes['failed_calculator']['rate']:
				if (!empty($serviceRating['blocked_rate'])) {
					return 'END_USER_SERVICE_REJECTED';
				}
				return 'END_USER_SERVICE_DENIED';
			case $returnCodes['failed_calculator']['customer']:
				return 'USER_UNKNOWN';
			case $returnCodes['failed_calculator']['pricing']:
				return 'RATING_FAILED';
			case $returnCodes['ok']:
				return 'SUCCESS';
			default:
				return 'QUOTA_MANAGEMENT_NOT_APPLICABLE';
		}
	}

	/**
	 * get the announcement to play to the subscriber when the request failed
	 * the announcement number is configured per language and result code, for example:
	 * realtime.announcement.languages.heb.RATING_FAILED=7104
	 * used as response field classMethod: {"classMethod": "getAnnouncement"}
	 *
	 * @return array|null the announcement, null to omit the field from the response
	 */
	protected function getAnnouncement() {
		$resultCode = $this->getAnnouncementResultCode();
		if (is_null($resultCode)) {
			return null;
		}

		$config = Billrun_Factory::config()->getConfigValue('realtime.announcement', []);
		$languages = $config['languages'] ?? [];
		$defaultLanguage = $config['default_language'] ?? '';
		$languageField = $config['subscriber_language_field'] ?? 'language';
		$language = $this->row['foreign']['subscriber'][$languageField] ?? $defaultLanguage;
		$codes = $languages[$language] ?? $languages[$defaultLanguage] ?? [];
		if (!isset($codes[$resultCode])) {
			return null;
		}

		return [
			'announcement_number' => intval($codes[$resultCode]),
		];
	}

	/**
	 * get the result code the announcement is chosen by, based on the line's return code
	 *
	 * @return string|null the result code, null if no announcement is required
	 */
	protected function getAnnouncementResultCode() {
		$returnCodes = Billrun_Factory::config()->getConfigValue('realtime.granted_code', []);
		switch ($this->row['granted_return_code'] ?? null) {
			case $returnCodes['no_available_balances']:
				return 'CREDIT_LIMIT_REACHED';
			case $returnCodes['failed_calculator']['customer']:
				return 'USER_UNKNOWN';
			case $returnCodes['failed_calculator']['rate']:
			case $returnCodes['failed_calculator']['pricing']:
			case $returnCodes['failed_calculator']['tax']:
				return 'RATING_FAILED';
			default:
				return null;
		}
	}

	/**
	 * see Billrun_ActionManagers_Realtime_Responder_Base::getResponseData
	 * the block over group return code is set before the response fields are read from the line
	 */
	protected function getResponseData() {
		$this->setBlockOverGroupReturnCode();
		return parent::getResponseData();
	}

	/**
	 * on postpay charge with block over group, a successful line that has nothing to grant
	 * is returned with the no available balances code
	 */
	protected function setBlockOverGroupReturnCode() {
		$returnCode = $this->row['granted_return_code'] ?? null;
		$okCode = Billrun_Factory::config()->getConfigValue('realtime.granted_code.ok', 1);
		if ($returnCode == $okCode && $this->requirePostpaidOverGroupBlock() && $this->getRateGroupLeft() == 0) {
			$this->row['granted_return_code'] = Billrun_Factory::config()->getConfigValue('realtime.granted_code.no_available_balances', -1);
		}
	}

}
