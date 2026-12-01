<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2016 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * BillRun Payment class
 *
 * @package  Billrun
 * @since    5.0
 */
abstract class Billrun_Bill_Payment extends Billrun_Bill {
	
	use Billrun_Traits_ForeignFields;

	/**
	 *
	 * @var string
	 */
	protected $type = 'rec';

	/**
	 * Payment method
	 * @var string
	 */
	protected $method;

	/**
	 * Payment direction (fc - from customer, tc - to customer)
	 * @var string
	 */
	protected $dir = 'fc';

	/**
	 * Optional fields to be saved to the payment. For some payment methods they are mandatory.
	 * @var array
	 */
	protected $optionalFields = array('payer_name', 'aaddress', 'azip', 'acity', 'IBAN', 'bank_name', 'BIC', 'cancel', 'RUM', 'correction', 'rejection', 'rejected', 'original_txid', 'rejection_code', 'source', 'pays', 'country', 'paid_by', 'vendor_response', 'payment_method', 'legacy_migration');
	protected $known_sources;
	public $forced_uf;
	protected static $aids;
        
        const txIdLength = 13;

	/**
	 * 
	 * @param type $options
	 */
	public function __construct($options) {
		$this->billsColl = Billrun_Factory::db()->billsCollection();
		$direction = 'fc';
		if (isset($options['_id'])) {
			$this->data = new Mongodloid_Entity($options, $this->billsColl);
		} elseif (isset($options['aid'], $options['amount'])) {
			if (!is_numeric($options['amount']) || $options['amount'] < 0 || ($options['amount'] == 0 && !isset($options['deposit'])) || !is_numeric($options['aid'])) {
				throw new Exception('Billrun_Bill_Payment: Wrong input. Was: Customer: ' . $options['aid'] . ', amount: ' . $options['amount'] . '.');
			}
			$this->data = new Mongodloid_Entity($this->billsColl);
			if (isset($options['dir'])) {
				$direction = $options['dir'];
			}
			$this->setDir($direction);
			$this->data['method'] = $this->method;
			$this->data['aid'] = intval($options['aid']);
			$this->data['type'] = $this->type;
			$this->data['amount'] = round(floatval($options['amount']), 2);
			if (isset($options['is_denial'])) {
                            $this->data['is_denial'] = $options['is_denial'];
                        }
			if (isset($options['due'])) {
				$this->data['due'] = round($options['due'], 2);
			} else {
				$this->data['due'] = $this->getDir() == 'fc' ? -$this->data['amount'] : $this->data['amount'];
			}
			if (isset($options['gateway_details'])) {
				$this->data['gateway_details'] = $options['gateway_details'];
			}
			if (isset($options['transaction_status'])) {
				$this->data['transaction_status'] = $options['transaction_status'];
			}
			if (isset($options['due_date'])) {
				$this->data['due_date'] = $options['due_date'];
			} else {
				$this->data['due_date'] = new Mongodloid_Date();
			}
			if (isset($options['charge'])) {
				$this->data['charge'] = $options['charge'];
			} 
			if (isset($options['installments'])) {
				$this->data['installments'] = $options['installments'];
			}
			if (isset($options['charge'])) {
				$this->data['charge'] = $options['charge'];
			}

			if (isset($options['denial'])) {
				$this->data['denial'] = $options['denial'];
				if ($this->data['due'] >= 0) {
					$this->data['left_to_pay'] = 0; 
				} else {
					$this->data['left'] = 0;
				}
			}
			if (isset($options['log_stamp'])) {
				$this->data['log_stamp'] = $options['log_stamp'];
			}
			if (isset($options['batch_id'])) {
				$this->data['batch_id'] = $options['batch_id'];
			}
			if (isset($options['process_time'])) {
				$this->data['process_time'] = $options['process_time'];
			}
			if (isset($options['file'])) {
				$this->data['file'] = $options['file'];
			}
			if (isset($options['pg_request'])) {
				$this->data['pg_request'] = $options['pg_request'];
			}
			if (isset($options['deposit']) && $options['deposit'] == true) {
				$this->data['deposit'] = $options['deposit'];
				if ($direction != 'fc') {
					throw new Exception('Deposit can only be received from customer');
				}
				$this->data['deposit_amount'] = $this->data['amount'];
				$this->data['amount'] = 0;
				$this->data['due'] = 0;
			}	
			if ($this->isDeposit()) {
				$this->data['left'] = 0;
			}
			if (isset($options['note'])) {
				$this->data['note'] = $options['note'];
			}
			if (isset($options['bills_merged'])) {
				$this->data['bills_merged'] = $options['bills_merged'];
			}

			if (isset($options['force_urt'])) {
				$this->data['urt'] = $options['force_urt'];
			} else {
			$this->data['urt'] = isset($options['urt']) ? new Mongodloid_Date(strtotime($options['urt'])) : new Mongodloid_Date();
			}
			foreach ($this->optionalFields as $optionalField) {
				if (isset($options[$optionalField])) {
					$this->data[$optionalField] = $options[$optionalField];
				}
			}
		    if (isset($options['uf']) && is_array($options['uf'])) {
				$data = array_merge($this->getRawData(), ['uf' => $options['uf']]);
				$this->data->setRawData($data);
                               }
			$this->known_sources = Billrun_Factory::config()->getConfigValue('payments.offline.sources') !== null ? array_merge(Billrun_Factory::config()->getConfigValue('payments.offline.sources'), array('POS', 'web')) : array('POS', 'web');
			$this->forced_uf = !empty($options['forced_uf']) ? $options['forced_uf'] : [];
			if (isset($options['source'])) {
				if (!in_array($options['source'], $this->known_sources)) {
					throw new Exception("Undefined payment source: " . $options['source'] . ", for account id: " . $this->data['aid'] . ", amount: " . $this->data['amount'] . ". This payment wasn't saved.");
				}
				$this->data['source'] = $options['source'];
			}
		} else {
			throw new Exception('Billrun_Bill_Payment: Insufficient options supplied.');
		}
		parent::__construct($options);
	}
	
	public static function getInstance($method, $params = []) {
		$paymentClass = self::getClassByPaymentMethod($method);
		if (!class_exists($paymentClass)) {
			return false;
		}
		
		return new $paymentClass($params);
	}
	
	public static function validatePaymentMethod($method, $params = []) {
		$paymentClass = self::getClassByPaymentMethod($method);
		return class_exists($paymentClass);
	}

	/**
	 * Save the payment to bills collection
	 * @param type $param
	 * @return type
	 */
	public function save() {
//		$this->coverInvoices();
		if (!isset($this->data['txid'])) {
			$this->setTxid();
		}
		Billrun_Factory::dispatcher()->trigger('beforeSavingPayment', array(&$this->data));
		return parent::save();
	}

	protected function setTxid($txid = NULL) {
		if ($txid) {
			$this->data['txid'] = $txid;
		} else {
			$this->data['_id'] = new Mongodloid_Id();
			$this->data['txid'] = isset($this->data['gateway_details']['txid']) ? $this->data['gateway_details']['txid'] : self::createTxid();
		}
	}

	/**
	 * Insert new payments to bills collection
	 * @param array $payments
	 */
	public static function savePayments($payments) {
		if ($payments) {
			foreach ($payments as $payment) {
				if (!$payment->getId()) {
					$payment->setTxid();
				}
				$rawPayments[] = $payment->zeroVoidedBalance()->getRawData();
			}
			$options = array(
				'w' => 1,
				'ordered' => FALSE,
			);
			return Billrun_Factory::db()->billsCollection()->batchInsert($rawPayments, $options);
		}
		return NULL;
	}

	/**
	 * Function to get bill instance, using it's id
	 * @param string $id
	 * @param string read_preference - caller can choose the read preference that is used to pull the data of the returned bill 
	 * @return Billrun_Bill_Payment
	 */
	public static function getInstanceByid($id, $read_preference = null) {
		Billrun_Factory::log("Getting bill data by txid: " .$id, Zend_Log::DEBUG);
                $id = self::padTxId($id);
		$data = Billrun_Factory::db()->billsCollection()->query('txid', $id)->cursor()->setReadPreference($read_preference)->current();
		if ($data->isEmpty()) {
			return NULL;
		}
		return self::getInstanceByData($data);
	}

