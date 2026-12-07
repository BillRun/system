<?php

use Codeception\Lib\ModuleContainer;
use Codeception\Module\Cli;

/**
 * BRCD-5456 - transactions response files of a batch.
 *
 * A transactions_request run that splits on max_records generates several
 * request files with a shared batch_id. The response files stay per request
 * file: a response file updates only the payments of the request file it is
 * correlated with, and the expected number of response files
 * (response_files_count) is counted per request file - not per batch.
 *
 * The test gateway: transactions_request with max_records = 2, and
 * transactions_response with file_status = only_rejections and
 * response_files_count = 2 - every row of a response file rejects a payment,
 * and the 2nd (last) response file of a request file confirms its remaining
 * payments. 5 debts => request files A (2 payments), B (2) and C (1).
 */
class BatchResponseFilesTest extends \Codeception\Test\Unit
{
    /** @var \UnitTester */
    protected $tester;
    private $cli;
    protected $configModel;
    protected $responseFiles = [];

    const TEST_GATEWAY = 'batch_response_test_gw';
    const TEST_REQUEST_FILE_TYPE = 'batch_response_test_request';
    const TEST_RESPONSE_FILE_TYPE = 'batch_response_test_response';

    protected function _before() {
        $this->tester->cleanDB();
        $moduleContainer = new ModuleContainer(new \Codeception\Lib\Di(), []);
        $this->cli = new Cli($moduleContainer);
        $this->configModel = new ConfigModel();
        $this->insertTestGatewaySettings();
    }

    protected function _after() {
        foreach ($this->responseFiles as $responseFile) {
            @unlink($responseFile);
        }
        $this->responseFiles = [];
        // Billrun_Base::getInstance caches instances by args - drop them so no
        // test leaks cached state (generator, config readers) into the next one
        $this->tester->resetBillrunInstances();
    }

    /**
     * A response file with a rejection updates only its own request file: the
     * rejected payment is of file A, the other payment of A keeps waiting (it
     * was only the 1st of the 2 response files of A), and the payments and log
     * records of files B and C are not changed.
     */
    public function testRejectionAffectsOnlyItsOwnRequestFile() {
        list($fileA, $fileB, $fileC) = $this->generateBatchOfThreeRequestFiles();

        $responseLog = $this->processResponseFile($fileA['stamp'], [$fileA['payments'][0]]);

        $this->assertSame($fileA['stamp'], $responseLog['related_request_file'], 'the response file must be correlated with request file A only');
        $this->assertEquals(1, $responseLog['file_count']);
        $this->assertFalse($responseLog['last_file']);
        $this->assertEquals(1, $responseLog['transactions']['rejected']);
        $this->assertEquals(0, $responseLog['transactions']['confirmed']);

        $this->assertPaymentRejected($fileA['payments'][0]);
        $this->assertPaymentWaiting($fileA['payments'][1]);
        $this->assertFilePaymentsWaiting($fileB);
        $this->assertFilePaymentsWaiting($fileC);

        $this->assertRequestFileLog($fileA['stamp'], 1, true);
        $this->assertRequestFileLog($fileB['stamp'], 0, true);
        $this->assertRequestFileLog($fileC['stamp'], 0, true);
        $this->assertSame(0, $this->countResponseFilesOf($fileB['stamp']));
        $this->assertSame(0, $this->countResponseFilesOf($fileC['stamp']));
    }

    /**
     * The response files are counted per request file: after the 1st response
     * file of A and the 1st response file of B, two response files were
     * processed in the batch - but none of them is the last (2nd) response
     * file of its own request file, so no payment is confirmed yet.
     */
    public function testResponseFilesAreCountedPerRequestFile() {
        list($fileA, $fileB, $fileC) = $this->generateBatchOfThreeRequestFiles();

        $responseOfA = $this->processResponseFile($fileA['stamp'], [$fileA['payments'][0]]);
        $responseOfB = $this->processResponseFile($fileB['stamp'], [$fileB['payments'][0]]);

        $this->assertSame($fileA['stamp'], $responseOfA['related_request_file']);
        $this->assertSame($fileB['stamp'], $responseOfB['related_request_file']);
        $this->assertEquals(1, $responseOfB['file_count'], 'the 1st response file of B is not the 2nd response file of the batch');
        $this->assertFalse($responseOfB['last_file']);
        $this->assertSame(1, $this->countResponseFilesOf($fileA['stamp']));
        $this->assertSame(1, $this->countResponseFilesOf($fileB['stamp']));
        $this->assertSame(0, $this->countResponseFilesOf($fileC['stamp']));

        $this->assertPaymentRejected($fileA['payments'][0]);
        $this->assertPaymentRejected($fileB['payments'][0]);
        // nothing was confirmed - each request file got only 1 of its 2 response files
        $this->assertPaymentWaiting($fileA['payments'][1]);
        $this->assertPaymentWaiting($fileB['payments'][1]);
        $this->assertFilePaymentsWaiting($fileC);
        $this->tester->verifyCollectionCount('bills', 0, ['batch_id' => $fileA['batch_id'], 'confirmation_time' => ['$exists' => true]]);
    }

