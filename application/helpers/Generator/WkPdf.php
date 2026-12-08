<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2013 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Generator PDF with webkit pdf generator
 *
 * @package  Billing
 * @since    3.0
 */
class Generator_WkPdf extends Billrun_Generator_Pdf {

	protected static $type = 'invoice_export';
	protected $accountsToInvoice = FALSE;
	protected $filePermissions = 0666;
	protected $invoice_threshold = 0.005;
	protected $render_usage_details = FALSE;
	protected $render_subscription_details = TRUE;
	protected $linesColl;
	protected $plansColl;
	protected $ratesColl;
	protected $servicesColl;
	protected $template;
	protected $is_fake_generation = FALSE;
	protected $is_onetime = FALSE;
	protected $exporterFlags = null;
	protected $invoice_extra_params = [];
	protected $header_path = "";
	protected $footer_path = "";
	protected $header_content = "";
	protected $footer_content = "";
	protected $font_awesome_css_path;
	protected $css_path;
	protected $logo_path;
	protected $view_path;
	protected $billrun_footer_logo_path;
	protected $tanent_css;
	protected $paths;
	protected $wkpdf_exec;	
	protected $loadFromFile = FALSE;
	
	/**
	 *
	 * @var Mongodloid_Cursor
	 */
	protected $billrun_data;
	protected $billrunColl;
	public $tmp_paths;
	public $render_detailed_quantitative_services;
	public $view;
	public $custom;

	public function __construct($options) {
		if(!empty($options['is_onetime'])) {
			$options['auto_create_dir'] = false;
		}
		parent::__construct($options);
		$this->template = array(
			'line' => array(
				'called_number' => 'uf.destination',
				'call_from' => 'call_from',
				'call_to' => 'call_to',
				'final_charge' => 'final_charge'
			),
			'local_calls' => array(
				'called_number' => ['uf.called_party_number','uf.called_number','uf.Destination'],
				'title' => 'שיחות טלפון בישראל'
			),
			'local_sms' => array(
				'called_number' => 'uf.destination',
				'title' => 'הודעות טקסט בישראל'
			),
			'local_mms' => array(
				'called_number' => 'uf.destination',
				'title' => 'הודעות מולטימדיה בישראל'
			),
			'roaming_sms' => array(
				'title' => 'הודעות טקסט שנשלחו בחו״ל'
			),
			'roaming_mms' => array(
				'title' => 'הודעות מולטימדיה שנשלחו בחו״ל'
			),
			'local_data' => array(
				'title' => 'גלישה סלולארית בישראל'
			),
			'roaming_data' => array(
				'title' => 'גלישה סלולארית בחו״ל'
			),
		);


		$this->billrunColl = Billrun_Factory::db()->billrunCollection();
		$this->filePermissions = Billrun_Util::getFieldVal($options['file_permisison'], 0666);

		//handle accounts both as  an array and as a comma seperated list (CSV row)
		$this->accountsToInvoice = Billrun_Util::getFieldVal($options['accounts'], FALSE, function($acts) {
				return Billrun_Util::verify_array(is_array($acts) ? $acts : explode(',', $acts), 'int');
			});

		$this->css_path = APPLICATION_PATH . Billrun_Factory::config()->getConfigValue(self::$type . '.theme');
		$this->logo_path = $this->getLogoPath();
		$this->billrun_footer_logo_path = APPLICATION_PATH . "/application/views/invoices/theme/logo.png";
		$this->wkpdf_exec = Billrun_Util::getFieldVal($options['exec'], Billrun_Factory::config()->getConfigValue('wkpdf.exec', 'wkhtmltopdf'));
		$this->view_path =  Billrun_Factory::config()->getConfigValue('application.directory') .
								( empty($options['is_onetime']) ?
									Billrun_Factory::config()->getConfigValue(self::$type . '.view_path', '/views/invoices/')  :
									Billrun_Factory::config()->getConfigValue(self::$type . '.onetime_view_path', '/views/invoices/onetime/'));
		 ;
		$this->linesColl = Billrun_Factory::db()->linesCollection();
		$this->plansColl = Billrun_Factory::db()->plansCollection();
		$this->ratesColl = Billrun_Factory::db()->ratesCollection();
		$this->servicesColl = Billrun_Factory::db()->servicesCollection();
		if(!empty($options['is_onetime']) ) {
			$this->is_onetime =$options['is_onetime'];
			$this->export_directory = Billrun_Util::getBillRunSharedFolderPath(Billrun_Factory::config()->getConfigValue(static::$type . '.export') . DIRECTORY_SEPARATOR.'one_time'. DIRECTORY_SEPARATOR . $this->stamp);
		}
		$this->paths = array(
			'html' => $this->export_directory . DIRECTORY_SEPARATOR . 'html/',
			'pdf' => (empty(Billrun_Util::getFieldVal($options['temp_pdf'], FALSE)) ? $this->export_directory : $this->getTempDir($this->stamp)) . DIRECTORY_SEPARATOR . 'pdf/',
			'tmp' => $this->getTempDir($this->stamp),
		);

		$this->tmp_paths = array(
			'header' => $this->paths['tmp'] . 'tmp_header.html',
			'footer' => $this->paths['tmp'] . 'tmp_footer.html',
		);
		$enableCustomHeader = Billrun_Factory::config()->getConfigValue(self::$type . '.status.header', false);
		$enableCustomFooter = Billrun_Factory::config()->getConfigValue(self::$type . '.status.footer', false);
		$this->setHeaderAndFooterPathAndContent($options);

		//only generate bills that are 0.01 and above.
		$this->invoice_threshold = Billrun_Util::getFieldVal($options['generator']['minimum_amount'], 0.005);
		$this->font_awesome_css_path = APPLICATION_PATH . '/public/css/font-awesome.css';
		$this->render_usage_details = Billrun_Util::getFieldVal($options['usage_details'], Billrun_Factory::config()->getConfigValue(self::$type . '.default_print_usage_details', FALSE));
		$this->render_subscription_details = Billrun_Util::getFieldVal($options['subscription_details'], Billrun_Factory::config()->getConfigValue(self::$type . '.default_print_subscription_details', TRUE));
		$this->tanent_css = $this->buildTanentCss(Billrun_Factory::config()->getConfigValue(self::$type . '.invoice_tanent_css', ''));
		$this->is_fake_generation = Billrun_Util::getFieldVal($options['is_fake'],FALSE);
		$this->render_detailed_quantitative_services = Billrun_Util::getFieldVal($options['detailed_quantitative_services'], Billrun_Factory::config()->getConfigValue(self::$type . '.default_print_detailed_quantitative_services', FALSE));
		$this->loadFromFile = Billrun_Util::getFieldVal($options['load_from_file'], $this->loadFromFile);
	}

