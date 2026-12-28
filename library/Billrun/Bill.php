<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2016 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * BillRun Bill class
 *
 * @package  Billrun
 * @since    5.0
 */
abstract class Billrun_Bill {

	/**
	 *
	 * @var string
	 */
	protected $type;

	/**
	 *
	 * @var Mongodloid_Entity
	 */
	protected $data;

	/**
	 *
	 * @var Mongodloid_Collection
	 */
	protected $billsColl;

	/**
	 * Optional fields to be saved to the payment. For some payment methods they are mandatory.
	 * @var array
	 */
	protected $optionalFields = array();

	const precision = 0.00001;
	
	/**
	 * 
	 * @param type $options
	 */
	public function __construct($options) {
		$this->updateLeft();
		$this->updateLeftToPay();
		$this->recalculatePaymentFields();
	}

	public function getRawData() {
		return $this->data->getRawData();
	}

	/**
	 * 
	 * @param array $rawData
	 */
	protected function setRawData($rawData) {
		$this->data = new Mongodloid_Entity($rawData, $this->billsColl);
	}

	public function getBIC() {
		if (isset($this->data['BIC'])) {
			return $this->data['BIC'];
		}
		return NULL;
	}

	public function getAmount() {
		if (isset($this->data['amount'])) {
			return $this->data['amount'];
		}
		return NULL;
	}

	public function getDue() {
		if (isset($this->data['due'])) {
			return $this->data['due'];
		}
		return 0;
	}

	public function getTime() {
		if (isset($this->data['urt'])) {
			return $this->data['urt'];
		}
		return NULL;
	}

	public function getAccountNo() {
		if (isset($this->data['aid'])) {
			return $this->data['aid'];
		}
		return NULL;
	}

	public function getIBAN() {
		if (isset($this->data['IBAN'])) {
			return $this->data['IBAN'];
		}
		return NULL;
	}

	public function getRUM() {
		if (isset($this->data['RUM'])) {
			return $this->data['RUM'];
		}
		return NULL;
	}

	public function getBankName() {
		if (isset($this->data['bank_name'])) {
			return $this->data['bank_name'];
		}
		return NULL;
	}

	public function getCustomerAddress() {
		if (isset($this->data['aaddress'])) {
			return $this->data['aaddress'];
		}
		return NULL;
	}

	public function getCustomerZipCode() {
		if (isset($this->data['azip'])) {
			return $this->data['azip'];
		}
		return NULL;
	}

	public function getCustomerCity() {
		if (isset($this->data['acity'])) {
			return $this->data['acity'];
		}
		return NULL;
	}

	public function getCustomerBankName() {
		if (isset($this->data['bank_name'])) {
			return $this->data['bank_name'];
		}
		return NULL;
	}

	/**
	 * Whether the given raw bill data represents a voided bill - rejected,
	 * cancelled or denied. This is the logical complement of
	 * getNotRejectedOrCancelledQuery().
	 *
	 * @param array $rawData
	 * @return bool
	 */
	public static function isVoidedBill(array $rawData) {
		return (($rawData['rejected'] ?? null) === true)
			|| (($rawData['rejection'] ?? null) === true)
			|| (($rawData['cancelled'] ?? null) === true)
			|| array_key_exists('cancel', $rawData)
			|| (($rawData['is_denial'] ?? null) === true)
			|| array_key_exists('denied_by', $rawData);
	}

	/**
	 * Zero left / left_to_pay on a voided bill, so it carries no
	 * positive balance; no-op otherwise. Call where the void flag is set.
	 *
	 * @return $this
	 */
	public function zeroVoidedBalance() {
		$rawData = $this->getRawData();
		if (self::isVoidedBill($rawData)) {
			foreach (array('left', 'left_to_pay') as $field) {
				if (array_key_exists($field, $rawData) && $rawData[$field] > 0) {
					$this->data[$field] = 0;
				}
			}
		}
		return $this;
	}

	public function save() {
		// A voided bill must never keep a positive left / left_to_pay.
		$this->zeroVoidedBalance();
		try{
			$res = $this->data->save(1);
			if(!$res){
				throw new Exception('failed to save bill to the data base.');
			}
		} catch(Exception $ex){
			Billrun_Factory::log()->log($ex->getMessage(), Zend_Log::ERR);
			Billrun_Factory::log()->log($ex->getTraceAsString(), Zend_Log::ERR);
            Billrun_Factory::log()->log('Trying to save the bill again', Zend_Log::DEBUG);
			$res = $this->data->save(1);
			if(!$res){
				throw new Exception('failed to save bill to the data base.');
			}
        }
		
		return true;
	}

	abstract public function getId();

	public static function getTotalDue($query = array(), $minBalance = false, $notFormatted = false) {
		$billsColl = Billrun_Factory::db()->billsCollection();
		$query = array(
			'$match' => $query,
		);
		$project1 = array(
			'$project' => array(
				'aid' => 1,
				'waiting_for_confirmation' => 1,
				'due' => 1,
				'waiting_for_confirmation_total' => array('$cond' => array('if' => array('$ne' => array('$waiting_for_confirmation', true)), 'then' => '$due' , 'else' => 0)),
				'pending_total' => array('$cond' => array('if' => array('$eq' => array('$pending', true)), 'then' => '$due' , 'else' => 0)),

			),
		);
		$group = array(
			'$group' => array(
				'_id' => '$aid',
				'total' => array(
					'$sum' => '$due',
				),
				'waiting_for_confirmation_total' => array(
					'$sum' => '$waiting_for_confirmation_total',
				),
				'pending_total' => array(
					'$sum' => '$pending_total',
				),
			),
		);
		
		$project2 = array(
			'$project' => array(
				'_id' => 0,
				'aid' => '$_id',
				'total' => 1,
				'waiting_for_confirmation_total' =>  1,
				'pending_total' => 1
			),
		);

		$having = array('$match' => array());
		if ($minBalance !== FALSE) {
			$having['$match']['total'] = array(
				'$gte' => $minBalance,
			);
		}
		if ($having['$match']) {
			$results = $billsColl->aggregate($query, $project1, $group, $project2, $having);
		} else {
			$results = $billsColl->aggregate($query,$project1, $group, $project2);
		}
		
		$results = iterator_to_array($results);
		if (!$notFormatted) {
			$results = array_map(function($ele) {
				$ele['total'] = Billrun_Util::getChargableAmount($ele['total']);
				$ele['waiting_for_confirmation_total'] = Billrun_Util::getChargableAmount($ele['waiting_for_confirmation_total']);
				$ele['pending_total'] = Billrun_Util::getChargableAmount($ele['pending_total']);
				return $ele;
			}, $results);
		}
		return array_combine(array_map(function($ele) {
				return $ele['aid'];
			}, $results), $results);
	}

	/**
	 * Return total / total waiting due for account
	 * @param int $aid
	 * @param boolean $notFormatted
	 * @return array
	 */
	public static function getTotalDueForAccount($aid, $date = null, $notFormatted = false, $include_future_chargeable = false) {
		$query = Billrun_Bill::getNotRejectedOrCancelledQuery();
		$query['aid'] = $aid;
		if (!empty($date)) {
			$relative_date = new Mongodloid_Date(strtotime($date));
			if (!$include_future_chargeable) {
				$query['$or'] = array(
					array('charge.not_before' => array('$exists' => true, '$lte' => $relative_date)),
					array('charge.not_before' => array('$exists' => false), 'urt' => array('$exists' => true , '$lte' => $relative_date)),
					array('charge.not_before' => array('$exists' => false), 'urt' => array('$exists' => false))
				);
			} else {
				$query['$or'] = array(
					array('urt' => array('$lte' => $relative_date)),
					array('urt' => array('$exists' => false)),
				);
			}
		}
		$results = static::getTotalDue($query, false, $notFormatted);
		if (count($results)) {
			$total =  current($results)['total'];
			$totalWaiting = current($results)['waiting_for_confirmation_total'];
			$totalPending = abs(current($results)['pending_total']);
		} else if ($notFormatted) {
			$total = $totalWaiting = $totalPending = 0;
		} else {
			$total = $totalWaiting = $totalPending = Billrun_Util::getChargableAmount(0);
		}
		return array('total' => $total, 'without_waiting' => $totalWaiting, 'total_pending_amount' => $totalPending);
	}

