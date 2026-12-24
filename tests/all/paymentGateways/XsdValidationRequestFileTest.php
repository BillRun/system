<?php

use Codeception\Lib\ModuleContainer;
use Codeception\Module\Cli;

/**
 * BRCD-5313 - XSD validation of a custom payment gateway transactions_request XML file.
 *
 * A file that failed the validation is flagged on its log record with the validation
 * errors, stays in the local directory and is not exported to the remote one - by the
 * generation or by send_file - and it does not stop the other files of the batch.
 * Its payments are created (the file can be cancelled later). The system log names
 * the file in every XSD error and also reports a validation that passed.
 *
 * The test gateway has no export connection (like the other request file tests), so an
 * export never succeeds here: "the file was exported" is checked as "the export was
 * started" - the generator writes path + start_upload_time on the file's log record
 * just before it uploads the file.
 */
class XsdValidationRequestFileTest extends \Codeception\Test\Unit
{
    /** @var \UnitTester */
    protected $tester;
    private $cli;
    protected $configSnapshot;

    const TEST_GATEWAY = 'xsd_validation_test_gw';
    const TEST_REQUEST_FILE_TYPE = 'xsd_validation_test_request';
    const XSD_FILE = 'xsd_validation_request.xsd';
    // the test gateway's directory, in the layout of conf/PaymentGateways: {cpf type}/{file type}/xsd/{XSD file}
    const XSD_GATEWAY_DIRECTORY = 'tests/all/paymentGateways/test_files/PaymentGateways/xsd_validation_test_gw';
    const XSD_NAMESPACE = 'urn:billrun:tests:xsd_validation_request';
    const EXPORT_DIRECTORY = '/tmp';
    // the XSD accepts only digits in the customer id
    const VALID_CUSTOMER_ID = 123456789;
    const INVALID_CUSTOMER_ID = 'NOT-DIGITS';

    protected function _before() {
        $this->tester->cleanDB();
        $moduleContainer = new ModuleContainer(new \Codeception\Lib\Di(), []);
        $this->cli = new Cli($moduleContainer);
        $this->configSnapshot = $this->tester->snapshotConfig();
        $this->removeRequestFiles();
        $this->linkXsdDirectory();
        $this->insertTestGatewaySettings();
    }

    protected function _after() {
        $this->unlinkXsdDirectory();
        $this->removeRequestFiles();
        $this->tester->restoreConfig($this->configSnapshot);
        // Billrun_Base::getInstance caches instances by args - drop them so no
        // test leaks cached state (generator, config readers) into the next one
        $this->tester->resetBillrunInstances();
    }

    /**
     * A file that matches the XSD is not flagged, the validation is reported in the
     * system log and the file is exported.
     */
    public function testValidFilePassesXsdValidationAndIsExported() {
        $this->createAccountWithDebt(self::VALID_CUSTOMER_ID, 10);
        $this->createAccountWithDebt(self::VALID_CUSTOMER_ID, 20);

        $this->generateRequestFile();

        $fileLogs = $this->getFileLogs();
        $this->assertCount(1, $fileLogs);
        $fileLog = current($fileLogs);
        $this->assertFilePassedXsdValidation($fileLog);
        $this->tester->seeInLogFileWithLevel('XSD validation of file ' . $fileLog['file_name'] . ' against ' . self::XSD_FILE . ' passed', 'INFO');
        $this->tester->dontSeeInLogFile('failed the XSD validation');
        $this->cli->seeInShellOutput('Exporting the file');
        $this->tester->verifyCollectionCount('bills', 2, ['dir' => 'fc', 'log_stamp' => $fileLog['stamp']]);
    }

    /**
     * A file that does not match the XSD is flagged on its log record, with the
     * validation errors (each one names the file), stays in the local directory and
     * is not exported.
     */
    public function testXsdFailedFileIsNotExported() {
        $this->createAccountWithDebt(self::VALID_CUSTOMER_ID, 10);
        $this->createAccountWithDebt(self::INVALID_CUSTOMER_ID, 20);

        $this->generateRequestFile();

        $fileLogs = $this->getFileLogs();
        $this->assertCount(1, $fileLogs);
        $fileLog = current($fileLogs);
        $this->assertFileFailedXsdValidation($fileLog);
        $this->tester->seeInLogFileWithLevel('XSD validation of file ' . $fileLog['file_name'] . ': line ', 'ERR');
        $this->tester->seeInLogFileWithLevel('File ' . $fileLog['file_name'] . ' failed the XSD validation - the file will not be sent', 'ALERT');
        $this->tester->dontSeeInLogFile('against ' . self::XSD_FILE . ' passed');
        $this->tester->dontSeeInLogFile('Failed moving file');
        $this->cli->dontSeeInShellOutput('Exporting the file');
        // the payments of the file are created - the file can be cancelled later
        $this->tester->verifyCollectionCount('bills', 2, ['dir' => 'fc', 'log_stamp' => $fileLog['stamp']]);
    }