	/**
	 * 
	 * @param Mongodloid_Entity|array $data
	 * @return Billrun_Bill_Payment
	 */
	public static function getInstanceByData($data) {
		$className = self::getClassByPaymentMethod($data['method']);
		$rawData = is_array($data) ? $data : $data->getRawData();
		$instance = new $className($rawData);
		$instance->setRawData($rawData);
		return $instance;
	}

	/**
	 * 
	 * @return Billrun_Bill_Payment
	 */
	public function getCancellationPayment() {
		$className = Billrun_Bill_Payment::getClassByPaymentMethod($this->getBillMethod());
                $this->unsetAllPendingLinkedBills();
                $rawData = $this->getRawData();
		unset($rawData['_id'], $rawData['log_stamp'], $rawData['batch_id']);
		$rawData['due'] = $rawData['due'] * -1;
		$rawData['cancel'] = $this->getId();
		$rawData['urt'] = date('c');
		$cancellation = new $className($rawData);
		// the constructor recomputes left / left_to_pay (updateLeft / updateLeftToPay),
		// so the zeroing must run on the constructed object - zeroing $rawData
		// would just be overwritten.
		return $cancellation->zeroVoidedBalance();
	}

	public static function getClassByPaymentMethod($paymentMethod) {
		return 'Billrun_Bill_Payment_' . str_replace(' ', '', ucwords(str_replace('_', ' ', $paymentMethod)));
	}

	/**
	 * 
	 * @param array $rejection
	 * @return Billrun_Bill_Payment
	 */
	public function getRejectionPayment($response) {
		$className = Billrun_Bill_Payment::getClassByPaymentMethod($this->getBillMethod());
		$this->unsetAllPendingLinkedBills();
                $rawData = $this->getRawData();
		unset($rawData['_id']);
		$rawData['original_txid'] = $this->getId();
		$rawData['due'] = $rawData['due'] * -1;
		$rawData['rejection'] = TRUE;
		$rawData['rejection_code'] = $response['status'];
		$rawData['urt'] = date('c');
		if (isset($response['additional_params'])) {
			$paymentMethodParams = $response['additional_params']['payment_method'] ?? array();
			if(!empty($paymentMethodParams)){
				$rawData['payment_method'] = $paymentMethodParams;
				unset($response['additional_params']['payment_method']);
			}
			$rawData['vendor_response'] = array_merge($response['additional_params'], $rawData['vendor_response'] ?? []);		}
        if (isset($response['urt'])) {
			$rawData['force_urt'] = $response['urt'];
		}
		$rejection = new $className($rawData);
		// the constructor recomputes left / left_to_pay (updateLeft / updateLeftToPay),
		// so the zeroing must run on the constructed object - zeroing $rawData
		// would just be overwritten.
		return $rejection->zeroVoidedBalance();
	}
        
	public function getId() {
		if (isset($this->data['txid'])) {
			return $this->data['txid'];
		}
		return NULL;
	}

	public function getRejectionCode() {
		if ($this->isRejection() && isset($this->data['rejection_code'])) {
			return $this->data['rejection_code'];
		}
		return NULL;
	}

	public function getCancellationId() {
		if (isset($this->data['cancel'])) {
			return $this->data['cancel'];
		}
		return NULL;
	}

	public function getDir() {
		return $this->data['dir'];
	}

	/**
	 * Set the direction of the payment (fc / tc)
	 * @param string $dir
	 */
	protected function setDir($direction = 'fc') {
		if (in_array($direction, array('fc', 'tc'))) {
			$this->data['dir'] = $direction;
		} else {
			throw new Exception('direction could be either \'fc\' or \'tc\'');
		}
	}

	/**
	 * Get non-rejected payments
	 * @param type $aid
	 * @param type $dir
	 * @param type $methods
	 * @param type $paymentDate
	 * @param type $amount
	 * @return type
	 */
	public static function getPayments($aid = null, $dir = array('fc'), $methods = array(), $to = null, $from = null, $amount = null, $includeRejected = false, $includeCancelled = false, $includeDenied = false) {
		if (!$includeRejected) {
			$query['rejected'] = array(// rejected payments
				'$ne' => TRUE,
			);
			$query['rejection'] = array(// rejecting payments
				'$ne' => TRUE,
			);
		}
		if (!$includeCancelled) {
			$query['cancelled'] = array(// cancelled payments
				'$ne' => TRUE,
			);
			$query['cancel'] = array(// cancelling payments
				'$exists' => FALSE,
			);
		}
		if (!$includeDenied) {
			$query['denied_by'] = array(// denied payments
				'$exists' => FALSE,
			);
			$query['is_denial'] = array(// denialing payments
				'$ne' => TRUE,
			);
		}
		if (!is_null($aid)) {
			$query['aid'] = $aid;
		}
		if ($dir) {
			$query['dir'] = array(
				'$in' => $dir
			);
		}

		if ($methods) {
			$query['method'] = array(
				'$in' => $methods,
			);
		}
		if ($to && $from) {
			$query['urt'] = array(
				'$gte' => new Mongodloid_Date(strtotime($from . ' 00:00:00')),
				'$lte' => new Mongodloid_Date(strtotime($to . ' 23:59:59')),
			);
		}
		if (!is_null($amount)) {
			$query['amount'] = $amount;
		}
		return static::queryPayments($query);
	}

	/**
	 * Run a query  on thepayments in the  bills  collection.
	 * @param array $query
	 * @return type
	 */
	public static function queryPayments($query = array(), $sort = array('urt' => -1)) {
		$billsColl = Billrun_Factory::db()->billsCollection();
		$query['type'] = 'rec';
		return iterator_to_array($billsColl->query($query)->cursor()->setRawReturn(true)->sort($sort), FALSE);
	}

	public static function getRejections() {
		$rejection_codesColl = Billrun_Factory::db()->rejection_codesCollection();
		$rejections = iterator_to_array($rejection_codesColl->find(array()), FALSE);
		return array_combine(array_map(function ($rejection) {
				return $rejection['code'];
			}, $rejections), $rejections);
	}

	/**
	 * Mark a payment as rejected to avoid rejecting it again
	 * @return boolean
	 * @todo Make rejections using transactions. This approach is not fail-safe.
	 */
	public function markRejected() {
		$this->data['rejected'] = true;
		$this->data['waiting_for_confirmation'] = false;
		$this->zeroVoidedBalance();
		$this->detachPaidBills(false, false);
		$this->detachPayingBills();
                $this->unsetAllPendingLinkedBills();
		$this->save();
		Billrun_Bill::payUnpaidBillsByOverPayingBills($this->getAid());
	}

	/**
	 * Find whether a payment has been rejected or not
	 * @return boolean
	 */
	public function isRejected() {
		return isset($this->data['rejected']) && $this->data['rejected'];
	}

	/**
	 * Find whether a payment is a rejection of an existing payment
	 * @return boolean
	 */
	public function isRejection() {
		return isset($this->data['rejection']) && $this->data['rejection'];
	}

	/**
	 * 
	 * @param type $query
	 * @return boolean
	 */
	public static function removePayments($query = array()) {
		if ($query) {
			$payments = static::queryPayments($query);
			if ($payments) {
				$res = Billrun_Factory::db()->billsCollection()->remove(array_merge($query, array('type' => 'rec')));
				if (isset($res['ok'], $res['n']) && $res['n']) {
					foreach ($payments as $payment) {
						$paymentObj = static::getInstanceByData($payment);
						$paymentObj->detachPaidBills();
					}
				} else {
					return FALSE;
				}
			}
		}
		return TRUE;
	}

	public function markCancelled() {
		$this->data['cancelled'] = true;
		$this->zeroVoidedBalance();
                $this->unsetAllPendingLinkedBills();
                $this->setPending(false);
                $this->setConfirmationStatus(false);
		return $this;
	}