	public static function payUnpaidBillsByOverPayingBills($aid, $sortByUrt = true, $include_pending_payments = false) {
		Billrun_Factory::log("Paying unpaid bills by over paying bills for aid " . $aid, Zend_Log::DEBUG);
		$query = array(
			'aid' => $aid,
		);
		$sort = array(
			'urt' => 1,
		);
		$updated_payments = [];
		//Get unpaid & paying bills
		$unpaidBills = array_map(function ($unpaid_bill)  use ($query, $sort) {
			return Billrun_Bill::getInstanceByData($unpaid_bill);
		}, Billrun_Bill::getUnpaidBills($query, $sort, 'RP_PRIMARY')); //BRCD-4521:Force read preference - in order to get the most updated bills data
		$overPayingBills = Billrun_Bill::getOverPayingBills($query, $sort, 'RP_PRIMARY');
		$pending_paying_bills = $include_pending_payments ? Billrun_Bill::getPendingBills($query, $sort, 'RP_PRIMARY') : [];
		Billrun_Factory::log("Found " . count($unpaidBills) . " unpaid bills," . count($overPayingBills) . " over paying bills, and " . count($pending_paying_bills) . " pending paying bills"  , Zend_Log::DEBUG);
		//Go over paying bills, to link to the unpaid ones, by priority
		foreach (['over_paying_bills' => $overPayingBills, 'pending_bills' => $pending_paying_bills] as $type => $payments) {
			Billrun_Factory::log("Processing " . $type . " payments"  , Zend_Log::DEBUG);
			foreach ($unpaidBills as &$unpaidBill) {
				Billrun_Factory::log("Trying to pay unpaid bill of type " . $unpaidBill->getType() . ", id: " . $unpaidBill->getId(), Zend_Log::DEBUG);
				$unpaidBillLeft = $unpaidBill->getLeftToPay();
				//Make sure there's still amount left to pay
				if (!Billrun_Util::isEqual($unpaidBillLeft, 0, static::precision)) {
					Billrun_Factory::log("Bill with id " . $unpaidBill->getId() . " left debt is " . $unpaidBillLeft, Zend_Log::DEBUG);
					foreach ($payments as $paying_index => &$paying_bill) {
						$payingBillAmountLeft = $paying_bill->getLeft();
						if ($payingBillAmountLeft) {
							//Prioritization of fully paying bill
							if (Billrun_Util::isEqual($unpaidBillLeft, $payingBillAmountLeft, static::precision)) {
								Billrun_Factory::log("Payment " . $paying_bill->getId() . " left is equal to the unpaid bill left - " . $unpaidBillLeft . ".Paying the exact amount" , Zend_Log::DEBUG);
								Billrun_Bill::payBillExactAmount($paying_bill, $unpaidBill, $payingBillAmountLeft);
								$updated_payments[$paying_bill->data['txid']] = $paying_bill->getRawData();
								$updated_payments[$unpaidBill->getId()] = $unpaidBill->getRawData();
								break;
							} else {
								//Checking the next sorted bills amount by urt. The chances to find another bill with the exact same urt, and exact unpaid amount is low - that is why I used "while"
								Billrun_Factory::log("Payment " . $paying_bill->getId() . " left is not equal to the unpaid bill left - " . $unpaidBillLeft . ".Checking other payments with the same urt" , Zend_Log::DEBUG);
								if ($paying_index !== (count($payments) -1)) {
									Billrun_Factory::log("Payment " . $paying_bill->getId() . " isn't the last payment, checking if the exact amount exists in other payments with the same urt" , Zend_Log::DEBUG);
									$next_paying_index = $paying_index + 1;
									$unpaid_bill_was_paid = false;
									while ($payments[$next_paying_index]->getTime()->sec === $paying_bill->getTime()->sec) {
										Billrun_Factory::log("Found payment " . $payments[$next_paying_index]->getId() . " with the same urt, checking it's left amount" , Zend_Log::DEBUG);
										//Checking if the next bill with the same urt covers the exact unpaid amount
										$next_paying_bill_left = $payments[$next_paying_index]->getLeft();
										if ($next_paying_bill_left && (Billrun_Util::isEqual($unpaidBillLeft, $next_paying_bill_left, static::precision))) {
											Billrun_Factory::log("Payment " . $payments[$next_paying_index]->getId() . " left is equal to the unpaid bill left - " . $unpaidBillLeft . ".Paying the exact amount" , Zend_Log::DEBUG);
											Billrun_Bill::payBillExactAmount($payments[$next_paying_index], $unpaidBill, $next_paying_bill_left);
											$unpaidBillLeft = $unpaidBill->getLeft();
											$unpaid_bill_was_paid = true;
											$updated_payments[$paying_bill->data['txid']] = $paying_bill->getRawData();
											$updated_payments[$unpaidBill->getId()] = $unpaidBill->getRawData();
											break;
										} else {
											Billrun_Factory::log("Payment " . $payments[$next_paying_index]->getId() . " left is not equal to the unpaid bill left - " . $unpaidBillLeft, Zend_Log::DEBUG);
											if ($next_paying_index !== (count($payments) -1)) {
												Billrun_Factory::log("Checking if the next payment has the same urt & exact debt amount", Zend_Log::DEBUG);
												$next_paying_index++;
											} else {
												Billrun_Factory::log("Reached the end of the payments array, and didn't find payment with the same urt that pays the exact debt amount " . $unpaidBillLeft, Zend_Log::DEBUG);
												break;
											}
										}
									}
								}
								//If we didn't find another bill with the same urt as the loop' original one & exact cover of the unpaid amount - use the original bill
								if (!$unpaid_bill_was_paid) {
									Billrun_Factory::log("No payment with the exact debt amount " . $unpaidBillLeft . " was found. Paying with partly/over paying bill " . $paying_bill->getId() , Zend_Log::DEBUG);
									Billrun_Bill::payBillPartlyAmount($unpaidBillLeft, $payingBillAmountLeft, $unpaidBill, $paying_bill);
									$updated_payments[$paying_bill->data['txid']] = $paying_bill->getRawData();
									$updated_payments[$unpaidBill->getId()] = $unpaidBill->getRawData();
								}
							}
							if (abs($unpaidBillLeft) < static::precision) {
								break;
							}
						}
					}
				}
			}	
		}
		return $updated_payments;
	}

	/**
	 * Function that pays the unpaid bill' whole debt - the paying bill left is the exact amount like the unpaid left to pay
	 * @param Billrun_Bill $payingBill 
	 * @param Billrun_Bill @unpaidBill
	 * @param $amount - debt amount 
	 */
	public static function payBillExactAmount(&$payingBill, &$unpaidBill, $amount) {
		$payingBill->attachPaidBill($unpaidBill->getType(), $unpaidBill->getId(), $amount, $unpaidBill->getRawData())->save();
		$unpaidBill->attachPayingBill($payingBill, $amount)->save();
	}

	/**
	 * Function that pays part of the unpaid bill' debt & updates the amount left to pay
	 * @param $unpaid_amount - keeps the debt amount, before & after the function
	 * @param $paying_amount - paying bill amount' to pay
	 * @param Billrun_Bill $unpaidBill
	 * @param Billrun_Bill $payingBill
	 */
	public static function payBillPartlyAmount(&$unpaid_amount, $paying_amount, &$unpaidBill, &$payingBill) {
		$amountPaid = min(array($unpaid_amount, $paying_amount));
		$payingBill->attachPaidBill($unpaidBill->getType(), $unpaidBill->getId(), $amountPaid, $unpaidBill->getRawData())->save();
		$unpaidBill->attachPayingBill($payingBill, $amountPaid)->save();
		$unpaid_amount -= $amountPaid;
	}

	public static function getUnpaidBills($query = array(), $sort = array(), $read_preference = null) {
		$mandatoryQuery = static::getUnpaidQuery();
		$query = array_merge($query, $mandatoryQuery);
		return static::getBills($query, $sort, $read_preference);
	}

	protected function updateLeft() {
		if ($this->getDue() < 0 && ($this->getBillMethod() != 'denial')) {
			$this->data['left'] = $this->getAmount();
			foreach ($this->getPaidBills() as $paidBill) {
				$this->data['left'] -= $paidBill['amount'];
			}
			if (abs($this->data['left']) < Billrun_Bill::precision) {
				$this->data['left'] = 0;
			}
		}
	}
		
	protected function updateLeftToPay() {
		if ($this->getDue() > 0 && ($this->getBillMethod() != 'denial')) {
			$this->data['left_to_pay'] = $this->getAmount();
			foreach ($this->getPaidByBills() as $paidByBill) {
				$this->data['left_to_pay'] -= floatval($paidByBill['amount']);
			}
			if ($this->data['left_to_pay'] < Billrun_Bill::precision) {
				$this->data['left_to_pay'] = 0;
			}
		}
	}

	public function getPaidByBills() {
		return isset($this->data['paid_by']) ? $this->data['paid_by'] : array();
	}

	/**
	 * Get bills awaiting to be paid
	 * @return array
	 */
	public static function getUnpaidQuery() {
		return array_merge(array('due' => array('$gt' => 0,), 'left_to_pay' => array('$gt' => 0), 'paid' => array('$nin' => array(TRUE, '1', '2'),),), static::getNotRejectedOrCancelledQuery()
		);
	}

	public static function getBills($query = array(), $sort = array(), $read_preference = null) {
		$billsColl = Billrun_Factory::db()->billsCollection();
		return iterator_to_array($billsColl->find($query)->sort($sort)->setReadPreference($read_preference), FALSE);
	}
	
	/**
	 * Get the latest $limit valid bills for the account (newest first by 'urt'),
	 * with a running 'balance' on each entry — what the customer owed at the time
	 * of that bill. Includes both invoices and payments.
	 *
	 * TODO: exclude pending payments.
	 *
	 * @param int $aid
	 * @param int $limit
	 * @return array bills with an extra 'balance' field
	 */
	public static function getLatestValidBillsWithBalance($aid, $limit) {
		$total = static::getTotalDueForAccount($aid, null, true)['total'];
		$validQuery = array_merge(['aid' => (int) $aid], static::getNotRejectedOrCancelledQuery());
		$billsColl = Billrun_Factory::db()->billsCollection();
		$bills = iterator_to_array(
			$billsColl->find($validQuery)->sort(['urt' => -1])->limit((int) $limit),
			false
		);
		$running = 0;
		foreach ($bills as &$bill) {
			$bill['balance'] = $total - $running;
			$running += isset($bill['due']) ? $bill['due'] : 0;
		}
		unset($bill);
		return $bills;
	}

