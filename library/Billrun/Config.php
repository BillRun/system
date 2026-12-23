<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2016 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Billing config class
 *
 * @package  Config
 * @since    0.5
 */
class Billrun_Config {

	/**
	 * the config instance (for singleton)
	 * 
	 * @var Billrun_Config 
	 */
	protected static $instance = null;

	/**
	 * the config container
	 * 
	 * @var Yaf_Config_Simple
	 */
	protected $config;

	/**
	 * the name of the tenant (or null if not running with tenant)
	 * 
	 * @var string
	 */
	protected $tenant = null;
	
	/**
	 * path for tenants config file
	 * 
	 * @var type 
	 */
	protected static $multitenantDir = null;
	
	/**
	 * save all available values for environment while running in production
	 * 
	 * @var array
	 */
	protected $productionValues = array('prod', 'product', 'production');

	/**
	 * Keeps track of already loaded configuration files
	 * @var array 
	 */
	protected $loadedFiles = [];

	/**
	 * configuration.include[] file paths collected from all loaded config files,
	 * to be loaded only after all ini files (base, host, tenant) were merged
	 * @var array
	 */
	protected $includedFiles = [];

	/**
	 * constructor of the class
	 * protected for converting this class to singleton design pattern
	 */
	protected function __construct($config) {
		$this->config = $config;
		$this->collectIncludedFiles($config->toArray());
		if (!isset($config['disableHostConfigLoad']) && file_exists($env_conf = APPLICATION_PATH . '/conf/' . Billrun_Util::getHostName() . '.ini')) {
			$this->addConfig($env_conf);
		}
		
		if (defined('APPLICATION_TENANT')) { // specific defined tenant
			$this->tenant = APPLICATION_TENANT;
			$this->loadTenantConfig();
		} else if (defined('APPLICATION_MULTITENANT') && php_sapi_name() != "cli") { // running from web and with multitenant
			$this->initTenant();
			$this->loadTenantConfig();
		} else {
			$this->tenant = $this->getEnv();
		}

		foreach ($this->includedFiles as $filePath) {
			$this->addConfig($filePath);
		}
	}
	
	public function addConfig($path) {
		if (!array_key_exists($path, $this->loadedFiles)) {
			if (file_exists($path)) {
				if (preg_match('/\.json$/', $path)) {
					$addedConf = json_decode(file_get_contents($path), TRUE);
				} else {
					$addedConf = (new Yaf_Config_Ini($path))->toArray();
				}
				if (is_array($addedConf)) {
					$this->collectIncludedFiles($addedConf);
					$this->config = new Yaf_Config_Simple(self::mergeConfigs($this->config->toArray(), $addedConf));
					$this->loadedFiles[$path] = true;
				} else {
					error_log("Couldn't load Configuration File {$path} !!");
				}
			} else {
				error_log("Configuration File {$path} doesn't exists or BillRun lack access permissions!!");
			}
		}
	}

	/**
	 * collect the configuration.include[] paths a config file declares, so they can be
	 * loaded after all ini files were merged. collected per file, because merging the
	 * files overrides the include entries of one file with another's (numeric keys collide)
	 * @param array $config configuration values
	 */
	protected function collectIncludedFiles($config) {
		if (!empty($config['configuration']['include'])) {
			$this->includedFiles = array_merge($this->includedFiles, array_values((array) $config['configuration']['include']));
		}
	}

