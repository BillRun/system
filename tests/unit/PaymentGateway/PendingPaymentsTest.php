<?php

/**
 * Unit tests for the pending payments of a CPF transactions request file (BRCD-3342):
 * - the query of the payments still waiting for confirmation of a request file
 * - the request files a transactions response file is linked with, as approval and / or rejection file (each once, empty stamps ignored)
 * - an unknown operation / missing stamp is refused before anything is loaded, by the API validation and by the run itself
 * Nothing here touches the DB.
 */
class PendingPaymentsTest extends \Codeception\Test\Unit {

	/**
	 * @var \UnitTester
	 */
	protected $tester;

	

	/**
	 * label => [[request file stamp, response stage] of the response file's bills (in order), expected request file stamp => kinds]
	 */
	protected function getRelatedRequestFilesTests() {
		$approval = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::APPROVE_PENDING_PAYMENTS;
		$rejection = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::REJECT_PENDING_PAYMENTS;
		$completed = 'Completed';
		$rejected = 'Rejected';
		return array(
			'no bills' => array(array(), array()),
			'approval file' => array(array(array('stamp_a', $completed), array('stamp_a', $completed)), array('stamp_a' => array($approval))),
			'rejection file' => array(array(array('stamp_a', $rejected)), array('stamp_a' => array($rejection))),
			'mixed file is both, once each' => array(array(array('stamp_a', $completed), array('stamp_a', $rejected), array('stamp_a', $completed)), array('stamp_a' => array($approval, $rejection))),
			'per request file' => array(array(array('stamp_a', $completed), array('stamp_b', $rejected), array('stamp_a', $completed)), array('stamp_a' => array($approval), 'stamp_b' => array($rejection))),
			'bills without a request file are ignored' => array(array(array(null, $completed), array('', $rejected), array('stamp_a', $rejected)), array('stamp_a' => array($rejection))),
			'only bills without a request file' => array(array(array(null, $completed), array('', $rejected)), array()),
			'other stages are ignored' => array(array(array('stamp_a', 'Pending'), array('stamp_a', null), array('stamp_a', 'completed'), array('stamp_b', 'Pending')), array()),
			'other stages beside a valid one' => array(array(array('stamp_a', 'Pending'), array('stamp_a', $rejected)), array('stamp_a' => array($rejection))),
		);
	}

	public function testRelatedRequestFiles() {
		$class = new ReflectionClass('Billrun_Processor_PaymentGateway_Custom_TransactionsResponse');
		$add = $class->getMethod('addRelatedRequestFile');
		$add->setAccessible(true);
		$related = $class->getProperty('relatedRequestFiles');
		$related->setAccessible(true);
		foreach ($this->getRelatedRequestFilesTests() as $label => list($bills, $expected)) {
			$processor = $class->newInstanceWithoutConstructor();
			foreach ($bills as list($stamp, $stage)) {
				$add->invoke($processor, $stamp, $stage);
			}
			$actual = array_map('array_keys', $related->getValue($processor));
			$this->assertSame($expected, $actual, $label);
		}
	}

	/**
	 * label => [log stamp, operation, expected error] - the request checks done before any DB access
	 */
	protected function getInvalidRequestTests() {
		$approve = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::APPROVE_PENDING_PAYMENTS;
		return array(
			'empty operation' => array('request_file_stamp', '', 'Unknown pending payments operation '),
			'null operation' => array('request_file_stamp', null, 'Unknown pending payments operation '),
			'other operation' => array('request_file_stamp', 'cancel', 'Unknown pending payments operation cancel'),
			'operation is case sensitive' => array('request_file_stamp', 'APPROVE', 'Unknown pending payments operation APPROVE'),
			'missing stamp' => array(null, $approve, 'Missing transactions request file stamp'),
			'empty stamp' => array('', $approve, 'Missing transactions request file stamp'),
			'stamp not a string' => array(array('request_file_stamp'), $approve, 'Missing transactions request file stamp'),
		);
	}

	/**
	 * The same validation runs in the API (before dispatching) and in the CLI / worker run (handlePendingPayments)
	 */
	public function testInvalidRequestIsRefused() {
		foreach ($this->getInvalidRequestTests() as $label => list($logStamp, $operation, $expected)) {
			foreach (array('validatePendingPaymentsRequest', 'handlePendingPayments') as $method) {
				try {
					Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::$method($logStamp, $operation);
					$this->fail($label . ' (' . $method . '): no exception');
				} catch (Exception $ex) {
					$this->assertSame($expected, $ex->getMessage(), $label . ' (' . $method . ')');
				}
			}
		}
	}
}