	public static function buildBaseBillFromInvoice(array $invoice, $dueDate = null, $chargeNotBefore = null) {
		$bill = [
			'type' => 'inv',
			'invoice_id' => $invoice['invoice_id'],
			'aid' => $invoice['aid'],
			'bill_unit' => Billrun_Util::getFieldVal($invoice['attributes']['bill_unit_id'], NULL),
			'due_date' => $dueDate,
			'charge' => ['not_before' => $chargeNotBefore],
			'due' => $invoice['totals']['after_vat_rounded'],
			'due_before_vat' => $invoice['totals']['before_vat'],
			'customer_status' => 'open',//$invoice['attributes']['account_status'],
			'payer_name' => $invoice['attributes']['lastname'] . ' ' . $invoice['attributes']['firstname'],
			'billrun_key' => $invoice['billrun_key'],
			'amount' => abs($invoice['totals']['after_vat_rounded']),
			'lastname' => $invoice['attributes']['lastname'],
			'firstname' => $invoice['attributes']['firstname'],
			'country_code' => Billrun_Util::getFieldVal($invoice['attributes']['country_code'], NULL),
			'method' => Billrun_Util::getFieldVal($invoice['attributes']['payment_method'], Billrun_Factory::config()->getConfigValue('PaymentGateways.payment_method')),
			'bank_name' => Billrun_Util::getFieldVal($invoice['attributes']['payment_info']['bank_name'], null),
			'BIC' => Billrun_Util::getFieldVal($invoice['attributes']['payment_info']['bic'], null),
			'IBAN' => Billrun_Util::getFieldVal($invoice['attributes']['payment_info']['iban'], null),
			'RUM' => Billrun_Util::getFieldVal($invoice['attributes']['payment_info']['rum'], null),
			'urt' => new Mongodloid_Date(),
			'invoice_date' => $invoice['invoice_date'],
			'invoice_file' => isset($invoice['invoice_file']) ? $invoice['invoice_file'] : null,
			'invoice_type' => isset($invoice['attributes']['invoice_type']) ? $invoice['attributes']['invoice_type'] : 'regular',
			'paid' => '0',
			'total_paid' => 0
		];
		if (!empty($invoice['note'])) {
			$bill['note'] = $invoice['note'];
		}
		if (!empty($invoice['invoicing_day'])) {
			$bill['invoicing_day'] = $invoice['invoicing_day'];
		}
		if (!empty($invoice['uf'])) {
			$bill['uf'] = $invoice['uf'];
		}
		if ($bill['due'] < 0) {
			$bill['left'] = $bill['amount'];
		} else {
			$bill['left_to_pay'] = $bill['due'];
			$bill['vatable_left_to_pay'] = $invoice['totals']['before_vat'];
		}
		if (!empty($invoice['attributes']['suspend_debit'])) {
			$bill['suspend_debit'] = $invoice['attributes']['suspend_debit'];
		}
		return $bill;
	}

	public static function getOverPayingBills($query = array(), $sort = array(), $read_preference = null) {
		$billObjs = array();
		$over_paying_query = array(
			'left' => array('$gt' => 0), 
			'$or' => array(
				array('pending' => ['$exists' => false]),
				array('pending' => false)
			));
		$query = array_merge($query, $over_paying_query, static::getNotRejectedOrCancelledQuery());
		$bills = static::getBills($query, $sort, $read_preference);
		if ($bills) {
			foreach ($bills as $bill) {
				$billObjs[] = static::getInstanceByData($bill);
			}
		}
		return $billObjs;
	}

	public static function getPendingBills($query, $sort, $read_preference = null) {
		$pending_query = array('pending' => true, 'left' => array('$gt' => 0));
		$query = array_merge($query, $pending_query, static::getNotRejectedOrCancelledQuery());
		$bills = static::getBills($query, $sort, $read_preference);
		return array_map(function ($bill) {
			return static::getInstanceByData($bill);
		}, $bills);
	}

	/**
	 * 
	 * @param Mongodloid_Entity|array $data
	 * @return Billrun_Bill
	 */
	public static function getInstanceByData($data) {
		if ($data['type'] == 'inv') {
			return Billrun_Bill_Invoice::getInstanceByData($data);
		} else if ($data['type'] == 'rec') {
			return Billrun_Bill_Payment::getInstanceByData($data);
		} else {
			throw new Exception('Unknown bill type');
		}
	}

	public function reduceLeft($byAmount = 0) {
		if ($byAmount) {
			$left = $this->getLeft();
			if ($left >= $byAmount) {
				$this->data['left'] = $left - $byAmount;
			}
		}
		return $this;
	}

	public function getLeft() {
		return isset($this->data['left']) ? $this->data['left'] : 0;
	}

	/**
	 * @param boolean $save_paying_bill - boolean value - choose to save source bill after changes or not
	 * @param boolean $update_paying_bill - update paying bill fields after detach - unset "pays" & update left amount 
	 * Function to detach bill paid bills. You can choose to save source bill after recalculating it's fields.
	 * Paid bills will be saved after detach anyway.
	 */
	public function detachPaidBills($save_paying_bill = false, $update_paying_bill = true) {
		$paid_bills = $this->getPaidBills();
		foreach ($paid_bills as $bill) {
			$billObj = Billrun_Bill::getInstanceByTypeAndid($bill['type'], $bill['id']);
			$billObj->detachPayingBill($this->getType(), $this->getId());
			if ($update_paying_bill) {
				$this->clearPaymentAfterDetachPaidBills();
			}
			$billObj->recalculatePaymentFields();
			$billObj->save();
		}
		if ($save_paying_bill && count($paid_bills) > 0) {
			$this->save();
		}
	}
	
	/**
	 * @param boolean $recalculate_bill_fields - recalculate bill fields after detach it's paying bills
	 * @param boolean $only_pending - detach only pending paying bills
	 * Function to detach bill paying bills. You can choose to recalculate the bill fields after detaching it's paying bills.
	 * You can also choose to detach only it's pending paying bills.
	 */
	public function detachPayingBills($recalculate_bill_fields = false, $only_pending = false) {
		foreach ($this->getPaidByBills() as $bill) {
			$billObj = Billrun_Bill::getInstanceByTypeAndid($bill['type'], $bill['id']);
			if (!$billObj->isPendingPayment() && $only_pending) {
				continue;
			}
			$billObj->detachPaidBill($this->getType(), $this->getId());
			if ($recalculate_bill_fields) {
				$billObj->data['waiting_payments'] = [];
				$billObj->recalculatePaymentFields();			
			}
			$billObj->save();
		}
	}

	public function getType() {
		return $this->type;
	}

	public function getPaidAmount() {
		return isset($this->data['total_paid']) ? $this->data['total_paid'] : 0;
	}

	protected function recalculatePaymentFields($billId = null, $status = null, $billType = null) {
		if ($this->getBillMethod() == 'denial') {
			return $this;
		}
		$due = $this->getDue();
		if ($due > 0) {
			$amount = 0;
			foreach (Billrun_Util::getIn($this->data, 'paid_by', []) as $relatedBill) {
				$amount += floatval($relatedBill['amount']);
			}
			$this->data['total_paid'] = $amount;
			$this->data['left_to_pay'] = round($this->getLeftToPay(), 2);
			$this->data['vatable_left_to_pay'] = min($this->getLeftToPay(), $this->getDueBeforeVat());
		} else if ($due < 0){
			$amount = 0;
			foreach (Billrun_Util::getIn($this->data, 'pays', []) as $relatedBill) {
				$amount += floatval($relatedBill['amount']);
			}
			$this->data['total_paid'] = $amount;
			$this->data['left'] = round($this->data['amount'] - $amount, 2);				
		}
		if (is_null($status)){
			$pending = !empty($this->data['waiting_payments']) || $this->data['pending'] ?? false;
			$this->data['paid'] = $pending ? '2' : $this->isPaid();
		} else {
			$this->data['paid'] = $this->calcPaidStatus($billId, $status, $billType);
		}
		$this->setPendingCoveringAmount();
		return $this;
	}
	
	/**
	 * Function to get bill instance, using it's type (inv/rec) and id
	 * @param string $type - inv/rec
	 * @param int $id - entity BillRun id
	 * @param string read_preference - caller can choose the read preference that is used to pull the data of the returned bill 
	 * @return Billrun_Bill_Invoice
	 */
	public static function getInstanceByTypeAndid($type, $id, $read_preference = null) {
		if ($type == 'inv') {
			return Billrun_Bill_Invoice::getInstanceByid($id, $read_preference);
		} else if ($type == 'rec') {
			return Billrun_Bill_Payment::getInstanceByid($id, $read_preference);
		}
		throw new Exception('Unknown bill type');
	}

	public function attachPayingBill(&$bill, $amount, $status = null) {
		$billId = $bill->getId();
		$billType = $bill->getType();
		if ($amount) {
			$paidBy = $this->getPaidByBills();
			$relatedBillId = Billrun_Bill::findRelatedBill($paidBy, $billType, $billId);
			if ($relatedBillId == -1) {
				Billrun_Bill::addRelatedBill($paidBy, $billType, $billId, $amount, $bill->getRawData());
			} else {
				$paidBy[$relatedBillId]['amount'] += floatval($amount);
			}
			if ($bill->isPendingPayment()) {
				$this->addToWaitingPayments($billId, $billType);
			}
			if ($status == 'Rejected') {
				$this->addToRejectedPayments($billId, $billType);
			}
			$this->updatePaidBy($paidBy, $billId, $status, $billType);
			if ($bill->isPendingPayment()) {
				$this->setPendingLinkedBills($billType, $billId);
				$bill->setPendingLinkedBills($this->getType(), $this->getId());
				$bill->setPendingCoveringAmount();
			}
		}
		$this->setPendingCoveringAmount();
		return $this;
	}

	public function detachPayingBill($billType, $id) {
		$paidBy = $this->getPaidByBills();
		$index = Billrun_Bill::findRelatedBill($paidBy, $billType, $id);
		if ($index > -1) {
			unset($paidBy[$index]);
			$this->updatePaidBy(array_values($paidBy));
			if ($billType == 'rec') {
				$this->removeFromWaitingPayments($id, $billType);
			}
		}
		$this->setPendingCoveringAmount();
		return $this;
	}
	
	public function detachPaidBill($billType, $id) {
		$pays = $this->getPaidBills();
		$index = Billrun_Bill::findRelatedBill($pays, $billType, $id);
		if ($index > -1) {
			unset($pays[$index]);
			$this->updatePays(array_values($pays));
		}
		$this->setPendingCoveringAmount();
		return $this;
	}

	protected function updatePaidBy($paidBy, $billId = null, $status = null, $billType = null) {
		if ($this->getDue() > 0 || $this->isRejection() || $this->isCancellation()) {
			$this->data['paid_by'] = $paidBy;
			$this->recalculatePaymentFields($billId, $status, $billType);
		}
	}
	