	/**
	 * Merge to  configuration into one overiding  the  less important config  with  a newer config
	 * @param type $lessImportantConf the configuration array to merge into and override
	 * @param type $moreImportantConf the  configuration array to merge from.
	 * @return type array containing the  overriden values.
	 */
	public static function mergeConfigs($lessImportantConf, $moreImportantConf) {
		// If the config value is not an array, or is a complex object then we
		// there is no further level to retrieve.
		// Return the conf value.
		if (!is_array($moreImportantConf)) {
			return $moreImportantConf;
		}
		$NewlessImportantConf = null;
		if (is_array($moreImportantConf) && !is_array($lessImportantConf)) {
			$NewlessImportantConf = [];
		}

		foreach ($moreImportantConf as $key => $value) {
			if (!isset($moreImportantConf[$key])) {
				continue;
			}

			// If the key exists in the less important config array then we have
			// another level of config values to process.
			if(isset($lessImportantConf[$key])) {
				$confValue = self::mergeConfigs($lessImportantConf[$key], $moreImportantConf[$key]);
			} else {
				$confValue = $moreImportantConf[$key];
			}
			if (is_array($NewlessImportantConf)) {
				$NewlessImportantConf[$key] = $confValue;
			} else {
				$lessImportantConf[$key] = $confValue;
			}
		}

		return !empty($NewlessImportantConf) ? $NewlessImportantConf : $lessImportantConf;
	}

	/**
	 * magic method for backward compatibility (Yaf_Config style)
	 * 
	 * @param string $key the key in the config container (Yaf_Config)
	 * 
	 * @return mixed the value in the config
	 */
	public function __get($key) {
		return $this->config->{$key};
	}

	/**
	 * method to get the instance of the class (singleton)
	 * @param type $config
	 * @return Billrun_Config
	 */
	static public function getInstance($config = null) {
		if ($config instanceof Yaf_Config_Abstract) {
			$stamp = Billrun_Util::generateArrayStamp($config->toArray());
		} else {
			$stamp = Billrun_Util::generateArrayStamp($config);
		}
		if (empty(self::$instance[$stamp])) {
			if (empty($config)) {
				$config = new Yaf_Config_Simple(Yaf_Application::app()->getConfig()->toArray());
				// convert ini to simple to be able to update it with env
				self::setDbEnvConfig($config);
			}
			self::$instance[$stamp] = new self($config);
			self::$instance[$stamp]->loadDbConfig();
		}
		return self::$instance[$stamp];
	}
	
	/**
	 * Apply BR_MDB_* environment variables to the db config block in-place.
	 *
	 * BREAKING CHANGE in 5.25.0: env values now override the corresponding
	 * ini values UNCONDITIONALLY (previously env was only applied when the
	 * matching ini key was empty). This is deliberate, to make containerized
	 * deployments behave predictably regardless of whatever ships in the
	 * baked-in *.ini files. Deployments that mix env vars and host.ini must
	 * be aware that env wins for any BR_MDB_* variable present at runtime.
	 *
	 * @param Yaf_Config_Simple $config
	 */
	static protected function setDbEnvConfig($config) {
		$mdbConfigEnv = array(
			'BR_MDB_HOST'            => 'host',
			'BR_MDB_PORT'            => 'port',
			'BR_MDB_DBNAME'          => 'name',
			'BR_MDB_USER'            => 'user',
			'BR_MDB_PASS'            => 'password',
			'BR_MDB_AUTHDB'          => 'options.authSource',
			'BR_MDB_TLS'             => 'options.tls',
			'BR_MDB_TLSKEYFILE'      => 'options.tlsCertificateKeyFile',
			'BR_MDB_TLSPASSWORD'     => 'options.tlsCertificateKeyFilePassword',
			'BR_MDB_TLSCAFILE'       => 'options.tlsCAFile',
			'BR_MDB_TLSINSECURE'     => 'options.tlsInsecure',
			'BR_MDB_TLSINVALIDCERT'  => 'options.tlsAllowInvalidCertificates',
			'BR_MDB_TLSINVALIDHOST'  => 'options.tlsAllowInvalidHostnames',
		);

		$dbConfig = $config['db']->toArray();
		$changed = false;
		foreach ($mdbConfigEnv as $envVar => $confVar) {
			if (!empty($envVal = getenv($envVar))) {
				Billrun_Util::setIn($dbConfig, $confVar, $envVal);
				$changed = true;
			}
		}
		if ($changed) {
			$config->set('db', $dbConfig);
		}
	}


