<?php

/**
 * Migration flow control: skip(), abort(), getEnv() / isEnv().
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
		} catch (Billrun_Migration_Exception_Abort $e) {
			$this->assertEquals('TEST-2: broken', $e->getMessage());
		}
		$config = $model->getConfig();
		$this->assertEquals(['TEST-1'], $config['past_migration_tasks']);
		$this->assertEquals(['TEST-1'], $config['touched_by']);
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
