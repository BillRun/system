<?php
namespace Helper;

use Codeception\Module\Cli;

// here you can define custom actions
// all public methods declared in helper class will be available in $I

class All extends \Codeception\Module
{

    /**
     * Run the CLI `--generate --type transactions_request` command for a custom payment gateway
     * on the provided Cli module instance. Returns the same Cli so callers can chain
     * assertions (e.g. seeInShellOutput) against the captured output.
     */
    public function sendGenerateRequestFileCommand(Cli $cli, $gateway, $fileType) {
        $command = 'php public/index.php --env container --generate --type transactions_request payment_gateway=' . $gateway . ' file_type=' . $fileType;
        $cli->runShellCommand($command);
        return $cli;
    }

    /**
     * Run the CLI `--generate --type reversals` command for a custom payment gateway
     * on the provided Cli module instance. Returns the same Cli so callers can chain
     * assertions (e.g. seeInShellOutput) against the captured output.
     */
    public function sendGenerateReversalsCommand(Cli $cli, $gateway, $fileType, $logStamp, $originalTxid = null) {
        $command = 'php public/index.php --env container --generate --type reversals payment_gateway=' . $gateway . ' file_type=' . $fileType . ' log_stamp=' . $logStamp;
        if (!empty($originalTxid)) {
            $command .= ' original_txid=' . $originalTxid;
        }
        $cli->runShellCommand($command);
        return $cli;
    }

    /**
     * Run the CLI `--send_file` command (re-send of files whose upload did not finish)
     * on the provided Cli module instance. Returns the same Cli so callers can chain
     * assertions (e.g. seeInShellOutput) against the captured output.
     *
     * @param string $type the files source, e.g. payment_gateways
     * @param string $name the sender name under that type, e.g. the payment gateway name
     * @param string|null $fileName send only this file
     */
    public function sendSendFileCommand(Cli $cli, $type, $name, $fileName = null) {
        $command = 'php public/index.php --env container --send_file --type ' . $type . ' name=' . $name;
        if (!empty($fileName)) {
            $command .= ' file_name=' . $fileName;
        }
        $cli->runShellCommand($command);
        return $cli;
    }

    /**
     * Approve all the payments of a transactions request file that are still waiting for
     * confirmation - the same run the approvePendingPayments API starts.
     *
     * @param string $logStamp - the stamp of the transactions request file's log (of a file, not of a batch)
     */
    public function approvePendingPayments($logStamp) {
        \Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::handlePendingPayments($logStamp, \Billrun_Generator_PaymentGateway_Custom_TransactionsRequest::APPROVE_PENDING_PAYMENTS);
    }

    public static function cleanDB(){
        $collections = [
            'subscribersCollection',
            'linesCollection',
            'queueCollection',
            'servicesCollection',
            'plansCollection',
            'discountsCollection',
            'billrunCollection',
            'billing_cycleCollection',
            'ratesCollection',
            'billsCollection',
            'operationsCollection',
            'balancesCollection',
	        'logCollection',
	        'archiveCollection',
            'chargesCollection',
            'eventsCollection',
            'collection_stepsCollection',
            'logCollection'
        ];

        foreach ($collections as $collectionMethod) {
            $collection = \Billrun_Factory::db()->$collectionMethod();
            if ($collection) {
                $collection->remove(['_id' => ['$exists' => true]]);
            }
        }
    }
}