	public function getFileTypeSettings($fileType, $enabledOnly = false) {
		$fileType = array_filter($this->getConfigValue('file_types'), function($fileSettings) use ($fileType, $enabledOnly) {
			return $fileSettings['file_type'] === $fileType &&
				(!$enabledOnly || Billrun_Config::isFileTypeConfigEnabled($fileSettings));
		});
		if ($fileType) {
			$fileType = current($fileType);
		}
		return $fileType;
	}
	
	public function getPluginSettings($pluginName, $enabledOnly = false) {
		$plugin = array_filter($this->getConfigValue('plugins'), function($pluginSettings) use ($pluginName, $enabledOnly) {
			return $pluginSettings['name'] === "{$pluginName}Plugin" &&
				(!$enabledOnly || Billrun_Config::isEnabled($pluginSettings));
		});
		if ($plugin) {
			$plugin = current($plugin);
		}
		return $plugin;
	}
	
	public function getExportGeneratorSettings($exportGenerator, $enabledOnly = true) {
		$exportGenerator = array_filter($this->getConfigValue('export_generators'), function($exportGeneratorSettings) use ($exportGenerator, $enabledOnly) {
			return $exportGeneratorSettings['name'] === $exportGenerator &&
				(!$enabledOnly || Billrun_Config::isExportGeneratorConfigEnabled($exportGeneratorSettings));
		});
		if ($exportGenerator) {
			$exportGenerator = current($exportGenerator);
		}
		return $exportGenerator;
	}

	public function getFileTypes($enabledOnly = false) {
		return array_filter(array_map(function($fileSettings) use($enabledOnly) {
			return ((!$enabledOnly || Billrun_Config::isFileTypeConfigEnabled($fileSettings)) ? $fileSettings['file_type'] : null);
		}, $this->getConfigValue('file_types')));
	}
	
	public function isConfigCacheEnabled() {
		return $this->getConfigValue('config_cache.enabled', false);
	}

	public function loadDbConfig() {
		try {
			$cache = $this->isConfigCacheEnabled() ? Billrun_Factory::cache() : null;
			if ($cache) {
				$cachedConfig = $cache->get('db_config', 'config');
				if (!empty($cachedConfig)) {
					$this->config = new Yaf_Config_Simple($cachedConfig);
					$this->setTenantTimezone($cachedConfig);
					return true;
				}
			}

			$configColl = Billrun_Factory::db()->configCollection();
			if ($configColl) {
				$dbCursor = $configColl->query()
					->cursor()->setReadPreference('RP_PRIMARY')
					->sort(array('urt' => -1,'_id' => -1))
					->limit(1)
					->current();
				if ($dbCursor->isEmpty()) {
					return true;
				}
				$dbConfig = $dbCursor->getRawData();
				unset($dbConfig['_id']);
				$iniConfig = $this->config->toArray();
				$this->translateComplex($dbConfig);
				$mergedConfig = self::mergeConfigs($iniConfig, $dbConfig);
				$this->config = new Yaf_Config_Simple($mergedConfig);

				if ($cache) {
					$configTtl = $this->getConfigValue('config_cache.ttl', 600);
					$cache->set('db_config', $mergedConfig, 'config', $configTtl);
				}

				// Set the timezone from the config.
				$this->setTenantTimezone($dbConfig);
			}
		} catch (MongoException $e) {
			// TODO: Exception should be thrown and handled by the error controller.
			error_log('MongoException - cannot load database config. Message: ' . $e->getMessage() . '. Trace: ' . $e->getTraceAsString());
//			Billrun_Factory::log('Cannot load database config', Zend_Log::CRIT);
//			Billrun_Factory::log($e->getCode() . ": " . $e->getMessage(), Zend_Log::CRIT);
			throw $e;
		}

		return true;
		}

	/**
	 * Refresh the values from the config in the DB.
	 */
	public function refresh() {
		$this->setTenantTimezone($this->toArray());
	}
	