	/**
	 * Cancel the payment: mark it as cancelled, detach it from its linked bills,
	 * save it, and save its cancellation (negative) payment.
	 * The cancellation payment must be created before the bills are detached, and is
	 * saved after the payment itself - a crash in between leaves a cancelled payment
	 * with no cancellation (detectable and repairable), never a cancellation whose
	 * payment is not marked cancelled (a re-run would then cancel it a second time).
	 * @return Billrun_Bill_Payment the saved cancellation payment
	 * @throws Exception when saving the cancellation payment fails
	 */
	public function cancel() {
		$cancellationPayment = $this->getCancellationPayment();
		$this->markCancelled();
		$this->detachPaidBills();
		$this->detachPayingBills();
		$this->save();
		$ret = static::savePayments([$cancellationPayment]);
		if (!isset($ret['ok']) || !$ret['ok']) {
			throw new Exception("An error occurred while saving the cancellation payment of {$this->getId()}");
		}
		return $cancellationPayment;
	}

	/**
	 * Approve a payment waiting for confirmation, the same way an approval response file does:
	 * confirm it, mark the bills it pays as paid, and trigger the charge / refund success events.
	 */
	public function approve() {
		Billrun_Factory::log('Approving pending transaction ' . $this->getId(), Zend_Log::DEBUG);
		$this->setPending(false);
		$this->updateConfirmation();
		$this->markApproved('Completed', 'RP_PRIMARY');
		$billData = $this->getRawData();
		if (isset($billData['left_to_pay']) && $billData['due'] > (0 + Billrun_Bill::precision)) {
			Billrun_Factory::dispatcher()->trigger('afterRefundSuccess', array($billData));
		}
		if (isset($billData['left']) && $billData['due'] < (0 - Billrun_Bill::precision)) {
			Billrun_Factory::dispatcher()->trigger('afterChargeSuccess', array($billData));
		}
	}

	/**
	 * Reject a payment waiting for confirmation, the same way a rejection response file does:
	 * save its rejection (negative) payment, mark it rejected and detach it from its linked bills.
	 * @param string $rejectionCode the rejection code saved on the rejection payment
	 * @return Billrun_Bill_Payment the saved rejection payment
	 */
	public function reject($rejectionCode = 'manual_rejection') {
		Billrun_Factory::log('Rejecting pending transaction ' . $this->getId(), Zend_Log::DEBUG);
		$this->setPending(false);
		$rejection = $this->getRejectionPayment(['status' => $rejectionCode]);
		$rejection->setConfirmationStatus(false);
		$rejection->save();
		$this->markRejected();
		$this->updatePastRejectionsOnProcessingFiles();
		Billrun_Factory::dispatcher()->trigger('afterRejection', array($this->getRawData()));
		return $rejection;
	}

	public function getCountry() {
		return isset($this->data['country']) ? $this->data['country'] : '';
	}

	/**
	 * Find whether a payment has been cancelled or not
	 * @return boolean
	 */
	public function isCancelled() {
		return isset($this->data['cancelled']) && $this->data['cancelled'];
	}

	/**
	 * Find whether a payment is a cancellation of an existing payment
	 * @return boolean
	 */
	public function isCancellation() {
		return isset($this->data['cancel']);
	}
	
	/**
	 * Find whether a payment has been denied or not
	 * @return boolean
	 */
	public function isDeniedPayment() {
		return isset($this->data['denied_by']);
	}

	/**
	 * Find whether a payment is a denial of an existing payment
	 * @return boolean
	 */
	public function isDenial() {
		return isset($this->data['is_denial']) && $this->data['is_denial'];
	}
	
	/**
	 * Update payment status
	 * @since 5.0
	 */
	public function updateConfirmation() {
		$this->data['waiting_for_confirmation'] = false;
		$this->data['confirmation_time'] = new Mongodloid_Date();
                $this->unsetAllPendingLinkedBills();
								$this->data['paid'] = $this->isPaid();
		$this->setUrt();
		$this->save();
		Billrun_Factory::dispatcher()->trigger('afterUpdateConfirmation', array($this->data));
	}

	/**
	 * Checks the status of the payment.
	 * 
	 * @return boolean - true if the payment is still not got through.
	 */
	public function isWaiting() {
		if (isset($this->data['waiting_for_confirmation'])) {
			$status = $this->data['waiting_for_confirmation'];
		}
		return !empty($status);
	}

	/**
	 * Sets to true if the payment not yet approved.
	 * 
	 */
	public function setConfirmationStatus($status) {
		$this->data['waiting_for_confirmation'] = $status;
	}

	/**
	 * Saves the response from the gateway about the status of the payment.
	 * 
	 */
	public function setPaymentStatus($response, $gatewayName) {
		$vendorResponse = array('name' => $gatewayName, 'status' => $response['status']);
		$this->data['last_checked_pending'] = new Mongodloid_Date();
		$paymentMethodParams = $response['additional_params']['payment_method'] ?? array();
		if(!empty($paymentMethodParams)){
			$this->data['payment_method'] = $paymentMethodParams;
			unset($response['additional_params']['payment_method']);
		}
		$extraParams = isset($response['additional_params']) ? $response['additional_params'] : array();
		$vendorResponse = array_merge($vendorResponse, $extraParams);
		$this->data['vendor_response'] = $vendorResponse;
		$this->save();
	}

	/**
	 * Saves the current time that represents the check to see if the a payment is pending.
	 * 
	 */
	public function updateLastPendingCheck() {
		$this->data['last_checked_pending'] = new Mongodloid_Date();
		$this->save();
	}
	
		/**
	 * Load payments with status pending and that their status had not been checked for some time. 
	 * 
	 */
	public static function loadPending() {
		$lastTimeChecked = Billrun_Factory::config()->getConfigValue('PaymentGateways.orphan_check_time');
		$paymentsOrphan = new Mongodloid_Date(strtotime('-' . $lastTimeChecked, time()));
		$query = array(
			'waiting_for_confirmation' => true,
			'last_checked_pending' => array('$lte' => $paymentsOrphan)
		);
		if (!empty(self::$aids)) {
			$query['aid'] = array('$in' => self::$aids);
		}	
		$payments = Billrun_Bill_Payment::queryPayments($query);
		$res = array();
		foreach ($payments as $payment) {
			$res[] = Billrun_Bill_Payment::getInstanceByData($payment);
		}
		
		return $res;
	}
	