	/**
	 * Prepre the invoice view for invoice  generation.
	 * @param type $params 
	 */
	public function prepereView($params = FALSE) {
		$this->view = new Billrun_View_Invoice($this->view_path);
		$this->view->assign('lines', array());
		$this->view->assign('subServices', []);
		$this->view->assign('tariffMultiplier', array(
			'call' => 60,
			'incoming_call' => 60,
			'data' => 1024 * 1024,
		));
		$this->view->assign('destinationsNumberTransforms', array('/B/' => '*', '/A/' => '#', '/^972/' => '0'));
		$this->view->assign('invoice_flat_tabels', []);
		$this->view->assign('invoice_usage_tabels', []);
		$this->view->assign('details_keys', []);
		$this->view->assign('css_path', $this->css_path);
		$this->view->assign('decimal_mark', Billrun_Factory::config()->getConfigValue(self::$type . '.decimal_mark', '.'));
		$this->view->assign('thousands_separator', Billrun_Factory::config()->getConfigValue(self::$type . '.thousands_separator', ','));
		$this->view->assign('company_name', Billrun_Util::getCompanyName());
		$this->view->assign('company_address', Billrun_Util::getCompanyAddress());
		$this->view->assign('company_phone', Billrun_Util::getCompanyPhone());
		$this->view->assign('company_email', Billrun_Util::getCompanyEmail());
		$this->view->assign('sumup_template', APPLICATION_PATH . Billrun_Factory::config()->getConfigValue(self::$type . '.sumup_template', ''));
		$this->view->assign('details_template', APPLICATION_PATH . Billrun_Factory::config()->getConfigValue(self::$type . '.details_template', ''));
		$this->view->assign('details_table_template', APPLICATION_PATH . Billrun_Factory::config()->getConfigValue(self::$type . '.details_table_template', '/application/views/invoices/details/details_table.phtml'));
		$this->view->assign('usage_line_types', Billrun_Factory::config()->getFileTypes());
		$this->view->assign('flat_line_types', Billrun_Factory::config()->getConfigValue(self::$type . '.flat_line_types', array('flat', 'service', 'credit')));
		$this->view->assign('tax_template', APPLICATION_PATH . Billrun_Factory::config()->getConfigValue(self::$type . '.tax_template', '/application/views/invoices/tax/tax.phtml'));
		$this->view->assign('discount_template', APPLICATION_PATH . Billrun_Factory::config()->getConfigValue(self::$type . '.discount_template', '/application/views/invoices/discounts/discounts.phtml'));
		$this->view->assign('simple_sumup_template', APPLICATION_PATH . Billrun_Factory::config()->getConfigValue(self::$type . '.simple_sumup_template', '/application/views/invoices/sumup/simple_sumup.phtml'));
		$this->view->assign('complex_sumup_template', APPLICATION_PATH . Billrun_Factory::config()->getConfigValue(self::$type . '.complex_sumup_template', '/application/views/invoices/sumup/complex_sumup.phtml'));
		$this->view->assign('currency', $this->view->currencySymbol());
		$this->view->assign('datetime_format', Billrun_Factory::config()->getConfigValue(self::$type . '.datetime_format', 'd/m/Y H:i:s'));
		$this->view->assign('date_format', Billrun_Factory::config()->getConfigValue(self::$type . '.date_format', 'd/m/Y'));
		$this->view->assign('span_date_format', Billrun_Factory::config()->getConfigValue(self::$type . '.span_date_format', 'd/m'));
		$this->view->assign('use_complex_sumup', Billrun_Factory::config()->getConfigValue(self::$type . '.use_complex_sumup', FALSE));
		$this->view->assign('show_refunds_details', Billrun_Factory::config()->getConfigValue(self::$type . '.show_refunds_details', FALSE));
		$this->view->assign('tanent_css', $this->tanent_css);
		$this->view->assign('linesColl', $this->linesColl);
		$this->view->assign('plansColl', $this->plansColl);
		$this->view->assign('servicesColl', $this->servicesColl);
		$this->view->assign('template', $this->template);
		$this->view->assign('font_awesome_css_path', $this->font_awesome_css_path);
		$this->view->assign('invoice_display_options', Billrun_Factory::config()->getConfigValue(self::$type . '.invoice_display_options', []));
		$this->view->assign('is_onetime', $this->is_onetime);
		$this->view->assign('construction_options', $this->constructionOptions);
		$this->prepareGraphicsResources();
	}