	protected function updatePays($pays, $billId = null) {
		if ($this->getDue() < 0) {
			$this->data['pays'] = $pays;
			$this->recalculatePaymentFields();
		}
	}

	public function attachPaidBill($billType, $billId, $amount, $bill) {
		$paymentRawData = $this->data->getRawData();
		if(!isset($paymentRawData['pays'])){
			$paymentRawData['pays'] = [];
		}
		$relatedBillId = Billrun_Bill::findRelatedBill($paymentRawData['pays'], $billType, $billId);
		if ($relatedBillId == -1) {
			Billrun_Bill::addRelatedBill($paymentRawData['pays'], $billType, $billId, $amount, $bill);
			if (isset($paymentRawData['pending'])) {
				if ($paymentRawData['pending'] === true) {
					$paymentRawData['pays'][array_key_last($paymentRawData['pays'])]['pending'] = true;
				}
			}
		} else {
			$paymentRawData['pays'][$relatedBillId]['amount'] += floatval($amount);
		}
		$this->data->setRawData($paymentRawData);
		$this->updateLeft();
		$this->setPendingCoveringAmount();
		$this->recalculatePaymentFields();
		return $this;
	}

	public function getPaidBills() {
		return isset($this->data['pays']) ? $this->data['pays'] : array();
	}

	public static function getNotRejectedOrCancelledQuery() {
		return array(
			'rejected' => array(
				'$ne' => TRUE,
			),
			'rejection' => array(
				'$ne' => TRUE,
			),
			'cancelled' => array(
				'$ne' => TRUE,
			),
			'cancel' => array(
				'$exists' => FALSE,
			),
			'is_denial' => array(
				'$ne' => TRUE,
			),
			'denied_by' => array(
				'$exists' => FALSE,
			),
		);
	}

	/**
	 * the balance of the accounts subject to collection (see getBalanceByAids)
	 *
	 * @param array $aids the accounts to check, empty - all
	 * @param float $minDebt the minimum debt, null - the configured one
	 * @param boolean $withCredit false - the accounts with at least the minimum debt, each with 'total' - its debt (the credit
	 *                            is ignored); true - every account with a balance, 'total' - its debt minus its credit
	 *                            (negative - in credit), the minimum debt is not applied
	 *
	 * @return array aid => ['aid', 'total']
	 */
	public static function getContractorsInCollection($aids = array(), $minDebt = null, $withCredit = false) {
		$account = Billrun_Factory::account();
		Billrun_Factory::log()->log("Pulling excluded/included accounts from/in collection, according to the configuration", Zend_Log::DEBUG);
		$exempted = $account->getExcludedFromCollection($aids);
		$subject_to = $account->getIncludedInCollection($aids);

		// white list exists but aids not included
		if (!is_null($subject_to) && empty($subject_to)) {
			return [];
		}
		// white list exists and aids included
		if (!is_null($subject_to) && !empty($subject_to)) {
			$aids = $subject_to;
		}
		
		
		if (!empty($aids)) {
			$aidsQuery = array('aid' => array('$in' => $aids));
		} else if (!empty($exempted)){
			$aidsQuery = array('aid' => array('$nin' => $aids));
		} else {
			$aidsQuery = array();
		}

		Billrun_Factory::log()->log("Calculating balance for the accounts that were found relevant for collection", Zend_Log::DEBUG);
		return static::getBalanceByAids($aidsQuery, true, !$withCredit, $minDebt);
	}

	public function getDueBeforeVat() {
		return isset($this->data['due_before_vat']) ? $this->data['due_before_vat'] : 0;
	}

	public static function getVatableLeftToPay($aid) {
		$billsColl = Billrun_Factory::db()->billsCollection();
		$query = array(
			'$match' => array(
				'aid' => $aid,
				'vatable_left_to_pay' => array(
					'$exists' => TRUE,
				)
			),
		);
		$group = array(
			'$group' => array(
				'_id' => 1,
				'vatable_left_to_pay' => array(
					'$sum' => '$vatable_left_to_pay',
				),
			),
		);
		$results = $billsColl->aggregate($query, $group);
		if ($results) {
			return $results[0]['vatable_left_to_pay'];
		} else {
			return 0;
		}
	}

	public function getLeftToPay() {
		return floatval($this->getDue() - $this->getPaidAmount());
	}

	public function isPaid() {
		return abs($this->getDue()) <= ($this->getPaidAmount() + static::precision);
	}
	