	/**
	 * Responsible for paying payments and classifying payments responses: completed, pending or rejected.
	 * 
	 * @param array $chargeOptions - Options regarding charge operation.
	 *
	 */
	public static function makePayment($chargeOptions) {
		Billrun_Factory::log("Running make payment function", Zend_Log::DEBUG);
		$paymentResponses = [
			'completed' => 1,
			'responses' => [],
		];
		Billrun_Factory::log("Checking if any aids were sent to the function", Zend_Log::DEBUG);
		if (!empty($chargeOptions['aids'])) {
			self::$aids = Billrun_Util::verify_array($chargeOptions['aids'], 'int');
			Billrun_Factory::log("Found " . count(self::$aids) . " aids in the charge options. Verifying aids array", Zend_Log::DEBUG);

		}
		Billrun_Factory::log("Processing size and page options", Zend_Log::DEBUG);
		$size = !empty($chargeOptions['size']) ? (int) $chargeOptions['size'] : 100;
		$page = !empty($chargeOptions['page']) ? (int) $chargeOptions['page'] : 0;
		Billrun_Factory::log("Building filter query using page " . $page . " and size " . $size, Zend_Log::DEBUG);
		$filtersQuery = self::buildFilterQuery($chargeOptions);
		Billrun_Factory::log("Done building filter query. Processing pay mode option", Zend_Log::DEBUG);
		$payMode = isset($chargeOptions['pay_mode']) ? $chargeOptions['pay_mode'] : 'one_payment';
		Billrun_Factory::log("Processed pay mode is " . $payMode . ". Checking gad limit configuration", Zend_Log::DEBUG);
		$gad_batch_limit = Billrun_Factory::config()->getConfigValue('subscribers.account.gad_limit', false, "int");
		if ($gad_batch_limit) {
			Billrun_Factory::log("Found gad batch limit of size " . $gad_batch_limit, Zend_Log::DEBUG);
		} else {
			Billrun_Factory::log("Couldn't find gad batch limit", Zend_Log::DEBUG);
		}
		Billrun_Factory::log("Page " . $page . ", size " . $size . ", pay mode " . $payMode, Zend_Log::DEBUG);
		$paymentData = Billrun_Util::getIn($chargeOptions, 'payment_data', []);
		$bills = [];
		if (!empty($chargeOptions['bills'])) {
			Billrun_Factory::log("Pulling aids data from " . count($chargeOptions['bills']) . " bills that were sent in the charge options", Zend_Log::DEBUG);
			$bills = $chargeOptions['bills'];
			Billrun_Factory::log("Pulled " . count($bills) . " bills that were sent", Zend_Log::DEBUG);
			$customersAids = array_column($chargeOptions['bills'], 'aid');
			Billrun_Factory::log("Pulled " . count($customersAids) . " accounts from the bills that were sent", Zend_Log::DEBUG);
		} else {
			Billrun_Factory::log("No bills were sent in the charge options. Building pagination query", Zend_Log::DEBUG);
			$paginationQuery = self::getPaginationQuery($filtersQuery, $page, $size);
			Billrun_Factory::log("Built pagination query, pulling bills from bills collection", Zend_Log::DEBUG);
			$bills = iterator_to_array(Billrun_Factory::db()->billsCollection()->aggregateWithOptions($paginationQuery, array('allowDiskUse' => true)));
			Billrun_Factory::log("Pulled " . count($bills) . " bills from bills collection", Zend_Log::DEBUG);
			$customersAids = array();
			Billrun_Factory::log("Pulling aids data from " . count($bills) . " bills that were pulled from bills collection", Zend_Log::DEBUG);
			foreach ($bills as $paginationResult) {
				$customersAids[] = $paginationResult->getRawData()['_id'];
			}
		}
		Billrun_Factory::log("Making sure aids array is unique", Zend_Log::DEBUG);
		$customersAids = array_unique($customersAids);
		Billrun_Factory::log("Setting gad batch limit to be the configured one/the number of aids processed - in case no limit was configured", Zend_Log::DEBUG);
		if (empty($gad_batch_limit)) {
			Billrun_Factory::log("No gad batch limit was configured. The number of unique aids," . count($customersAids) . ", will be the limit. Splitting the aids array to chunks that size", Zend_Log::DEBUG);
			$gad_batch_limit = count($customersAids);
		} else {
			Billrun_Factory::log("Gad configured batch limit is " . $gad_batch_limit . ". Splitting the aids array to chunks that size" , Zend_Log::DEBUG);
		}
		$aids_batches = array_chunk($customersAids, $gad_batch_limit);
		Billrun_Factory::log("Got " . count($aids_batches) . " aids chunks" , Zend_Log::DEBUG);
		
		$involvedAccounts = array();
		$options = array('collect' => true, 'payment_gateway' => TRUE, 'payment_data' => $paymentData);
		$options['pretend_bills'] = !empty($chargeOptions['bills']);

		$payment_manager = Billrun_PaymentManager::getInstance();
		for ($i = 0; $i < count($aids_batches); $i++) {
			$accounts_in_array = [];
			Billrun_Factory::log("Processing aids batch number " . ($i + 1) . " out of " . count($aids_batches) . ", with " . count($aids_batches[$i]) . " aids" , Zend_Log::DEBUG);
			$accounts_in_array = self::getAccountsToCharge($aids_batches[$i]);
			Billrun_Factory::log("Processing " . count($accounts_in_array) . " accounts bills" , Zend_Log::DEBUG);
			foreach ($aids_batches[$i] as $customerAid) {
				Billrun_Factory::log("Checking if bills links should be switched for account " . $customerAid, Zend_Log::DEBUG);
				$switch_links = Billrun_Bill::shouldSwitchBillsLinks($customerAid);
				Billrun_Factory::log("Switch links value is " . ($switch_links ? "true" : "false") . " for account " . $customerAid . ". Trying to lock charge action for account " . $customerAid, Zend_Log::DEBUG);
				if (!$payment_manager->lockPaymentAction(['action' => 'charge_account', 'aid' => $customerAid])) {
					Billrun_Factory::log("Failed locking charge_account action for account " . $customerAid . ". Continue to the next account", Zend_Log::ALERT);
					continue;
				}
				$accountIdQuery = self::buildFilterQuery(array('aids' => array($customerAid)));
				$filtersQuery['$and'] = array($accountIdQuery);
				Billrun_Factory::log("Preparing bills details to pay" , Zend_Log::DEBUG);
				if (!empty($chargeOptions['bills'])) {
					$billsDetails = array_filter($chargeOptions['bills'], function ($bill) use ($customerAid) {
						return $bill['aid'] == $customerAid;
					});
				} else {
					$billsDetails = iterator_to_array(Billrun_Bill::getBillsAggregateValues($filtersQuery, $payMode));
				}
				Billrun_Factory::log("Processing and trying to pay " . count($billsDetails) . " bills" , Zend_Log::DEBUG);
				foreach ($billsDetails as $billDetails) {
					Billrun_Factory::log("Processing bills for account " . $billDetails['aid'], Zend_Log::DEBUG);
					$paymentParams = array();
					$subscriber = $accounts_in_array[$billDetails['aid']];
					// BRCD-785: when this account does not pay itself (is_payer=false), charge using the
					// nearest payer ancestor's payment gateway. Resolved from current flags at execution time;
					// the bill/payment still references the account's own aid (A/R stays put).
					$defaultGatewayDetails = self::resolvePayerGatewayDetails($subscriber);
					$gatewayDetails = Billrun_Util::getIn($paymentData, $billDetails['aid'], $defaultGatewayDetails);
					if (!Billrun_PaymentGateway::isValidGatewayStructure($gatewayDetails)) {
						Billrun_Factory::log("Non valid payment gateway for aid = " . $billDetails['aid'], Zend_Log::ALERT);
						continue;
					}
					Billrun_Factory::log("Payment gateway is valid for account " . $billDetails['aid'] . ". Checking left to pay and left values", Zend_Log::DEBUG);
					if (!Billrun_Util::isEqual($billDetails['left_to_pay'], 0, Billrun_Bill::precision) && !Billrun_Util::isEqual($billDetails['left'], 0, Billrun_Bill::precision)) {
						Billrun_Factory::log("Wrong payment! left and left_to_pay fields are both set, Account id: " . $billDetails['aid'], Zend_Log::ALERT);
						continue;
					}
					Billrun_Factory::log("Left to pay & left values are relevant for account " . $billDetails['aid'], Zend_Log::DEBUG);
					if (Billrun_Util::isEqual($billDetails['left_to_pay'], 0, Billrun_Bill::precision) && Billrun_Util::isEqual($billDetails['left'], 0, Billrun_Bill::precision)) {
						Billrun_Factory::log("Can't pay! left and left_to_pay fields are missing, Account id: " . $billDetails['aid'], Zend_Log::ALERT);
						continue;
					} else if (!empty($billDetails['left_to_pay'])) {
						Billrun_Factory::log("left_to_pay value isn't empty. Setting payment params", Zend_Log::DEBUG);
						$paymentParams['amount'] = $gatewayDetails['amount'] = $billDetails['left_to_pay'];
						if ($payMode == 'multiple_payments') {
							if (!isset($paymentParams['pays'])) {
								$paymentParams['pays'] = [];
							}
							Billrun_Factory::log("Adding related bill according to the 'pays' field value, which includes " . count($paymentParams['pays']) . " bills", Zend_Log::DEBUG);
							Billrun_Bill::addRelatedBill($paymentParams['pays'], $billDetails['type'], $billDetails['unique_id'], $paymentParams['amount'], $billDetails['invoices'][0]); //assume that could be only one invoice 
						}
						$paymentParams['dir'] = 'fc';
					} else if (!empty($billDetails['left'])) {
						Billrun_Factory::log("left value isn't empty. Setting payment params", Zend_Log::DEBUG);
						$paymentParams['amount'] = $billDetails['left'];
						$gatewayDetails['amount'] = -$billDetails['left'];
						if ($payMode == 'multiple_payments') {
							if (!isset($paymentParams['paid_by'])) {
								$paymentParams['paid_by'] = [];
							}
							Billrun_Factory::log("Adding related bill according to the 'paid_by' field value, which includes " . count($paymentParams['paid_by']) . " bills", Zend_Log::DEBUG);
							Billrun_Bill::addRelatedBill($paymentParams['paid_by'], $billDetails['type'], $billDetails['unique_id'], $paymentParams['amount'], $billDetails['invoices'][0]); //assume that could be only one invoice 
						}
						$paymentParams['dir'] = 'tc';
					}
					Billrun_Factory::log("Payment direction is " . $paymentParams['dir'], Zend_Log::DEBUG);
					if ($payMode == 'one_payment' && !empty($billDetails['invoices']) && is_array($billDetails['invoices'])) {
						Billrun_Factory::log("Pay mode is 'one payment', and invoices array was specified. Processing invoices array with " . count($billDetails['invoices']) . " invoices", Zend_Log::DEBUG);
						foreach ($billDetails['invoices'] as $invoice) {
							$id = isset($invoice['invoice_id']) ? $invoice['invoice_id'] : $invoice['txid'];
							$amount = isset($invoice['left']) ? $invoice['left'] : $invoice['left_to_pay'];
							if (Billrun_Util::isEqual($amount, 0, Billrun_Bill::precision)) {
								continue;
							}
							$payDir = isset($invoice['left']) ? 'paid_by' : 'pays';
							if (!isset($paymentParams[$payDir])) {
								$paymentParams[$payDir] = [];
							}
							Billrun_Factory::log("Adding related invoice bill, according to the payment direction", Zend_Log::DEBUG);
							Billrun_Bill::addRelatedBill($paymentParams[$payDir], $invoice['type'], $id, $amount, $invoice);
						}
					}
					if (Billrun_Util::isEqual($paymentParams['amount'], 0, Billrun_Bill::precision)) {
						continue;
					}
					Billrun_Factory::log("Building payment & gateway params before charging account " . $billDetails['aid'], Zend_Log::DEBUG);
					$involvedAccounts[] = $paymentParams['aid'] = $billDetails['aid'];
					$paymentParams['billrun_key'] = $billDetails['billrun_key'];
					$gatewayDetails['currency'] = !empty($billDetails['currency']) ? $billDetails['currency'] : Billrun_Factory::config()->getConfigValue('pricing.currency');
					$gatewayName = $gatewayDetails['name'];
					$gatewayInstanceName = $gatewayDetails['instance_name'] ?? $gatewayDetails['name']; // temp fix for BRCD-4010
					if (!empty($chargeOptions['uf'])) {
						$paymentParams['uf'] = $chargeOptions['uf'];
					}
					$paymentParams['gateway_details'] = $gatewayDetails;
					if ($gatewayDetails['amount'] > 0) {
						Billrun_Factory::log("Charging account " . $billDetails['aid'] . ". Amount: " . $paymentParams['amount'], Zend_Log::INFO);
					} else {
						Billrun_Factory::log("Refunding account " . $billDetails['aid'] . ". Amount: " . $paymentParams['amount'], Zend_Log::INFO);
					}
					Billrun_Factory::log("Starting to pay bills", Zend_Log::INFO);
					try {
						$options['account'] = $subscriber;
						$paymentResponse = $payment_manager->pay($billDetails['payment_method'], array($paymentParams), $options);
						if (empty($paymentResponse['response'])) {
							$paymentResponses['completed'] = 0;
						} else {
							$paymentResponses['responses'] += $paymentResponse['response'];
						}
					} catch (Exception $e) {
						$paymentResponses['completed'] = 0;
						Billrun_Factory::log($e->getMessage(). ", Stack Trace:\n" . $e->getTraceAsString(), Zend_Log::ALERT);
						Billrun_Factory::log("Trying to release charge action for account " . $customerAid, Zend_Log::DEBUG);
						if (!$payment_manager->releasePaymentAction(['action' => 'charge_account', 'aid' => $customerAid])) {
							Billrun_Factory::log("Failed releasing charge_account action for account " . $customerAid, Zend_Log::ALERT);	
						}
						continue;
					}
					Billrun_Factory::log("Processing payment response payments", Zend_Log::DEBUG);
					foreach ($paymentResponse['payment'] as $payment) {
						$paymentData = $payment->getRawData();
						$transactionId = $paymentData['payment_gateway']['transactionId'];
						if (isset($paymentResponse['response'][$transactionId]['status']) && $paymentResponse['response'][$transactionId]['status'] === '000') {
							if ($paymentData['gateway_details']['amount'] > 0) {
								Billrun_Factory::log("Successful charging of account " . $paymentData['aid'] . ". Amount: " . $paymentData['amount'], Zend_Log::INFO);
							} else {
								Billrun_Factory::log("Successful refunding of account " . $paymentData['aid'] . ". Amount: " . $paymentData['amount'], Zend_Log::INFO);
							}
						}
						self::updateAccordingToStatus($paymentResponse['response'][$transactionId], $payment, $gatewayName);
						$completed = $paymentResponses['completed'];
						if ($paymentResponse['response'][$transactionId]['stage'] != 'Completed') {
							$completed = 0;
						}
						
						if ($paymentResponse['response'][$transactionId]['stage'] == 'Rejected') {
							$gateway = Billrun_PaymentGateway::getInstance($gatewayInstanceName);
							$newPaymentParams['amount'] = $paymentData['amount'];
							$newPaymentParams['aid'] = $paymentData['aid'];
							$newPaymentParams['gateway_details'] = $paymentData['gateway_details'];
							$newPaymentParams['dir'] = $paymentData['dir'];
							$updatedPaymentParams = $gateway->handleTransactionRejectionCases($paymentResponse['response'][$transactionId], $newPaymentParams);
							try {
								if ($updatedPaymentParams) {
									$paymentResponse = Billrun_PaymentManager::getInstance()->pay($paymentData['method'], array($updatedPaymentParams), $options);
									$paymentResponses['responses'] += $paymentResponse['response'];
									if ($paymentResponse['response'][$transactionId]['stage'] != 'Completed') {
										$completed = $paymentResponses['completed'];
									}
									$newPaymentData = $paymentResponse['payment'][0]->getRawData();
									$newTransactionId = $newPaymentData['payment_gateway']['transactionId'];
									self::updateAccordingToStatus($paymentResponse['response'][$newTransactionId], $paymentResponse['payment'][0], $gatewayName);
									if (isset($paymentResponse['response'][$newTransactionId]['status']) && $paymentResponse['response'][$newTransactionId]['status'] === '000') {
										if ($newPaymentData['gateway_details']['amount'] > 0) {
											Billrun_Factory::log("Successful charging of account " . $newPaymentData['aid'] . ". Amount: " . $newPaymentData['amount'], Zend_Log::INFO);
										} else {
											Billrun_Factory::log("Successful refunding of account " . $newPaymentData['aid'] . ". Amount: " . $newPaymentData['amount'], Zend_Log::INFO);
										}
									}
								}
							} catch (Exception $ex) {
								Billrun_Factory::log($ex->getMessage() . ", Stack Trace:\n" . $e->getTraceAsString(), Zend_Log::ALERT);
								Billrun_Factory::log("Trying to release charge action for account " . $customerAid, Zend_Log::DEBUG);
								if (!$payment_manager->releasePaymentAction(['action' => 'charge_account', 'aid' => $customerAid])) {
									Billrun_Factory::log("Failed releasing charge_account action for account " . $customerAid, Zend_Log::ALERT);	
								}
							}
						}
						
						$paymentResponses['completed'] = $completed;
						if ($switch_links) {
							Billrun_Factory::log("Switch links value is true. Detaching paid bills for payment " . $payment->getId(), Zend_Log::DEBUG);
							$payment->detachPaidBills(true);
						}
					}
				}
				if ($switch_links) {
					Billrun_Factory::log("Switch links value is true. Detaching pending payments for account " . $customerAid, Zend_Log::DEBUG);
					Billrun_Bill_Payment::detachPendingPayments($customerAid);
					Billrun_Factory::log("Switch links value is true. paying unpaid bills by over paying bills for account " . $customerAid, Zend_Log::DEBUG);
					Billrun_Bill::payUnpaidBillsByOverPayingBills($customerAid, true, $switch_links);
				}
				Billrun_Factory::log("Trying to release charge action for account " . $customerAid, Zend_Log::DEBUG);
				if (!$payment_manager->releasePaymentAction(['action' => 'charge_account', 'aid' => $customerAid])) {
					Billrun_Factory::log("Failed releasing charge_account action for account " . $customerAid, Zend_Log::ALERT);	
				}
			}
		}
		
		return $paymentResponses;
	}