	/*
	 * generate invoice for each billrun object fetched in load()
	 * an html file for each invoice is created
	 * for each html a pdf invoice file is generated using wkhtmltopdf tool
	 */

	public function generate($lines = FALSE) {
		$this->prepereView();
		$customizedFileName = 0;
                if(!empty($fileNameConfig = $this->getFileNameConfig())){
                    $customizedFileName = 1;
                }
                if(count($this->getExportPaths()) > 0){
                    $exportPaths = $this->getExportPaths();
                }
		foreach ($this->billrun_data as $object) {
		    $defaultFileName = $object['billrun_key'] . "_" . $object['aid'] . "_" . $object['invoice_id'] . ".pdf";
                    if($customizedFileName){
                        $fileName = $this->getFileName($object, $fileNameConfig, $defaultFileName);
                    }else{
                        $fileName = $defaultFileName;
                    }
                    $this->setFileName($object, $fileName);
                    if(!$this->isOnetime()){
                        if(count($this->getExportPaths()) > 0){
                            $paths = $this->getBillrunExportPath($object, $exportPaths);
                            $this->setBillrunExportPath($object, $paths);
                	}
		     }
			if (isset($object['invoice_id'])) {
				if (empty($lines))  {
					$lines = $this->loadLines($object);
				}
				$this->generateAccountInvoices($object, $lines);
			}
		}
	}
/**
         * 
         * @param Mongodloid_Entity $billrunObject 
         * @param type $exportPaths array - contains 'path' => [conditions to get this path]
         * @return $path - invoice export path
         */

        public function getBillrunExportPath($billrunObject, $exportPaths) {
            if ($billrunObject instanceof Mongodloid_Entity) {
                    $meetConditions = 0;
                    $billrun = $billrunObject->getRawData();
                    foreach ($exportPaths as $path => $conditions){
                        foreach($conditions as $condition){
                            if (Billrun_Util::isConditionMet ($billrun, $condition)){
                                $meetConditions = 1;
                            }
                        }
                    if($meetConditions && !$this->is_fake_generation){
                        $relative_path = Billrun_Util::getBillRunSharedFolderPath(Billrun_Factory::config()->getConfigValue(static::$type . '.export') . DIRECTORY_SEPARATOR . $this->stamp . DIRECTORY_SEPARATOR . $path);
                        $this->paths['pdf'] = $relative_path . "pdf/";
                        $this->paths['html'] = $relative_path . "html/";
                        return $this->paths;
                    }
                }
                return $this->paths;
            }
        }
		
        public function getFileName($billrunObject, $fileNameConfig, $defaultFileName) {
            if ($billrunObject instanceof Mongodloid_Entity){
                $meetConditions = 0;
                $billrun = $billrunObject->getRawData();
                foreach ($fileNameConfig as $index => $currentConfig){
                    foreach ($currentConfig['conditions'] as $condition){
                        if (Billrun_Util::isConditionMet($billrun, $condition)){
                            $meetConditions = 1;
                        }
                    }
                    if ($meetConditions){
                        foreach ($currentConfig['params'] as $paramObj){
                            $translations[$paramObj['param']] = $this->getTranslationValue($paramObj, $billrun);
                            if(empty($translations[$paramObj['param']])){
                                $translations[$paramObj['param']] = "No_" . $paramObj['linked_entity']['field_name'];
                            }
                        }
                        if (!in_array(-1, $translations)){
                            return Billrun_Util::translateTemplateValue($currentConfig['pattern'], $translations, null, true);
                        }else{
                            return $defaultFileName;
                        }
                    }
                }
                return $defaultFileName;
            }
        }

        public function setFileName($billrunObject, $fileName) {
            $billrunObject->set('file_name', $fileName);
        }

