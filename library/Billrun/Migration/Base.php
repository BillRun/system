<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2021 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Base class for one-file-per-task DB migrations.
 *
 * Each concrete migration lives in its own file under application/migrations/
 * and is discovered/loaded by DbmigrateAction. The runner wraps `run()` in a
 * runOnce guard keyed by `getTaskCode()`, so each migration applies at most
 * once per config revision.
 *
 * Inside run(), skip() stops the migration without recording it (it runs
 * again next time) and abort() stops the whole run with an error. getEnv() /
 * isEnv() let a migration act only in some deployment environments.
 */
abstract class Billrun_Migration_Base {

	/**
	 * @var Billrun_Db
	 */
	protected $db;

	/**
	 * Reference to the in-flight config record being mutated by this run.
	 *
	 * @var array
	 */
	protected $lastConfig;

	/**
	 * CLI controller, used for status output.
	 *
	 * @var CliController
	 */
	protected $controller;

	/**
	 * Bind the migration to the runtime context. Called by the loader before run().
	 *
	 * @param Billrun_Db $db
	 * @param array      $lastConfig in-flight config record (by reference)
	 * @param mixed      $controller optional controller for addOutput; pass null when called from non-action context
	 */
	public function setContext(Billrun_Db $db, array &$lastConfig, $controller = null) {
		$this->db = $db;
		$this->lastConfig = &$lastConfig;
		$this->controller = $controller;
	}

	/**
	 * Unique task code for this migration. Must end with -<digits>, e.g. 'BRCD-1443'.
	 *
	 * @return string
	 */
	abstract public function getTaskCode();

	/**
	 * Apply the migration. Mutate $this->lastConfig and/or call collection ops via $this->db.
	 */
	abstract public function run();

	// =========================================================================
	// Shared helpers (ported from mongo/migration/script.js)
	// =========================================================================

	/**
	 * Idempotent append-by-field_name into $config[$entityName]['fields'].
	 */
	protected function addFieldToConfig(array &$config, $entityName, array $fieldConf) {
		if (!isset($config[$entityName]) || !is_array($config[$entityName])) {
			$config[$entityName] = ['fields' => []];
		}
		if (!isset($config[$entityName]['fields']) || !is_array($config[$entityName]['fields'])) {
			$config[$entityName]['fields'] = [];
		}
		foreach ($config[$entityName]['fields'] as $existing) {
			if (isset($existing['field_name']) && $existing['field_name'] === $fieldConf['field_name']) {
				return;
			}
		}
		$config[$entityName]['fields'][] = $fieldConf;
	}

	/**
	 * Remove one or more fields by field_name from $config[$entityName]['fields'].
	 *
	 * @param string|string[] $fieldNames
	 */
	protected function removeFieldFromConfig(array &$config, $entityName, $fieldNames) {
		if (!isset($config[$entityName]['fields']) || !is_array($config[$entityName]['fields'])) {
			return;
		}
		$toDelete = is_array($fieldNames) ? $fieldNames : [$fieldNames];
		$config[$entityName]['fields'] = array_values(array_filter(
			$config[$entityName]['fields'],
			function ($field) use ($toDelete) {
				return !isset($field['field_name']) || !in_array($field['field_name'], $toDelete, true);
			}
		));
	}

	/**
	 * Emit a status line to the controller output when a controller is available.
	 *
	 * No-op when no controller was passed to setContext() (e.g. when a
	 * migration runs from a non-CLI caller such as a test or admin tool).
	 */
	protected function log($message) {
		if ($this->controller && method_exists($this->controller, 'addOutput')) {
			$this->controller->addOutput($message);
		}
	}

	// =========================================================================
	// Flow control: skip / abort
	// =========================================================================

	/**
	 * Stop this migration without recording it, and go on with the next one.
	 *
	 * The config changes this migration made are discarded, and its task code
	 * is not added to past_migration_tasks, so it runs again on the next
	 * invocation. Use it when the migration cannot run yet but nothing is wrong
	 * (e.g. data it waits for is not there yet, or it is not meant for this
	 * environment). Changes already written to collections are not undone, so
	 * call it before writing.
	 *
	 * @param string $reason why it was skipped, for the output
	 * @throws Billrun_Migration_Exception_Skip always
	 */
	protected function skip($reason = '') {
		$message = $this->getTaskCode() . ': skipped' . ($reason !== '' ? ': ' . $reason : '');
		$this->log($message);
		throw new Billrun_Migration_Exception_Skip($message);
	}

	/**
	 * Stop this migration and the whole migration run with an error.
	 *
	 * The config changes this migration made are discarded and its task code
	 * is not recorded, so it runs again on the next invocation, once the cause
	 * is fixed. The migrations that ran before it are saved; the ones after it
	 * do not run. The command exits with an error. Changes already written to
	 * collections are not undone, so check before writing.
	 *
	 * @param string $reason what is wrong, for the output and the log
	 * @throws Billrun_Migration_Exception_Abort always
	 */
	protected function abort($reason) {
		$message = $this->getTaskCode() . ': ' . $reason;
		Billrun_Factory::log($message, Zend_Log::ALERT);
		$this->log($message);
		throw new Billrun_Migration_Exception_Abort($message);
	}

	// =========================================================================
	// Environment
	// =========================================================================

	/**
	 * The deployment environment the migration runs in (e.g. dev, uat,
	 * preprod, prod), lower-cased.
	 *
	 * Taken from the BILLRUN_ENV environment variable. APPLICATION_ENV is not
	 * enough for this: it selects the conf/<env>.ini file, and container
	 * deployments run every environment with `--env container`. Without
	 * BILLRUN_ENV, falls back to APPLICATION_ENV.
	 *
	 * @return string
	 */
	public function getEnv() {
		$env = getenv('BILLRUN_ENV');
		if ($env === false || trim($env) === '') {
			$env = Billrun_Factory::config()->getEnv();
		}
		return strtolower(trim($env));
	}

	/**
	 * Whether the migration runs in one of the given environments.
	 *
	 * Compared case-insensitively, ignoring "-", "_" and spaces, so
	 * 'pre-prod' matches 'preprod'.
	 *
	 * @param string|string[] $envs
	 * @return bool
	 */
	public function isEnv($envs) {
		$current = $this->normalizeEnv($this->getEnv());
		foreach ((array) $envs as $env) {
			if ($this->normalizeEnv($env) === $current) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Canonical form of an environment name, for comparing names that are
	 * spelled differently across deployments.
	 *
	 * Lower-cases the name and removes every "-", "_" and whitespace, so
	 * 'Pre-Prod', 'pre_prod' and 'preprod' all become 'preprod'. Used by
	 * isEnv() on both the current environment and the names it is given.
	 *
	 * @param string $env environment name
	 * @return string the normalized name
	 */
	protected function normalizeEnv($env) {
		return preg_replace('/[\s_-]+/', '', strtolower((string) $env));
	}

}
