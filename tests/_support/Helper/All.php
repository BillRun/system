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