    /**
     * The last (2nd) response file of a request file confirms the remaining
     * payments of this request file only: after the 2nd response file of A the
     * remaining payment of A is confirmed while B (1 of 2 response files) and C
     * (no response file) keep waiting; the 2nd response file of B then confirms
     * the remaining payment of B, and C still waits.
     */
    public function testSecondResponseFileConfirmsOnlyItsOwnRequestFile() {
        list($fileA, $fileB, $fileC) = $this->generateBatchOfThreeRequestFiles();
        $this->processResponseFile($fileA['stamp'], [$fileA['payments'][0]]);
        $this->processResponseFile($fileB['stamp'], [$fileB['payments'][0]]);

        $secondOfA = $this->processResponseFile($fileA['stamp'], []);

        $this->assertSame($fileA['stamp'], $secondOfA['related_request_file']);
        $this->assertEquals(2, $secondOfA['file_count']);
        $this->assertTrue($secondOfA['last_file']);
        $this->assertPaymentRejected($fileA['payments'][0]);
        $this->assertPaymentConfirmed($fileA['payments'][1]);
        $this->assertPaymentRejected($fileB['payments'][0]);
        $this->assertPaymentWaiting($fileB['payments'][1]);
        $this->assertFilePaymentsWaiting($fileC);

        $secondOfB = $this->processResponseFile($fileB['stamp'], []);

        $this->assertSame($fileB['stamp'], $secondOfB['related_request_file']);
        $this->assertEquals(2, $secondOfB['file_count']);
        $this->assertTrue($secondOfB['last_file']);
        $this->assertPaymentConfirmed($fileB['payments'][1]);
        $this->assertPaymentRejected($fileB['payments'][0]);
        $this->assertFilePaymentsWaiting($fileC);
        $this->assertSame(0, $this->countResponseFilesOf($fileC['stamp']));
        // the state of file A was not changed by the response files of B
        $this->assertPaymentRejected($fileA['payments'][0]);
        $this->assertPaymentConfirmed($fileA['payments'][1]);
        $this->assertSame(2, $this->countResponseFilesOf($fileA['stamp']));
    }

    // -------------------------------------------------------------------------
    // Setup helpers
    // -------------------------------------------------------------------------

