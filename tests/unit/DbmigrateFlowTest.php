<?php

/**
 * Migration flow control: skip(), error(), abort() / unexpected exceptions,
 * getEnv() / isEnv().
 */
class DbmigrateFlowTest extends \Codeception\Test\Unit {

	/**
	 * @var \UnitTester
	 */
	protected $tester;

	protected $envBackup;

	protected function _before() {
		$this->envBackup = getenv('BILLRUN_ENV');
	}

	protected function _after() {
		putenv($this->envBackup === false ? 'BILLRUN_ENV' : 'BILLRUN_ENV=' . $this->envBackup);
	}

	protected function newModel(array $config) {
		return new class($config) extends DbmigrateModel {

			public function __construct(array $config) {
				$this->lastConfig = $config;
			}

			public function getConfig() {
				return $this->lastConfig;
			}

			public function apply(Billrun_Migration_Base $migration, Billrun_Db $db) {
				$migration->setContext($db, $this->lastConfig);
				return $this->runOnce($migration->getTaskCode(), function () use ($migration) {
					$migration->run();
				});
			}
		};
	}

	/**
	 * @param string $code
	 * @param string $mode done | skip | abort
	 */
	protected function newMigration($code, $mode) {
		return new class($code, $mode) extends Billrun_Migration_Base {

			protected $code;
			protected $mode;

			public function __construct($code, $mode) {
				$this->code = $code;
				$this->mode = $mode;
			}

			public function getTaskCode() {
				return $this->code;
			}

			public function run() {
				$this->lastConfig['touched_by'][] = $this->code;
				if ($this->mode === 'skip') {
					$this->skip('not now');
				}
				if ($this->mode === 'abort') {
					$this->abort('broken');
				}
			}
		};
	}

	public function testDoneIsRecorded() {
		$model = $this->newModel([]);
		$this->assertTrue($model->apply($this->newMigration('TEST-1', 'done'), $this->createMock(Billrun_Db::class)));
		$config = $model->getConfig();
		$this->assertEquals(['TEST-1'], $config['past_migration_tasks']);
		$this->assertEquals(['TEST-1'], $config['touched_by']);
	}

	public function testSkipIsNotRecordedAndUndoesConfig() {
		$db = $this->createMock(Billrun_Db::class);
		$model = $this->newModel([]);
		$this->assertTrue($model->apply($this->newMigration('TEST-1', 'done'), $db));
		$this->assertFalse($model->apply($this->newMigration('TEST-2', 'skip'), $db));
		$this->assertTrue($model->apply($this->newMigration('TEST-3', 'done'), $db));
		$config = $model->getConfig();
		$this->assertEquals(['TEST-1', 'TEST-3'], $config['past_migration_tasks']);
		$this->assertEquals(['TEST-1', 'TEST-3'], $config['touched_by']);
	}

	public function testAbortIsNotRecordedUndoesConfigAndThrows() {
		$db = $this->createMock(Billrun_Db::class);
		$model = $this->newModel([]);
		$model->apply($this->newMigration('TEST-1', 'done'), $db);
		try {
			$model->apply($this->newMigration('TEST-2', 'abort'), $db);
			$this->fail('abort did not throw');
		} catch (Billrun_Migration_Exception $e) {
			$this->assertSame(Billrun_Migration_Exception::class, get_class($e), 'abort() throws the base class');
			$this->assertEquals('TEST-2: broken', $e->getMessage());
		}
		$config = $model->getConfig();
		$this->assertEquals(['TEST-1'], $config['past_migration_tasks']);
		$this->assertEquals(['TEST-1'], $config['touched_by']);
	}

	// -------------------------------------------------------------------------
	// execute(): a run of 4 migration files where the 3rd aborts
	// -------------------------------------------------------------------------

	/**
	 * Write <root>/application/migrations/ with one file per $modes entry,
	 * coded RUN-1, RUN-2, ... Each file appends its code to
	 * $GLOBALS['dbmigrate_flow_ran'] (outside lastConfig, so it shows the
	 * migration ran even when its config changes are discarded).
	 *
	 * @param string[] $modes in run order: done | skip | error (expected error) |
	 *                        abort | exception (unexpected exception) |
	 *                        php_error (PHP engine error)
	 * @return string the plugin root, for execute()'s $basePath
	 */
	protected function writeMigrations(array $modes) {
		$root = sys_get_temp_dir() . '/dbmigrate_flow_' . uniqid();
		$dir = $root . '/application/migrations';
		mkdir($dir, 0777, true);
		foreach (array_values($modes) as $i => $mode) {
			$code = 'RUN-' . ($i + 1);
			$call = [
				'done' => '',
				'skip' => '$this->skip("not now");',
				'error' => '$this->error("bad data");',
				'abort' => '$this->abort("broken");',
				'exception' => 'throw new RuntimeException("boom");',
				'php_error' => '$this->noSuchMethod();',
			][$mode];
			file_put_contents(sprintf('%s/20990101_%03d_%s.php', $dir, $i + 1, $code), <<<PHP
<?php
return new class extends Billrun_Migration_Base {
	public function getTaskCode() { return '$code'; }
	public function run() {
		\$GLOBALS['dbmigrate_flow_ran'][] = '$code';
		\$this->lastConfig['touched_by'][] = '$code';
		$call
	}
};
PHP
			);
		}
		$this->tempRoots[] = $root;
		return $root;
	}

