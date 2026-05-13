<?php

use Codeception\Lib\ModuleContainer;
use Codeception\Module\Cli;

/**
 * BRCD-5287 - Reversals CPF type end-to-end tests.
 */
class generateCpReversalsFileTest extends \Codeception\Test\Unit
{
    /** @var \UnitTester */
    protected $tester;
    private $cli;
    protected $configModel;
    protected $tested_account;
    protected $tested_bill;
    protected $generated_log_stamp;

    const TEST_GATEWAY = 'reversals_test_gw';
    const TEST_REQUEST_FILE_TYPE = 'reversals_test_request';
    const TEST_REVERSALS_FILE_TYPE = 'reversals_test_reversals';

    protected function _before() {
        $this->tester->cleanDB();
        $moduleContainer = new ModuleContainer(new \Codeception\Lib\Di(), []);
        $this->cli = new Cli($moduleContainer);
        $this->configModel = new ConfigModel();
        $this->insertTestGatewaySettings();
    }

    protected function _after() {
    }

    /**
     * Happy path: seed → request → confirm → reverse → assert.
     */
    public function testReversalsHappyPath() {
        $this->setUpAccountAndConfirmedBill();
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->getRequestBillTxid(),
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'cancel' => $this->getRequestBillTxid(),
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->tested_bill['txid'],
            'dir' => $this->tested_bill['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);
    }

    /**
     * Subset filter: only the specified original_txid is reversed; others stay confirmed.
     */
    public function testReversalsSubsetFilter() {
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills();
        $targetTxid = $this->getRequestBillTxid();
        $otherTxid = $this->getRequestBillTxid($second['account']['aid']);
        $this->sendGenerateReversalsCommand($this->generated_log_stamp, $targetTxid);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $targetTxid,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $otherTxid,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'cancel' => $targetTxid,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->tested_bill['txid'],
            'dir' => $this->tested_bill['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);
    }

    /**
     * Two-stage cleanup (BRCD-5287 comment #105061): three accounts produce three request
     * bills under the same log_stamp; first call reverses one by original_txid, second
     * call reverses the remainder via log_stamp alone. All three must end up cancelled.
     */
    public function testReversalsSubsetThenFullLogStamp() {
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill(20);
        $third = $this->seedAdditionalAccountWithBill(30);
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills();
        $txidA = $this->getRequestBillTxid();
        $txidB = $this->getRequestBillTxid($second['account']['aid']);
        $txidC = $this->getRequestBillTxid($third['account']['aid']);

        // Stage 1: reverse only account A.
        $this->sendGenerateReversalsCommand($this->generated_log_stamp, $txidA);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $third['account']['aid'],
            'txid' => $txidC,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'cancel' => $txidA,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->tested_bill['txid'],
            'dir' => $this->tested_bill['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);

        // Stage 2: reverse the remainder via log_stamp only.
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $third['account']['aid'],
            'txid' => $txidC,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'cancel' => $txidB,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $second['bill']['txid'],
            'dir' => $second['bill']['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $third['account']['aid'],
            'cancel' => $txidC,
            'log_stamp' => ['$exists' => true],
            'process_time' => ['$exists' => true],
            'file' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $third['account']['aid'],
            'txid' => $third['bill']['txid'],
            'dir' => $third['bill']['dir'],
            'paid' => false,
            'paid_by' => [],
        ]);
    }

    /**
     * Abort when the source request bill is still waiting_for_confirmation (not confirmed).
     */
    public function testReversalsAbortsWhenNotConfirmed() {
        $this->setRelevantData();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        // intentionally do NOT confirm the bill
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->cli->seeInShellOutput('No cancellable bills under log_stamp ' . $this->generated_log_stamp);
        $bill = $this->tester->getFromCollection('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $this->getRequestBillTxid(),
        ]);
        $cancelled = is_array($bill) && isset($bill['cancelled']) ? $bill['cancelled'] : null;
        $this->assertNotTrue($cancelled, 'Bill must not be cancelled when source bill is still waiting_for_confirmation');
    }

    /**
     * Abort when no log match the given log_stamp.
     */
    public function testReversalsAbortsWhenNoBillsMatch() {
        $this->setRelevantData();
        $bogusLogStamp = str_repeat('0', 32);
        $this->sendGenerateReversalsCommand($bogusLogStamp);
        $this->cli->seeInShellOutput('Source transactions_request log file with stamp ' . $bogusLogStamp);
    }

    /**
     * Abort when the source transactions_request log file is in the `assume_approved` state —
     * reversals are not applicable for that file_status.
     */
    public function testReversalsAbortsWhenSourceFileIsAssumeApproved() {
        $this->setUpAccountAndConfirmedBill();
        // Flip the source log record's file_status to assume_approved.
        Billrun_Factory::db()->logCollection()->update(
            [
                'source' => 'custom_payment_files',
                'stamp' => $this->generated_log_stamp,
                'payments_file_type' => 'transactions_request',
            ],
            ['$set' => ['file_status' => Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::ASSUME_APPROVED_FILE_STATE]]
        );
        $txidA = $this->getRequestBillTxid();
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->cli->seeInShellOutput('Reversals are not applicable on assume_approved transactions_request file');
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => ['$ne' => true],
        ]);
    }

    /**
     * Two bills under the same log_stamp where one is not confirmed; reversal with log_stamp only
     * must silently skip the unconfirmed one and reverse just the confirmed one.
     */
    public function testReversalsLogStampOnlySkipsUnconfirmed() {
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        // Confirm only account A's request bill; B stays waiting_for_confirmation.
        $this->confirmGeneratedBills($this->tested_account['aid']);
        $txidA = $this->getRequestBillTxid();
        $txidB = $this->getRequestBillTxid($second['account']['aid']);
        $this->sendGenerateReversalsCommand($this->generated_log_stamp);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => true,
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => ['$ne' => true],
        ]);
    }

    /**
     * Same setup (one unconfirmed) but original_txid explicitly includes the unconfirmed one:
     * strict abort — NEITHER bill must be cancelled, and the strict-abort message must appear.
     */
    public function testReversalsAbortsWhenOriginalTxidIncludesUnconfirmed() {
        $this->setRelevantData();
        $second = $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills($this->tested_account['aid']);
        $txidA = $this->getRequestBillTxid();
        $txidB = $this->getRequestBillTxid($second['account']['aid']);
        $this->sendGenerateReversalsCommand($this->generated_log_stamp, $txidA . ',' . $txidB);
        $this->cli->seeInShellOutput('Reversals strict abort');
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => ['$ne' => true],
        ]);
    }

    /**
     * original_txid contains a txid from a DIFFERENT log_stamp (foreign to the supplied log_stamp):
     * strict abort — NEITHER bill must be cancelled.
     */
    public function testReversalsAbortsWhenOriginalTxidFromDifferentLogStamp() {
        // Batch 1: account A → log_stamp1, confirmed.
        $this->setRelevantData();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $logStamp1 = $this->generated_log_stamp;
        $this->confirmGeneratedBills();
        $txidA = $this->getRequestBillTxid();
        // Batch 2: account B → log_stamp2, confirmed.
        $second = $this->seedAdditionalAccountWithBill();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp($second['account']['aid']);
        $this->confirmGeneratedBills();
        $txidB = $this->getRequestBillTxid($second['account']['aid']);
        $this->assertNotEquals($logStamp1, $this->generated_log_stamp, 'Second generate must produce a distinct log_stamp');
        // Reverse against log_stamp1 but include txidB (which belongs to log_stamp2).
        $this->sendGenerateReversalsCommand($logStamp1, $txidA . ',' . $txidB);
        $this->cli->seeInShellOutput('Reversals strict abort');
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $this->tested_bill['aid'],
            'txid' => $txidA,
            'cancelled' => ['$ne' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $second['account']['aid'],
            'txid' => $txidB,
            'cancelled' => ['$ne' => true],
        ]);
    }

    /* ---------- helpers ---------- */

    protected function setUpAccountAndConfirmedBill() {
        $this->setRelevantData();
        $this->sendGenerateRequestFileCommand();
        $this->captureGeneratedLogStamp();
        $this->confirmGeneratedBills();
    }

    protected function confirmGeneratedBills($aid = null) {
        $criteria = ['log_stamp' => $this->generated_log_stamp, 'cancel' => ['$exists' => false]];
        if (!is_null($aid)) {
            $criteria['aid'] = $aid;
        }
        $bills = Billrun_Factory::db()->billsCollection();
        $bills->update(
            $criteria,
            ['$set' => ['waiting_for_confirmation' => false, 'confirmation_time' => new Mongodloid_Date()]],
            ['multiple' => true]
        );
    }

    protected function seedAdditionalAccountWithBill($amount = 20) {
        $account = $this->tester->createAccountWithAllMandatoryCustomFields([
            'payment_gateway' => [
                'active' => [
                    'name' => self::TEST_GATEWAY,
                    'bank_code' => 1,
                    'bank_branch_num' => 1,
                    'account_num' => 1,
                    'customer_id' => 1,
                ],
            ],
        ])['entity'];
        $this->tester->payApi(['aid' => $account['aid'], 'amount' => $amount, 'dir' => 'tc']);
        $bill = current($this->tester->sendBillapiGet(['aid' => $account['aid']], 'bills')['details']);
        return ['account' => $account, 'bill' => $bill];
    }

    protected function setRelevantData() {
        $this->tested_account = $this->tester->createAccountWithAllMandatoryCustomFields([
            'payment_gateway' => [
                'active' => [
                    'name' => self::TEST_GATEWAY,
                    'bank_code' => 1,
                    'bank_branch_num' => 1,
                    'account_num' => 1,
                    'customer_id' => 1,
                ],
            ],
        ])['entity'];
        $this->tester->payApi(['aid' => $this->tested_account['aid'], 'amount' => 10, 'dir' => 'tc']);
        $this->tested_bill = current($this->tester->sendBillapiGet(['aid' => $this->tested_account['aid']], 'bills')['details']);
    }

    protected function sendGenerateRequestFileCommand() {
        return $this->tester->sendGenerateRequestFileCommand($this->cli, self::TEST_GATEWAY, self::TEST_REQUEST_FILE_TYPE);
    }

    protected function sendGenerateReversalsCommand($logStamp, $originalTxid = null) {
        return $this->tester->sendGenerateReversalsCommand($this->cli, self::TEST_GATEWAY, self::TEST_REVERSALS_FILE_TYPE, $logStamp, $originalTxid);
    }

    protected function captureGeneratedLogStamp($aid = null) {
        $bill = Billrun_Factory::db()->billsCollection()->query([
            'aid' => $aid ?: $this->tested_account['aid'],
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
        ])->cursor()->current();
        $this->generated_log_stamp = $bill->isEmpty() ? null : $bill->get('log_stamp');
    }

    protected function getRequestBillTxid($aid = null) {
        $bill = Billrun_Factory::db()->billsCollection()->query([
            'aid' => $aid ?: $this->tested_account['aid'],
            'dir' => 'fc',
            'log_stamp' => $this->generated_log_stamp,
            'cancel' => ['$exists' => false],
        ])->cursor()->current();
        return $bill->isEmpty() ? null : $bill->get('txid');
    }

    /**
     * Inject a synthetic gateway config that defines BOTH transactions_request and reversals.
     */
    public function insertTestGatewaySettings() {
        $test_conf = $this->getSampleConfiguration();
        Billrun_Config::getInstance()->loadDbConfig();
        $current_conf = $this->configModel->getConfig();
        $existing_idx = null;
        foreach ($current_conf['payment_gateways'] as $idx => $pg) {
            if (isset($pg['name']) && $pg['name'] === self::TEST_GATEWAY) {
                $existing_idx = $idx;
                break;
            }
        }
        if ($existing_idx === null) {
            $current_conf['payment_gateways'][] = $test_conf;
        } else {
            $current_conf['payment_gateways'][$existing_idx] = $test_conf;
        }
        $this->configModel->setConfig($current_conf);
        Billrun_Config::getInstance()->loadDbConfig();
        $instances = new ReflectionProperty('Billrun_Base', 'instance');
        $instances->setAccessible(true);
        $instances->setValue(null, []);
    }

    public function getSampleConfiguration() {
        return [
            'name' => self::TEST_GATEWAY,
            'custom' => true,
            'transactions_request' => [[
                'file_type' => self::TEST_REQUEST_FILE_TYPE,
                'export' => [
                    'connection_type' => '',
                    'host' => '',
                    'user' => '',
                    'password' => '',
                    'remote_directory' => '',
                    'export_directory' => '/tmp',
                ],
                'filename' => 'reqfile[[param2_seq]].csv',
                'filename_params' => [[
                    'param' => 'param2_seq',
                    'type' => 'autoinc',
                    'min_value' => 0,
                    'max_value' => 999,
                    'date_group' => '',
                    'padding' => ['character' => '0', 'length' => 3, 'direction' => 'left'],
                    'value' => 'now',
                ]],
                'filtration' => [
                    'placeholders' => [['field' => 'payment_direction', 'op' => '$eq', 'value' => 'fc']],
                    'accounts' => [['field' => 'payment_gateway.active.name', 'op' => '$eq', 'value' => self::TEST_GATEWAY]],
                ],
                'generator' => [
                    'type' => 'fixed',
                    'separator' => '',
                    'header_structure' => [['name' => 'record_id', 'path' => 1, 'type' => 'string', 'hard_coded_value' => 'K']],
                    'data_structure' => [
                        ['name' => 'customer_id', 'path' => 1, 'type' => 'string', 'padding' => ['character' => '0', 'length' => 9, 'direction' => 'left'],
                            'linked_entity' => ['field_name' => 'payment_gateway.active.customer_id', 'entity' => 'account']],
                        ['name' => 'transaction_amount', 'path' => 2, 'padding' => ['character' => '0', 'length' => 13, 'direction' => 'left'],
                            'number_format' => ['decimals' => 2, 'dec_point' => '', 'thousands_sep' => ''], 'type' => 'string',
                            'linked_entity' => ['field_name' => 'amount', 'entity' => 'payment_request']],
                        ['name' => 'transaction_id', 'path' => 3, 'padding' => ['character' => '0', 'length' => 20, 'direction' => 'left'], 'type' => 'string',
                            'linked_entity' => ['field_name' => 'txid', 'entity' => 'payment_request']],
                    ],
                    'trailer_structure' => [
                        ['name' => 'record_typ', 'path' => 1, 'hard_coded_value' => '5'],
                        ['name' => 'number_of_transactions', 'path' => '10', 'type' => 'string',
                            'padding' => ['character' => '0', 'length' => 7, 'direction' => 'left'], 'predefined_values' => 'transactions_num'],
                    ],
                ],
            ]],
            'reversals' => [[
                'file_type' => self::TEST_REVERSALS_FILE_TYPE,
                'export' => [
                    'connection_type' => '',
                    'host' => '',
                    'user' => '',
                    'password' => '',
                    'remote_directory' => '',
                    'export_directory' => '/tmp',
                ],
                'filename' => 'revfile[[param2_seq]].csv',
                'filename_params' => [[
                    'param' => 'param2_seq',
                    'type' => 'autoinc',
                    'min_value' => 0,
                    'max_value' => 999,
                    'date_group' => '',
                    'padding' => ['character' => '0', 'length' => 3, 'direction' => 'left'],
                    'value' => 'now',
                ]],
                'generator' => [
                    'type' => 'fixed',
                    'separator' => '',
                    'header_structure' => [['name' => 'record_id', 'path' => 1, 'type' => 'string', 'hard_coded_value' => 'R']],
                    'data_structure' => [
                        ['name' => 'customer_id', 'path' => 1, 'type' => 'string', 'padding' => ['character' => '0', 'length' => 9, 'direction' => 'left'],
                            'linked_entity' => ['field_name' => 'payment_gateway.active.customer_id', 'entity' => 'account']],
                        ['name' => 'original_txid', 'path' => 2, 'type' => 'string', 'padding' => ['character' => '0', 'length' => 20, 'direction' => 'left'],
                            'linked_entity' => ['field_name' => 'txid', 'entity' => 'original_payment_request']],
                        ['name' => 'original_aid', 'path' => 3, 'type' => 'string', 'padding' => ['character' => '0', 'length' => 9, 'direction' => 'left'],
                            'linked_entity' => ['field_name' => 'aid', 'entity' => 'original_payment_request']],
                        ['name' => 'cancel_amount', 'path' => 4, 'padding' => ['character' => '0', 'length' => 13, 'direction' => 'left'],
                            'number_format' => ['decimals' => 2, 'dec_point' => '', 'thousands_sep' => ''], 'type' => 'string',
                            'linked_entity' => ['field_name' => 'amount', 'entity' => 'payment_request']],
                    ],
                    'trailer_structure' => [
                        ['name' => 'record_typ', 'path' => 1, 'hard_coded_value' => '5'],
                        ['name' => 'number_of_transactions', 'path' => '10', 'type' => 'string',
                            'padding' => ['character' => '0', 'length' => 7, 'direction' => 'left'], 'predefined_values' => 'transactions_num'],
                    ],
                ],
            ]],
        ];
    }
}