    /**
     * 5 accounts with one debt each, and one transactions_request run with
     * max_records = 2 => a batch of 3 request files.
     *
     * @return array the 3 files, the two files with 2 payments first (A, B) and the
     * file with 1 payment last (C) - each as [stamp, batch_id, payments (txids, sorted)]
     */
    protected function generateBatchOfThreeRequestFiles() {
        foreach ([10, 20, 30, 40, 50] as $index => $amount) {
            $account = $this->tester->createAccountWithAllMandatoryCustomFields([
                'payment_gateway' => [
                    'active' => [
                        'name' => self::TEST_GATEWAY,
                        'bank_code' => 1,
                        'bank_branch_num' => 1,
                        'account_num' => 1,
                        'customer_id' => $index + 1,
                    ],
                ],
            ])['entity'];
            $this->tester->payApi(['aid' => $account['aid'], 'amount' => $amount, 'dir' => 'tc']);
        }
        $this->tester->sendGenerateRequestFileCommand($this->cli, self::TEST_GATEWAY, self::TEST_REQUEST_FILE_TYPE);

        $batchLog = Billrun_Factory::db()->logCollection()->query(['source' => 'custom_payment_files', 'is_batch_log' => true])->cursor()->current();
        $this->assertFalse($batchLog->isEmpty(), 'the request run was expected to split to a batch');
        $batchId = $batchLog->get('stamp');
        $files = [];
        foreach (Billrun_Factory::db()->logCollection()->query(['source' => 'custom_payment_files', 'batch_id' => $batchId])->cursor() as $fileLog) {
            $payments = [];
            foreach (Billrun_Factory::db()->billsCollection()->query(['dir' => 'fc', 'log_stamp' => $fileLog->get('stamp')])->cursor()->sort(['txid' => 1]) as $payment) {
                $this->assertSame($batchId, $payment->get('batch_id'));
                $this->assertTrue($payment->get('waiting_for_confirmation'), 'a generated payment is expected to wait for confirmation');
                $payments[] = $payment->get('txid');
            }
            $files[] = ['stamp' => $fileLog->get('stamp'), 'batch_id' => $batchId, 'payments' => $payments];
        }
        $this->assertCount(3, $files, 'max_records = 2 with 5 debts must generate 3 request files');
        // stable order: the two full files (A, B) and then the file with the single payment (C)
        usort($files, function ($a, $b) {
            return (count($b['payments']) <=> count($a['payments'])) ?: strcmp($a['payments'][0], $b['payments'][0]);
        });
        $this->assertSame([2, 2, 1], array_map(function ($file) {
            return count($file['payments']);
        }, $files));
        return $files;
    }

    /**
     * Write a response file correlated with a request file (its header row holds
     * the request file's stamp) with a row per rejected payment, and process it
     * with the CLI, by path.
     *
     * @param string $requestFileStamp the stamp of the request file the response file answers
     * @param array $rejectedTxids the payments the response file rejects (may be empty)
     * @return array the log record of the processed response file
     */
    protected function processResponseFile($requestFileStamp, array $rejectedTxids) {
        $path = sys_get_temp_dir() . '/batch_response_' . uniqid() . '.csv';
        $rows = ['H,' . $requestFileStamp];
        foreach ($rejectedTxids as $txid) {
            $rows[] = 'D,' . $txid . ',0';
        }
        file_put_contents($path, implode("\n", $rows) . "\n");
        $this->responseFiles[] = $path;

        $this->cli->runShellCommand('php public/index.php --env container --process --type transactions_response --path=' . $path
            . ' payment_gateway=' . self::TEST_GATEWAY . ' file_type=' . self::TEST_RESPONSE_FILE_TYPE);

        $responseLog = Billrun_Factory::db()->logCollection()->query(['file_name' => basename($path)])->cursor()->current();
        $this->assertFalse($responseLog->isEmpty(), 'no log record for response file ' . basename($path));
        $responseLog = $responseLog->getRawData();
        $this->assertArrayHasKey('process_time', $responseLog, 'response file ' . basename($path) . ' was not processed');
        $this->assertEmpty($responseLog['errors'], 'response file ' . basename($path) . ' was processed with errors');
        return $responseLog;
    }

    // -------------------------------------------------------------------------
    // Assertions
    // -------------------------------------------------------------------------

    protected function getPayment($txid) {
        $payment = Billrun_Factory::db()->billsCollection()->query(['txid' => $txid, 'dir' => 'fc', 'rejection' => ['$ne' => true]])->cursor()->current();
        $this->assertFalse($payment->isEmpty(), 'payment ' . $txid . ' was not found');
        return $payment->getRawData();
    }

    protected function assertPaymentWaiting($txid) {
        $payment = $this->getPayment($txid);
        $this->assertTrue($payment['waiting_for_confirmation'], 'payment ' . $txid . ' must still wait for confirmation');
        $this->assertArrayNotHasKey('confirmation_time', $payment, 'payment ' . $txid . ' must not be confirmed');
        $this->assertEmpty($payment['rejected'] ?? null, 'payment ' . $txid . ' must not be rejected');
        $this->tester->verifyCollectionCount('bills', 0, ['original_txid' => $txid, 'rejection' => true]);
    }

    protected function assertPaymentRejected($txid) {
        $payment = $this->getPayment($txid);
        $this->assertTrue($payment['rejected'] ?? null, 'payment ' . $txid . ' must be rejected');
        $this->assertArrayNotHasKey('confirmation_time', $payment, 'a rejected payment must not be confirmed');
        $this->tester->verifyCollectionCount('bills', 1, ['original_txid' => $txid, 'rejection' => true]);
    }