	public static function getAccountsToCharge($customersAids) {
		Billrun_Factory::log("Trying to pull " . count($customersAids) . " accounts" , Zend_Log::DEBUG);
		$query['aid'] = array(
			'$in' => $customersAids
		);
		$accounts = Billrun_Factory::account()->loadAccountsForQuery($query);
		Billrun_Factory::log("Pulled " . count($accounts) . " accounts revisions" , Zend_Log::DEBUG);
		if (!empty($accounts)) {
			foreach ($accounts as $account) {
				$accounts_in_array[$account['aid']] = $account;
			}
		}
		return $accounts_in_array;
	}

	/**
	 * BRCD-785: the payment-gateway details that should be charged for the given account.
	 *
	 * If the account pays itself (is_payer=true/absent) its own active gateway is used. Otherwise the
	 * nearest ancestor up the parent_aid chain with is_payer=true is located (at execution time, from the
	 * accounts' current revisions) and that ancestor's active gateway is used. Falls back to the account's
	 * own gateway when no payer ancestor resolves (the caller's gateway-validity check then handles it).
	 *
	 * @param array|Mongodloid_Entity $account
	 * @return mixed payment_gateway.active details (or null)
	 */
	protected static function resolvePayerGatewayDetails($account) {
		$data = ($account instanceof Mongodloid_Entity) ? $account->getRawData() : (array) $account;
		$ownGateway = Billrun_Util::getIn($data, array('payment_gateway', 'active'), null);
		if (self::accountIsPayer($data)) {
			return $ownGateway;
		}
		$payerData = self::findPayerAccount($data);
		if (!empty($payerData)) {
			return Billrun_Util::getIn($payerData, array('payment_gateway', 'active'), $ownGateway);
		}
		return $ownGateway;
	}