	public static function pay($method, $paymentsArr, $options = array()) {
		$involvedAccounts = $payments = array();
		if (in_array($method, array('automatic', 'cheque', 'wire_transfer', 'cash', 'credit', 'write_off', 'debit', 'installment_agreement', 'merge_installments'))) {
			$className = Billrun_Bill_Payment::getClassByPaymentMethod($method);
			foreach ($paymentsArr as $rawPayment) {
				$aid = intval($rawPayment['aid']);
				$dir = Billrun_Util::getFieldVal($rawPayment['dir'], null);			
				if (in_array($dir, array('fc', 'tc')) || is_null($dir)) { // attach invoices to payments and vice versa
					if (!empty($rawPayment['pays'])) {
						if (!empty($rawPayment['pays']['inv'])) {
							$paidInvoices = $rawPayment['pays']['inv']; // currently it is only possible to specifically pay invoices only and not payments
							$invoices = Billrun_Bill_Invoice::getInvoices(array('aid' => $aid, 'invoice_id' => array('$in' => Billrun_Util::verify_array(array_keys($paidInvoices), 'int'))));
							if (count($invoices) != count($paidInvoices)) {
								throw new Exception('Unknown invoices for account ' . $aid);
							}
							if (($rawPayment['amount'] - array_sum($paidInvoices)) <= -Billrun_Bill::precision) {
								throw new Exception($aid . ': Total to pay is less than the subtotals');
							}
							foreach ($invoices as $invoice) {
								$invoiceObj = Billrun_Bill_Invoice::getInstanceByData($invoice);
								if ($invoiceObj->isPaid()) {
									throw new Exception('Invoice ' . $invoiceObj->getId() . ' already paid');
								}
								if (!is_numeric($rawPayment['pays']['inv'][$invoiceObj->getId()])) {
									throw new Exception('Illegal amount ' . $rawPayment['pays']['inv'][$invoiceObj->getId()] . ' for invoice ' . $invoiceObj->getId());
								} else {
									$invoiceAmountToPay = floatval($paidInvoices[$invoiceObj->getId()]);
								}
								if ((($leftToPay = $invoiceObj->getLeftToPay()) < $invoiceAmountToPay) && (number_format($leftToPay, 2) != number_format($invoiceAmountToPay, 2))) {
									throw new Exception('Invoice ' . $invoiceObj->getId() . ' cannot be overpaid');
								}
								$updateBills['inv'][$invoiceObj->getId()] = $invoiceObj;
							}
						}
						if (!empty($rawPayment['pays']['rec'])) {
							$paidInvoices = $rawPayment['pays']['rec'];
							$invoices = Billrun_Bill_Payment::queryPayments(array('aid' => $aid, 'txid' => array('$in' => array_keys($paidInvoices))));
							if (count($invoices) != count($paidInvoices)) {
								throw new Exception('Unknown payments for account ' . $aid);
							}
							if (($rawPayment['amount'] - array_sum($paidInvoices)) <= -Billrun_Bill::precision) {
								throw new Exception($aid . ': Total to pay is less than the subtotals');
							}
							foreach ($invoices as $invoice) {
								$invoiceObj = Billrun_Bill_Payment::getInstanceByData($invoice);
								if ($invoiceObj->isPaid()) {
									throw new Exception('Payment ' . $invoiceObj->getId() . ' already paid');
								}
								if (!is_numeric($rawPayment['pays']['rec'][$invoiceObj->getId()])) {
									throw new Exception('Illegal amount ' . $rawPayment['pays']['rec'][$invoiceObj->getId()] . ' for payment ' . $invoiceObj->getId());
								} else {
									$invoiceAmountToPay = floatval($paidInvoices[$invoiceObj->getId()]);
								}
								if ((($leftToPay = $invoiceObj->getLeftToPay()) < $invoiceAmountToPay) && (number_format($leftToPay, 2) != number_format($invoiceAmountToPay, 2))) {
									throw new Exception('Payment ' . $invoiceObj->getId() . ' cannot be overpaid');
								}
								$updateBills['rec'][$invoiceObj->getId()] = $invoiceObj;
							}
						}
					} else if (!empty($rawPayment['paid_by'])) {
						if (!empty($rawPayment['paid_by']['inv'])) {
							$paidBy = $rawPayment['paid_by']['inv'];
							$invoices = Billrun_Bill_Invoice::getInvoices(array('aid' => $aid, 'invoice_id' => array('$in' => Billrun_Util::verify_array(array_keys($paidBy), 'int'))));
							if (count($invoices) != count($paidBy)) {
								throw new Exception('Unknown invoices for account ' . $aid);
							}
							if (($rawPayment['amount'] - array_sum($paidBy)) <= -Billrun_Bill::precision) {
								throw new Exception($aid . ': Total to pay is less than the subtotals');
							}
							foreach ($invoices as $invoice) {
								$invoiceObj = Billrun_Bill_Invoice::getInstanceByData($invoice);
								if (!is_numeric($rawPayment['paid_by']['inv'][$invoiceObj->getId()])) {
									throw new Exception('Illegal amount ' . $rawPayment['paid_by']['inv'][$invoiceObj->getId()] . ' for invoice ' . $invoiceObj->getId());
								} else {
									$invoiceAmountToPay = floatval($paidBy[$invoiceObj->getId()]);
								}
								if ((($left = $invoiceObj->getLeft()) < $invoiceAmountToPay) && (number_format($left, 2) != number_format($invoiceAmountToPay, 2))) {
									throw new Exception('Invoice ' . $invoiceObj->getId() . ' Credit was exhausted when paying bills');
								}
								$updateBills['inv'][$invoiceObj->getId()] = $invoiceObj;
							}
						}
						if (!empty($rawPayment['paid_by']['rec'])) {
							$paidBy = $rawPayment['paid_by']['rec'];
							$invoices =  Billrun_Bill_Payment::queryPayments(array('aid' => $aid, 'txid' => array('$in' => array_keys($paidBy))));
							if (count($invoices) != count($paidBy)) {
								throw new Exception('Unknown payments for account ' . $aid);
							}
							if (($rawPayment['amount'] - array_sum($paidBy)) <= -Billrun_Bill::precision) {
								throw new Exception($aid . ': Total to pay is less than the subtotals');
							}
							foreach ($invoices as $invoice) {
								$invoiceObj = Billrun_Bill_Payment::getInstanceByData($invoice);
								if (!is_numeric($rawPayment['paid_by']['rec'][$invoiceObj->getId()])) {
									throw new Exception('Illegal amount ' . $rawPayment['paid_by']['rec'][$invoiceObj->getId()] . ' for payment ' . $invoiceObj->getId());
								} else {
									$invoiceAmountToPay = floatval($paidBy[$invoiceObj->getId()]);
								}
								if ((($left = $invoiceObj->getLeft()) < $invoiceAmountToPay) && (number_format($left, 2) != number_format($invoiceAmountToPay, 2))) {
									throw new Exception('Payment ' . $invoiceObj->getId() . ' Credit was exhausted when paying bills');
								}
								$updateBills['rec'][$invoiceObj->getId()] = $invoiceObj;
							}	
						}
					} else if ($rawPayment['dir'] == 'fc') {
						$leftToSpare = floatval($rawPayment['amount']);
						$sort = array(
							'urt' => 1,
						);
						$unpaidBills = Billrun_Bill::getUnpaidBills(array('aid' => $aid), $sort);
						foreach ($unpaidBills as $rawUnpaidBill) {
							$unpaidBill = Billrun_Bill::getInstanceByData($rawUnpaidBill);
							$invoiceAmountToPay = min($unpaidBill->getLeftToPay(), $leftToSpare);
							if ($invoiceAmountToPay) {
								$billType = $unpaidBill->getType();
								$billId = $unpaidBill->getId();
								$leftToSpare -= $rawPayment['pays'][$billType][$billId] = $invoiceAmountToPay;
								$updateBills[$billType][$billId] = $unpaidBill;
							}
						}
					} else if ($rawPayment['dir'] == 'tc') {
						$leftToSpare = floatval($rawPayment['amount']);
						$sort = array(
							'urt' => 1,
						);
						$overPayingBills = Billrun_Bill::getOverPayingBills(array('aid' => $aid), $sort);
						foreach ($overPayingBills as $overPayingBill) {
							$credit = min($overPayingBill->getLeft(), $leftToSpare);
							if ($credit) {
								$billType = $overPayingBill->getType();
								$billId = $overPayingBill->getId();
								$leftToSpare -= $rawPayment['paid_by'][$billType][$billId] = $credit;
								$updateBills[$billType][$billId] = $overPayingBill;
							}
						}
					}
				}
				$involvedAccounts[] = $aid;
				if (!empty($options['file_based_charge']) && isset($options['log_stamp'])) {
					$rawPayment['log_stamp'] = $options['log_stamp'];
				}
				if (!empty($options['file_based_charge']) && isset($options['batch_id'])) {
					$rawPayment['batch_id'] = $options['batch_id'];
				}
				if (!empty($options['file_based_charge']) && isset($options['process_time'])) {
					$rawPayment['process_time'] = $options['process_time'];
				}
				if (!empty($options['file_based_charge']) && isset($options['file'])) {
					$rawPayment['file'] = $options['file'];
				}
				$payments[] = new $className($rawPayment);
			}
			$res = Billrun_Bill_Payment::savePayments($payments);
			if ($res && isset($res['ok']) && $res['ok']) {
				if (isset($options['payment_gateway']) && $options['payment_gateway']) {
					$responsesFromGateway = array();
					$paymentSuccess = array();
					foreach ($payments as $payment) {
						$gatewayDetails = $payment->getPaymentGatewayDetails();
						$gatewayName = $gatewayDetails['name'];
						$gatewayInstanceName = $gatewayDetails['instance_name'];
						$gateway = Billrun_PaymentGateway::getInstance($gatewayInstanceName);
						if (is_null($gateway)) {
							Billrun_Factory::log("Illegal payment gateway object", Zend_Log::ALERT);
						} else {
							Billrun_Factory::log("Paying bills through " . $gatewayName, Zend_Log::INFO);
							Billrun_Factory::log("Charging payment gateway details: " . "name=" . $gatewayName . ", amount=" . $gatewayDetails['amount'] . ', charging account=' . $aid, Zend_Log::DEBUG);
						}
						if (empty($options['single_payment_gateway'])) {
							try {
								$payment->setPending(true);
								$addonData = array('aid' => $payment->getAid(), 'txid' => $payment->getId());
								$paymentStatus = $gateway->makeOnlineTransaction($gatewayDetails, $addonData);
							} catch (Exception $e) {
								$payment->setGatewayChargeFailure($e->getMessage());
								$responseFromGateway = array('status' => $e->getCode(), 'stage' => "Rejected");
								Billrun_Factory::log('Failed to pay bill: ' . $e->getMessage(), Zend_Log::ALERT);
								continue;
							}
						} else {
							$paymentStatus = array(
								'status' => $payment->getSinglePaymentStatus(),
								'additional_params' => isset($options['additional_params']) ? $options['additional_params'] : array()
							);
							if (empty($paymentStatus['status'])) {
								throw new Exception("Missing status from gateway for single payment");
							}
						}
						$responseFromGateway = Billrun_PaymentGateway::checkPaymentStatus($paymentStatus['status'], $gateway, $paymentStatus['additional_params']);
						$txId = $gateway->getTransactionId();
						$payment->updateDetailsForPaymentGateway($gatewayName, $txId);
						$paymentSuccess[] = $payment;
						$responsesFromGateway[$txId] = $responseFromGateway;
					}
				} else {
					$paymentSuccess = $payments;
				}
				foreach ($paymentSuccess as $payment) {
					$paymantData = $payment->getRawData();
					$transactionId = isset($paymantData['payment_gateway']['transactionId']) ? $paymantData['payment_gateway']['transactionId'] : null;
					if (isset($paymantData['payment_gateway']) && empty($transactionId)) {
						throw new Exception('Illegal transaction id for aid ' . $paymantData['aid'] . ' in response from ' . $gatewayName);
					}
					if ($payment->getDir() == 'fc') {
						foreach ($payment->getPaidBills() as $bill) {
								if (isset($options['file_based_charge']) && $options['file_based_charge']) {
									$payment->setPending(true);
								}
								if (isset($responsesFromGateway[$transactionId]) && $responsesFromGateway[$transactionId]['stage'] != 'Pending') {
									$payment->setPending(false);
								}
							$updateBills[$bill['type']][$bill['id']]->attachPayingBill($payment, $bill['amount'], empty($responsesFromGateway[$transactionId]['stage']) ? 'Completed' : $responsesFromGateway[$transactionId]['stage'])->save();
						}
					} else if ($payment->getDir() == 'tc') {
						foreach ($payment->getPaidByBills() as $bill) {
								if (isset($options['file_based_charge']) && $options['file_based_charge']) {
									$payment->setPending(true);
								}
								if (isset($responsesFromGateway[$transactionId]) && $responsesFromGateway[$transactionId]['stage'] != 'Pending') {
									$payment->setPending(false);
								}
							$updateBills[$bill['type']][$bill['id']]->attachPaidBill($payment->getType(), $payment->getId(), $bill['amount'], $payment->getRawData())->save();
						}
					} else {
						Billrun_Bill::payUnpaidBillsByOverPayingBills($payment->getAccountNo());
					}

					$involvedAccounts = array_unique($involvedAccounts);
					if (!empty($gatewayDetails)) {
						$gatewayAmount = isset($gatewayDetails['amount']) ? $gatewayDetails['amount'] : $gatewayDetails['transferred_amount'];
					}
					if (!empty($responsesFromGateway[$transactionId]) && $responsesFromGateway[$transactionId]['stage'] == 'Completed' && ($gatewayAmount < (0 - Billrun_Bill::precision))) {
						Billrun_Factory::dispatcher()->trigger('afterRefundSuccess', array($payment->getRawData()));
					}
					if (!empty($responsesFromGateway[$transactionId]) && $responsesFromGateway[$transactionId]['stage'] == 'Completed' && ($gatewayAmount > (0 + Billrun_Bill::precision))) {
						Billrun_Factory::dispatcher()->trigger('afterChargeSuccess', array($payment->getRawData()));
					}
					if (empty($responsesFromGateway[$transactionId]) && !isset($options['file_based_charge']) && $payment->getDue() > 0) { // offline payment
						Billrun_Factory::dispatcher()->trigger('afterChargeSuccess', array($payment->getRawData()));
					}
				}
			} else {
				throw new Exception('Error encountered while saving the payments');
			}
		} else {
			throw new Exception('Unknown payment method');
		}
		if (isset($options['payment_gateway'])) {
			return array('payment' => $payments, 'response' => $responsesFromGateway);
		} else {
			return $payments;
		}
	}

	protected function calcPaidStatus($billId = null, $status = null, $billType = null) {
		if (is_null($billId) || is_null($status)){
			return;
		}
		switch ($status) {
			case 'Rejected':
				$result = '0';
				$this->removeFromWaitingPayments($billId, $billType);
				break;

			case 'Completed':
				$pending = $this->data['waiting_payments'];
				if (!empty($pending)) {
					$this->removeFromWaitingPayments($billId, $billType);
					$result = count($this->data['waiting_payments']) ? '2' : ($this->isPaid() ? '1' : '0');
				}
				else {
					$result = $this->isPaid() ? '1' : '0'; 
				}
				break;

			case 'Pending':
				$result = '2';
				break;
			default:
				$result = '0';
				break;
		}
		
		return $result;
	}
	