        public function getTranslationValue($paramObj, $billrunObject) {
            if(isset($paramObj['linked_entity'])){
                if(isset($paramObj['type']) && $paramObj['type'] === "date"){
                    $dateFormat = isset($paramObj['format']) ? $paramObj['format'] : Billrun_Base::base_datetimeformat;
                    $date = $billrunObject[$paramObj['linked_entity']['field_name']];
                    if($date instanceof Mongodloid_Date){
                        $date = $date->sec;
                        if (isset($paramObj['offset'])){
                            $date = $this->getDateWithOffset($paramObj['offset'], $date);
                        }
                        return date($dateFormat, $date);
                    }else{
                        Billrun_Factory::log("Unsupported filename_params value for param: " . $paramObj['param'] . ". Wanted field isn't a date field. 'now' was chosen instead.", Zend_Log::ERR);
                        return date($dateFormat, time());
                    }
                }else{
                    if(isset($paramObj['type']) && $paramObj['type'] === "string"){
                        return trim(Billrun_Util::getIn($billrunObject, $paramObj['linked_entity']['field_name']));
                    }else{
                        Billrun_Factory::log("Unsupported filename_params value for param: " . $paramObj['param'] . ". type is'nt string/date. None customized file name was chosen.", Zend_Log::ERR);
                    }
                }
            } else{
                if((isset($paramObj['type']) && $paramObj['type'] === "date") && !(isset($paramObj['linked_entity']))){
                    if($paramObj['value'] === "now"){
                        $dateFormat = isset($paramObj['format']) ? $paramObj['format'] : Billrun_Base::base_datetimeformat;
                        if (isset($paramObj['offset'])){
                            $date = $this->getDateWithOffset($paramObj['offset'], "now");
                        }
                        return date($dateFormat, time());
                    }else{
                        Billrun_Factory::log("Unsupported filename_params value for param: " . $paramObj['param'] . ". Date's value isn't 'now'. 'now' was chsen.", Zend_Log::ERR);
                        return date($dateFormat, time());
                    }
                }else{
                    if((isset($paramObj['type']) && $paramObj['type'] === "string") && !(isset($paramObj['linked_entity']))){
                        return trim($paramObj['value']);
                    }else{
                        Billrun_Factory::log("Unsupported filename_params value for param: " . $paramObj['param'] . ". Missing 'linked entity, and the type isn't date/string.  None customized file name was chosen.", Zend_Log::ERR);
                        return -1;
                    }
                }
            }
        }
        
        public function getDateWithOffset($offset, $date){
            try{
                $shiftedDate = strtotime($offset, $date);
                $date = $shiftedDate;
            }catch(Exception $ex){
                Billrun_Factory::log($offset . " - wrong offset syntex. Date was taken without offset.", Zend_Log::ERR);  
            }
            return $date;
        }

	/*
	 * load billrun objects from billrun collection  
	 */

	public function load() {
		if($this->loadFromFile) {
			$this->billrun_data = [ new Mongodloid_Entity(Billrun_Utils_Mongo::recursiveConvertJSONToMongo(json_decode(file_get_contents($this->loadFromFile),JSON_OBJECT_AS_ARRAY))) ];
		} else {
		$billrun = Billrun_Factory::db()->billrunCollection();
		$query = array('billrun_key' => $this->stamp, '$or' => array(
				array('totals.after_vat' => array('$not' => array('$gt' => -$this->invoice_threshold, '$lt' => $this->invoice_threshold))),
				array('totals.credit.after_vat' => array('$not' => array('$gt' => -$this->invoice_threshold, '$lt' => $this->invoice_threshold)))
//					array('totals.before_discounts'=>array('$not' => array('$gt'=>-$this->invoice_threshold,'$lt'=>$this->invoice_threshold)))
		));
		if (!empty($this->accountsToInvoice)) {
			$query['aid'] = array('$in' => $this->accountsToInvoice);
		}
		Billrun_Factory::dispatcher()->trigger("beforeLoadWkpdf", array(&$query, $this->accountsToInvoice));
		$this->billrun_data = $billrun->query($query)->cursor()->limit($this->limit)->skip($this->limit * $this->page)->sort(['aid'=>1]);
 		}
	}

	public function loadLines( $data ) {
		$billrun_key = $data['billrun_key'];
		// BRCD-785: load lines for every contributing aid (invoicing account + rolled-up sub-accounts),
		// identified by the aid tag on each subs entry. Degenerates to the single aid for a flat account.
		$aids = array(intval($data['aid']));
		if (!empty($data['subs'])) {
			foreach ($data['subs'] as $sub) {
				if (isset($sub['aid'])) {
					$aids[] = intval($sub['aid']);
				}
			}
		}
		$query = array('aid' => array('$in' => array_values(array_unique($aids))), 'billrun' => $billrun_key);
		$accountLines = Billrun_Factory::db()->linesCollection()->query($query);

		return $accountLines;
	}


	public function setData($billrunData) {
		$this->billrun_data = $billrunData;
	}