	/**
	 * Whether an account pays its own bills (is_payer true/absent).
	 */
	protected static function accountIsPayer($data) {
		if (!array_key_exists('is_payer', $data) || is_null($data['is_payer'])) {
			return true;
		}
		return Billrun_Util::toBool($data['is_payer'], true);
	}

	/**
	 * Walk up the parent_aid chain to the nearest payer ancestor; null if none resolves.
	 *
	 * Intentionally resolves from each account's CURRENT (latest) revision, not an end-of-cycle snapshot:
	 * per spec, charging/collection uses the payer in effect at execution time, so debt on older invoices
	 * follows the account's latest is_payer/parent_aid. (This is why it loads via the account source
	 * directly rather than through the cycle-scoped Billrun_Cycle_Hierarchy resolver.)
	 *
	 * @param array $data account raw data
	 * @return array|null payer account raw data
	 */
	protected static function findPayerAccount($data) {
		$maxDepth = Billrun_Cycle_Hierarchy::getMaxDepth();
		$visited = array();
		if (isset($data['aid'])) {
			$visited[intval($data['aid'])] = true;
		}
		$parentAid = self::parentAidOf($data);
		$hops = 0;
		while (!is_null($parentAid) && !isset($visited[$parentAid]) && $hops <= $maxDepth) {
			$visited[$parentAid] = true;
			// only query keys allowed by Billrun_Account::buildQuery may be passed (an unknown key, e.g.
			// 'type', makes the load fail and the charge silently falls back to the child's own gateway)
			$parent = Billrun_Factory::account()->loadAccountForQuery(array('aid' => $parentAid));
			if (empty($parent)) {
				return null; // dangling parent
			}
			$parentData = ($parent instanceof Mongodloid_Entity) ? $parent->getRawData() : (array) $parent;
			if (self::accountIsPayer($parentData)) {
				return $parentData;
			}
			$parentAid = self::parentAidOf($parentData);
			$hops++;
		}
		return null;
	}

	protected static function parentAidOf($data) {
		if (!isset($data['parent_aid']) || $data['parent_aid'] === '' || is_null($data['parent_aid'])) {
			return null;
		}
		return intval($data['parent_aid']);
	}

	/**
	 * Updating the payment status.
	 * 
	 * @param $response - the returned payment gateway status and stage of the payment.
	 * @param Payment payment- the current payment.
	 * @param String $gatewayName - name of the payment gateway.
	 * 
	 */
	public static function updateAccordingToStatus($response, $payment, $gatewayName) {
		if ($response['stage'] == "Completed") { // payment succeeded 
			$payment->updateConfirmation();
			$payment->setPaymentStatus($response, $gatewayName);
		} else if ($response['stage'] == "Pending") { // handle pending
			$payment->setPaymentStatus($response, $gatewayName);
		} else { //handle rejections
			if (!$payment->isRejected()) {
				Billrun_Factory::log('Rejecting transaction  ' . $payment->getId(), Zend_Log::INFO);
				$rejection = $payment->getRejectionPayment($response);
				$rejection->setConfirmationStatus(false);
				$rejection->save();
				$payment->markRejected();
				Billrun_Factory::dispatcher()->trigger('afterRejection', array($payment->getRawData()));
			} else {
				Billrun_Factory::log('Transaction ' . $payment->getId() . ' already rejected', Zend_Log::NOTICE);
			}
		}
	}
	
	public static function checkPendingStatus($pendingOptions) {
		if (!empty($pendingOptions['aids'])) {
			self::$aids = Billrun_Util::verify_array($pendingOptions['aids'], 'int');
		}
		$pendingPayments = self::loadPending();
		foreach ($pendingPayments as $payment) {
			$gatewayName = $payment->getPaymentGatewayName();
			$gatewayInstanceName = $payment->getPaymentGatewayInstanceName();
			$paymentGateway = Billrun_PaymentGateway::getInstance($gatewayInstanceName);
			if (is_null($paymentGateway) || !$paymentGateway->hasPendingStatus()) {
				continue;
			}
			$txId = $payment->getPaymentGatewayTransactionId();
			Billrun_Factory::log("Checking status of pending payments", Zend_Log::INFO);
			$status = $paymentGateway->verifyPending($txId);
			if ($paymentGateway->isPending($status)) { // Payment is still pending
				Billrun_Factory::log("Payment with transaction id=" . $txId . ' is still pending', Zend_Log::INFO);
				$payment->updateLastPendingCheck();
				continue;
			}
			$response = $paymentGateway->checkPaymentStatus($status, $paymentGateway);
			Billrun_Factory::log("Updating payment with transaction id=" . $txId . ' to status ' . $response['stage'], Zend_Log::INFO);
			self::updateAccordingToStatus($response, $payment, $gatewayName);
		}
	}
	
	public function updateDetailsForPaymentGateway($gatewayName, $txId) {
		if (is_null($txId)) {
			$this->data['payment_gateway'] = array('name' => $gatewayName);
		} else {
			$this->data['payment_gateway'] = array('name' => $gatewayName, 'transactionId' => $txId);
		}
		$this->save();
	}
	
	public function getPaymentGatewayDetails() {
		return $this->data['gateway_details'];
	}
	
	public function getAid() {
		return $this->data['aid'];
	}
	
	protected function getPaymentGatewayTransactionId() {
		return $this->data['payment_gateway']['transactionId'];
	}
			
	protected function getPaymentGatewayName() {
		return $this->data['payment_gateway']['name'];
	}
        
	protected function getPaymentGatewayInstanceName() {
		return $this->data['payment_gateway']['instance_name'];
	}
	
	public function setGatewayChargeFailure($message) {
		return $this->data['failure_message'] = $message;
	}
	