	protected $tempRoots = [];

	protected function cleanTempRoots() {
		foreach ($this->tempRoots as $root) {
			array_map('unlink', glob($root . '/application/migrations/*.php'));
			@rmdir($root . '/application/migrations');
			@rmdir($root . '/application');
			@rmdir($root);
		}
		$this->tempRoots = [];
	}

	/**
	 * A model whose config is loaded from / saved to memory instead of Mongo.
	 * $saved holds a copy of every saved config; $output the controller lines.
	 */
	protected function newExecuteModel(array $config) {
		return new class($config) extends DbmigrateModel {

			public $saved = [];
			public $output = [];
			protected $initial;

			public function __construct(array $config) {
				$this->initial = $config;
			}

			public function loadLastConfig(Billrun_Db $db) {
				$this->lastConfig = $this->initial;
				return true;
			}

			public function saveConfig(Billrun_Db $db) {
				$this->saved[] = $this->lastConfig;
				$this->output[] = '<saved>';
			}

			public function addOutput($message) {
				$this->output[] = $message;
			}
		};
	}

	/**
	 * Run execute() over the given modes and return [model, what execute() threw or null].
	 */
	protected function executeRun(array $modes, array $config = []) {
		$GLOBALS['dbmigrate_flow_ran'] = [];
		$root = $this->writeMigrations($modes);
		$model = $this->newExecuteModel($config);
		$abort = null;
		try {
			$model->execute($this->createMock(Billrun_Db::class), $model, $root);
		} catch (Throwable $e) {
			$abort = $e;
		} finally {
			$this->cleanTempRoots();
		}
		return [$model, $abort];
	}

	public function testAbortSavesConfigOfEarlierMigrations() {
		list($model) = $this->executeRun(['done', 'done', 'abort', 'done']);
		$this->assertCount(1, $model->saved, 'config saved once on abort');
		$saved = $model->saved[0];
		$this->assertEquals(['RUN-1', 'RUN-2'], $saved['past_migration_tasks']);
		// RUN-3's own change to the config is discarded
		$this->assertEquals(['RUN-1', 'RUN-2'], $saved['touched_by']);
	}

	public function testAbortStopsLaterMigrations() {
		$this->executeRun(['done', 'done', 'abort', 'done']);
		$this->assertEquals(['RUN-1', 'RUN-2', 'RUN-3'], $GLOBALS['dbmigrate_flow_ran'], 'RUN-4 must not run');
	}

	public function testAbortStillFailsAfterSave() {
		list($model, $abort) = $this->executeRun(['done', 'done', 'abort', 'done']);
		$this->assertInstanceOf(Billrun_Migration_Exception::class, $abort, 'execute() re-throws the abort');
		$this->assertEquals('RUN-3: broken', $abort->getMessage());
		// saved first, then reported as aborted - never reported as done
		$savedAt = array_search('<saved>', $model->output, true);
		$this->assertContains('Aborting: RUN-3: broken', $model->output);
		$abortedAt = array_search('DB data migrations aborted.', $model->output, true);
		$this->assertNotFalse($savedAt);
		$this->assertNotFalse($abortedAt);
		$this->assertLessThan($abortedAt, $savedAt);
		$this->assertNotContains('DB data migrations done.', $model->output);
	}

	public function testRerunAfterAbortResumesAtAbortedMigration() {
		list($first) = $this->executeRun(['done', 'done', 'abort', 'done']);
		// cause fixed: RUN-3 now succeeds; start from the config the abort saved
		list($second, $abort) = $this->executeRun(['done', 'done', 'done', 'done'], $first->saved[0]);
		$this->assertNull($abort);
		$this->assertEquals(['RUN-3', 'RUN-4'], $GLOBALS['dbmigrate_flow_ran']);
		$this->assertEquals(['RUN-1', 'RUN-2', 'RUN-3', 'RUN-4'], end($second->saved)['past_migration_tasks']);
	}

	public function testSkipDoesNotStopTheRun() {
		list($model, $abort) = $this->executeRun(['done', 'skip', 'done']);
		$this->assertNull($abort);
		$this->assertEquals(['RUN-1', 'RUN-2', 'RUN-3'], $GLOBALS['dbmigrate_flow_ran']);
		$this->assertEquals(['RUN-1', 'RUN-3'], $model->saved[0]['past_migration_tasks']);
		$this->assertContains('DB data migrations done.', $model->output);
	}