	/**
	 * Generate account invoice.
	 * @param type $account the account to generate an invoice for.
	 */
	public function generateAccountInvoices($account, $lines = FALSE) {
		$account = $this->reconstructBillrunObject($account);
		Billrun_Factory::dispatcher()->trigger('beforeGeneratorEntity',array($this, &$account,&$lines));
		$this->applySubscriberDetailsLimit($account);
		$this->addFolder($this->paths['html']);
		$this->addFolder($this->paths['pdf']);
		$this->addFolder($this->paths['tmp']);
		$this->view->assign('data', $account);
		$this->view->assign('details_keys', $this->getDetailsKeys());
		$this->view->assign('invoice_extra_params', @$this->invoice_extra_params);

		$this->addExtraParamsToCurrentView($this->invoice_extra_params);

		$this->view->setLines($lines);


		$this->tmp_paths = array(
			'header' => $this->paths['tmp'].$account['aid'] . 'tmp_header.html',
			'footer' => $this->paths['tmp'].$account['aid'] . 'tmp_footer.html',
		);
		
		$file_name = $account['billrun_key'] . "_" . $account['aid'] . "_" . $account['invoice_id'] . ".html";
                if(isset($account['file_name']) & !empty($account['file_name']) && !$this->is_fake_generation){
                    $pdf_name = $account['file_name'];
                }else{
		$pdf_name = $account['billrun_key'] . "_" . $account['aid'] . "_" . $account['invoice_id'] . ".pdf";
                }
		$html = $this->paths['html'] . $file_name;
		$pdf = $this->paths['pdf'] . $pdf_name;

		$this->accountSpecificViewParams($account);
		
		Generator_Translations::load();
		Generator_Translations::setLanguage(isset($account['attributes']['invoice_language'])? $account['attributes']['invoice_language'] : null);
		
		$invoice_html =  $this->view->render($this->view_path . 'invoice.phtml');
		Billrun_Factory::dispatcher()->trigger('beforeInvoiceHTMLCommit',array(&$invoice_html,$this,$account));
		file_put_contents($html, $invoice_html);
		chmod($html, $this->filePermissions);
		Billrun_Factory::dispatcher()->trigger('afterInvoiceHTMLCommit',array(&$invoice_html,$this,$account));

		$this->updateHtmlDynamicData($account);
		//$ExporterFlagsString = Billrun_Factory::config()->getConfigValue(static::$type.'.exporter_flags','-R 0.1 -L 0 --print-media-type');
		Billrun_Factory::log('Generating invoice ' . $pdf_name . " to : $pdf", Zend_Log::INFO);
		exec($this->wkpdf_exec . " {$this->exporterFlags} --header-html " . escapeshellarg($this->tmp_paths['header']) . " --footer-html " . escapeshellarg($this->tmp_paths['footer']) . " " . escapeshellarg($html) . " " . escapeshellarg($pdf));

		if (Billrun_Factory::config()->getConfigValue(self::$type . '.exclude_pages')) {
			$firstPage = $this->view_path . 'first_page/main.phtml';
			$lastPage = $this->view_path . 'last_page/main.phtml';
			$this->excludeFirstAndLastPages($file_name, $pdf_name, $firstPage, $lastPage);
		}

		chmod($pdf, $this->filePermissions);
		$this->updateInvoicePropertyToBillrun($account, $pdf, $html);
        
		$this->signPdf($pdf);
        
		Billrun_Factory::dispatcher()->trigger('afterGeneratorEntity',array($this, &$account,&$lines));
	}

	/**
	 * Disable per-subscriber detail rendering when the account exceeds the configured subscriber limit.
	 *
	 * @param Mongodloid_Entity $account The (reconstructed) billrun object.
	 */
	protected function applySubscriberDetailsLimit($account) {
		$maxSubsForDetails = Billrun_Factory::config()->getConfigValue('billrun.max_subscribers_for_invoice_pdf', 10000);
		if (count($account['subs'] ?? []) > $maxSubsForDetails) {
			Billrun_Factory::log('AID: ' . $account['aid'] . '. Subscriber count exceeds limit (' . $maxSubsForDetails . '). Setting render_subscription_details to false.', Zend_Log::DEBUG);
			$this->render_subscription_details = false;
		}
	}

	/**
	 * Reconstructs the billrun object by fetching subscribers and grouping data from
	 * separate collections and re-attaching them.
	 *
	 * @param Mongodloid_Entity $accountObject The main billrun object.
	 * @return Mongodloid_Entity The reconstructed object with all its related data.
	 */
	protected function reconstructBillrunObject(Mongodloid_Entity $accountObject)
	{
		$accountData = $accountObject->getRawData();
		// Subs already attached: in-cycle generation passes the in-memory invoice (subs never stripped),
		if (isset($accountData['subs'])) {
			return $accountObject;
		}
		$billrun_subs_coll = Billrun_Factory::db()->billrun_subsCollection();
		$billrun_grouping_coll = Billrun_Factory::db()->billrun_groupingCollection();

		$subsQuery = ['aid' => $accountData['aid'], 'key' => $accountData['billrun_key']];

		$subscribers = [];
		foreach ($billrun_subs_coll->query($subsQuery)->cursor() as $subObject) {
			$subscribers[] = $subObject->getRawData();
		}

		$subscribersMap = [];
		foreach ($subscribers as &$subscriber) {
			unset($subscriber['_id']);
			$subscribersMap[$subscriber['sid']] = &$subscriber;
		}

		$groupingQuery = ['aid' => $accountData['aid'], 'billrun_key' => $accountData['billrun_key']];

		$groupingData = [];
		foreach ($billrun_grouping_coll->query($groupingQuery)->cursor() as $groupObject) {
			$groupingData[] = $groupObject->getRawData();
		}

		foreach ($groupingData as $groupItem) {
			if (isset($subscribersMap[$groupItem['sid']])) {
				$subscriberRef = &$subscribersMap[$groupItem['sid']];

				if (!isset($subscriberRef['totals'])) {
					$subscriberRef['totals'] = [];
				}
				if (!isset($subscriberRef['totals']['grouping'])) {
					$subscriberRef['totals']['grouping'] = [];
				}

				unset($groupItem['_id']);
				unset($groupItem['sid']);
				unset($groupItem['billrun_key']);
				unset($groupItem['aid']);

				$subscriberRef['totals']['grouping'][] = $groupItem;
			}
		}

		$accountData['subs'] = $subscribers;
		$accountObject->setRawData($accountData);
		return $accountObject;
	}