    /**
     * A batch with valid and invalid files: every file that holds an invalid account
     * fails the validation and is not exported, the other files are exported, and the
     * batch log lists the files that were not sent. The system log tells, by file name,
     * which files failed and which passed. A failed file does not stop the batch.
     *
     * max_records = 2 with 6 debts => 3 files.
     */
    public function testBatchExportsOnlyFilesThatPassedXsdValidation() {
        $this->insertTestGatewaySettings(['max_records' => 2]);
        $customerIds = [
            self::INVALID_CUSTOMER_ID, self::VALID_CUSTOMER_ID,
            self::VALID_CUSTOMER_ID, self::VALID_CUSTOMER_ID,
            self::INVALID_CUSTOMER_ID, self::VALID_CUSTOMER_ID,
        ];
        foreach ($customerIds as $index => $customerId) {
            $this->createAccountWithDebt($customerId, ($index + 1) * 10);
        }

        $this->generateRequestFile();

        $batchLog = $this->getBatchLog();
        $this->assertEquals(3, $batchLog['files_count']);
        $fileLogs = $this->getFileLogs();
        $this->assertCount(3, $fileLogs, 'a file that failed the XSD validation must not stop the generation of the next files');
        $failedFiles = 0;
        foreach ($fileLogs as $fileLog) {
            $fileName = $fileLog['file_name'];
            $notSentMessage = 'File ' . $fileName . ' failed the XSD validation - the file was not sent';
            $validationErrorLog = 'XSD validation of file ' . $fileName . ': line ';
            $validationPassedLog = 'XSD validation of file ' . $fileName . ' against ' . self::XSD_FILE . ' passed';
            if ($this->fileHoldsInvalidCustomerId($fileLog)) {
                $failedFiles++;
                $this->assertFileFailedXsdValidation($fileLog);
                $this->assertContains($notSentMessage, $batchLog['errors'], 'the batch log must list ' . $fileName . ' as not sent');
                $this->tester->seeInLogFileWithLevel($validationErrorLog, 'ERR');
                $this->tester->dontSeeInLogFile($validationPassedLog);
            } else {
                $this->assertFilePassedXsdValidation($fileLog);
                $this->assertNotContains($notSentMessage, $batchLog['errors'], 'the batch log must not list the valid file ' . $fileName . ' as not sent');
                $this->tester->seeInLogFileWithLevel($validationPassedLog, 'INFO');
                $this->tester->dontSeeInLogFile($validationErrorLog);
            }
        }
        $this->assertGreaterThan(0, $failedFiles, 'the batch must hold a file that failed the XSD validation');
        $this->assertLessThan(3, $failedFiles, 'the batch must hold a file that passed the XSD validation');
        $this->assertCount($failedFiles, preg_grep('/ failed the XSD validation - the file was not sent$/', $batchLog['errors']));
        $this->tester->verifyCollectionCount('bills', 6, ['dir' => 'fc', 'log_stamp' => ['$exists' => true]]);
    }

    /**
     * When all the files of the batch failed the validation nothing is exported.
     *
     * max_records = 1 with 2 debts of invalid accounts => 2 files.
     */
    public function testBatchWithOnlyXsdFailedFilesExportsNothing() {
        $this->insertTestGatewaySettings(['max_records' => 1]);
        $this->createAccountWithDebt(self::INVALID_CUSTOMER_ID, 10);
        $this->createAccountWithDebt(self::INVALID_CUSTOMER_ID, 20);

        $this->generateRequestFile();

        $batchLog = $this->getBatchLog();
        $fileLogs = $this->getFileLogs();
        $this->assertCount(2, $fileLogs);
        foreach ($fileLogs as $fileLog) {
            $this->assertFileFailedXsdValidation($fileLog);
            $this->assertContains('File ' . $fileLog['file_name'] . ' failed the XSD validation - the file was not sent', $batchLog['errors']);
        }
        $this->assertArrayNotHasKey('start_upload_time', $batchLog, 'no upload must be registered on the batch log');
        $this->cli->dontSeeInShellOutput('Exporting the file');
    }