	protected function setTenantTimezone($dbConfig) {
		if(!isset($dbConfig['billrun']['timezone'])){
			return;
		}
		
		// Get the timezone.
		$timezone = $dbConfig['billrun']['timezone'];
		if(empty($timezone)) {
			return;
		}
		
		// Setting the default timezone.
		$setTimezone = @date_default_timezone_set($timezone);
	}

	/**
	 * method to get config value
	 * 
	 * @param mixed  $keys array of keys or string divided by period
	 * @param mixed  $defVal the value return if the keys not found in the config
	 * @param string $retType the type of the return value (int, bool, string, float, array, object)
	 *               if null passed the return value type will be declare by the default value type
	 *               this argument is deprecated; the return value type is defined by the default value type
	 * @return mixed the config value
	 * 
	 * @todo add cache for the config get method
	 */
	public function getConfigValue($keys, $defVal = null, $retType = null) {
		$currConf = $this->config;

		if (!is_array($keys)) {
			$path = explode(".", $keys);
		}

		foreach ($path as $key) {
			if (!isset($currConf[$key])) {
				$currConf = $defVal;
				break;
			}
			$currConf = $currConf[$key];
		}

		if ($currConf instanceof Yaf_Config_Ini || $currConf instanceof Yaf_Config_Simple) {
			$currConf = $currConf->toArray();
		}

		if (isset($retType) && $retType) {
			settype($currConf, $retType);
		} else if (strtoupper($type = gettype($defVal)) != 'NULL') {
			settype($currConf, $type);
		}

		return $currConf;
	}

 /**
  * Sets a value in the configuration at the specified path
  * 
  * This method updates the configuration by setting a value at the specified key path.
  * It converts the current configuration to an array, creates a new array with the 
  * specified value, and then merges them together.
  * 
  * @param mixed $keys String with dot notation or array representing the path to the config value
  * @param mixed $val The value to set at the specified path
  * 
  * @return void
  */
  public function setConfigValue($keys, $val) {
    $config = $this->config->toArray();
    $importantConf = [];
    Billrun_Util::setIn($importantConf, $keys, $val);
    $this->config = new Yaf_Config_Simple(self::mergeConfigs($config, $importantConf));
}

	/**
	 * Return a wrapper for input data.
	 * @param mixed $complex - Data to wrap with complex wrapper.
	 * @return \Billrun_DataTypes_Conf_Base
	 */
	public static function getComplexWrapper (&$complex) {
		// Get complex wrapper.
		$name = "Billrun_DataTypes_Conf_" . ucfirst(strtolower($complex['t']));
		if(!@class_exists($name)) {
			return null;
		}
		
		return new $name($complex);
	}
	
	/**
	 * Translate all complex values in a config array
	 * @param array $config - Config array, changed by reference.
	 */
	public static function translateComplex(&$config) {
		if(self::isComplex($config)) {
			return self::getComplexValue($config);
		}
		if(!Billrun_Util::isMultidimentionalArray($config)) {
			// Check if it is a complex value.
			return $config;
		}
		
		// Go through the config values.
		foreach ($config as $key => $value) {
			$config[$key] = self::translateComplex($value);
		}
		
		return $config;
	}
	
	/**
	 * Check if complex data set is valid by creating a wrapper and validating.
	 * @param mixed $complex - Complex data
	 * @return boolean - True if valid.
	 */
	public static function isComplexValid(&$complex) {
		$wrapper = self::getComplexWrapper($complex);
		if(!$wrapper) {
			return false;
		}
		if (!$wrapper->validate()) {
			return false;
		}
		return true;
	}
	
	/**
	 * Get the complex value from a complex record
	 * @param array $complex - Complex record.
	 * @return type
	 */
	public static function getComplexValue(&$complex) {
		$wrapper = self::getComplexWrapper($complex);
		if(!$wrapper) {
			return null;
		}
		return $wrapper->value();
	}
	