	protected function accountSpecificViewParams($billrunData) {
		$this->view->assign('render_usage_details', $this->render_usage_details);
		$this->view->assign('render_subscription_details', $this->render_subscription_details);
		$this->view->assign('render_detailed_quantitative_services', $this->render_detailed_quantitative_services);

		if (isset($billrunData['attributes']['invoice_details']['usage_details'])) {
			$this->view->assign('render_usage_details', $billrunData['attributes']['invoice_details']['usage_details']);
		}
		if (isset($billrunData['attributes']['invoice_details']['subscription_details'])) {
			$this->view->assign('render_subscription_details', $billrunData['attributes']['invoice_details']['subscription_details']);
		}
		if (!empty($billrunData['attributes']['invoice_display_options'])) {
			$this->view->assign('invoice_display_options', $billrunData['attributes']['invoice_display_options']);
		}
	}

	protected function getDetailsKeys() {
		return Billrun_Factory::config()->getConfigValue('billrun.breakdowns', array());
	}

	protected function getTranslations() {
		return Billrun_Factory::config()->getConfigValue(self::$type . '.html_translation', array());
	}

	protected function updateHtmlDynamicData($account) {
		$translations = $this->getTranslations();

		$headerContent = $this->view->render($this->header_path);
		$headerContent = str_replace("[[invoiceHeaderTemplate]]", $this->getInvoiceHeaderContent(), $headerContent);
		$headerContent = str_replace("[[invoiceTemplateStyle]]", $this->css_path, $headerContent);
		$customHeader = ($this->custom['header'] !== false) ? "<div class='section-custom-header'>{$this->custom['header']}</div>" : '';
		$headerContent = str_replace("[[invoiceCustomHeader]]", $customHeader, $headerContent);

		$footerContent = $this->view->render($this->footer_path);
		$footerContent = str_replace("[[invoiceFooterTemplate]]", $this->getInvoiceFooterContent(), $footerContent);
		$footerContent = str_replace("[[invoiceTemplateStyle]]", $this->css_path, $footerContent);
		$footerContent = str_replace("[[invoiceTemplateFontAwesomeStyle]]", $this->font_awesome_css_path, $footerContent);
		$customFooter = (!empty($this->custom['footer']) !== false) ? "<div class='section-custom-footer'>{$this->custom['footer']}</div>" : '';
		$footerContent = str_replace("[[invoiceCustomFooter]]", $customFooter, $footerContent);

		foreach(array(&$headerContent,&$footerContent) as &$content) {
			$content = Billrun_Util::translateTemplateValue($content, $translations, $this);
		}
		file_put_contents($this->tmp_paths['header'], $headerContent);
		file_put_contents($this->tmp_paths['footer'], $footerContent);
	}

	public static function getCompanyName() {
		return Billrun_Util::getCompanyName();
	}

	public function getCompanyAddress() {
		return Billrun_Util::getCompanyAddress();
	}

	public function getCompanyWebsite() {
		return Billrun_Util::getCompanyWebsite();
	}

	public function getCompanyPhone() {
		return Billrun_Util::getCompanyPhone();
	}

	public function getCompanyEmail() {
		return Billrun_Util::getCompanyEmail();
	}

	public function getHeaderDate() {
		$date_seperator = Billrun_Factory::config()->getConfigValue(self::$type . '.date_seperator', '/');
		return date('d' . $date_seperator . 'm' . $date_seperator . 'Y');
	}
	
	public function isOnetime() {
		return $this->is_onetime;
	}

	protected function getInvoiceHeaderContent() {
		return "
			{$this->tanent_css}
			<div class='table'>
				<table>
					<tbody>
					<tr>
						<td><img src='" . $this->logo_path . "' alt='' style='width:100px;object-fit:contain;'>&nbsp;&nbsp;" . $this->getCompanyName() . "</div></td>
						<td><div class='paging'> ".Generator_Translations::stranslate('DEF_INV_PAGE'). " <span class='page'></span>  " . Generator_Translations::stranslate('DEF_INV_OF') . " <span class='topage'></span></div></td>
					</tr>
					</tbody>
				</table>
			</div>";
	}