    /**
     * A configured XSD file that does not exist is handled like a file that failed the
     * validation - also when the file's content is valid: the file is flagged, the
     * missing XSD file is reported on the log record and the file is not exported.
     */
    public function testMissingXsdFileIsTreatedAsXsdValidationFailure() {
        $this->insertTestGatewaySettings(['xsd_file' => 'no_such_file.xsd']);
        $this->createAccountWithDebt(self::VALID_CUSTOMER_ID, 10);

        $this->generateRequestFile();

        $fileLogs = $this->getFileLogs();
        $this->assertCount(1, $fileLogs);
        $fileLog = current($fileLogs);
        $this->assertFileFailedXsdValidation($fileLog, '/XSD file not found at .*no_such_file\.xsd/');
        $this->tester->dontSeeInLogFile('Failed moving file');
        $this->cli->dontSeeInShellOutput('Exporting the file');
    }

    /**
     * The validation runs only when generator.xsd_file is configured.
     */
    public function testFileIsNotValidatedWithoutXsdFileSetting() {
        $this->insertTestGatewaySettings(['xsd_file' => null]);
        $this->createAccountWithDebt(self::INVALID_CUSTOMER_ID, 10);

        $this->generateRequestFile();

        $fileLogs = $this->getFileLogs();
        $this->assertCount(1, $fileLogs);
        $fileLog = current($fileLogs);
        $this->assertArrayNotHasKey('xsd_validation_failed', $fileLog);
        $this->assertEmpty(preg_grep('/XSD/', $fileLog['errors']), 'no XSD error is expected when no XSD file is configured');
        $this->assertFileExportWasStarted($fileLog);
        $this->tester->dontSeeInLogFile('XSD validation of file');
    }

    /**
     * send_file picks the files whose upload did not finish - the valid file of the
     * batch (its upload was started 7 hours ago) - and never the file that failed the
     * XSD validation, by name or without it. The failed file's log record is not touched.
     *
     * max_records = 2 with 4 debts => 2 files, one of them holds the invalid account.
     */
    public function testSendFileDoesNotPickXsdFailedFile() {
        $this->insertTestGatewaySettings(['max_records' => 2]);
        foreach ([self::VALID_CUSTOMER_ID, self::VALID_CUSTOMER_ID, self::INVALID_CUSTOMER_ID, self::VALID_CUSTOMER_ID] as $index => $customerId) {
            $this->createAccountWithDebt($customerId, ($index + 1) * 10);
        }
        $this->generateRequestFile();
        $failedFileLogs = $this->getFileLogs(['xsd_validation_failed' => true]);
        $validFileLogs = $this->getFileLogs(['xsd_validation_failed' => ['$ne' => true]]);
        $this->assertCount(1, $failedFileLogs);
        $this->assertCount(1, $validFileLogs);
        $failedFileLog = current($failedFileLogs);
        $validFileLog = current($validFileLogs);
        // older than send_file.orphan_time (6 hours)
        $this->setUploadStartTime('-7 hours');

        $this->sendFile($failedFileLog['file_name']);
        $this->tester->seeInLogFile('No relevant files found');
        $this->cli->seeInShellOutput('Nothing was sent');

        $this->sendFile($validFileLog['file_name']);
        $this->tester->seeInLogFile('Found 1 files to send..');

        $this->sendFile();
        $this->tester->seeInLogFile('Found 1 files to send..');

        $this->assertEquals($failedFileLog, current($this->getFileLogs(['stamp' => $failedFileLog['stamp']])), 'send_file must not touch the log record of the file that failed the XSD validation');
    }

    /**
     * The file was validated and found valid / was not validated: not flagged, no XSD
     * error on its log record, and its export was started.
     */
    protected function assertFilePassedXsdValidation(array $fileLog) {
        $this->assertArrayNotHasKey('xsd_validation_failed', $fileLog, $fileLog['file_name'] . ' must not be flagged as failed the XSD validation');
        $this->assertEmpty(preg_grep('/XSD/', $fileLog['errors']), 'no XSD error is expected on the log record of ' . $fileLog['file_name']);
        $this->assertFileExportWasStarted($fileLog);
    }