	protected function addToWaitingPayments($billId, $billType) {
		if ($billType == 'inv') {
			return;
		}
		$waiting_payments = isset($this->data['waiting_payments']) ? $this->data['waiting_payments'] : array();
		array_push($waiting_payments, $billId);
		$this->data['waiting_payments'] = array_unique($waiting_payments);
	}
	
	protected function setPendingLinkedBills($billType, $billId) {
		$paidBy = $this->getPaidByBills();
		$index = Billrun_Bill::findRelatedBill($paidBy, $billType, $billId);
		if ($index > -1) {
			$paidBy[$index]['pending'] = true;
			$this->data['paid_by'] = array_values($paidBy);
		} else {
			$pays = $this->getPaidBills();
			$index = Billrun_Bill::findRelatedBill($pays, $billType, $billId);
			if ($index > -1) {
				$pays[$index]['pending'] = true;
				$this->data['pays'] = array_values($pays);
			}
		}
	}

	protected function unsetPendingLinkedBills($billType, $billId) {
		$paidBy = $this->getPaidByBills();
		$index = Billrun_Bill::findRelatedBill($paidBy, $billType, $billId);
		if ($index > -1) {
			unset($paidBy[$index]['pending']);
			$this->data['paid_by'] = array_values($paidBy);
		} else {
			$pays = $this->getPaidBills();
			$index = Billrun_Bill::findRelatedBill($pays, $billType, $billId);
			if ($index > -1) {
				unset($pays[$index]['pending']);
				$this->data['pays'] = array_values($pays);
			}
		}
	}
	
	/**
	 * This method assumes paid_by / pays field are already updated with the correct pending status
	 */
	protected function setPendingCoveringAmount() {
		$this->data['pending_covering_amount'] = 0;
		foreach (array('pays', 'paid_by') as $key) {
			if (isset($this->data[$key])) {
				$this->data['pending_covering_amount'] += array_sum(array_column(array_filter($this->data[$key], array($this, 'isPendingLink')), 'amount'));
			}
		}
	}

	protected function isPendingLink($link) {
		return !empty($link['pending']);
	}

	protected function addToRejectedPayments($billId, $billType) {
		if ($billType == 'inv') {
			return;
		}
		$rejectedPayments = isset($this->data['past_rejections']) ? $this->data['past_rejections'] : array();
		array_push($rejectedPayments, $billId);
		$this->data['past_rejections'] = $rejectedPayments;
	}

	protected function removeFromWaitingPayments($billId, $billType) {
		if ($billType == 'rec') {
			$pending = isset($this->data['waiting_payments']) ? $this->data['waiting_payments'] : array();
			$key = array_search($billId, $pending);
			if ($key !== false) {
				unset($pending[$key]);
			}
			$this->data['waiting_payments'] = $pending;
			$this->unsetPendingLinkedBills($billType, $billId);
		}
	}

	public function updatePendingBillToConfirmed($billId, $status, $billType) {
		$paidBy = $this->getPaidByBills();
		$this->updatePaidBy($paidBy, $billId, $status, $billType);
		return $this;
	}
	
	public function isPendingPayment() {
		return (isset($this->data['pending']) && $this->data['pending']);
	}
	
	public static function getBillsAggregateValues($filters = array(), $payMode = 'one_payment', $limit = null, $afterGroupMatch = null) {
		$billsColl = Billrun_Factory::db()->billsCollection();
		$nonRejectedOrCanceled = Billrun_Bill::getNotRejectedOrCancelledQuery();
		$match = array('$match' => array());
		if (!empty($filters)) {
			$match['$match'] = $filters;
		}
		// $and (not array_merge) so the not-rejected/cancelled conditions never
		// overwrite a caller filter that uses one of the voided fields.
		$match['$match']['$and'][] = $nonRejectedOrCanceled;
		$match['$match']['$and'][] = array('$or' => array(
				array('charge.not_before' => array('$exists' => false)),
				array('charge.not_before' => array('$lt' => new Mongodloid_Date())),
		));
		$match['$match']['$and'][] = array('$or' => array(
				array('left_to_pay' => array('$gt' => 0)),
				array('left' => array('$gt' => 0)),
		));
		$pipelines[] = $match;
		
		$pipelines[] = array(
			'$addFields' => array(
				'method' => 'automatic',
				'unique_id' => array('$ifNull' => array('$invoice_id', '$txid')),
			),
		);
		$pipelines[] = array(
			'$addFields' => array(
				'method' => 'automatic',
				// We concatenate with an empty string to force everything to become a String type
				'unique_id_str' => array(
					'$concat' => array(
						array('$substr' => array(array('$ifNull' => array('$invoice_id', '$txid')), 0, -1)),
						""
					)
				),
			),
		);

		$pipelines[] = array(
			'$group' => self::getGroupByMode($payMode),
		);

		// Keyset pagination: resume strictly after the previous batch. See TransactionsRequest::getAlreadyLoadedQuery.
		if (!is_null($afterGroupMatch)) {
			$pipelines[] = array('$match' => $afterGroupMatch);
		}

		// The chargeability filter below (non-zero due, no suspend_debit) must run
		// BEFORE the $sort/$limit stages: with a $limit (max_records_per_batch) in
		// place, a group dropped only after the $limit would still consume a batch
		// slot, so the caller would get back a partial batch while chargeable
		// bills remain - and the batched loader (TransactionsRequest::load, which
		// keeps pulling only while a batch comes back full) would wrongly conclude
		// the bills are exhausted and stop charging early.
		$pipelines[] = array(
			'$project' => array(
				'_id' => 1,
				'suspend_debit' => 1,
				'type' => 1,
				'payment_method' => 1,
				'aid' => 1,
				'billrun_key' => 1,
				'lastname' => 1,
				'firstname' => 1,
				'bill_unit' => 1,
				'bank_name' => 1,
				'due_date'=> 1,
				'charge.not_before'=> 1,
				'source' => 1,
				'currency' => 1,
				'invoices' => 1,
				'left' => 1,
				'left_to_pay' => 1,
				'due' => array('$subtract' => array('$left_to_pay', '$left')),
				'invoice_id' => 1,
				'txid' => 1,
				'unique_id' => 1,
				'unique_id_str' => 1,
			),
		);
		
		$pipelines[] = array(
			'$match' => array(
				'$or' => array(
					array('due' => array('$gt' => Billrun_Bill::precision)),
					array('due' => array('$lt' => -Billrun_Bill::precision)),
				),
				'suspend_debit' => NULL,
			),
		);

		// Order by the max invoice_id / txid (unique_id_str) of the group, newest
		// first. txid is left zero-padded (leading '0') while invoice_id is an
		// unpadded number (leading '1'-'9'), so this also keeps invoice groups
		// ahead of txid groups without an explicit 'type' key. invoice_id and txid
		// are each unique auto-increment sequences, so unique_id_str is a total
		// order on its own - which the keyset pagination above relies on.
		$pipelines[] = [
			'$sort' => array('unique_id_str' => -1)
		];
		if(!is_null($limit)){
			$pipelines[] = array(
				'$limit' => $limit
			);
		}

		
		$res = $billsColl->aggregateWithOptions($pipelines, ['allowDiskUse' => true]);
		return $res;
	}

	protected static function getGroupByMode($mode = false) {
		$group = array(
				'_id' => '$aid',
				'suspend_debit' => array(
					'$first' => '$suspend_debit',
				),
				'type' => array(
					'$first' => '$type',
				),
				'payment_method' => array(
					'$first' => '$method',
				),
				'aid' => array(
					'$first' => '$aid',
				),
				'billrun_key' => array(
					'$first' => '$billrun_key',
				),
				'lastname' => array(
					'$first' => '$lastname',
				),
				'firstname' => array(
					'$first' => '$firstname',
				),
				'bill_unit' => array(
					'$first' => '$bill_unit',
				),
				'bank_name' => array(
					'$first' => '$bank_name',
				),
				'due_date' => array(
					'$first' => '$due_date',
				),
				'source' => array(
					'$first' => '$source',
				),
				'currency' => array(
					'$first' => '$currency',
				),
				'left_to_pay' => array(
					'$sum' => '$left_to_pay',
				),
				'left' => array(
					'$sum' => '$left',
				),
				'invoices' => array(
					'$push' => array(
						'invoice_id' => '$invoice_id',
						'amount' => '$amount',
						'left' => '$left',
						'left_to_pay' => '$left_to_pay',
						'txid' => '$txid',
						'type' => '$type',
                                                'invoice_date' => '$invoice_date',
                                                'urt' => '$urt'
					)
				),
				// max invoice_id / txid (as string) of the grouped bills - used to
				// order the aggregate result for both pay modes.
				'unique_id_str' => array(
					'$max' => '$unique_id_str',
				),
			);
		if ($mode == 'multiple_payments') {
			$group['_id'] = '$unique_id';
			$group['unique_id'] = array('$first' => '$unique_id');
		}
			
		return $group;
	}
	protected function setDueDate($dueDate) {
		$this->data['due_date'] = $dueDate;
	}
	/**
	 * Function that return bills with method = "installment_agreement", by chosen conditions.
	 * @param type $aid - account id.
	 * @param type $dueDateStartBillrunKey - billrun key, to find bills that their due date is after it's beginning.
	 * @param type $dueDateEndBillrunKey - billrun key, to find bills that their due date is before it's beginning.
	 * @param type $type - bill type, 'rec' by default.
	 * @param type $urtStartBillrunKey - billrun key, to find bills that their urt is after it's beginning.
	 * @param type $urtEndBillrunKey - billrun key, to find bills that their urt is before it's beginning.
	 * @return type
	 */
	public static function getInstallmentsByKeysRangeAndMethod($aid, $dueDateStartBillrunKey, $dueDateEndBillrunKey, $type = 'rec', $urtStartBillrunKey = "197101", $urtEndBillrunKey = "999901") {
		$startBillrun = new Billrun_DataTypes_CycleTime($dueDateStartBillrunKey);
		$endBillrun = new Billrun_DataTypes_CycleTime($dueDateEndBillrunKey);
		$query['method'] = 'installment_agreement';
		$query['type'] = $type;
		$query['aid'] = $aid;
		$query['urt'] = array('$gte' => new Mongodloid_Date(Billrun_Billingcycle::getStartTime($urtStartBillrunKey)),
                              '$lte' => new Mongodloid_Date(Billrun_Billingcycle::getStartTime($urtEndBillrunKey)));
		$query['due_date'] = array('$gte' => new Mongodloid_Date($startBillrun->start()), '$lt' => new Mongodloid_Date($endBillrun->start()));
		return self::getBills($query);
	}
	