	protected function getInvoiceFooterContent() {
		return "
			{$this->tanent_css}
			<div class='table footer'>
			  <table style='font-size:16px;'>
				<tbody><tr>
					<td>
					  <ul class='list-contacts'>
						<li><i class='fa fa-map-marker' aria-hidden='true'></i> " . $this->getCompanyAddress() . "</li>

						<li><i class='fa fa-phone' aria-hidden='true'></i> " . $this->getCompanyPhone() . "</li>

						<li><a href='" . $this->getCompanyWebsite() . "'><i class='fa fa-globe' aria-hidden='true'></i> " . $this->getCompanyWebsite() . "</a></li>

						<li><a href='mailto:" . $this->getCompanyEmail() . "'><i class='fa fa-at' aria-hidden='true'></i> " . $this->getCompanyEmail() . "</a></li>
					  </ul>
					</td>
					<td>
					  <p class='credentials'> <span class='text'>".Generator_Translations::stranslate('DEF_INV_POWERED_BY')."</span> <img class='billrun-logo' src='" . $this->billrun_footer_logo_path . "' alt=''></p>
					</td>
				  </tr>
				</tbody>
			  </table>
			</div>";
	}

	/**
	 * generate Teanat specific CSS 
	 * @param type $css
	 * @return type
	 */
	protected function buildTanentCss($css) {
		return '<style>' . str_replace('<', '', $css) . '</style>';
	}

	/**
	 * Retrive and create tenant temporary direcotory
	 * @return string the  directory path
	 */
	public static function getTempDir($stamp) {
		$tmpdirPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . str_replace(' ', '_', static::getCompanyName()) . DIRECTORY_SEPARATOR . $stamp . DIRECTORY_SEPARATOR;
		if (!file_exists($tmpdirPath)) {
			mkdir($tmpdirPath, 0775, true);
			chmod($tmpdirPath, 0775);
		}
		return $tmpdirPath;
	}

	/**
	 * retrive the  invoice logo path
	 * @param type $options
	 * @return type
	 */
	protected function getLogoPath($options = array()) {
		if (!Billrun_Config::isMultitenantEnabled()) {
			return APPLICATION_PATH . Billrun_Util::getFieldVal($options['header_tpl_logo'], "/application/views/invoices/theme/logo.png");
		}
		return $this->getTempDir($this->stamp) . DIRECTORY_SEPARATOR . 'logo.png';
	}

	/**
	 * generate graphic that is required for generating the invoice.
	 */
	protected function prepareGraphicsResources() {
		$gridFsColl = Billrun_Factory::db()->getGridFS();
		// generate the tenant logo.
		$logo = $gridFsColl->find(array('billtype' => 'logo'))->sort(array('uploadDate' => -1))->limit(1)->getNext();
		if ($logo) {
			if (!($logo instanceof Mongodloid_GridFSFile)) {
				$logo = new Mongodloid_GridFSFile($gridFsColl, $logo);
			}
			$exportPath = dirname($this->logo_path) . DIRECTORY_SEPARATOR . ($logo instanceof Mongodloid_GridFSFile ? $logo->getFilename() : $logo['filename'] );
			$fileData = $logo->getBytes();

			if (file_put_contents($exportPath, $fileData) === FALSE) {
				Billrun_Factory::log("Failed to export logo from DB to {$exportPath}");
			}
			$this->logo_path = $exportPath;
		} else {
			Billrun_Factory::log('Couldn`t find logo file in DB');
		}
	}

	protected function updateInvoicePropertyToBillrun(&$account, $pdfPath, $htmlPath = false) {
		$update = ['invoice_file' => $pdfPath ];
		if($htmlPath) {
			$update['invoice_html'] = $htmlPath;
		}

		Billrun_Factory::dispatcher()->trigger('alterGenerationBillrunUpdate',[&$update, $account, $pdfPath, $htmlPath, $this->constructionOptions, $this ]);

		if(!$this->is_fake_generation) {
			$account['invoice_file'] = $pdfPath;
			$query = [
				"_id" => $account['_id']->getMongoID(), 
				"invoice_id" => $account['invoice_id'], 
				"aid" => $account['aid'], 
				"billrun_key" => $account['billrun_key']
			];
			$update = [
				'$set' => $update
			];
			$this->billrunColl->update($query, $update);
		}
	}

	protected function excludeFirstAndLastPages($fileName, $pdfName, $firstPage, $lastPage) {
		$pdf = $this->paths['pdf'] . $pdfName;
		$lastPageHtml = $this->paths['html'] . 'last' . $fileName;
		$lastPagePdf = $this->paths['pdf'] . 'last' . $pdfName;
		$firstPageHtml = $this->paths['html'] . 'first' . $fileName;
		$firstPagePdf = $this->paths['pdf'] . 'first' . $pdfName;

		file_put_contents($firstPageHtml, $this->view->render($firstPage));
		file_put_contents($lastPageHtml, $this->view->render($lastPage));
		chmod($firstPageHtml, $this->filePermissions);
		chmod($lastPageHtml, $this->filePermissions);

		//exec($this->wkpdf_exec . " --page-size A4 --dpi 120 --print-media-type {$firstPageHtml} {$firstPagePdf}");
		//exec($this->wkpdf_exec . " --print-media-type -L 0 -R 0 -T 0 -B 0 --dpi 120 --zoom 0.75 --image-quality 70 {$lastPageHtml} {$lastPagePdf}");
		//chmod($firstPagePdf, $this->filePermissions);
		//chmod($lastPagePdf, $this->filePermissions);

		$merged = $this->paths['pdf'] . 'merged' . $pdfName;
		//exec("pdftk  $pdf $lastPagePdf cat output $merged");
		chmod($merged, $this->filePermissions);
	}