	public function testExpectedErrorContinuesToNextMigration() {
		list($model, $thrown) = $this->executeRun(['done', 'error', 'done']);
		$this->assertNull($thrown, 'an expected error does not fail the command');
		$this->assertEquals(['RUN-1', 'RUN-2', 'RUN-3'], $GLOBALS['dbmigrate_flow_ran']);
		$this->assertEquals(['RUN-2'], $model->getFailedTasks());
		$this->assertContains('Error: RUN-2: bad data', $model->output);
		$this->assertContains('DB data migrations done, with errors in RUN-2 (will be retried on the next run).', $model->output);
	}

	public function testExpectedErrorIsNotRecordedAndUndoesConfig() {
		list($model) = $this->executeRun(['done', 'error', 'done']);
		$this->assertCount(1, $model->saved);
		$this->assertEquals(['RUN-1', 'RUN-3'], $model->saved[0]['past_migration_tasks']);
		$this->assertEquals(['RUN-1', 'RUN-3'], $model->saved[0]['touched_by']);
	}

	public function testExpectedErrorIsRetriedOnNextRun() {
		list($first) = $this->executeRun(['done', 'error', 'done']);
		list($second, $thrown) = $this->executeRun(['done', 'done', 'done'], $first->saved[0]);
		$this->assertNull($thrown);
		$this->assertEquals(['RUN-2'], $GLOBALS['dbmigrate_flow_ran']);
		$this->assertEquals([], $second->getFailedTasks());
		$this->assertEquals(['RUN-1', 'RUN-3', 'RUN-2'], $second->saved[0]['past_migration_tasks']);
	}

	public function testDirectlyThrownExpectedErrorContinues() {
		$model = $this->newModel([]);
		$db = $this->createMock(Billrun_Db::class);
		$this->assertFalse($model->runOnce('TEST-1', function () {
			throw new Billrun_Migration_Exception_Error('no task code in this message');
		}));
		$this->assertTrue($model->apply($this->newMigration('TEST-2', 'done'), $db));
		$this->assertEquals(['TEST-1'], $model->getFailedTasks());
		$this->assertEquals(['TEST-2'], $model->getConfig()['past_migration_tasks']);
	}

	public function testDirectlyThrownNotApplicableContinues() {
		$model = $this->newModel([]);
		$db = $this->createMock(Billrun_Db::class);
		$this->assertFalse($model->runOnce('TEST-1', function () {
			throw new Billrun_Migration_Exception_NotApplicable('not for this environment');
		}));
		$this->assertTrue($model->apply($this->newMigration('TEST-2', 'done'), $db));
		$this->assertEquals([], $model->getFailedTasks(), 'not applicable is not an error');
		$this->assertEquals(['TEST-2'], $model->getConfig()['past_migration_tasks']);
	}

	public function testMigrationExceptionHierarchy() {
		$this->assertInstanceOf(Billrun_Migration_Exception::class, new Billrun_Migration_Exception_NotApplicable());
		$this->assertInstanceOf(Billrun_Migration_Exception::class, new Billrun_Migration_Exception_Error());
	}

	/**
	 * An unexpected exception or PHP error behaves like abort(): earlier
	 * migrations saved, later ones not run, the original throwable re-thrown.
	 *
	 * @dataProvider unexpectedFailures
	 */
	public function testUnexpectedFailureAborts($mode, $class, $messagePart) {
		list($model, $thrown) = $this->executeRun(['done', 'done', $mode, 'done']);
		$this->assertInstanceOf($class, $thrown);
		$this->assertEquals(['RUN-1', 'RUN-2', 'RUN-3'], $GLOBALS['dbmigrate_flow_ran'], 'RUN-4 must not run');
		$this->assertCount(1, $model->saved);
		$this->assertEquals(['RUN-1', 'RUN-2'], $model->saved[0]['past_migration_tasks']);
		$this->assertEquals(['RUN-1', 'RUN-2'], $model->saved[0]['touched_by']);
		$this->assertEquals([], $model->getFailedTasks());
		$aborting = array_values(array_filter($model->output, function ($line) {
			return strpos($line, 'Aborting: RUN-3: ') === 0;
		}));
		$this->assertCount(1, $aborting);
		$this->assertStringContainsString($messagePart, $aborting[0]);
		$this->assertNotContains('DB data migrations done.', $model->output);
	}

	public function unexpectedFailures() {
		return [
			'exception' => ['exception', RuntimeException::class, 'RuntimeException: boom'],
			'php error' => ['php_error', Error::class, 'noSuchMethod'],
		];
	}

	public function testGetEnvFromVariable() {
		$migration = $this->newMigration('TEST-1', 'done');
		putenv('BILLRUN_ENV=Pre-Prod');
		$this->assertEquals('pre-prod', $migration->getEnv());
		$this->assertTrue($migration->isEnv('preprod'));
		$this->assertTrue($migration->isEnv(['prod', 'PRE_PROD']));
		$this->assertFalse($migration->isEnv('prod'));
	}

	public function testGetEnvFallsBackToApplicationEnv() {
		putenv('BILLRUN_ENV');
		$migration = $this->newMigration('TEST-1', 'done');
		$this->assertEquals(strtolower(APPLICATION_ENV), $migration->getEnv());
	}

}