	public function updatePastRejectionsOnProcessingFiles() {
		foreach ($this->getPaidBills() as $bill) {
			$bill = Billrun_Bill::getInstanceByTypeAndid($bill['type'], $bill['id']);
				$bill->addToRejectedPayments($this->getId(), $this->getType());
				$bill->save();
		}
	}
	
	public function getBillMethod() {
		if (empty($this->method)) {
			return null;
		}
		return $this->method;
	}
	
	/**
	 * Function to get the debt or the credit balance, of all the accounts that are in collection, by aids (aids list or query).
	 * @param array $aids - array of aids, or query array on "aid" field in bill
	 * @param boolean $is_aids_query - true if "$aids" variable is query, true if it's a list of specific aids.
	 * @param boolean $only_debts - true if we want to get all the accounts that are in collection, with their debts
	 * (if they have credit balance they will not show) otherwise show also get all the accounts that are in collection that they have credit/debt
	 * @param $min_debt - minimum debt amount can be sent - and it will override the collection configured minimum debt
         * @return 
	 */
	public static function getBalanceByAids($aids = array(), $is_aids_query = false, $only_debts = false, $min_debt = null) {
		$billsColl = Billrun_Factory::db()->billsCollection();
		$account_query = !empty($aids) ? (!$is_aids_query ? array('aid' => array('$in' => $aids)) : $aids) : [];
	
		$rejection_required_aids = static::getRejectionRequiredAids($account_query);
		Billrun_Factory::log()->log("Building aggregate query", Zend_Log::DEBUG);
		$nonRejectedOrCanceled = Billrun_Bill::getNotRejectedOrCancelledQuery();
		$match = array(
			'$match' => $nonRejectedOrCanceled,
		);
		$match['$match']['$or'] = array(
			array('left' => array('$exists' => true, '$ne' => 0)),
			array('left_to_pay' => array('$exists' => true, '$ne' => 0)), 
			array(
        '$and' => array(
            array('paid' => array('$in' => array('2', 2))),
            array('due' => array('$gt' => 0))
        )
    	)
		);
		if (!empty($aids)) {
			$match['$match']['aid'] = $is_aids_query ? $aids['aid'] : array('$in' => $aids);
		}
		$project = array(
			'$project' => array(
				'rejection_required' => array('$cond' => array(array('$in' => array('$aid', $rejection_required_aids)), true, false)),
				'past_rejections' => array('$cond' => array(array('$and' => array(array('$ifNull' => array('$past_rejections', false)), array('$ne' => array('$past_rejections', [])))), true, false)),
				'paid' => array('$cond' => array(array('$in' => array('$paid', array(false, '0', 0))), false, true)),
				'valid_due_date' => array('$cond' => array(array('$and' => array(array('$ne' => array('$due_date', null)), array('$lt' => array('$due_date', new Mongodloid_Date())))), true, false)),
				'aid' => 1,
				'left_to_pay' => 1,
				'left' => 1                              
			)
		);
                
                    $project['$project']['pending'] = array('$cond' => array(array('$in' => array('$paid', array('2', 2))), true, false));
                    $project['$project']['pending_covering_amount'] = 1;

		$addFields = array(
			'$addFields' => array(
				'total_debt_valid_cond' => array('$and' => array(array('$and' => array(
								array('$eq' => array('$rejection_required', true)),
								array('$ne' => array('$past_rejections', false)))), array('$and' => array(
								array('$eq' => array('$valid_due_date', true)),
								array('$eq' => array('$paid', false))))
					)
				),
				'total_debt_invalid_cond' => array('$and' => array(
						array('$and' => array(
								array('$eq' => array('$rejection_required', false)),
								array('$eq' => array('$valid_due_date', true)))),
						array('$eq' => array('$paid', false))
					)
				),
				'total_credit_cond' => array(
					'$cond' => array(array('$and' => array(array('$ne' => array('$left', null)), array('$eq' => array('$valid_due_date', true)))), true, false)
				),
			)
		);
               
                    $addFields['$addFields']['total_pending_debt_valid_cond'] = array('$and' => array(array('$and' => array(
                                                        array('$eq' => array('$rejection_required', true)),
                                                        array('$ne' => array('$past_rejections', false)))), array('$and' => array(
                                                        array('$eq' => array('$valid_due_date', true)),
                                                        array('$eq' => array('$pending', true))))
                                )
                        );
                    $addFields['$addFields']['total_pending_debt_invalid_cond'] = array('$and' => array(
						array('$and' => array(
								array('$eq' => array('$rejection_required', false)),
								array('$eq' => array('$valid_due_date', true)))),
						array('$eq' => array('$pending', true))
					)
				);
                
		$group = array(
			'$group' => array(
				'_id' => '$aid',
				'total_debt_valid' => array(
					'$sum' => array(
						'$cond' => array(array('$eq' => array('$total_debt_valid_cond', true)), '$left_to_pay', 0)
					),
				),
				'total_debt_invalid' => array(
					'$sum' => array(
						'$cond' => array(array('$eq' => array('$total_debt_invalid_cond', true)), '$left_to_pay', 0)
					),
				),
				'total_credit' => array(
					'$sum' => array(
						'$cond' => array(array('$eq' => array('$total_credit_cond', true)), array('$multiply' => array('$left', -1)), 0)
					),
				),
			),
		);
                
                    $group['$group']['total_pending_debt_valid'] = array(
                                '$sum' => array(
												'$cond' => array(array('$eq' => array('$total_pending_debt_valid_cond', true)), array('$add' => array('$pending_covering_amount', '$left_to_pay')), 0)
                                ),
                        );
                    $group['$group']['total_pending_debt_invalid'] = array(
                                '$sum' => array(
												'$cond' => array(array('$eq' => array('$total_pending_debt_invalid_cond', true)), array('$add' => array('$pending_covering_amount', '$left_to_pay')), 0)
                                ),
                        );
                
		$project3 = array(
			'$project' => array(
				'_id' => 0,
				'aid' => '$_id',
			),
		);
		if ($only_debts) {			              
      $project3['$project']['total'] = array('$add'=> array(array('$add' => array(array('$add' => array('$total_debt_valid', '$total_debt_invalid')), '$total_pending_debt_valid')),'$total_pending_debt_invalid'));
			$minBalance = is_null($min_debt) ? Billrun_Factory::config()->getConfigValue('collection.settings.min_debt', Billrun_Collection::DEFAULT_MIN_DEBT) : $min_debt;
			$minBalance = floatval(!is_numeric($minBalance) ? Billrun_Collection::DEFAULT_MIN_DEBT : $minBalance);
			$match2 = array(
				'$match' => array(
					'total' => array(
						'$gte' => $minBalance
					)
				)
			);
		} else {			
                            $project3['$project']['total'] =  array('$add'=>array(array('$add' => array(array('$add' => array(array('$add' => array('$total_debt_valid', '$total_debt_invalid')), '$total_pending_debt_valid')), '$total_pending_debt_invalid')), '$total_credit'));
                        $match2 = array(
				'$match' => array(
					'total' => array(
						'$ne' => 0
					)
				)
			);
		}
		$results = iterator_to_array($billsColl->aggregateWithOptions([$match, $project, $addFields, $group, $project3, $match2], ['allowDiskUse' => true]));
		Billrun_Factory::log()->log("Combining bills to aids", Zend_Log::DEBUG);
		return array_combine(array_map(function($ele) {
				return $ele['aid'];
			}, $results), $results);
	}

	protected static function getRejectionRequiredAids($account_query){
		$account = Billrun_Factory::account();
		$currentAccounts = [];
		$rejection_required_conditions = Billrun_Factory::config()->getConfigValue("collection.settings.rejection_required.conditions.customers", null);
		if (is_null($rejection_required_conditions)) {
			Billrun_Factory::log()->log("Rejection required conditions are not configured - no accounts require rejection in order to be in collection", Zend_Log::DEBUG);
			return [];
		}
		$rejectionQuery = $account->convertConditionsToAccountQuery($rejection_required_conditions);
		$billsFields = Billrun_Factory::config()->getConfigValue("collection.settings.rejection_required.bills_queries.fields", ['aid']);
		$loadFromBills = true;
		foreach(array_merge($rejectionQuery, $account_query) as $queryKey => $field){
			if(!in_array($queryKey, $billsFields)) {	
				$loadFromBills = false;
				break;
			}
		}
		
		if($loadFromBills){
			if(!empty($account_query)){
				$rejectionQuery = !empty($rejectionQuery) ? array('$and' => array($account_query, $rejectionQuery)) : $account_query;
			}
			Billrun_Factory::log()->log("Pulling the bills of accounts that require rejection in order to be in collection", Zend_Log::DEBUG);
			$rejection_required_aids = Billrun_Factory::db()->billsCollection()->distinct('aid', $rejectionQuery) ?: [];
		}else{
			if(!empty($account_query)){
				$rejectionQuery = array_merge_recursive($account_query, $rejectionQuery);
			}
			Billrun_Factory::log()->log("Pulling the accounts that require rejection in order to be in collection", Zend_Log::DEBUG);
			$currentAccounts = $account->loadAccountsForQuery($rejectionQuery);
			$currentAccounts = empty($currentAccounts) ? [] : $currentAccounts;
			$rejection_required_aids = array_column(array_map(function($account) {
					return $account->getRawData();
				}, $currentAccounts), 'aid') ?? [];
		}
		Billrun_Factory::log()->log("Pulled " . count($rejection_required_aids) . " accounts that require rejection in order to be in collection.", Zend_Log::DEBUG);
		return $rejection_required_aids;
	}
	