    /**
     * The file failed the validation: flagged, the validation errors and the "will
     * not be sent" error are on its log record - with the file name - no export was
     * started and the file is still in the local directory.
     *
     * @param array $fileLog the file's log record
     * @param string|null $validationError pattern of the error that failed the file,
     * by default the XSD violation of the invalid customer id
     */
    protected function assertFileFailedXsdValidation(array $fileLog, $validationError = null) {
        $fileName = $fileLog['file_name'];
        $this->assertTrue($fileLog['xsd_validation_failed'] ?? false, $fileName . ' must be flagged as failed the XSD validation');
        if (is_null($validationError)) {
            $validationError = '/^XSD validation of file .*: line \d+ - .*' . preg_quote(self::INVALID_CUSTOMER_ID, '/') . '/';
        }
        $validationErrors = preg_grep($validationError, $fileLog['errors']);
        $this->assertNotEmpty($validationErrors, 'the XSD error of ' . $fileName . ' must be on its log record');
        $this->assertStringContainsString($fileName, current($validationErrors), 'the XSD error must name the file');
        $this->assertContains('File ' . $fileName . ' failed the XSD validation - the file will not be sent', $fileLog['errors']);
        foreach (['path', 'start_upload_time', 'end_upload_time'] as $exportField) {
            $this->assertArrayNotHasKey($exportField, $fileLog, 'the export of ' . $fileName . ' must not be started');
        }
        $this->assertEmpty(preg_grep('/^Failed moving file /', $fileLog['errors']), 'the export of ' . $fileName . ' must not be tried');
        $this->assertFileExists(self::EXPORT_DIRECTORY . '/' . $fileName, 'the file that failed the XSD validation must stay in the local directory');
    }

    protected function assertFileExportWasStarted(array $fileLog) {
        $this->assertArrayHasKey('start_upload_time', $fileLog, 'the export of ' . $fileLog['file_name'] . ' must be started');
        $this->assertEquals(self::EXPORT_DIRECTORY . '/' . $fileLog['file_name'], $fileLog['path'] ?? null);
    }

    /**
     * Create an account of the test gateway with one debt.
     *
     * @param mixed $customerId the gateway customer id - INVALID_CUSTOMER_ID breaks the XSD
     * @param float $amount the debt amount
     * @return array the created account entity
     */
    protected function createAccountWithDebt($customerId, $amount) {
        $account = $this->tester->createAccountWithAllMandatoryCustomFields([
            'payment_gateway' => [
                'active' => [
                    'name' => self::TEST_GATEWAY,
                    'customer_id' => $customerId,
                ],
            ],
        ])['entity'];
        $this->tester->payApi(['aid' => $account['aid'], 'amount' => $amount, 'dir' => 'tc']);
        return $account;
    }

    /**
     * Whether the generated file holds the customer id that the XSD does not accept.
     */
    protected function fileHoldsInvalidCustomerId(array $fileLog) {
        $filePath = self::EXPORT_DIRECTORY . '/' . $fileLog['file_name'];
        $this->assertFileExists($filePath);
        return strpos(file_get_contents($filePath), self::INVALID_CUSTOMER_ID) !== false;
    }

    /**
     * Generate the request file of the test gateway by the CLI. The system log
     * assertions that follow see only what this run logged.
     */
    protected function generateRequestFile() {
        $this->tester->clearLogFile();
        return $this->tester->sendGenerateRequestFileCommand($this->cli, self::TEST_GATEWAY, self::TEST_REQUEST_FILE_TYPE);
    }

    /**
     * Run send_file for the test gateway by the CLI. The system log assertions
     * that follow see only what this run logged.
     *
     * @param string|null $fileName send only this file
     */
    protected function sendFile($fileName = null) {
        $this->tester->clearLogFile();
        return $this->tester->sendSendFileCommand($this->cli, 'payment_gateways', self::TEST_GATEWAY, $fileName);
    }

    /**
     * The log records of the request files of the test gateway (not the batch log), by file name.
     */
    protected function getFileLogs(array $query = []) {
        return $this->tester->getAllFromCollection('log', array_merge([
            'source' => 'custom_payment_files',
            'payment_gateway' => self::TEST_GATEWAY,
            'payments_file_type' => 'transactions_request',
            'is_batch_log' => ['$ne' => true],
        ], $query), ['file_name' => 1]);
    }

    /**
     * The batch log record of the run - a run that generated more than one file has exactly one.
     */
    protected function getBatchLog() {
        $batchLogs = $this->tester->getAllFromCollection('log', [
            'source' => 'custom_payment_files',
            'payment_gateway' => self::TEST_GATEWAY,
            'is_batch_log' => true,
        ]);
        $this->assertCount(1, $batchLogs);
        return current($batchLogs);
    }

