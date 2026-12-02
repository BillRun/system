<?php

use Codeception\Lib\ModuleContainer;
use Codeception\Module\Cli;

class generateCpRequestFileTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;
    private $cli;
    protected $configModel;
    protected $general_locked_account;
    protected $tested_account;
    protected $tested_whitelist_account;
    protected $tested_bill;
    protected $tested_whitelist_bill;

    protected function _before() {
        $moduleContainer = new ModuleContainer(new \Codeception\Lib\Di(), []);
        $this->cli = new Cli($moduleContainer);
        $this->configModel = new ConfigModel();
        $this->tester->cleanDB();
    }

    protected function _after()
    {
        // Billrun_Base::getInstance caches instances by args - drop them so no
        // test leaks cached state (generator, config readers) into the next one
        $this->tester->resetBillrunInstances();
    }

    /**
     * Function to check if the lock operation locks the right account, and creates request file
     */
    public function testLockOperationProcess() {
        $this->setRelevantData();
        $this->insertMasavRequestFileSettings();
        $this->sendGenerateRequestFileCommand();
        $this->checkTestAccountsBillWasPaidByCpGenerateCommand($this->tested_bill);
        $this->sendGenerateRequestFileWithWhitelistCommand();
        $this->checkTestAccountsBillWasPaidByCpGenerateCommand($this->tested_whitelist_bill);
    }

    /**
     * Function to set relevant test data
     */
    protected function setRelevantData() {
        //create general account just to have operation lock to test the lock of the tested account
        $this->general_locked_account = $this->tester->createAccountWithAllMandatoryCustomFields()['entity'];
        //need to create general operation object
        $this->tester->addOperationToDb("charge_account", $this->general_locked_account['aid'], new \DateTime(), new \DateTime('+1 hour'));
        //create account with masav gateway
        $this->tested_account = $this->tester->createAccountWithAllMandatoryCustomFields([
            "payment_gateway" => [
                "active" => [
                    "name" => "masav",
                    "bank_code" => 1,
                    "bank_branch_num" => 1,
                    "account_num" => 1,
                    "customer_id" => 1
                ]
            ]
        ])['entity'];
        //created debt that will be pulled to the cpg request file
        $this->tester->payApi(['aid' => $this->tested_account['aid'], 'amount' => 10, 'dir' => 'tc']);
        $this->tested_bill = current($this->tester->sendBillapiGet(['aid' => $this->tested_account['aid']],'bills')['details']);
    }

    /**
     * Sends generates request file command
     *
     * @param array $account in case whitelist is sent to the command
     * @return Cli cli object
     */
    protected function sendGenerateRequestFileCommand($account = null, $options = null, $payMode = null) {
        $options = !is_null($options) ? $options : $this->getPgOptions();
        $command = 'php public/index.php --env container --generate --type transactions_request payment_gateway=' . $options['payment_gateway'] . ' file_type=' . $options['file_type'];
        if (!is_null($account)) {
            $command .= " aids=" . $this->tested_whitelist_account['aid'];
        }
        if (!is_null($payMode)) {
            $command .= " pay_mode=" . $payMode;
        }
        $this->cli->runShellCommand($command);
        return $this->cli;
    }

    /**
     * Function to set new data for "whitelist" check + execute command
     */
    protected function sendGenerateRequestFileWithWhitelistCommand() {
        //create account with masav gateway
        $this->tested_whitelist_account = $this->tester->createAccountWithAllMandatoryCustomFields([
            "payment_gateway" => [
                "active" => [
                    "name" => "masav",
                    "bank_code" => 1,
                    "bank_branch_num" => 1,
                    "account_num" => 1,
                    "customer_id" => 1
                ]
            ]
        ])['entity'];
        //created debt that will be pulled to the cpg request file
        $this->tester->payApi(['aid' => $this->tested_whitelist_account['aid'], 'amount' => 10, 'dir' => 'tc']);
        $this->tested_whitelist_bill = current($this->tester->sendBillapiGet(['aid' => $this->tested_whitelist_account['aid']],'bills')['details']);
        $this->sendGenerateRequestFileCommand($this->tested_whitelist_bill);
    }

    public function getPgOptions() {
        return ['payment_gateway' => 'masav', 'file_type' => 'masav_request', 'parameters' => []];
    }

    /**
     * Function to check the result. As decided, checking the effected bills is enough.
     */
    public function checkTestAccountsBillWasPaidByCpGenerateCommand($bill) {
        $this->tester->verifyCollectionRecord(
            'bills',
            [
                'aid' => $bill['aid'],
                'txid' => $bill['txid'],
                'dir' => $bill['dir'],
                'paid' => "2",
                'pending_covering_amount' => $bill['amount']
            ]);
        $this->tester->verifyCollectionRecord(
            'bills',
            [
                'aid' => $bill['aid'],
                'dir' => 'fc',
                'log_stamp' => ['$exists' => true],
                'process_time' => ['$exists' => true],
                'file' => ['$exists' => true],
                'pending_covering_amount' => $bill['amount'],
                'pays.id' => $bill['txid'],
                'pays.amount' => ['$eq' => $bill['amount']]
            ]);
    }

    /**
     * BRCD-5302
     */
    public function testNoPerRowAccountLoadAfterBulkLoad() {
        $this->insertMasavRequestFileSettings();
        $accounts = [];
        for ($i = 0; $i < 2; $i++) {
            $customerId = 100 + $i;
            $account = $this->tester->createAccountWithAllMandatoryCustomFields([
                "payment_gateway" => [
                    "active" => [
                        "name" => "masav",
                        "bank_code" => 1,
                        "bank_branch_num" => 1,
                        "account_num" => 1,
                        "customer_id" => $customerId
                    ]
                ]
            ])['entity'];
            $this->tester->payApi(['aid' => $account['aid'], 'amount' => 10, 'dir' => 'tc']);
            $accounts[] = ['aid' => $account['aid'], 'customer_id' => $customerId];
        }
        $this->tester->clearLogFile();
        $this->sendGenerateRequestFileCommand();
        $this->tester->dontSeeInLogFile('Custom PG generator: preloaded account missing');
        foreach ($accounts as $acc) {
            $expectedSavedCustomerId = str_pad((string) $acc['customer_id'], 9, '0', STR_PAD_LEFT);
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $acc['aid'],
                'dir' => 'fc',
                'log_stamp' => ['$exists' => true],
                'pg_request.customer_id' => $expectedSavedCustomerId,
            ]);
        }
    }

    /**
     * BRCD-5327
     *
     * The `value_mult` configuration in the generator's data_structure must be
     * applied against the amount exactly ONCE, not twice.
     *
     * With amount = 5 and value_mult = 100 the saved value must be 500
     * (5 * 100), and NOT 50000 (5 * 100 * 100).
     *
     * The amount is saved to the bill (save_to_bill => true) under
     * `pg_request.value_mult_amount`, so we assert the single-multiplication
     * result there.
     */
    public function testValueMultAppliedOnceInDataStructure() {
        $this->insertMasavRequestFileSettings();
        $account = $this->tester->createAccountWithAllMandatoryCustomFields([
            "payment_gateway" => [
                "active" => [
                    "name" => "masav",
                    "bank_code" => 1,
                    "bank_branch_num" => 1,
                    "account_num" => 1,
                    "customer_id" => 1
                ]
            ]
        ])['entity'];
        //created debt of 5 that will be pulled to the cpg request file
        $this->tester->payApi(['aid' => $account['aid'], 'amount' => 5, 'dir' => 'tc']);

        $this->sendGenerateRequestFileCommand();

        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $account['aid'],
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
            'pg_request.value_mult_amount' => 500,
        ]);
    }

    /**
     * BRCD-5327
     *
     * Regression guard: every formatting attribute handled by
     * Billrun_Util::formattingValue() (value_mult, number_format, date,
     * substring, padding) must be applied to the data_structure value exactly
     * ONCE. A second application (the original value_mult bug) would corrupt the
     * value saved to the bill, so we assert the single-application result of each
     * attribute on its matching pg_request.<field>.
     */
    public function testFormattingAttributesAppliedOnceInDataStructure() {
        $this->insertMasavRequestFileSettings();
        
        $account = $this->tester->createAccountWithAllMandatoryCustomFields([
            "payment_gateway" => [
                "active" => [
                    "name" => "masav",
                    "bank_code" => 1,
                    "bank_branch_num" => 1,
                    "account_num" => 1,
                    "customer_id" => 1
                ]
            ]
        ])['entity'];
        //created debt of 5 that will be pulled to the cpg request file
        $this->tester->payApi(['aid' => $account['aid'], 'amount' => 5, 'dir' => 'tc']);

        $this->sendGenerateRequestFileCommand();

        $this->tester->verifyCollectionRecord('bills', [
            'aid' => $account['aid'],
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
            'pg_request.value_mult_amount' => 500,         // value_mult applied once (doubled => 50000)
            'pg_request.customer_id'       => '000000001', // padding applied once (customer_id=1, len 9)
            'pg_request.reg_number_format' => '1,234.50',  // number_format applied once (doubled => "1.00")
            'pg_request.reg_date'          => '20200115',  // date applied once (doubled => "19700822")
            'pg_request.reg_substring'     => 'BCD',       // substring applied once (doubled => "CD")
            'pg_request.reg_padding'       => '******42',  // padding applied once
            'pg_request.reg_relative_time' => '20200114',  // date - 1 day, applied once (doubled => "20200113")
        ]);
    }

    /**
     * BRCD-4676
     *
     * With pay_mode=multiple_payments the generator must group the outstanding
     * bills by their unique_id (invoice_id / txid) rather than by account, so
     * every debt is charged in its OWN payment. This is the opposite of the
     * default one_payment mode, where all of an account's debts are aggregated
     * into a single payment.
     *
     * A single account is given THREE separate debts (10, 20, 30). We also set
     * max_records_per_batch=1 so the loader pulls one bill per batch, which
     * exercises the multiple_payments pagination in getAlreadyLoadedQuery()
     * (the keyset cursor that seeks past the last loaded unique_id_str).
     * The expected result is THREE
     * distinct fc payments - one covering each debt - and not a single
     * aggregated payment of 60.
     */
    public function testMultiplePaymentsPayModeChargesEachBillSeparately() {
        // one bill per batch, to also cover the multiple_payments pagination cursor
        $this->insertMasavRequestFileSettings(['max_records_per_batch' => 1]);
        $account = $this->tester->createAccountWithAllMandatoryCustomFields([
            "payment_gateway" => [
                "active" => [
                    "name" => "masav",
                    "bank_code" => 1,
                    "bank_branch_num" => 1,
                    "account_num" => 1,
                    "customer_id" => 1
                ]
            ]
        ])['entity'];

        // Three separate debts for the SAME account.
        $amounts = [10, 20, 30];
        foreach ($amounts as $amount) {
            $this->tester->payApi(['aid' => $account['aid'], 'amount' => $amount, 'dir' => 'tc']);
        }
        $debts = $this->tester->sendBillapiGet(['aid' => $account['aid']], 'bills')['details'];
        $this->assertCount(count($amounts), $debts, 'expected one debt bill per payApi call');

        $this->sendGenerateRequestFileCommand(null, null, 'multiple_payments');

        // Each debt is fully covered by its own dedicated payment.
        foreach ($debts as $debt) {
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $account['aid'],
                'txid' => $debt['txid'],
                'dir' => $debt['dir'],
                'paid' => "2",
                'pending_covering_amount' => $debt['amount'],
            ]);
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $account['aid'],
                'dir' => 'fc',
                'log_stamp' => ['$exists' => true],
                'pending_covering_amount' => $debt['amount'],
                'pays.0.id' => $debt['txid'],
                'pays.0.amount' => ['$eq' => $debt['amount']],
            ]);
        }

        // The defining behaviour of multiple_payments: one payment per debt bill
        // (three fc payments), rather than a single aggregated one.
        $this->tester->verifyCollectionCount('bills', count($amounts), [
            'aid' => $account['aid'],
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
        ]);
    }

    /**
     * BRCD-4676
     *
     * Counterpart to testMultiplePaymentsPayModeChargesEachBillSeparately.
     *
     * With pay_mode=one_payment (the default) the generator groups the
     * outstanding bills by account, so ALL of an account's debts are charged
     * in a SINGLE aggregated payment. A single account is given THREE separate
     * debts (10, 20, 30). We keep max_records_per_batch=1 - here it exercises
     * the one_payment pagination in getAlreadyLoadedQuery() (the keyset cursor
     * that seeks past the last loaded account, aid as the tie breaker). The
     * expected result is exactly ONE fc payment whose 'pays' list covers all
     * three debts, and not three separate payments.
     */
    public function testOnePaymentPayModeAggregatesBillsIntoSinglePayment() {
        // one entity per batch, to also cover the one_payment (aid based) pagination cursor
        $this->insertMasavRequestFileSettings(['max_records_per_batch' => 1]);
        $account = $this->tester->createAccountWithAllMandatoryCustomFields([
            "payment_gateway" => [
                "active" => [
                    "name" => "masav",
                    "bank_code" => 1,
                    "bank_branch_num" => 1,
                    "account_num" => 1,
                    "customer_id" => 1
                ]
            ]
        ])['entity'];

        // Three separate debts for the SAME account.
        $amounts = [10, 20, 30];
        foreach ($amounts as $amount) {
            $this->tester->payApi(['aid' => $account['aid'], 'amount' => $amount, 'dir' => 'tc']);
        }
        $debts = $this->tester->sendBillapiGet(['aid' => $account['aid']], 'bills')['details'];
        $this->assertCount(count($amounts), $debts, 'expected one debt bill per payApi call');

        $this->sendGenerateRequestFileCommand(null, null, 'one_payment');

        // Every debt is covered, and all of them by the same single payment.
        foreach ($debts as $debt) {
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $account['aid'],
                'txid' => $debt['txid'],
                'dir' => $debt['dir'],
                'paid' => "2",
                'pending_covering_amount' => $debt['amount'],
            ]);
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $account['aid'],
                'dir' => 'fc',
                'log_stamp' => ['$exists' => true],
                'pays' => ['$elemMatch' => ['id' => $debt['txid'], 'amount' => $debt['amount']]],
            ]);
        }

        // The defining behaviour of one_payment: all debts merged into a single
        // fc payment, rather than one payment per bill.
        $this->tester->verifyCollectionCount('bills', 1, [
            'aid' => $account['aid'],
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
        ]);
    }

    /**
     * BRCD-4676
     *
     * Same as testMultiplePaymentsPayModeChargesEachBillSeparately, but with
     * the default batch size (no max_records_per_batch). This proves the
     * per-bill charging of multiple_payments is driven purely by the grouping
     * (by unique_id), and holds even when every bill is loaded in one batch -
     * i.e. it does not depend on the batching/pagination path.
     */
    public function testMultiplePaymentsPayModeChargesEachBillSeparatelyDefaultBatch() {
        $this->insertMasavRequestFileSettings();
        $account = $this->tester->createAccountWithAllMandatoryCustomFields([
            "payment_gateway" => [
                "active" => [
                    "name" => "masav",
                    "bank_code" => 1,
                    "bank_branch_num" => 1,
                    "account_num" => 1,
                    "customer_id" => 1
                ]
            ]
        ])['entity'];

        // Three separate debts for the SAME account.
        $amounts = [10, 20, 30];
        foreach ($amounts as $amount) {
            $this->tester->payApi(['aid' => $account['aid'], 'amount' => $amount, 'dir' => 'tc']);
        }
        $debts = $this->tester->sendBillapiGet(['aid' => $account['aid']], 'bills')['details'];
        $this->assertCount(count($amounts), $debts, 'expected one debt bill per payApi call');

        $this->sendGenerateRequestFileCommand(null, null, 'multiple_payments');

        // Each debt is fully covered by its own dedicated payment.
        foreach ($debts as $debt) {
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $account['aid'],
                'txid' => $debt['txid'],
                'dir' => $debt['dir'],
                'paid' => "2",
                'pending_covering_amount' => $debt['amount'],
            ]);
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $account['aid'],
                'dir' => 'fc',
                'log_stamp' => ['$exists' => true],
                'pending_covering_amount' => $debt['amount'],
                'pays.0.id' => $debt['txid'],
                'pays.0.amount' => ['$eq' => $debt['amount']],
            ]);
        }

        // The defining behaviour of multiple_payments: one payment per debt bill
        // (three fc payments), rather than a single aggregated one.
        $this->tester->verifyCollectionCount('bills', count($amounts), [
            'aid' => $account['aid'],
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
        ]);
    }

    /**
     * BRCD-4676
     *
     * Complex batching guard for multiple_payments across THREE batches with a
     * mix of invoice (inv) and receipt (rec) debts.
     *
     * One account is given 6 outstanding debts - 3 invoices (unpadded invoice_id,
     * so '9...' unique_id strings) and 3 receipts (zero-padded txid, so '0...'
     * strings) - and max_records_per_batch = 2, so the loader runs 3 full batches.
     * With multiple_payments each debt is charged in its own payment, so the run
     * must:
     *   (a) charge every debt exactly once - none skipped, none charged twice in a
     *       later batch (the keyset pagination guarantee);
     *   (b) process debts newest-unique_id-first, which - because invoice_id
     *       strings sort above zero-padded txid strings - also charges all inv
     *       before all rec.
     */
    public function testMixedInvRecMultiplePaymentsOrderAndNoDuplicatesAcrossBatches() {
        $this->insertMasavRequestFileSettings(['max_records_per_batch' => 2]);
        $account = $this->createMasavAccount(1);
        $aid = $account['aid'];

        // 3 invoice debts (invoice_id -> '9...' unique_id strings) ...
        foreach ([900001 => 11, 900002 => 22, 900003 => 33] as $invoiceId => $amount) {
            $this->insertInvoiceDebt($aid, $invoiceId, $amount);
        }
        // ... and 3 receipt debts (createTxid zero-pads to 13 -> '0...' strings).
        foreach ([10, 20, 30] as $amount) {
            $this->tester->payApi(['aid' => $aid, 'amount' => $amount, 'dir' => 'tc']);
        }

        $this->sendGenerateRequestFileCommand(null, null, 'multiple_payments');

        // (a) exactly one fc per debt (6) - proves no debt was skipped and none was
        // charged in more than one of the 3 batches.
        $this->tester->verifyCollectionCount('bills', 6, [
            'aid' => $aid,
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
        ]);

        // (b) the fc payments, read in creation order (their own ascending txid ==
        // the order they were processed across all batches), must cover debts by
        // strictly descending unique_id string. Descending order simultaneously
        // proves "newest first" and "inv ('9...') before rec ('0...')".
        $coveredIds = array_map(function ($fc) {
            return (string) $fc['pays'][0]['id'];
        }, $this->getGeneratedFcBillsSortedByTxid($aid));
        $this->assertCount(6, $coveredIds, 'expected one covered debt per fc payment');
        $this->assertSame(6, count(array_unique($coveredIds)), 'a debt was covered by more than one batch');
        $expectedOrder = $coveredIds;
        rsort($expectedOrder, SORT_STRING);
        $this->assertSame($expectedOrder, $coveredIds, 'debts were not charged newest-unique_id-first / inv-before-rec across batches');
    }

    /**
     * BRCD-4676
     *
     * Complex batching guard for one_payment across THREE batches with a mix of
     * invoice (inv) and receipt (rec) debts.
     *
     * Three accounts each get one invoice + two receipt debts (3 debts each), and
     * max_records_per_batch = 1, so each account is pulled in its own batch. With
     * one_payment all of an account's debts are aggregated into a single payment,
     * so the run must:
     *   (a) produce exactly one fc per account (3) - an account is never split or
     *       re-charged across batches (whole-account atomicity of the cursor);
     *   (b) each fc aggregates ALL THREE of its account's debts;
     *   (c) process the accounts newest-first by their MAX unique_id, which is each
     *       account's invoice_id, so descending invoice_id => the account order.
     */
    public function testMixedInvRecOnePaymentOrderAndNoDuplicatesAcrossBatches() {
        $this->insertMasavRequestFileSettings(['max_records_per_batch' => 1]);

        // invoice_id drives the account order (it is each account's max unique_id:
        // an unpadded '9...' string always sorts above the zero-padded '0...' txids
        // of the receipt debts).
        $invoiceIds = [900010, 900020, 900030];
        $aidByInvoice = [];
        foreach ($invoiceIds as $i => $invoiceId) {
            $acc = $this->createMasavAccount($i + 1);
            $this->insertInvoiceDebt($acc['aid'], $invoiceId, 10 * ($i + 1));
            // two receipt debts per account, to also cover aggregation of several
            // rec bills (plus the invoice) into the single one_payment charge.
            $this->tester->payApi(['aid' => $acc['aid'], 'amount' => 5, 'dir' => 'tc']);
            $this->tester->payApi(['aid' => $acc['aid'], 'amount' => 7, 'dir' => 'tc']);
            $aidByInvoice[$invoiceId] = $acc['aid'];
        }

        $this->sendGenerateRequestFileCommand(null, null, 'one_payment');

        // (a) exactly one fc per account (3) - no account skipped or re-charged in a
        // later batch.
        $this->tester->verifyCollectionCount('bills', 3, [
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
        ]);

        // (b) each account's single fc aggregates all three of its debts (invoice +
        // two receipts).
        foreach ($aidByInvoice as $invoiceId => $accAid) {
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $accAid,
                'dir' => 'fc',
                'log_stamp' => ['$exists' => true],
                'pays' => ['$size' => 3],
            ]);
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $accAid,
                'dir' => 'fc',
                'pays' => ['$elemMatch' => ['id' => $invoiceId]],
            ]);
        }

        // (c) accounts processed newest-invoice-first: fc creation order (ascending
        // own txid) must be invoice 900030, 900020, 900010.
        $actualAids = array_map(function ($fc) {
            return (int) $fc['aid'];
        }, $this->getGeneratedFcBillsSortedByTxid());
        $expectedAids = [$aidByInvoice[900030], $aidByInvoice[900020], $aidByInvoice[900010]];
        $this->assertSame($expectedAids, $actualAids, 'accounts not processed newest-invoice-first across batches, or an account was duplicated');
    }

    /**
     * BRCD-4676
     *
     * Customer case: a suspended-debit bill must not cut the batched charging
     * short.
     *
     * When the customer aggregator passthrough copies the account's suspend
     * flag onto the invoice bill (customer.aggregator.passthrough_data
     * [suspend_debit]="suspend_debit"), getBillsAggregateValues() drops the
     * suspended bill from the aggregate only AFTER the $limit
     * (max_records_per_batch) stage. The generator then gets back FEWER
     * entities than max_records_per_batch, and its batching loop - which keeps
     * pulling only while a batch comes back full - wrongly concludes the bills
     * are exhausted and stops after the first batch.
     *
     * Original report: max_records_per_batch=10, 31 bills to pay, the bill
     * with the HIGHEST invoice_id suspended => only the 9 other bills of the
     * first batch were charged instead of all 30 non-suspended ones. Scaled
     * down here: max_records_per_batch=3, 7 bills (invoice_id 900001..900007),
     * 900007 suspended. The bug charges only 900006 + 900005 (2 bills);
     * expected is all 6 non-suspended bills charged, and the suspended one
     * left untouched.
     */
    public function testSuspendDebitBillDoesNotCutBatchedChargingShort() {
        $this->insertMasavRequestFileSettings(['max_records_per_batch' => 3]);

        $invoiceIds = [900001, 900002, 900003, 900004, 900005, 900006];
        $aidByInvoice = [];
        foreach ($invoiceIds as $i => $invoiceId) {
            $acc = $this->createMasavAccount($i + 1);
            $this->insertInvoiceDebt($acc['aid'], $invoiceId, 10 * ($i + 1));
            $aidByInvoice[$invoiceId] = $acc['aid'];
        }
        // The bill with the HIGHEST invoice_id is the suspended one, so it is
        // part of the FIRST batch. suspend_debit is set on the bill itself,
        // exactly as the aggregator passthrough_data stamps it at cycle time.
        $suspendedAccount = $this->createMasavAccount(7);
        $this->insertInvoiceDebt($suspendedAccount['aid'], 900007, 70, ['suspend_debit' => true]);

        $this->sendGenerateRequestFileCommand();

        // Every non-suspended bill is charged: the short first batch (2 loaded
        // out of max_records_per_batch=3) must not stop the loader before the
        // remaining bills are pulled.
        $this->tester->verifyCollectionCount('bills', count($invoiceIds), [
            'dir' => 'fc',
            'log_stamp' => ['$exists' => true],
        ]);
        foreach ($aidByInvoice as $invoiceId => $accAid) {
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $accAid,
                'dir' => 'fc',
                'log_stamp' => ['$exists' => true],
                'pays' => ['$elemMatch' => ['id' => $invoiceId]],
            ]);
        }
        // ... and the suspended bill itself is NOT charged.
        $this->tester->verifyCollectionCount('bills', 0, [
            'aid' => $suspendedAccount['aid'],
            'dir' => 'fc',
        ]);
    }

    /**
     * BRCD-5456
     *
     * When max_records is hit the run must continue into a new file until all the
     * records are exported. A separate batch/parent log record is created (flagged
     * is_batch_log, its own stamp is the batch_id, sums the run's totals); every
     * file gets a regular log record carrying the batch_id (its presence marks a
     * batch member - nested under the parent row in the CPF list), and all the
     * run's bills carry the batch_id next to their own file's log_stamp.
     *
     * max_records = 1 with 3 debts => 3 member files + one batch/parent log.
     */
    public function testBatchGeneratesMultipleFilesWithSharedBatchId() {
        $this->insertMasavRequestFileSettings(['max_records' => 1]);
        $amounts = [10, 20, 30];
        $accounts = [];
        foreach ($amounts as $index => $amount) {
            $account = $this->createMasavAccount($index + 1);
            $this->tester->payApi(['aid' => $account['aid'], 'amount' => $amount, 'dir' => 'tc']);
            $accounts[] = $account;
        }

        $this->sendGenerateRequestFileCommand();

        // one separate batch/parent log record, closed with the run's totals
        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs, 'expected exactly one batch/parent log record');
        $batchLog = current($batchLogs);
        $batchId = $batchLog['stamp'];
        $this->assertArrayNotHasKey('batch_id', $batchLog, 'the batch log stamp is the batch_id - no separate batch_id field');
        $this->assertArrayNotHasKey('file_name', $batchLog, 'the batch log is not a file - it has no file name');
        $this->assertEquals(3, $batchLog['files_count']);
        $this->assertEquals(3, $batchLog['transactions'], 'the batch log holds the total transactions of the run');
        $this->assertEquals(array_sum($amounts), $batchLog['total_amount']);
        $this->assertEquals(3, $batchLog['entities_loaded']);
        $this->assertEquals(3, $batchLog['entities_treated']);
        $this->assertContains('generator entities loaded: 3', $batchLog['info']);
        $this->assertContains('generator entities treated: 3', $batchLog['info']);
        $this->assertArrayHasKey('start_process_time', $batchLog);
        $this->assertArrayHasKey('process_time', $batchLog);

        // every file (the first one retroactively) got a regular log record carrying the shared batch_id
        $fileLogs = $this->getCpfLogs(['batch_id' => $batchId]);
        $this->assertCount(3, $fileLogs, 'every file of the batch must have its own log record');
        $this->assertCount(3, array_unique(array_column($fileLogs, 'file_name')), 'every batch file must have its own file name');
        foreach ($fileLogs as $fileLog) {
            $this->assertEquals(1, $fileLog['transactions']);
        }
        // every file log holds its own total_amount (one debt each here), and
        // together they make up exactly the batch log's total_amount
        $fileAmounts = array_column($fileLogs, 'total_amount');
        sort($fileAmounts);
        $this->assertEquals($amounts, $fileAmounts);
        $this->assertEquals($batchLog['total_amount'], array_sum($fileAmounts));

        // every bill created by the run carries the shared batch_id
        foreach ($accounts as $account) {
            $this->tester->verifyCollectionRecord('bills', [
                'aid' => $account['aid'],
                'dir' => 'fc',
                'batch_id' => $batchId,
                'log_stamp' => ['$exists' => true],
            ]);
        }
        // the bills spread over the 3 files (3 distinct per-file log stamps), and
        // none of them is the batch stamp - every bill's log_stamp is its own
        // file's stamp, the batch link is only the batch_id field
        $billLogStamps = array_column($this->getGeneratedFcBillsSortedByTxid(), 'log_stamp');
        $this->assertCount(3, array_unique($billLogStamps));
        $this->assertCount(0, array_keys($billLogStamps, $batchId));
    }

    /**
     * BRCD-5456
     *
     * A run that fits in a single file behaves exactly as before: no batch level
     * log record, no batch_id anywhere - batch_id marks only the files (and
     * bills) of a run that actually split on max_records.
     */
    public function testSingleFileRunCreatesNoBatchLog() {
        $this->insertMasavRequestFileSettings();
        $account = $this->createMasavAccount(1);
        $this->tester->payApi(['aid' => $account['aid'], 'amount' => 10, 'dir' => 'tc']);

        $this->sendGenerateRequestFileCommand();

        $bills = $this->getGeneratedFcBillsSortedByTxid($account['aid']);
        $this->assertCount(1, $bills);
        $this->assertArrayNotHasKey('batch_id', $bills[0], 'a single file run must not stamp batch_id on its bills');
        $this->assertCount(0, $this->getCpfLogs(['is_batch_log' => true]), 'no batch level log record for a single file run');
        $this->assertCount(0, $this->getCpfLogs(['batch_id' => ['$exists' => true]]), 'no batch_id on a single file run log record');
        $fileLogs = $this->getCpfLogs([]);
        $this->assertCount(1, $fileLogs);
        $fileLog = current($fileLogs);
        $this->assertSame($bills[0]['log_stamp'], $fileLog['stamp']);
        $this->assertEquals(1, $fileLog['transactions']);
        $this->assertEquals(10, $fileLog['total_amount'], 'a single file log holds its own total_amount');
    }

    /**
     * BRCD-5456
     *
     * The max_files safety cap bounds the number of files one run may generate:
     * the run stops with an alert on the batch log, and the untreated debts stay
     * unpaid for the next run to pick up.
     *
     * max_records = 1, max_files = 2 with 3 debts => 2 files, 1 debt left unpaid.
     */
    public function testBatchStopsOnMaxFilesCap() {
        $this->insertMasavRequestFileSettings(['max_records' => 1, 'max_files' => 2]);
        $accounts = [];
        for ($i = 1; $i <= 3; $i++) {
            $account = $this->createMasavAccount($i);
            $this->tester->payApi(['aid' => $account['aid'], 'amount' => 10, 'dir' => 'tc']);
            $accounts[] = $account;
        }

        $this->sendGenerateRequestFileCommand();

        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs);
        $batchLog = current($batchLogs);
        $this->assertEquals(2, $batchLog['files_count']);
        $this->assertEquals(2, $batchLog['transactions']);
        $this->assertEquals(20, $batchLog['total_amount'], 'the batch total_amount covers only the files that were generated');
        $this->assertNotEmpty(preg_grep('/maximum of 2 generated files/', $batchLog['errors']), 'the batch log must carry the max_files stop alert');
        $this->assertCount(2, $this->getCpfLogs(['batch_id' => $batchLog['stamp']]));
        // only 2 of the 3 debts were paid - the third stays for the next run
        $this->assertCount(2, $this->getGeneratedFcBillsSortedByTxid());
    }

    /**
     * BRCD-5456
     *
     * A run with exactly max_records debts fits in one file: the run does not
     * split, so there is no second (empty) file, no batch/parent log and no
     * batch_id on the file log or on the bills.
     *
     * max_records = 2 with 2 debts => 1 file with 2 transactions.
     */
    public function testExactlyMaxRecordsCreatesSingleFileWithoutBatch() {
        $this->insertMasavRequestFileSettings(['max_records' => 2]);
        $this->createMasavAccountsWithDebts([10, 20]);

        $this->sendGenerateRequestFileApi();

        $this->assertCount(0, $this->getCpfLogs(['is_batch_log' => true]), 'a run that fits in one file must not create a batch log');
        $fileLogs = $this->getCpfLogs([]);
        $this->assertCount(1, $fileLogs, 'exactly max_records debts must be exported in a single file');
        $fileLog = current($fileLogs);
        $this->assertArrayNotHasKey('batch_id', $fileLog, 'a single file run must not stamp batch_id on its log record');
        $this->assertEquals(2, $fileLog['transactions']);
        $this->assertEquals(30, $fileLog['total_amount']);
        $bills = $this->getGeneratedFcBillsSortedByTxid();
        $this->assertCount(2, $bills);
        foreach ($bills as $bill) {
            $this->assertArrayNotHasKey('batch_id', $bill, 'a single file run must not stamp batch_id on its bills');
            $this->assertSame($fileLog['stamp'], $bill['log_stamp']);
        }
    }

    /**
     * BRCD-5456
     *
     * When the number of debts is a multiple of max_records the last file is
     * full, and the run must stop there - no extra, empty file (and log record)
     * after it.
     *
     * max_records = 2 with 4 debts => 2 files with 2 transactions each.
     */
    public function testMultipleOfMaxRecordsCreatesNoEmptyFile() {
        $this->insertMasavRequestFileSettings(['max_records' => 2]);
        $this->createMasavAccountsWithDebts([10, 20, 30, 40]);

        $this->sendGenerateRequestFileApi();

        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs);
        $batchLog = current($batchLogs);
        $this->assertEquals(2, $batchLog['files_count']);
        $this->assertEquals(4, $batchLog['transactions']);
        $this->assertEquals(100, $batchLog['total_amount']);
        $fileLogs = $this->getCpfLogs(['batch_id' => $batchLog['stamp']]);
        $this->assertCount(2, $fileLogs);
        foreach ($fileLogs as $fileLog) {
            $this->assertEquals(2, $fileLog['transactions'], 'every file of the batch must be full');
        }
        // the 2 files and their batch log are the only log records - no third, empty file
        $this->assertCount(3, $this->getCpfLogs([]));
        $bills = $this->getGeneratedFcBillsSortedByTxid();
        $this->assertCount(4, $bills);
        foreach ($bills as $bill) {
            $this->assertSame($batchLog['stamp'], $bill['batch_id']);
        }
    }

    /**
     * BRCD-5456
     *
     * Every file of a batch holds only its own transactions: its data rows are
     * exactly the payments created with this file's log_stamp (same txid and
     * amount), its trailer counts only its own rows, and every payment of the
     * run is written to exactly one file.
     *
     * max_records = 2 with 5 debts => 3 files with 2 / 2 / 1 transactions.
     */
    public function testBatchFilesContentHoldOwnTransactions() {
        $this->insertMasavRequestFileSettings(['max_records' => 2]);
        $this->createMasavAccountsWithDebts([10, 20, 30, 40, 50]);
        // the generator appends to an existing file of the same name, and the
        // autoinc file names repeat between runs (the sequence wraps at 999 and
        // is not reset by cleanDB) - so drop the files previous runs left behind
        $this->removeMasavRequestFiles();

        $this->sendGenerateRequestFileApi();

        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs);
        $fileLogs = $this->getCpfLogs(['batch_id' => current($batchLogs)['stamp']]);
        $this->assertCount(3, $fileLogs);
        $this->assertCount(3, array_unique(array_column($fileLogs, 'file_name')), 'every batch file must have its own file name');
        $bills = $this->getGeneratedFcBillsSortedByTxid();
        $this->assertCount(5, $bills);

        $transactionsPerFile = [];
        $txidsInFiles = [];
        foreach ($fileLogs as $fileLog) {
            $expectedTransactions = [];
            foreach ($bills as $bill) {
                if ($bill['log_stamp'] !== $fileLog['stamp']) {
                    continue;
                }
                $this->assertSame($fileLog['file_name'], $bill['file'], 'a payment must point to the file it was written to');
                $expectedTransactions[$this->getMasavFileTxid($bill['txid'])] = (float) $bill['amount'];
            }
            $this->assertFileExists($fileLog['path']);
            $fileContent = $this->readMasavRequestFile($fileLog['path']);
            ksort($expectedTransactions);
            ksort($fileContent['transactions']);
            $this->assertSame($expectedTransactions, $fileContent['transactions'], 'file ' . $fileLog['file_name'] . ' must hold exactly the payments created for it');
            $this->assertSame(count($expectedTransactions), $fileContent['trailer_transactions'], 'the trailer of ' . $fileLog['file_name'] . ' must count only its own transactions');
            $this->assertEquals($fileLog['transactions'], count($expectedTransactions));
            $this->assertEquals($fileLog['total_amount'], array_sum($expectedTransactions));
            $transactionsPerFile[] = count($expectedTransactions);
            $txidsInFiles = array_merge($txidsInFiles, array_keys($fileContent['transactions']));
        }
        sort($transactionsPerFile);
        $this->assertSame([1, 2, 2], $transactionsPerFile);
        // every payment of the run is in exactly one of the files
        $this->assertCount(5, $txidsInFiles);
        $this->assertCount(5, array_unique($txidsInFiles));
    }

    /**
     * BRCD-5456
     *
     * pay_mode=one_payment in a batch: all the debts of an account stay in ONE
     * transaction, so the account counts once towards max_records.
     *
     * max_records = 2, account A with 2 debts + accounts B, C with 1 debt each
     * => 3 transactions in 2 files (2 + 1).
     */
    public function testBatchOnePaymentKeepsAccountDebtsInOneTransaction() {
        $this->insertMasavRequestFileSettings(['max_records' => 2]);
        $accountA = $this->seedTwoDebtsAccountBetweenOtherAccounts();

        $this->sendGenerateRequestFileApi('one_payment');

        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs);
        $batchLog = current($batchLogs);
        $this->assertEquals(2, $batchLog['files_count']);
        $this->assertEquals(3, $batchLog['transactions']);
        $this->assertEquals(100, $batchLog['total_amount']);
        $fileTransactions = array_column($this->getCpfLogs(['batch_id' => $batchLog['stamp']]), 'transactions');
        sort($fileTransactions);
        $this->assertEquals([1, 2], $fileTransactions);

        $paymentsOfA = $this->getGeneratedFcBillsSortedByTxid($accountA['aid']);
        $this->assertCount(1, $paymentsOfA, 'one_payment must charge both debts of the account in a single transaction');
        $this->assertEquals(50, $paymentsOfA[0]['amount']);
        $this->assertCount(2, $paymentsOfA[0]['pays'], 'the single transaction must cover both debts');
        $this->assertSame($batchLog['stamp'], $paymentsOfA[0]['batch_id']);
        $this->assertCount(3, $this->getGeneratedFcBillsSortedByTxid());
    }

    /**
     * BRCD-5456
     *
     * pay_mode=multiple_payments in a batch: every debt is its own transaction
     * and counts on its own towards max_records, so the debts of one account can
     * land in different files of the batch - each payment with its own file's
     * log_stamp, and both with the shared batch_id.
     *
     * max_records = 2, account A with 2 debts (the oldest and the newest one) +
     * accounts B, C with 1 debt each => 4 transactions in 2 files (2 + 2), the
     * two payments of account A in different files.
     */
    public function testBatchMultiplePaymentsSplitsAccountDebtsBetweenFiles() {
        $this->insertMasavRequestFileSettings(['max_records' => 2]);
        $accountA = $this->seedTwoDebtsAccountBetweenOtherAccounts();

        $this->sendGenerateRequestFileApi('multiple_payments');

        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs);
        $batchLog = current($batchLogs);
        $this->assertEquals(2, $batchLog['files_count']);
        $this->assertEquals(4, $batchLog['transactions']);
        $this->assertEquals(100, $batchLog['total_amount']);
        $fileLogs = $this->getCpfLogs(['batch_id' => $batchLog['stamp']]);
        $this->assertCount(2, $fileLogs);
        foreach ($fileLogs as $fileLog) {
            $this->assertEquals(2, $fileLog['transactions']);
        }

        $paymentsOfA = $this->getGeneratedFcBillsSortedByTxid($accountA['aid']);
        $this->assertCount(2, $paymentsOfA, 'multiple_payments must charge every debt of the account in its own transaction');
        $amountsOfA = array_column($paymentsOfA, 'amount');
        sort($amountsOfA);
        $this->assertEquals([10, 40], $amountsOfA);
        $this->assertNotSame($paymentsOfA[0]['log_stamp'], $paymentsOfA[1]['log_stamp'], 'the two payments of the account are expected in different files of the batch');
        foreach ($paymentsOfA as $payment) {
            $this->assertSame($batchLog['stamp'], $payment['batch_id']);
            $this->assertContains($payment['log_stamp'], array_column($fileLogs, 'stamp'));
        }
        $this->assertCount(4, $this->getGeneratedFcBillsSortedByTxid());
    }

    /**
     * BRCD-5456
     *
     * A batch log is not a file: approving / rejecting the pending payments is
     * refused on the batch stamp (by the API validation and by the run itself)
     * and changes nothing. The operation works per file - approving one file of
     * the batch leaves the payments of the other file pending.
     */
    public function testPendingPaymentsOnBatchLogAreRefused() {
        $this->insertMasavRequestFileSettings(['max_records' => 1]);
        $this->createMasavAccountsWithDebts([10, 20]);
        $this->sendGenerateRequestFileApi();
        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs);
        $batchStamp = current($batchLogs)['stamp'];

        $approve = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::APPROVE_PENDING_PAYMENTS;
        $reject = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::REJECT_PENDING_PAYMENTS;
        $expectedError = Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::getBatchLogNotAllowedMessage($batchStamp);
        foreach ([$approve, $reject] as $operation) {
            foreach (['validatePendingPaymentsRequest', 'handlePendingPayments'] as $method) {
                try {
                    Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::$method($batchStamp, $operation);
                    $this->fail($operation . ' (' . $method . ') on a batch log: no exception');
                } catch (Exception $ex) {
                    $this->assertSame($expectedError, $ex->getMessage(), $operation . ' (' . $method . ')');
                }
            }
        }
        $bills = $this->getGeneratedFcBillsSortedByTxid();
        $this->assertCount(2, $bills);
        foreach ($bills as $bill) {
            $this->assertTrue($bill['waiting_for_confirmation'], 'a refused operation must leave the payments pending');
            $this->assertArrayNotHasKey('confirmation_time', $bill);
            $this->assertEmpty($bill['rejected'] ?? null);
        }
        $this->tester->verifyCollectionCount('bills', 0, ['rejection' => true]);

        // per file it works, and only on the requested file
        $approvedFileStamp = $bills[0]['log_stamp'];
        Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::handlePendingPayments($approvedFileStamp, $approve);
        $this->tester->verifyCollectionRecord('bills', [
            'txid' => $bills[0]['txid'],
            'waiting_for_confirmation' => false,
            'confirmation_time' => ['$exists' => true],
        ]);
        $this->tester->verifyCollectionRecord('bills', [
            'txid' => $bills[1]['txid'],
            'log_stamp' => ['$ne' => $approvedFileStamp],
            'waiting_for_confirmation' => true,
            'confirmation_time' => ['$exists' => false],
        ]);
    }

    /**
     * BRCD-5456
     *
     * A file whose export (upload) failed must not stop the batch: the run goes
     * on to the next files, all the payments are created, every file's log
     * record carries only its own "Failed moving file" error and the batch log
     * carries all of them.
     *
     * The sample configuration has no export connection, so the export of every
     * file fails. max_records = 1 with 3 debts => 3 files.
     */
    public function testFailedExportOfAFileDoesNotStopTheBatch() {
        $this->insertMasavRequestFileSettings(['max_records' => 1]);
        $this->createMasavAccountsWithDebts([10, 20, 30]);

        $this->sendGenerateRequestFileApi();

        $batchLogs = $this->getCpfLogs(['is_batch_log' => true]);
        $this->assertCount(1, $batchLogs);
        $batchLog = current($batchLogs);
        $this->assertEquals(3, $batchLog['files_count']);
        $fileLogs = $this->getCpfLogs(['batch_id' => $batchLog['stamp']]);
        $this->assertCount(3, $fileLogs, 'a failed export must not stop the generation of the next files');
        foreach ($fileLogs as $fileLog) {
            $ownError = '/^Failed moving file ' . preg_quote($fileLog['file_name'], '/') . '/';
            $this->assertCount(1, preg_grep($ownError, $fileLog['errors']), 'the failed export must be reported on the log record of ' . $fileLog['file_name']);
            $this->assertCount(1, preg_grep('/^Failed moving file /', $fileLog['errors']), 'a file log record must not carry the export errors of the other files');
            $this->assertCount(1, preg_grep($ownError, $batchLog['errors']), 'the batch log must carry the failed export of ' . $fileLog['file_name']);
            $this->assertArrayNotHasKey('end_upload_time', $fileLog);
            $this->assertFileExists($fileLog['path']);
        }
        $this->assertCount(3, $this->getGeneratedFcBillsSortedByTxid(), 'the payments of all the files must be created');
    }

    /**
     * Generate the request file through the API the UI uses
     * (custompaymentgateway/generateTransactionsRequestFile). The API starts the
     * generation in the background - the helper waits for it to finish.
     *
     * @param string|null $payMode one_payment / multiple_payments
     * @return array the API response
     */
    protected function sendGenerateRequestFileApi($payMode = null) {
        $options = $this->getPgOptions();
        return $this->tester->sendGenerateRequestFileApi($options['payment_gateway'], $options['file_type'], $payMode);
    }

    /**
     * Create a masav account per amount, each with one debt of that amount.
     *
     * @param array $amounts the debt amounts
     * @return array the created account entities, in the amounts order
     */
    protected function createMasavAccountsWithDebts(array $amounts) {
        $accounts = [];
        foreach (array_values($amounts) as $index => $amount) {
            $account = $this->createMasavAccount($index + 1);
            $this->tester->payApi(['aid' => $account['aid'], 'amount' => $amount, 'dir' => 'tc']);
            $accounts[] = $account;
        }
        return $accounts;
    }

    /**
     * Account A with two debts (10 and 40) and accounts B and C with one debt
     * each (20, 30). The debts are created in the order A, B, C, A: the entities
     * are loaded from the newest debt to the oldest one, so with max_records = 2
     * and a transaction per debt the debts of A are the first and the last ones.
     *
     * @return array the account A entity
     */
    protected function seedTwoDebtsAccountBetweenOtherAccounts() {
        $accountA = $this->createMasavAccount(1);
        $accountB = $this->createMasavAccount(2);
        $accountC = $this->createMasavAccount(3);
        $this->tester->payApi(['aid' => $accountA['aid'], 'amount' => 10, 'dir' => 'tc']);
        $this->tester->payApi(['aid' => $accountB['aid'], 'amount' => 20, 'dir' => 'tc']);
        $this->tester->payApi(['aid' => $accountC['aid'], 'amount' => 30, 'dir' => 'tc']);
        $this->tester->payApi(['aid' => $accountA['aid'], 'amount' => 40, 'dir' => 'tc']);
        return $accountA;
    }

    /**
     * Remove the masav request files of previous runs from the export directory
     * (file names of getSampleConfiguration: msv<sequence>.csv).
     */
    protected function removeMasavRequestFiles() {
        $exportDirectory = $this->getSampleConfiguration()['transactions_request'][0]['export']['export_directory'];
        foreach (glob(rtrim($exportDirectory, '/') . '/msv*.csv') as $requestFile) {
            @unlink($requestFile);
        }
    }

    /**
     * The txid as it is written to the masav request file (transaction_id of
     * getSampleConfiguration: 20 chars, zero padded on the left).
     */
    protected function getMasavFileTxid($txid) {
        return str_pad((string) $txid, 20, '0', STR_PAD_LEFT);
    }

    /**
     * Read a generated masav request file (fixed width, see getSampleConfiguration):
     * the header row "K", a data row per transaction - customer id (9 chars),
     * amount in agorot (13 chars), txid (20 chars), ... - and the trailer row,
     * "5" followed by the number of transactions (7 chars).
     *
     * @param string $path
     * @return array transactions: file txid => amount, trailer_transactions: the trailer's counter
     */
    protected function readMasavRequestFile($path) {
        $rows = array_values(array_filter(explode("\n", file_get_contents($path)), 'strlen'));
        $this->assertGreaterThanOrEqual(2, count($rows), 'a request file must have at least a header and a trailer row');
        $header = array_shift($rows);
        $trailer = array_pop($rows);
        $this->assertSame('K', $header);
        $this->assertSame('5', substr($trailer, 0, 1));
        $transactions = [];
        foreach ($rows as $row) {
            $transactions[substr($row, 22, 20)] = (float) (intval(substr($row, 9, 13)) / 100);
        }
        return [
            'transactions' => $transactions,
            'trailer_transactions' => intval(substr($trailer, 1, 7)),
        ];
    }

    /**
     * The custom_payment_files log records matching $query, as raw arrays.
     */
    protected function getCpfLogs(array $query) {
        $query['source'] = 'custom_payment_files';
        $cursor = Billrun_Factory::db()->logCollection()->query($query)->cursor();
        $logs = [];
        foreach ($cursor as $log) {
            $logs[] = $log->getRawData();
        }
        return $logs;
    }

    /**
     * Create a masav-gateway account (the gateway the request file filters on).
     *
     * @param int $customerId the gateway customer id
     * @return array the created account entity
     */
    protected function createMasavAccount($customerId) {
        return $this->tester->createAccountWithAllMandatoryCustomFields([
            "payment_gateway" => [
                "active" => [
                    "name" => "masav",
                    "bank_code" => 1,
                    "bank_branch_num" => 1,
                    "account_num" => 1,
                    "customer_id" => $customerId,
                ]
            ]
        ])['entity'];
    }

    /**
     * Insert an outstanding invoice (type 'inv') debt straight into the bills
     * collection. Real invoices are produced by a billing cycle; for the batching
     * tests we only need a chargeable invoice with a controlled invoice_id (to
     * drive the unique_id ordering) and a positive left_to_pay.
     *
     * @param int $aid
     * @param int $invoiceId
     * @param float $amount
     * @param array $extraFields extra bill fields (e.g. the suspend_debit flag
     * the aggregator passthrough_data stamps on the bill)
     */
    protected function insertInvoiceDebt($aid, $invoiceId, $amount, $extraFields = []) {
        $doc = [
            'aid' => (int) $aid,
            'type' => 'inv',
            'invoice_id' => (int) $invoiceId,
            'amount' => (float) $amount,
            'due' => (float) $amount,
            'due_before_vat' => (float) $amount,
            'left_to_pay' => (float) $amount,
            'vatable_left_to_pay' => (float) $amount,
            'billrun_key' => '202007',
            'urt' => new Mongodloid_Date(),
            'invoice_date' => new Mongodloid_Date(),
            'due_date' => new Mongodloid_Date(),
        ];
        $doc = array_merge($doc, $extraFields);
        Billrun_Factory::db()->billsCollection()->insert($doc);
    }

    /**
     * The generated fc payments, in creation order. Each fc gets its own
     * createTxid() value, which increases with creation, so sorting by txid
     * reproduces the exact order the entities were processed across all batches.
     *
     * @param int|null $aid optionally restrict to one account
     * @return array raw fc bill documents
     */
    protected function getGeneratedFcBillsSortedByTxid($aid = null) {
        $query = ['dir' => 'fc', 'log_stamp' => ['$exists' => true]];
        if (!is_null($aid)) {
            $query['aid'] = (int) $aid;
        }
        $cursor = Billrun_Factory::db()->billsCollection()->query($query)->cursor()->sort(['txid' => 1]);
        $bills = [];
        foreach ($cursor as $bill) {
            $bills[] = $bill->getRawData();
        }
        return $bills;
    }

    /**
     * Function to insert masav data to db
     */
    public function insertMasavRequestFileSettings($generatorOverrides = []) {
        $test_conf = $this->getSampleConfiguration($generatorOverrides);
        $test_pg_name = $test_conf['name'];
        Billrun_Config::getInstance()->loadDbConfig();
        $current_conf = $this->configModel->getConfig();
        // Upsert the masav gateway: the config collection is NOT cleared by
        // cleanDB(), so a masav entry from a previous test persists. A plain
        // "add only if missing" guard would then silently ignore any override
        // (e.g. max_records_per_batch), so replace the existing entry instead.
        $existingIndex = null;
        foreach ($current_conf['payment_gateways'] as $index => $pg) {
            if (isset($pg['name']) && $pg['name'] === $test_pg_name) {
                $existingIndex = $index;
                break;
            }
        }
        if (is_null($existingIndex)) {
            $current_conf['payment_gateways'][] = $test_conf;
        } else {
            $current_conf['payment_gateways'][$existingIndex] = $test_conf;
        }
        $this->configModel->setConfig($current_conf);
        Billrun_Config::getInstance()->loadDbConfig();
        // Drop cached singletons so the just-written config is the one used.
        $this->tester->resetBillrunInstances();
    }

    public function getSampleConfiguration($generatorOverrides = []) {
        $conf = [
			"name" => "masav",
			"custom" => true,
			"transactions_request" => [
				[
					"file_type" => "masav_request",
					"export" => [
						"connection_type" => "",
						"host" => "",
						"user" => "",
						"password" => "",
						"remote_directory" => "",
						"export_directory" => "/tmp"
                    ],
					"filename" => "msv[[param2_seq]].csv",
					"filename_params" => [
						[
							"param" => "param2_seq",
							"type" => "autoinc",
							"min_value" => 0,
							"max_value" => 999,
							"date_group" => "",
							"padding" => [
								"character" => "0",
								"length" => 3,
								"direction" => "left"
                            ],
							"value" => "now"
                        ]
					],
					"filtration" => [
						"placeholders" => [
							[
								"field" => "payment_direction",
								"op" => '$eq',
								"value" => "fc"
                            ]
						],
						"accounts" => [
							[
								"field" => "payment_gateway.active.name",
								"op" => '$eq',
								"value" => "masav"
                            ]
						]
                    ],
					"generator" => [
						"type" => "fixed",
						"separator" => "",
						"encoding" => "CP862",
						"header_structure" => [
							[
								"name" => "record_id",
								"path" => 1,
								"type" => "string",
								"hard_coded_value" => "K"
                            ]
						],
						"data_structure" => [
							[
								"name" => "value_mult_amount",
								"path" => 4,
								"type" => "number",
								"value_mult" => 100,
								"save_to_bill" => true,
								"linked_entity" => [
									"field_name" => "amount",
									"entity" => "payment_request"
								]
							],
							[
								"name" => "customer_id",
								"path" => 1,
								"type" => "string",
								"save_to_bill" => true,
								"padding" => [
									"character" => "0",
									"length" => 9,
									"direction" => "left"
                                ],
								"linked_entity" => [
									"field_name" => "payment_gateway.active.customer_id",
									"entity" => "account"
                                ]
							],
							[
								"name" => "transaction_amount",
								"path" => 2,
								"padding" => [
									"character" => "0",
									"length" => 13,
									"direction" => "left"
                                ],
								"number_format" => [
									"decimals" => 2,
									"dec_point" => "",
									"thousands_sep" => ""
                                ],
								"type" => "string",
								"linked_entity" => [
									"field_name" => "amount",
									"entity" => "payment_request"
                                ]
                            ],
							[
								"name" => "transaction_id",
								"path" => 3,
								"padding" => [
									"character" => "0",
									"length" => 20,
									"direction" => "left"
                                ],
								"type" => "string",
								"linked_entity" => [
									"field_name" => "txid",
									"entity" => "payment_request"
                                ]
                            ],
							[
								"name" => "reg_number_format",
								"path" => 5,
								"type" => "number",
								"hard_coded_value" => 1234.5,
								"number_format" => [
									"decimals" => 2,
									"dec_point" => ".",
									"thousands_sep" => ","
								],
								"save_to_bill" => true
							],
							[
								"name" => "reg_date",
								"path" => 6,
								"type" => "date",
								"format" => "Ymd",
								"hard_coded_value" => 1579089600, // 2020-01-15 12:00:00 UTC
								"save_to_bill" => true
							],
							[
								"name" => "reg_substring",
								"path" => 7,
								"type" => "string",
								"hard_coded_value" => "ABCDEF",
								"substring" => [
									"offset" => 1,
									"length" => 3
								],
								"save_to_bill" => true
							],
							[
								"name" => "reg_padding",
								"path" => 8,
								"type" => "string",
								"hard_coded_value" => "42",
								"padding" => [
									"character" => "*",
									"length" => 8,
									"direction" => "left"
								],
								"save_to_bill" => true
							],
							[
								"name" => "reg_relative_time",
								"path" => 9,
								"type" => "date",
								"format" => "Ymd",
								"relative_time" => "-1 day",
								"hard_coded_value" => 1579089600, // 2020-01-15 12:00:00 UTC
								"save_to_bill" => true
							]
						],
						"trailer_structure" => [
							[
								"name" => "record_typ",
								"path" => 1,
								"hard_coded_value" => "5"
                            ],
							[
								"name" => "number_of_transactions",
								"path" => "10",
								"type" => "string",
								"padding" => [
									"character" => "0",
									"length" => 7,
									"direction" => "left"
                                ],
								"predefined_values" => "transactions_num"
                            ]
						]
                    ]
                ]
			]
        ];
        if (!empty($generatorOverrides)) {
            $conf['transactions_request'][0]['generator'] = array_merge($conf['transactions_request'][0]['generator'], $generatorOverrides);
        }
        return $conf;
    }
    
}
