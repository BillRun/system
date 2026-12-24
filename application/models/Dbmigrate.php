<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2021 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * DB migration model class.
 *
 * Discovers per-file migrations under application/migrations/, each one a
 * Billrun_Migration_Base subclass with a unique task code. Wraps each in a
 * runOnce guard so applied codes are recorded in lastConfig.past_migration_tasks.
 *
 * Used by DbmigrateAction for CLI migration execution and by CreatetenantAction
 * to apply migrations to a newly created tenant database.
 *
 * An optional base path (e.g. a client plugin root) replaces APPLICATION_PATH,
 * so only <basePath>/application/migrations/ is applied - the core migrations
 * are not run in that mode. Without a base path, migrations under
 * application/migrations/plugins/ are applied after the core ones.
 *
 * @package  Models
 * @since    5.25.0
 */
class DbmigrateModel {

	/**
	 * In-memory copy of the latest config record (without _id) - mutated by
	 * migration steps and re-inserted at the end as a new revision.
	 *
	 * @var array|null
	 */
	protected $lastConfig;

	/**
	 * Task codes that failed with an expected error in the last execute().
	 *
	 * @var string[]
	 */
	protected $failedTasks = [];

	/**
	 * Task codes that failed with an expected error
	 * (Billrun_Migration_Exception_Error) in the last execute(). They were
	 * not recorded and will be retried on the next run.
	 *
	 * @return string[]
	 */
	public function getFailedTasks() {
		return $this->failedTasks;
	}

	/**
	 * Full migration flow: load config, apply migrations, save config.
	 *
	 * @param Billrun_Db $db
	 * @param mixed      $controller optional controller for addOutput
	 * @param string|null $basePath optional root containing application/migrations/ (defaults to APPLICATION_PATH)
	 * @return bool true if migrations were applied (or skipped because none pending), false if no config found
	 */
	public function execute(Billrun_Db $db, $controller = null, $basePath = null) {
		$this->log($controller, 'Starting DB data migrations...');
		$db->setReadPreference('RP_PRIMARY');

		if (!$this->loadLastConfig($db)) {
			$this->log($controller, 'Warning: no config record found, skipping db migrations');
			return false;
		}

		$this->failedTasks = [];
		try {
			$this->applyMigrations($db, $controller, $basePath);
		} catch (Throwable $e) {
			// A migration threw something other than skip / expected error:
			// keep what the migrations before it did (runOnce already dropped
			// its own config changes), then fail.
			$this->saveConfig($db);
			$this->log($controller, 'DB data migrations aborted.');
			throw $e;
		}
		$this->saveConfig($db);
		if ($this->failedTasks) {
			$this->log($controller, 'DB data migrations done, with errors in ' . implode(', ', $this->failedTasks) . ' (will be retried on the next run).');
		} else {
			$this->log($controller, 'DB data migrations done.');
		}
		return true;
	}

	/**
	 * Return the list of task codes already applied to this database.
	 *
	 * Loads the latest config record on demand. Useful for diagnostics
	 * ("why didn't migration X run?") from CLI tools, tests, or admin pages.
	 *
	 * @param Billrun_Db $db
	 * @return string[] task codes recorded in lastConfig.past_migration_tasks
	 */
	public function getAppliedTasks(Billrun_Db $db) {
		if (!$this->loadLastConfig($db)) {
			return [];
		}
		if (!isset($this->lastConfig['past_migration_tasks']) || !is_array($this->lastConfig['past_migration_tasks'])) {
			return [];
		}
		return $this->lastConfig['past_migration_tasks'];
	}

	/**
	 * Discover migration files, instantiate each, and run any whose task code
	 * is not already recorded in lastConfig.past_migration_tasks.
	 *
	 * Without a base path, application/migrations/ runs first, followed by
	 * application/migrations/plugins/ (client plugin migrations).
	 *
	 * @param Billrun_Db $db
	 * @param mixed      $controller optional controller for addOutput
	 * @param string|null $basePath optional root containing application/migrations/ (defaults to APPLICATION_PATH)
	 */
	protected function applyMigrations(Billrun_Db $db, $controller = null, $basePath = null) {
		$dir = rtrim($basePath ?: APPLICATION_PATH, '/') . '/application/migrations';
		$this->applyMigrationsFromDir($dir, $db, $controller);
		// In core mode, client plugin migrations (symlinked into
		// application/migrations/plugins/ by enable_client_plugin.sh) run
		// after all core migrations.
		if (!$basePath) {
			$this->applyMigrationsFromDir($dir . '/plugins', $db, $controller);
		}
	}

	/**
	 * Run the migration files found directly under a single directory
	 * (non-recursive), in filename order.
	 *
	 * @param string     $dir
	 * @param Billrun_Db $db
	 * @param mixed      $controller optional controller for addOutput
	 */
	protected function applyMigrationsFromDir($dir, Billrun_Db $db, $controller = null) {
		if (!is_dir($dir)) {
			return;
		}
		$this->log($controller, 'Running migrations from ' . $dir);
		$files = glob($dir . '/*.php') ?: [];
		sort($files);
		foreach ($files as $file) {
			$basename = basename($file);
			// Only load files that match the documented migration filename
			// convention: YYYYMMDD_NNN_<JIRA_REF>.php.
			if (!preg_match('/^\d{8}_\d{3}_[A-Za-z0-9-]+\.php$/', $basename)) {
				$this->log($controller, 'Skipping ' . $basename . ': filename does not match migration convention');
				continue;
			}
			$migration = require $file;
			if (!$migration instanceof Billrun_Migration_Base) {
				$this->log($controller, 'Skipping ' . $basename . ': not a Billrun_Migration_Base');
				continue;
			}
			$migration->setContext($db, $this->lastConfig, $controller);
			$this->runOnce($migration->getTaskCode(), function () use ($migration) {
				$migration->run();
			}, $controller);
		}
	}