    /**
     * Move the upload start of the files whose export was started, e.g. '-7 hours'.
     */
    protected function setUploadStartTime($time) {
        Billrun_Factory::db()->logCollection()->update(
            [
                'source' => 'custom_payment_files',
                'payment_gateway' => self::TEST_GATEWAY,
                'start_upload_time' => ['$exists' => true],
            ],
            ['$set' => ['start_upload_time' => new Mongodloid_Date(strtotime($time))]],
            ['multiple' => true]
        );
    }

    /**
     * The generator looks for the XSD file only under
     * conf/PaymentGateways/{gateway}/{cpf type}/{file type}/xsd/ - the test gateway's
     * directory there is a link to its directory under tests, so the XSD file that
     * is used is the one under tests (nothing is copied).
     */
    protected function getXsdDirectoryLink() {
        return APPLICATION_PATH . '/conf/PaymentGateways/' . self::TEST_GATEWAY;
    }

    protected function linkXsdDirectory() {
        $this->unlinkXsdDirectory();
        // relative to conf/PaymentGateways
        symlink('../../' . self::XSD_GATEWAY_DIRECTORY, $this->getXsdDirectoryLink());
    }

    protected function unlinkXsdDirectory() {
        if (is_link($this->getXsdDirectoryLink())) {
            unlink($this->getXsdDirectoryLink());
        }
    }

    /**
     * Remove the request files of the test gateway from the export directory
     * (file names of getSampleConfiguration: xsdreq<sequence>.xml).
     */
    protected function removeRequestFiles() {
        foreach (glob(self::EXPORT_DIRECTORY . '/xsdreq*.xml') as $requestFile) {
            @unlink($requestFile);
        }
    }

    /**
     * Set the test gateway in the payment gateways configuration.
     *
     * @param array $generatorOverrides generator settings to change, null removes a setting
     */
    protected function insertTestGatewaySettings(array $generatorOverrides = []) {
        $gateways = [];
        foreach ($this->tester->snapshotConfig()['payment_gateways'] ?? [] as $gateway) {
            if (!isset($gateway['name']) || $gateway['name'] !== self::TEST_GATEWAY) {
                $gateways[] = $gateway;
            }
        }
        $gateways[] = $this->getSampleConfiguration($generatorOverrides);
        $this->tester->overrideConfigValue('payment_gateways', $gateways);
        // drop cached singletons so the just-written config is the one used
        $this->tester->resetBillrunInstances();
    }

    /**
     * A gateway with an XML transactions_request file:
     * Document > PaymentRequest > Header (MsgId, NbOfTxs) + a Payment (TxId, Amount, CustId) per transaction.
     */
    public function getSampleConfiguration(array $generatorOverrides = []) {
        $conf = [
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
                    'export_directory' => self::EXPORT_DIRECTORY,
                ],
                'filename' => 'xsdreq[[param2_seq]].xml',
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
                    'type' => 'xml',
                    'separator' => '',
                    'name_space' => 'ns1',
                    'root_attribute' => self::XSD_NAMESPACE,
                    'xsd_file' => self::XSD_FILE,
                    'header_structure' => [
                        ['name' => 'message_id', 'path' => 'Document.PaymentRequest.Header.MsgId', 'type' => 'string', 'predefined_values' => 'log_stamp'],
                        ['name' => 'number_of_transactions', 'path' => 'Document.PaymentRequest.Header.NbOfTxs', 'type' => 'string', 'predefined_values' => 'transactions_num'],
                    ],
                    'data_structure' => [
                        ['name' => 'transaction_id', 'path' => 'Document.PaymentRequest.Payment.TxId', 'type' => 'string',
                            'linked_entity' => ['field_name' => 'txid', 'entity' => 'payment_request']],
                        ['name' => 'transaction_amount', 'path' => 'Document.PaymentRequest.Payment.Amount', 'type' => 'string',
                            'number_format' => ['decimals' => 2, 'dec_point' => '.', 'thousands_sep' => ''],
                            'linked_entity' => ['field_name' => 'amount', 'entity' => 'payment_request']],
                        ['name' => 'customer_id', 'path' => 'Document.PaymentRequest.Payment.CustId', 'type' => 'string',
                            'linked_entity' => ['field_name' => 'payment_gateway.active.customer_id', 'entity' => 'account']],
                    ],
                    'trailer_structure' => [],
                ],
            ]],
        ];
        $generator = array_merge($conf['transactions_request'][0]['generator'], $generatorOverrides);
        $conf['transactions_request'][0]['generator'] = array_filter($generator, function ($setting) {
            return !is_null($setting);
        });
        return $conf;
    }
}