    protected function assertPaymentConfirmed($txid) {
        $payment = $this->getPayment($txid);
        $this->assertFalse($payment['waiting_for_confirmation'], 'payment ' . $txid . ' must not wait for confirmation any more');
        $this->assertArrayHasKey('confirmation_time', $payment, 'payment ' . $txid . ' must be confirmed');
        $this->assertEmpty($payment['rejected'] ?? null, 'payment ' . $txid . ' must not be rejected');
        $this->tester->verifyCollectionCount('bills', 0, ['original_txid' => $txid, 'rejection' => true]);
    }

    protected function assertFilePaymentsWaiting(array $file) {
        foreach ($file['payments'] as $txid) {
            $this->assertPaymentWaiting($txid);
        }
    }

    /**
     * The request file's own log record: the number of response files that
     * rejected payments of it, and whether it still has pending payments.
     */
    protected function assertRequestFileLog($stamp, $linkedRejectionFiles, $waitingForConfirmation) {
        $log = Billrun_Factory::db()->logCollection()->query(['source' => 'custom_payment_files', 'stamp' => $stamp])->cursor()->current()->getRawData();
        $this->assertEquals($linkedRejectionFiles, $log['linked_rejection_files'], 'linked_rejection_files of request file ' . $stamp);
        $this->assertSame($waitingForConfirmation, $log['waiting_for_confirmation'], 'waiting_for_confirmation of request file ' . $stamp);
    }

    /**
     * The number of processed response files that are correlated with a request file
     */
    protected function countResponseFilesOf($requestFileStamp) {
        return Billrun_Factory::db()->logCollection()->query([
            'related_request_file' => $requestFileStamp,
            'process_time' => ['$exists' => true],
        ])->cursor()->count();
    }

    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    /**
     * Upsert the test gateway (the config collection is not cleared by cleanDB)
     */
    protected function insertTestGatewaySettings() {
        $testConf = $this->getSampleConfiguration();
        Billrun_Config::getInstance()->loadDbConfig();
        $currentConf = $this->configModel->getConfig();
        $existingIndex = null;
        foreach ($currentConf['payment_gateways'] as $index => $pg) {
            if (isset($pg['name']) && $pg['name'] === self::TEST_GATEWAY) {
                $existingIndex = $index;
                break;
            }
        }
        if (is_null($existingIndex)) {
            $currentConf['payment_gateways'][] = $testConf;
        } else {
            $currentConf['payment_gateways'][$existingIndex] = $testConf;
        }
        $this->configModel->setConfig($currentConf);
        Billrun_Config::getInstance()->loadDbConfig();
        $this->tester->resetBillrunInstances();
    }

    protected function getSampleConfiguration() {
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
                'filename' => 'batchresp[[param2_seq]].csv',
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
                    'max_records' => 2,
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
            'transactions_response' => [[
                'file_type' => self::TEST_RESPONSE_FILE_TYPE,
                // every row of a response file is a rejection; the last of the
                // response_files_count response files of a request file confirms
                // the payments of this request file that were not rejected
                'file_status' => 'only_rejections',
                'response_files_count' => 2,
                // the response file's header row holds the stamp of the request file it answers
                'correlation' => ['source' => 'header', 'field' => 'request_file_stamp', 'file_field' => 'stamp'],
                'processor' => [
                    'amount_field' => 'amount',
                    'transaction_identifier_field' => 'txid',
                    'orphan_files_time' => '1 hour',
                    'limit' => '1',
                ],
                'parser' => [
                    'type' => 'separator',
                    'separator' => ',',
                    'header_structure' => [
                        ['name' => 'record_type', 'checked' => true],
                        ['name' => 'request_file_stamp', 'checked' => true],
                    ],
                    'data_structure' => [
                        ['name' => 'record_type', 'checked' => true],
                        ['name' => 'txid', 'checked' => true],
                        ['name' => 'amount', 'checked' => true],
                    ],
                    'trailer_structure' => [],
                    'csv_has_header' => false,
                    'csv_has_footer' => false,
                    'line_types' => ['H' => '/^H/', 'D' => '/^D/'],
                ],
            ]],
        ];
    }
}