	public function getInvoicesIdFromReceipt() {
		$ids = [];
		foreach (Billrun_Util::getIn($this->data, 'pays', []) as $bill) {
			if ($bill['type'] == 'inv') {
				$ids[] = $bill['id'];
			}
		}
		return $ids;
	}

	public function markApproved($status, $read_preference = null) {
		$aid = $this->getAid();
		Billrun_Factory::log("Checking if bills links should be switched for account " . $aid, Zend_Log::DEBUG);
		$switch_links = Billrun_Bill::shouldSwitchBillsLinks($aid);
		if ($switch_links) {
			Billrun_Factory::log("System should switch links for aid " . $aid . ". Detaching pending payments for account " . $aid, Zend_Log::DEBUG);
			static::detachPendingPayments($this->getAid());
			$this->detachPaidBills(true);
			Billrun_Factory::log("Setting updated payment data after paying unpaid bills by over paying bills for aid " . $aid, Zend_Log::DEBUG);
			$this->setUpdatedPaymentAfterPayingUnpaidBills(Billrun_Bill::payUnpaidBillsByOverPayingBills($this->getAid(), true, $switch_links));
		}
		foreach ($this->getPaidBills() as $bill) {
			$billObj = Billrun_Bill::getInstanceByTypeAndid($bill['type'], $bill['id'], $read_preference);
			$billObj->updatePendingBillToConfirmed($this->getId(), $status, $this->getType())->save();
		}
	}

	public function setPending($pending = true) {
		$this->data['pending'] = $pending;
		if (!$pending) {
			$this->data['pending_covering_amount'] = 0;
		}else{
			$this->data['paid'] = "2";
		}
	}
	
	public function getRejectionPayments($aid) {
		$query = array(
			'aid' => $aid,
			'$or' => array(
				array('rejected' => array('$eq' => true)),
				array('rejection' => array('$eq' => true)),
			),
		);
		return static::getBills($query);
	}
	
	public function getCancellationPayments($aid) {
		$query = array(
			'aid' => $aid,
			'$or' => array(
				array('cancelled' => array('$eq' => true)),
				array('cancel' => array('$exists' => true)),
			),
		);
		return static::getBills($query);
	}
	
	public static function buildFilterQuery($chargeFilters) {
		$filtersQuery = array();
		$errorMessage = self::validateChargeFilters($chargeFilters);
		if ($errorMessage) {
			throw new Exception($errorMessage);
		}

		if (self::isChargeMode($chargeFilters)) {
			$filtersQuery['due'] = ['$gt' => 0]; 
		} elseif (self::isRefundMode($chargeFilters)) {
			$filtersQuery['due'] = ['$lt' => 0]; 
		}
			
			
		if (!empty($chargeFilters['aids'])) {
			$aids = Billrun_Util::verify_array($chargeFilters['aids'], 'int');
			$aidsQuery = array('aid' => array('$in' => $aids));
			$filtersQuery = array_merge($filtersQuery, $aidsQuery);
		}
		
		if (!empty($chargeFilters['invoices'])) {
			$invoices = Billrun_Util::verify_array($chargeFilters['invoices'], 'int');
			$invoicesQuery = array('invoice_id' => array('$in' => $invoices));
			$filtersQuery = array_merge($filtersQuery, $invoicesQuery);
		}
		
		if (isset($chargeFilters['exclude_accounts'])) {
			$excludeAids = Billrun_Util::verify_array($chargeFilters['exclude_accounts'], 'int');
			$excludeAidsQuery = array('aid' => array('$nin' => $excludeAids));
			$filtersQuery = array_merge($filtersQuery, $excludeAidsQuery);
		}

		if (isset($chargeFilters['billrun_key'])) {
			$stampQuery = array('billrun_key' => $chargeFilters['billrun_key']);
			$filtersQuery = array_merge($filtersQuery, $stampQuery);
		}

		if (isset($chargeFilters['min_invoice_date'])) {
			$minInvoiceDateQuery = array('invoice_date' => array('$gte' => new Mongodloid_Date(strtotime($chargeFilters['min_invoice_date']))));
			$filtersQuery = array_merge($filtersQuery, $minInvoiceDateQuery);
		}

		return $filtersQuery;
	}

	protected static function isRefundMode($options) {
		return isset($options['mode']) && $options['mode'] == 'refund';
	}

	protected static function isChargeMode($options) {
		return isset($options['mode']) && $options['mode'] == 'charge';
	}
	
	public static function validateChargeFilters($filters) {
		$errorMessage = false;
		if (isset($filters['aids']) && isset($filters['exclude_accounts'])) {
			$errorMessage = "Wrong input! please choose between aids filter to exclude_accounts filter";
		}
		if (isset($filters['min_invoice_date']) && strtotime($filters['min_invoice_date']) === false) {
			$errorMessage = "Wrong input! min_invoice_date filter is invalid";
		}
		if (isset($filters['pay_mode']) && !in_array($filters['pay_mode'], array('one_payment', 'multiple_payments'))) {
			$errorMessage = "Wrong input! pay_mode can be multiple_payments or one_payment";
		}
		if (isset($filters['mode']) && !in_array($filters['mode'], array('charge', 'refund'))) {
			$errorMessage = "Wrong input! mode can be charge or refund";
		}
		if (isset($filters['billrun_key']) && !Billrun_Util::isBillrunKey($filters['billrun_key'])) {
			$errorMessage = "Wrong input! billrun key is invalid";
		}
		if (!$errorMessage) {
			return self::validateArrayNumericValues($filters);
		}

		return $errorMessage;
	}
	
	protected static function validateArrayNumericValues($filters) {
		$filtersPossibleArray = array();
		$numericFields = array('aids', 'exclude_accounts', 'invoices');
		foreach ($numericFields as $fieldName) {
			if (isset($filters[$fieldName])) {
				$filtersPossibleArray[$fieldName] = $filters[$fieldName];
			}
		}
		foreach ($filtersPossibleArray as $filterName => $inputArray) {
			if (!is_array($inputArray)) {
				$inputArray = array($inputArray);
			}
			foreach ($inputArray as $value) {
				if (!Billrun_Util::IsIntegerValue($value)) {
					return 'Wrong input! non numeric values in ' . $filterName . ' filter';
				}
			}
		}
		
		return false;
	}

	public function getSinglePaymentStatus() {
		return !empty($this->data['transaction_status']) ? $this->data['transaction_status'] : null;
	}
	
	public static function payAndUpdateStatus($paymentMethod, $paymentParams, $options = array()) {
		$paymentManager = Billrun_PaymentManager::getInstance();
		$paymentResponse = $paymentManager->pay($paymentMethod, array($paymentParams), $options);
		$gatewayName = $paymentParams['gateway_details']['name'];
		$gatewayInstanceName = $paymentParams['gateway_details']['instance_name'];
		$gateway = Billrun_PaymentGateway::getInstance($gatewayInstanceName);
		foreach ($paymentResponse['payment'] as $payment) {
			$paymentData = $payment->getRawData();
			$transactionId = $paymentData['payment_gateway']['transactionId'];
			if (isset($paymentResponse['response'][$transactionId]['status']) && preg_match($gateway->getCompletionCodes(), $paymentResponse['response'][$transactionId]['status'])) {
				Billrun_Factory::log("Received payment for account " . $paymentData['aid'] . ". Amount: " . $paymentData['gateway_details']['transferred_amount'], Zend_Log::INFO);
			}
			self::updateAccordingToStatus($paymentResponse['response'][$transactionId], $payment, $gatewayName);
		}
		return $paymentResponse;
	}
	
	protected static function getPaginationQuery($filtersQuery, $page, $size) {
		$nonRejectedOrCanceled = Billrun_Bill::getNotRejectedOrCancelledQuery();
		$notPaidBiils = array(
			'$or' => array(
				array('left' => array('$gt' => Billrun_Bill::precision)),
				array('left_to_pay' => array('$gt' => Billrun_Bill::precision)),
			),
		);
		$updatedQuery = array_merge($filtersQuery, $nonRejectedOrCanceled, $notPaidBiils);
		$pipelines[] = array(
			'$match' => $updatedQuery,
		);
		$pipelines[] = array(
			'$sort' => array(
				'type' => 1,
				'due_date' => -1,
			),
		);		
		$pipelines[] = array(
			'$group' => array(
				'_id' => '$aid',
			),
		);
		$pipelines[] = array(
			'$skip' => intval($page) * intval($size)
		);	
		$pipelines[] = array(
			'$limit' => intval($size),
		);
		Billrun_Factory::log('Paginated debts query: ' . json_encode($pipelines), Zend_Log::DEBUG);
		return $pipelines;
	}
	