	/**
	* Function that sets the extra param's value, in the relevant key of $invoice_extra_params.
	* @param sring $key
	* @param type $value
	*/
	public function setInvoiceExtraParams($key, $value) {
		$this->invoice_extra_params[$key] = $value;
	}

	public function addExtraParamsToCurrentView($extraParams) {
		if (!empty($extraParams)) {
			foreach ($extraParams as $paramKey => $paramVal) {
				$this->view->assign('extra_' . $paramKey, $paramVal);
			}
		}
	}

        public function setBillrunExportPath($object, $paths) {
            $object->set('export_path', $paths);
	}

	public function setHeaderAndFooterPathAndContent($options) {
		foreach (['header', 'footer'] as $index => $segment) {
			$path = $segment . "_path";
			$content = $segment . "_content";
			$tpl = $segment . "_tpl";
			$this->custom[$segment] = false;			
			$this->{$path} = $this->view_path . '/' . $segment . '/' . $tpl . '.html';
			$enableCustomSegment = Billrun_Factory::config()->getConfigValue(self::$type . '.status.' . $segment, false);
			if (isset($options[$path]) && isset($options[$content])) {
				if($enableCustomSegment) {
					$this->custom[$segment] = Billrun_Factory::config()->getConfigValue(self::$type . '.' . $content, '');
					$this->{$path} = $this->view_path . Billrun_Util::getFieldVal($options[$tpl], '/' . $segment . '/' . $tpl . '.html');
				} else {
					$this->{$path} = !empty($options[$path]) ? $this->view_path . $options[$path] : $this->{$path};
				}
			} else {
				Billrun_Factory::log($segment . "_path / " . $segment . "_content wasn't set in config, checking if '" . $segment . "' field is set..", Zend_Log::DEBUG);
				if (isset($options[$segment])) {
					if ($enableCustomSegment) {
						$options[$segment] = str_replace('<p>', "", $options[$segment]);
						$this->custom[$segment] = $options[$segment];
					} elseif(preg_match('/^\/([A-z0-9-_+]+\/)*([A-z0-9]+\.((html)|(phtml)))$/', $options[$segment])) {
						$this->{$path} = $this->view_path . $options[$segment];
					} else {
						Billrun_Factory::log($segment . " isn't custom, but it's path isn't valid. Default path was taken..", Zend_Log::ERR);
					}
				} else {
					Billrun_Factory::log($segment . " field wasn't set in config, default path was taken..", Zend_Log::ERR);
				}
			}
		}
		$this->exporterFlags =   Billrun_Util::getFieldVal($options['exporter_flags'],  Billrun_Factory::config()->getConfigValue(static::$type.'.exporter_flags','-R 0.1 -L 0 --print-media-type --enable-local-file-access'));
	}

    public function signPdf(string $pdf) {
		try {
			$signerType = Billrun_Factory::config()->getConfigValue('signer.use', 'none');

			if (empty($signerType)) {
				throw new Exception('Signer type not set');
			}

			if (empty($signerType) || $signerType === 'none') {
				return;
			}

			$sigherClass = 'Billrun_Signer_' . ucfirst($signerType) . 'Signer';

			if (!class_exists($sigherClass)) {
				throw new Exception('Signer class not found');
			}

			/** @var Billrun_Signer_SignerAbstract $signer */
			$signer = new $sigherClass($pdf);
			$signer->sign();
		} catch (Exception $e) {
			Billrun_Factory::log("Failed to sign pdf: " . $e->getMessage(), Zend_Log::ERR);
		}
        }

	public function regenerateInvoice() {
		Billrun_Factory::log()->log("Loading data to Generate...", Zend_Log::DEBUG);
		try{
			$this->load();
			Billrun_Factory::log()->log("Starting to Generate. This action can take a while...", Zend_Log::DEBUG);
			$this->generate();
		} catch(Exception $ex){
			Billrun_Factory::log()->log($ex->getMessage(), Zend_Log::ERR);
			return false;
		}
		Billrun_Factory::log()->log("Finished generating", Zend_Log::DEBUG);
		if ($this->shouldFileBeMoved()) {
			Billrun_Factory::log()->log("Exporting the file", Zend_Log::DEBUG);
			$this->move();
			Billrun_Factory::log()->log("Finished exporting", Zend_Log::DEBUG);
		}
		return true;
	}
			

	/**
	 * Get the generator export paths (html, pdf, tmp)
	 * 
	 * @return array
	 */
	public function getPaths() {
		return $this->paths;
	}

	/**
	 * Set a single generator export path
	 * 
	 * @param string $type path type (html, pdf, tmp)
	 * @param string $path the path to set
	 */
	public function setPath($type, $path) {
		$this->paths[$type] = $path;
	}

}