	/**
	 * Check if an object is complex (not primitive or array).
	 * @return true if complex.
	 */
	public static function isComplex($obj) {
		if(empty($obj) || is_scalar($obj) || $obj instanceof MongoDate || $obj instanceof Mongodloid_Date) {
			return false;
		}
		
		if(!is_array($obj)) {
			return true;
		}
		
		// TODO: that means that 't' is a sensitive value! If a simple array 
		// will have a 't' field, we will treat it as a complex object.
		return isset($obj['t']);
	}
	
	/**
	 * method to receive the environment the app running
	 * 
	 * @return string the environment (prod, test or dev)
	 */
	public function getEnv() {
		return APPLICATION_ENV;
	}

	/**
	 * method to retrieve the tenant name
	 * 
	 * @return string
	 */
	public function getTenant() {
		if (empty($this->tenant)) {
			return $this->getEnv();
		}
		return $this->tenant;
	}

	/**
	 * method to set the tenant support
	 */
	protected function loadTenantConfig() {
		if (isset($this->config['billrun']['multitenant']['basedir'])) {
			$multitenant_basedir = $this->config['billrun']['multitenant']['basedir'] . DIRECTORY_SEPARATOR;
		} else {
			$multitenant_basedir = APPLICATION_PATH . '/conf/tenants/';
		}
		self::$multitenantDir = $multitenant_basedir;
		if (file_exists($tenant_conf = $multitenant_basedir . $this->tenant . '.ini')) {
			$this->addConfig($tenant_conf);
		}
	}
	
	/**
	 * method to initialize tenanat
	 */
	protected function initTenant() {
		if(!isset($_SERVER['HTTP_HOST'])) {
			return die('no tenant declare');
		}

		$server = $_SERVER['HTTP_HOST'];

		$subDomains = explode(".", $server);

		if (!isset($subDomains[0])) {
			return die('no tenant declare');
		}
		$this->tenant = $subDomains[0];
	}
	
	/**
	 * method to check if the environment is set under some specific environment
	 * 
	 * @param string $env the environment to check
	 * 
	 * @return boolean true if the environment is the one that supplied, else false
	 */
	public function checkEnv($env) {
		if (is_array($env) && in_array($this->getEnv(), $env)) {
			return true;
		}
		if ($this->getEnv() === $env) {
			return true;
		}
		return false;
	}

	/**
	 * method to check if the environment is production
	 * 
	 * @return boolean true if it's production, else false
	 */
	public function isProd() {
		if ($this->checkEnv($this->productionValues)) {
			return true;
		}
		if ($this->isCompanyInProd()) {
			return true;
		}
		return false;
	}

	public function toArray() {
		return $this->config->toArray();
	}
	
	protected function isCompanyInProd() {
		return in_array($this->getInstance()->getConfigValue("environment"), $this->productionValues);
	}
	
	public static function getMultitenantConfigPath() {
		return self::$multitenantDir;
	}

	public static function isMultitenantEnabled() {
		return defined('APPLICATION_MULTITENANT') && APPLICATION_MULTITENANT;
	}
		
	public static function isFileTypeConfigEnabled($fileTypeSettings) {
		return (!isset($fileTypeSettings['enabled']) || $fileTypeSettings['enabled']);
	}
		
	public static function isExportGeneratorConfigEnabled($exportGeneratorSettings) {
		return (!isset($exportGeneratorSettings['enabled']) || $exportGeneratorSettings['enabled']);
	}

	public static function isEnabled($settings) {
		return (!isset($settings['enabled']) || $settings['enabled']);
	}

	public static function getParserStructure($fileTypeName, $lineType = null) {
		$fileType = Billrun_Factory::config()->getLineTypeConfigByName($fileTypeName, false, $lineType);
		if (!empty($fileType)) {
			return $fileType['parser']['structure'];
		}
		return array();
	}
	
	public function getCustomFieldType($customFieldsKey, $fieldName) {
		$customFields = $this->getConfigValue("{$customFieldsKey}.fields", []);
		foreach ($customFields as $customField) {
			if ($customField['field_name'] == $fieldName) {
				return isset($customField['type']) ? $customField['type'] : 'string';
			}
		}
		return 'string';
	}
	