	/**
	 * Load the latest config revision into $this->lastConfig (without _id).
	 *
	 * @param Billrun_Db $db
	 * @return bool true if a config record was loaded, false otherwise
	 */
	public function loadLastConfig(Billrun_Db $db) {
		$cursor = $db->configCollection()
			->query()
			->cursor()
			->setReadPreference('RP_PRIMARY')
			->sort(['urt' => -1, '_id' => -1])
			->limit(1)
			->current();
		if (!$cursor || $cursor->isEmpty()) {
			$this->lastConfig = null;
			return false;
		}
		$data = $cursor->getRawData();
		unset($data['_id']);
		$this->lastConfig = $data;
		return true;
	}

	/**
	 * Insert the (mutated) lastConfig as a new revision into the capped config
	 * collection.
	 *
	 * @param Billrun_Db $db
	 */
	public function saveConfig(Billrun_Db $db) {
		$this->lastConfig['urt'] = new Mongodloid_Date();
		$db->configCollection()->insert($this->lastConfig);
	}

	/**
	 * Guard a callback so it runs at most once per task code across migration
	 * runs. The task code is recorded in lastConfig.past_migration_tasks.
	 *
	 * When the callback throws, the config changes it made are discarded and
	 * the task code is not recorded, so it is retried on the next run. Then:
	 * - Billrun_Migration_Exception_NotApplicable: reported as skipped, the
	 *   next migration runs.
	 * - Billrun_Migration_Exception_Error (expected error): logged (ERR),
	 *   added to getFailedTasks(), the next migration runs.
	 * - anything else (a plain Billrun_Migration_Exception from abort(), or
	 *   an unexpected exception / PHP error): logged (ALERT) and re-thrown to
	 *   stop the run.
	 *
	 * @param string   $taskCode e.g. 'BRCD-1443' - must end in -<digits>
	 * @param callable $callback no-arg callable performing the migration
	 * @param mixed    $controller optional controller for addOutput
	 * @return bool true if the callback ran and was recorded
	 * @throws Throwable anything the callback threw, other than a not-applicable or an expected error
	 */
	public function runOnce($taskCode, callable $callback, $controller = null) {
		if (!isset($this->lastConfig['past_migration_tasks']) || !is_array($this->lastConfig['past_migration_tasks'])) {
			$this->lastConfig['past_migration_tasks'] = [];
		}
		$taskCode = strtoupper($taskCode);
		if (in_array($taskCode, $this->lastConfig['past_migration_tasks'], true)) {
			return false;
		}
		if (!preg_match('/.*-\d+$/', $taskCode)) {
			$this->log($controller, 'Illegal task code ' . $taskCode);
			return false;
		}
		$this->log($controller, 'running task ' . $taskCode);
		// The migration holds lastConfig by reference: assigning the snapshot
		// back undoes its changes in place.
		$snapshot = $this->lastConfig;
		try {
			$callback();
		} catch (Billrun_Migration_Exception_NotApplicable $e) {
			$this->lastConfig = $snapshot;
			$this->log($controller, $this->describeFailure($taskCode, $e));
			return false;
		} catch (Billrun_Migration_Exception_Error $e) {
			$this->lastConfig = $snapshot;
			$this->failedTasks[] = $taskCode;
			$message = $this->describeFailure($taskCode, $e);
			Billrun_Factory::log($message, Zend_Log::ERR);
			$this->log($controller, 'Error: ' . $message);
			return false;
		} catch (Throwable $e) {
			$this->lastConfig = $snapshot;
			$message = $this->describeFailure($taskCode, $e);
			Billrun_Factory::log($message, Zend_Log::ALERT);
			$this->log($controller, 'Aborting: ' . $message);
			throw $e;
		}
		$this->lastConfig['past_migration_tasks'][] = $taskCode;
		return true;
	}

	/**
	 * One-line description of what a migration threw, starting with its task
	 * code. The skip / error / abort helpers already put the task code first;
	 * an exception that is not a Billrun_Migration_Exception also gets its
	 * class name, file and line.
	 *
	 * @param string    $taskCode
	 * @param Throwable $e
	 * @return string
	 */
	protected function describeFailure($taskCode, Throwable $e) {
		$message = $e->getMessage();
		if (stripos($message, $taskCode . ':') === 0) {
			return $message;
		}
		if ($e instanceof Billrun_Migration_Exception) {
			return $taskCode . ': ' . $message;
		}
		return $taskCode . ': ' . get_class($e) . ': ' . $message
			. ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
	}

	/**
	 * Emit a status line to the controller output when a controller is available.
	 *
	 * @param mixed  $controller
	 * @param string $message
	 */
	protected function log($controller, $message) {
		if ($controller && method_exists($controller, 'addOutput')) {
			$controller->addOutput($message);
		}
	}

}