	public static function createTxid() {
		$txid = Billrun_Factory::db()->billsCollection()->createAutoInc();
		return self::padTxId($txid);
	}
        
        public static function padTxId($txId) {
            return str_pad($txId, self::txIdLength, '0', STR_PAD_LEFT);
        }

	public static function createInstallmentAgreement($params) {
		$installmentAgreement = new Billrun_Bill_Payment_InstallmentAgreement($params);
		return $installmentAgreement->splitBill();
	}
	
	/**
	 * Checks if payment is a deposit.
	 * 
	 * @return true if the payment is deposit.
	 */
	public function isDeposit() {
		 return (!empty($this->data['deposit']) && isset($this->data['deposit_amount']));
	}

	/**
	 * Method to unfreeze deposit.
	 * @param int - timestamp - to save the deposit's unfreeze date
	 * 
	 * @return true if the deposit got unfreezed.
	 */
	public function unfreezeDeposit($urt = null) {
		if (!$this->isDeposit()) {
			throw new Exception('Payment is not a deposit');
		}
		if (empty($this->data['deposit_amount'])) {
			return false;
		}
		$depositAmount = $this->data['deposit_amount'];
		$this->data['deposit_amount'] = 0;
		$this->data['amount'] = $depositAmount;
		$this->data['due'] = -$depositAmount;
		$this->data['left'] = $depositAmount;
		$this->setUrt($urt);
		$this->save();
		Billrun_Bill::payUnpaidBillsByOverPayingBills($this->data['aid']);
		return true;
	}

	public static function createDenial($denialParams, $matchedPayment) {
		$paymentAmount = $matchedPayment->getDue();
		$denialParams['payment_amount'] = $paymentAmount;
		$denial = new Billrun_Bill_Payment_Denial($denialParams);
		if (!is_null($matchedPayment)) {
			$denial->copyLinks($matchedPayment);
		}
		$denial->setTxid();
		$res = $denial->save();
		if ($res) {
			return $denial;
		}
		return false;
	}
	
	/**
	 * Deny a payment
	 * @param $denial- the information about the denied transaction.
	 */
	public function deny($denial) {
		$txId = $denial->getId();
		$deniedBy = array();
		$amount = $denial->getAmount();
		$deniedBy[$txId] = $amount;
		$this->data['denied_by'] = isset($this->data['denied_by']) ? array_merge($this->data['denied_by'], $deniedBy) : $deniedBy;
		$this->data['denied_amount'] = isset($this->data['denied_amount']) ? $this->data['denied_amount'] + $amount : $amount;
		$this->zeroVoidedBalance();
		$this->detachPaidBills();
		$this->detachPayingBills();
		$paymentSaved = $this->save();
		if (!$paymentSaved) {
			$message = "Denied flagging failed for rec " . $txId;
			Billrun_Factory::log($message, Zend_Log::ALERT);
			return array('status' => false, 'massage' => $message);
		} else {
			$this->updatePastRejectionsOnProcessingFiles();
			Billrun_Bill::payUnpaidBillsByOverPayingBills($this->getAid());
		}
		return array('status' => true);
	}
	
	public function isDenied($denialAmount) {
		$alreadyDenied = 0;
		if (isset($this->data['denied_amount'])) {
			$alreadyDenied = $this->data['denied_amount'];
		}
		$totalAmountToDeny = $denialAmount + $alreadyDenied;
		return $totalAmountToDeny > $this->data['amount'];
	}

	public function addUserFields($fields = array()) {
		$this->data['uf'] = !empty($fields) ? $fields : new stdClass();
	}
	
	/**
	 * Checks if possible to deny a requested amount according to the bill amount.
	 * @param $denialAmount- the amount to deny.
	 * 
	 * return true when the sum of denied amount is larger than the bill amount
	 */
	public function isAmountDeniable($denialAmount) {
		$alreadyDenied = 0;
		if (isset($this->data['denied_amount'])) {
			$alreadyDenied = $this->data['denied_amount'];
		}
		$totalAmountToDeny = $denialAmount + $alreadyDenied;
		return $totalAmountToDeny > $this->data['amount'];
	}

	public static function mergeSpllitedInstallments($params) {
		$mergedInstallmentsObj = new Billrun_Bill_Payment_MergeInstallments($params);
		return $mergedInstallmentsObj->merge();
	}
    
    /**
     * get bills affected by payment
     * 
     * @return array of Bills on success, false on error
     */
    public function getPaymentBills() {
        switch ($this->getDir()) {
            case 'fc':
                return $this->getPaidBills();
            case 'tc':
                return $this->getPaidByBills();
            default:
                return false;
        }
    }
	
	public function setForeignFields($foreignData = []) {
		$paymentData = $this->getRawData();
		$paymentData = array_merge_recursive($paymentData, $foreignData);
		$this->setRawData($paymentData);
	}
	
	public function getForeignFieldsEntity() {
		return 'bills';
	}
	
	public function setUserFields($data, $unsetOriginalUfFromData = false) {
		$paymentUf = [];
		$config = Billrun_Factory::config();
		$paymentUfConfig = $config->getConfigValue('payments.offline.uf', []);
		$billUfConfig = $config->getConfigValue('bills.uf', []);
		$confUserFields = array_unique(array_merge($paymentUfConfig, $billUfConfig));
		$paymentData = ($this instanceof Billrun_Bill) ? $this->getRawData() : $this->getData();
		if (!empty($confUserFields)) {
			foreach ($confUserFields as $key => $field_name) {
				if (!empty($this->forced_uf[$field_name])) {
					$paymentUf['uf'][$field_name] = $this->forced_uf[$field_name];
				}
				if (!empty($data['uf'][$field_name])) {
					$paymentUf['uf'][$field_name] = $data['uf'][$field_name];
					if ($unsetOriginalUfFromData) {
						unset($paymentData['uf'][$field_name]);
					}			
				}
			}
		} else if (!empty($data['uf'])) {
			unset($data['uf']);
		}
		if ($unsetOriginalUfFromData) {
			unset($paymentData['uf']);
		}
		$paymentData = array_merge_recursive($paymentData, $paymentUf);
		$this->setRawData($paymentData);
	}
        
        protected function unsetAllPendingLinkedBills() {
            $pays = $this->getPaidBills();
		foreach ($pays as $pay) {
			if (isset($pay['pending'])) {
                    $this->unsetPendingLinkedBills($pay['type'], $pay['id']);
                }
            }
        }

	public static function getNotWaitingPaymentsQuery() {
		return array(
			'waiting_for_confirmation' => array(
				'$ne' => TRUE,
			),
		);
	}

	public static function detachPendingPayments($aid) {
		$query = [
			'aid' => $aid,
			'$or' => array(
				['pending' => true],
				['waiting_payments' => ['$exists' => true, '$ne' => []]]
			)
		];
		$sort = ['urt' => 1];
		$pending_bills = Billrun_Bill::getBills($query, $sort);
		foreach ($pending_bills as $bill) {
			if (isset($bill['pays'])) {
				$bill_obj = Billrun_Bill::getInstanceByData($bill);
				$bill_obj->detachPaidBills(true);
			} elseif (isset($bill['paid_by'])) {
				$bill_obj = Billrun_Bill::getInstanceByData($bill);
				$bill_obj->detachPayingBills(true, true);
			}
		}
	}

	public function setUpdatedPaymentAfterPayingUnpaidBills($payments = []) {
		$updated_payment = isset($payments[$this->getId()]) ? $payments[$this->getId()] : null;
		if (!is_null($updated_payment)) {
			$data = array_merge(($this instanceof Billrun_Bill) ? $this->getRawData() : $this->getData(), $updated_payment);
			$this->setBillData($data);
		}
	}

}