	protected function setChargeNotBefore($chargeNotBefore) {
		$rawData = $this->getRawData();
		$rawData['charge']['not_before'] = $chargeNotBefore;
		$this->setRawData($rawData);
	}
	
	public static function getDistinctBills($query, $distinctField) {
		if (empty($distinctField)) {
			Billrun_Factory::log("Billrun_Bill: no field to distinct by was passed", Zend_Log::ALERT);
			return false;
		}
		$billsColl = Billrun_Factory::db()->billsCollection();
		return $billsColl->distinct($distinctField, $query);
	}
	
	/**
	 * Function that returns bills that are payments, Within billrun keys range 
	 * @param type $aid
	 * @param type $urtStartBillrunKey - billrun key, to find bills that their urt is after it's beginning.
	 * @param type $urtEndBillrunKey - billrun key, to find bills that their urt is before it's beginning.
	 * @param type $method - array of methods - optional
	 * @return type
	 */
	public static function getPaymentsByKeysRange ($aid, $urtStartBillrunKey = "197001", $urtEndBillrunKey = "999901", $method = []) {
		$startUrt = new Billrun_DataTypes_CycleTime($urtStartBillrunKey);
		$endUrt = new Billrun_DataTypes_CycleTime($urtEndBillrunKey);
		$query['aid'] = $aid;
		$query['urt'] = array('$gte' => new Mongodloid_Date(Billrun_Billingcycle::getStartTime($urtStartBillrunKey)),
                              '$lte' => new Mongodloid_Date(Billrun_Billingcycle::getStartTime($urtEndBillrunKey)));
		$query['method'] = array('$ne' => 'installment_agreement');
		$query['type'] = 'rec';
		$query = array_merge($query, Billrun_Bill::getNotRejectedOrCancelledQuery(), Billrun_Bill_Payment::getNotWaitingPaymentsQuery());
		if (!empty($method)) {
			$query['method']['$in'] = $method;
		}
		return self::getBills($query);
	}

	/**
	 * Function to set custom fields in the paymet objects
	 * @param array $fields - array of "field path" => "field value" (field valut can be an array) to insert.
	 * @param boolean $mergeToExistingArray - array of fields names - for fields that their path leads to an array that needs
	 * to be merge with the given "field_value" - which have to be an array in this case as well. 
	 */
	public function setExtraFields($fields, $mergeToExistingArray = []) {
		if (empty($fields)) {
			return;
		}
		$paymentData = $this->getRawData();
		foreach ($fields as $path => $value) {
			$currentValue = Billrun_Util::getIn($paymentData, $path);
			if (!in_array($path, $mergeToExistingArray) || empty($currentValue)
				|| !is_array($currentValue) || !is_array($value)) {
				Billrun_Util::setIn($paymentData, $path, $value);
			} else {
				$merged = array_merge_recursive($currentValue, $value);
				$merged = array_map(function($v) {
					if (!is_array($v)) {
						return $v;
					}
					$unique = array_unique($v, SORT_REGULAR);
					return count($unique) === 1 ? reset($unique) : array_values($unique);
				}, $merged);
				// dedupe flat lists too (e.g. cpg_name): the same value written twice
				// per payment (at payment creation and again with the data line save)
				// must not stack, while genuinely different values still accumulate
				if ($merged === array_values($merged)) {
					$merged = array_values(array_unique($merged, SORT_REGULAR));
				}
				Billrun_Util::setIn($paymentData, $path, $merged);
			}
		}
		$this->setRawData($paymentData);
		$this->save();
	}
	
	/**
	 * Function that sets payment urt
	 * @param int $date - unix timestamp
	 */
	public function setUrt($date = null) {
		$this->data['urt'] = new Mongodloid_Date(!empty($date)? $date : time());
	}

	/**
	 * Function that sets payment process time
	 * @param int $date - unix timestamp to set as the process time.
	 */
	public function setProcessTime ($date = null) {
		$this->data['process_time'] = new Mongodloid_Date(!empty($date)? $date : time());
	}
	
	/**
	 * Function that sets deposit's freeze date
	 * @param int $date - unix timestamp
	 */
	public function setDepositFreezeDate ($date = null) {
		$this->data['freeze_date'] = new Mongodloid_Date(!empty($date)? $date : time());
	}
	
	/**
	 * will add a related/linked bill to an existing bill
	 * 
	 * @param array $relatedBills - the bills object to which we want to add a linked bill	
	 * @param srting $type - related bill's type. one of: "rec"/"inv"
	 * @param mixed $id - related bill's id
	 * @param float $amount - related bill's amount (calculated by left / left_to_pay fields)
         * @param array $relatedBill - the related bill
	 */
	public static function addRelatedBill(&$relatedBills, $type, $id, $amount, $relatedBill = []) {
		if (empty($relatedBills)) {
			$relatedBills = [];
		}
		$relatedBillDetails = [
			'type' => $type,
			'id' => $type === 'inv' ? intval($id) : $id,
			'amount' => floatval($amount)
		];
                if(isset($relatedBill['amount'])){
                    $relatedBillDetails['total_amount'] = $relatedBill['amount'];
                }
                if(($type === 'inv' && isset($relatedBill['invoice_date'])) || isset($relatedBill['urt'])){
                    $relatedBillDetails['date'] =  $type === 'inv' ?  $relatedBill['invoice_date'] : $relatedBill['urt'];
                }             
                $relatedBills[] = $relatedBillDetails;
	}
	
	/**
	 * get index of related bill, -1 if not found
	 * 
	 * @param array $relatedBills - array of related bills
	 * @param srting $type - related bill's type. one of: "rec"/"inv"
	 * @param mixed $id - related bill's id
	 */
	public static function findRelatedBill($relatedBills, $type, $id) {
		$id = $type === 'inv' ? intval($id) : $id;
		foreach ($relatedBills as $i => $bill) {
			if ($bill['type'] == $type && $bill['id'] == $id) {
				return $i;
			}
		}
		
		return -1;
	}
	
	/**
	 * get related bill
	 * 
	 * @param array $relatedBills - array of related bills
	 * @param srting $type - related bill's type. one of: "rec"/"inv"
	 * @param mixed $id - related bill's id
	 */
	public static function getRelatedBill($relatedBills, $type, $id) {
		$index = Billrun_Bill::findRelatedBill($relatedBills, $type, $id);
		return $index == -1 ? false : $relatedBills[$index];
	}
	
	/**
	 * get related bills 
	 * 
	 * @param array $relatedBills - array of related bills
	 * @param srting $type - related bill's type. one of: "rec"/"inv"
	 */
	public static function getRelatedBills($relatedBills, $type) {
		$ret = [];
		foreach ($relatedBills as $bill) {
			if ($bill['type'] == $type) {
				$ret[] = $bill;
			}
		}
		
		return $ret;
	}
	
	/**
	 * converts related bills (pays/paid_by) of given array
	 * 
	 * @param array $paymentParams
	 */
	public static function convertRelatedBills(&$paymentParams) {
		foreach (['pays', 'paid_by'] as $dir) {
			if (empty($paymentParams[$dir])) {
				continue;
			}
			if (!Billrun_Util::isAssoc($paymentParams[$dir])) { // already in the new format
				continue;
			}
			
			$newPaymentParam = [];
			foreach ($paymentParams[$dir] as $billType => $bills) {
				foreach ($bills as $billId => $amount) {                                       
					Billrun_Bill::addRelatedBill($newPaymentParam, $billType, $billId, $amount);
				}
			}
			
			$paymentParams[$dir] = $newPaymentParam;
		}
	}

	/**
	 * Function that will return true if the current payments linking should be chagned, because newer invoices/debt was paid before older pending one 
	 * @param int - urt - relative time 
	 */
	public static function shouldSwitchBillsLinks($aid, $urt = null) {
		if (empty($aid) || !is_numeric($aid)) {
			Billrun_Factory::log("Aid field is empty or not numeric in 'shouldSwitchBillsLinks function'. return false", Zend_Log::DEBUG);
			return false;
		}
		$switch_links_config = Billrun_Factory::config()->getConfigValue('bills.switch_links', false);
		if (!$switch_links_config) {
			return false;
		}
		$query = [
			'aid' => $aid,
			'urt' => array(
				'$lt' => new Mongodloid_Date(is_null($urt) ? time() : $urt)
			),
			'$or' => array(
				//Old unpaid bill
				array('left_to_pay' => ['$gt' => 0]),
				//Old bill paid by pending bill - check no 1
				array('pending_covering_amount' => ['$gt' => 0]),
				//Old bill paid by pending bill - check no 2
				array('waiting_payments' => ['$exists' => true, '$ne' => []],'paid_by' => ['$elemMatch' => ['pending' => true]])
			)
		];
		$query = array_merge($query, Billrun_Bill::getNotRejectedOrCancelledQuery());
		return count(static::getBills($query));
	}

	public function setBillData($data) {
		if (!is_array($data)) {
			return false;
		}
		$this->setRawData($data);
	}

	public function clearPaymentAfterDetachPaidBills() {
		$this->data['left'] = $this->getAmount();
		unset($this->data['pays']);
		return $this;
	}
}