	/**
	 * method to get all input processors settings
	 * 
	 * @param boolean $enabledOnly - indicates if input processor enabled or not
	 * @return array - input processors settings
	 */
	public function getFileTypesSettings($enabledOnly = false) {		
		$fileTypes = array_filter($this->getConfigValue('file_types'), function($fileSettings) use ($enabledOnly) {
			return (!$enabledOnly || Billrun_Config::isFileTypeConfigEnabled($fileSettings));
		});

		return $fileTypes;
	}

	/**
	 * method to get monthly invoice's display config
	 * @return invoice display options if was configured, else returns null.
	 */
	public function getInvoiceDisplayConfig() {		
		return $this->getConfigValue('invoice_export.invoice_display_options', null);
	}

	/**
	 * method to check the cycle's mode
	 * @return boolean true if it's multi day cycle mode, false otherwise.
	 */
	public function isMultiDayCycle() {
		return $this->getConfigValue('billrun.multi_day_cycle', false);
	}

	/**
	 * whether customers / subscribers are managed inside the billing (internal / db mode)
	 *
	 * @param array $config full config to check (e.g. a config being saved), null for the current config
	 * @return boolean
	 */
	public function isInternalSubscribersMode($config = null) {
		$type = is_null($config)
			? $this->getConfigValue('subscribers.subscriber.type', 'db')
			: Billrun_Util::getIn($config, 'subscribers.subscriber.type', 'db');
		return $type === 'db';
	}

	/**
	 * whether customers / subscribers may be created with a caller-supplied aid / sid
	 * (subscribers.accept_external_ids, internal subscribers mode only)
	 *
	 * @param array $config full config to check (e.g. a config being saved), null for the current config
	 * @return boolean
	 */
	public function isExternalIdsAccepted($config = null) {
		$accepted = is_null($config)
			? $this->getConfigValue('subscribers.accept_external_ids', false)
			: Billrun_Util::getIn($config, 'subscribers.accept_external_ids', false);
		return $this->isInternalSubscribersMode($config) && filter_var($accepted, FILTER_VALIDATE_BOOLEAN);
	}
	
	/**
	 * 
	 * @return returns the default charging/invoicing day from the config.
	 */
	public function getConfigChargingDay() {
		return !is_null($this->getConfigValue('billrun.invoicing_day', null)) ? $this->getConfigValue('billrun.invoicing_day', 1) : $this->getConfigValue('billrun.charging_day', 1);
	}

	public static function haveMultipleLineTypes($lineTypes) {		
		if(isset($lineTypes) && isset($lineTypes[0]) && is_array($lineTypes[0])){
			return true;
		}
		return false;
	}

	public static function getLineTypesField($fileSettings,  $field, $recordType = 'D') {
		$fieldValuesByLineType = [];
		$lineTypes = $fileSettings['line_types'] ?? [];
		if(!empty($lineTypes) && Billrun_Config::haveMultipleLineTypes($lineTypes)){
			foreach ($lineTypes as $lineType){
				if($lineType['record_type'] == $recordType && isset($lineType['line_type']) && !empty(Billrun_Util::getIn($lineType, $field, null))){
					$fieldValuesByLineType[$lineType['line_type']] = Billrun_Util::getIn($lineType,$field, Billrun_Util::getIn($fileSettings,$field, null));
				}
			}
		}
		return $fieldValuesByLineType;
	}

	public Static function getLineTypeConfigByName($fileTypeName, $enabledOnly = false, $linet = null){
		$fileType = Billrun_Factory::config()->getFileTypeSettings($fileTypeName, $enabledOnly);
		if(isset($fileType['line_types']) && isset($linet)){
			foreach ($fileType['line_types']  as $lineType){
				if(isset($lineType['line_type']) && $lineType['line_type'] == $linet){
					return $lineType;
				}
			}
		}
		return $fileType;
	}


}
