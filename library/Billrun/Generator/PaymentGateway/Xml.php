<?php

/**
 * @package         Billing
 * @copyright       Copyright (C) 2012-2019 BillRun Technologies Ltd. All rights reserved.
 * @license         GNU Affero General Public License Version 3; see LICENSE.txt
 */

/**
 * Generator XML for payment gateways files
 */
class Billrun_Generator_PaymentGateway_Xml {

    protected $input_array = [];
    protected $workingArray = [];
    protected $pathes = [];
    protected $parents = [];
    protected $pathDelimiter = '.';
    protected $file_name;
    protected $file_path;
    protected $local_dir;
    protected $SegmentsPathesAndValues;
    protected $pathesBySegment;
    protected $commonPath;
    protected $commonPathAsArray;
    protected $name_space = "";
    protected $root_NS = "";
    protected $attributes;
    protected $repeatedTags;
    protected $encoding = 'utf-8';
    protected $transactionsCounter = 0;
    protected $xsd_file_name;
    protected $gateway_name;
    protected $cpf_type;
    protected $file_type;
    protected $xsd_validation_errors = array();
    /**
     * true when the generated file was validated against the XSD and found invalid
     * @var bool
     */
    protected $xsd_validation_failed = false;


    public function __construct($options) {
        $this->validateOptions($options['configByType']);
        $this->name_space = isset($options['configByType']['generator']['name_space']) ? $options['configByType']['generator']['name_space'] : $this->name_space;
        $this->root_NS = isset($options['configByType']['generator']['root_attribute']) ? $options['configByType']['generator']['root_attribute'] : $this->root_NS;
        $this->encoding = isset($options['configByType']['generator']['encoding']) ? $options['configByType']['generator']['encoding'] : $this->encoding;
        $this->xsd_file_name = isset($options['configByType']['generator']['xsd_file']) ? $options['configByType']['generator']['xsd_file'] : null;
        $this->gateway_name = isset($options['gateway_name']) ? $options['gateway_name'] : null;
        $this->cpf_type = isset($options['cpf_type']) ? $options['cpf_type'] : null;
        $this->file_type = isset($options['file_type']) ? $options['file_type'] : null;
        if (isset($options['local_dir'])) {
            $this->local_dir = $options['local_dir'];
        }
    }

    /**
	 * validate the config.
	 *
	 * @param  array   $options   Relevant params from the config
	 * @return true - in case all the expected config params exist, and if the config is built as expected, error message - otherwise.
	 */ 
    protected static function validateOptions($config){
        $structures = ['header_structure', 'data_structure', 'trailer_structure'];
        $structuresArray = array();
        for($i = 0; $i < count($structures); $i++){
            $structuresArray[$structures[$i]] = $config['generator'][$structures[$i]];
        }
        foreach ($structuresArray as $segment => $indexes) {
            for ($a = 0; $a < count($indexes); $a++) {
                if (isset($structuresArray[$segment][$a])) {
                    $curentPathes = array_keys($structuresArray[$segment][$a]);
                    for ($i = 0; $i < count($curentPathes); $i++) {
                        if ((in_array('attributes', $curentPathes)) && (isset($structuresArray[$segment][$a]['attributes']))) {
                            for ($b = 0; $b < count($structuresArray[$segment][$a]['attributes']); $b++) {
                                if(empty($structuresArray[$segment][$a]['attributes'][$b]['key']) || empty($structuresArray[$segment][$a]['attributes'][$b]['value'])){
                                    throw new Exception("One of the attributes's key/value is missing. No generate was made.", Zend_Log::ALERT);
                                }
                            }
                        }
                        $pathes[] = $structuresArray[$segment][$a]['path'];
                        $pathesBySegment[$segment][] = $structuresArray[$segment][$a]['path'];
                    }
                }
            }
        }
        sort($pathes);
        if (count($pathes) > 1) {
            $commonPrefix = array_shift($pathes);  // take the first item as initial prefix
            $length = strlen($commonPrefix);
            foreach ($pathes as $item) {
                // check if there is a match; if not, decrease the prefix by one character at a time
                while ($length && substr($item, 0, $length) !== $commonPrefix) {
                    $length--;
                    $commonPrefix = substr($commonPrefix, 0, -1);
                }
                if (!$length) {
                    break;
                }
            }
            $LastPointPosition = strrpos($commonPrefix, '.', 0);
            $commonPrefix = substr($commonPrefix, 0, $LastPointPosition);
            $commonPrefix = rtrim($commonPrefix, '.');
            if((count($structuresArray['data_structure']) == 0) || (count($structuresArray['header_structure']) == 0)){
                $lastDelimiterPos = strrpos($commonPrefix, '.', 0);
                $commonPrefix = substr($commonPrefix, 0, $lastDelimiterPos);
                $commonPrefix = rtrim($commonPrefix, '.');
            }
            $commonPath = $commonPrefix;
        }
        foreach ($pathesBySegment as $segment => $paths) {
            if (count($pathesBySegment[$segment]) > 1) {
                sort($pathesBySegment[$segment]);
                $commonPrefix = array_shift($pathesBySegment[$segment]);  // take the first item as initial prefix
                $length = strlen($commonPrefix);
                foreach ($pathesBySegment[$segment] as $item) {
                    // check if there is a match; if not, decrease the prefix by one character at a time
                    while ($length && substr($item, 0, $length) !== $commonPrefix) {
                        $length--;
                        $commonPrefix = substr($commonPrefix, 0, -1);
                    }
                    if (!$length) {
                        break;
                    }
                }
                $LastPointPosition = strrpos($commonPrefix, '.', 0);
                $commonPrefix = substr($commonPrefix, 0, $LastPointPosition);
                $commonPrefix = rtrim($commonPrefix, '.');
                $repeatedPrefix = trim(str_replace($commonPath, "", $commonPrefix), '.');
                $returnedValue[$segment] = ['repeatedTag' => $repeatedPrefix];
            } else {
                if (count($pathesBySegment[$segment]) == 1) {
                    $pathWithNoParents = str_replace($commonPath, "", $pathesBySegment[$segment][0]);
                    $pathWithNoParents = trim($pathWithNoParents, '.');
                    $firstPointPos = strpos($pathWithNoParents, '.');
                    $repeatedPrefix = substr_replace($pathWithNoParents, "", $firstPointPos);
                    if($repeatedPrefix !== $commonPath){
                        $returnedValue[$segment] = ['repeatedTag' => $repeatedPrefix];
                    }
                } else {
                    if ($segment === "data_structure") {
                        throw new Exception("No paths in data segment. No generate was made.", Zend_Log::ALERT);
                    }
                }
            }
        }
        if($commonPath == ""){
            throw new Exception("Billrun_Generator_PaymentGateway_Xml: No common path was found. No generate was made.", Zend_Log::ALERT);
        }
        foreach($structuresArray as $segment => $data){
            // Only data_structure requires a single repeated tag wrapper (it repeats per row).
            // header_structure / trailer_structure are emitted once per file; they may contain
            // multiple sibling sub-trees under the cross-segment commonPath
            // (e.g. ISO20022 pain.007: <GrpHdr> AND <OrgnlGrpInf> as siblings under <CstmrPmtRvsl>).
            if ($segment !== 'data_structure') {
                continue;
            }
            if((count($structuresArray[$segment]) !== 0) && ((!isset($returnedValue[$segment]) || (count($returnedValue[$segment]) == 0) || empty($returnedValue[$segment]['repeatedTag'])))){
                throw new Exception($segment . " segment has paths, without repeated tag. No generate was made.", Zend_Log::ALERT);
            }
        }
        return true;    
    }

    
    public function generate() {
        $this->preXmlBuilding();
        $result = $this->repeatedTags;
        foreach ($result as $segment => $repeatedTag) {
            $tags[$segment]['repeatedTag'] = $repeatedTag['repeatedTag'];
        }

        $doc = new DOMDocument('1.0');
        $doc->formatOutput = true;
        $xml_file_name = $this->file_name;

        $this->commonPathAsArray = explode($this->pathDelimiter, $this->commonPath);
        $firstTag = array_shift($this->commonPathAsArray);
        $rootNode = $doc->createElement($this->name_space . ':' . $this->commonPathAsArray[count($this->commonPathAsArray) - 1]);
        $document = $doc->appendChild($rootNode);
        $flag = 0;
        foreach ($this->workingArray as $segment => $indexes) {
            foreach($indexes as $nodeIndex => $values){
                for ($a = 0; $a < count($values); $a++) {
                    if ($a == 0) {
                            $pathAsArray = $this->pathAsArray($segment, $tags[$segment]['repeatedTag'], $nodeIndex, $a);
                            $val = $this->workingArray[$segment][$nodeIndex][$a]['value'];
                        $pathAndValueAsArr = array();
                        Billrun_Util::setIn($pathAndValueAsArr, $pathAsArray, $val);

                        $nodeArray = $pathAndValueAsArr;
                        continue 1;
                    }

                        $pathAsArray = $this->pathAsArray($segment, $tags[$segment]['repeatedTag'], $nodeIndex, $a);
                        $val = $this->workingArray[$segment][$nodeIndex][$a]['value'];
                    $pathAndValueAsArr = array();
                    Billrun_Util::setIn($pathAndValueAsArr, $pathAsArray, $val);
                    $this->set_in_without_override($nodeArray, $pathAndValueAsArr);

                }
                $this->newNode($nodeArray, $document, $doc);
                if($segment === "data"){
                    $this->transactionsCounter++;
                }
            }
        }
        $root = $doc->createElement($this->name_space . ':' . $firstTag);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:' . $this->name_space, $this->root_NS);
        $root->appendChild($document);
        $doc->loadXML($root->ownerDocument->saveXML($root));
        $xpath = new DOMXpath($doc);
        
        if(isset($this->attributes)){
            foreach($this->attributes as $path => $attribute){
                $query = '/' . $this->name_space . ':' . str_replace('.', '/' . $this->name_space . ':', $path);
            
                $elements = $xpath->query($query);
                    foreach($elements as $element){
                        $element->setAttribute($attribute['key'], $attribute['value']);
                    }
            }
        }
        $doc->encoding = $this->encoding;
        $doc->save($this->file_path);
        $this->validateAgainstXsd($doc);
    }

    /**
     * Validate the generated XML against the configured XSD, if any.
     *
     * The XSD file name comes from generator.xsd_file in config and is resolved under
     * conf/PaymentGateways/{gateway_name}/{cpf_type}/{file_type}/xsd/.
     * Any validation errors are accumulated in $this->xsd_validation_errors and exposed via
     * getXSDValidationErrors() so the calling generator can write them to the log file.
     */
    protected function validateAgainstXsd(DOMDocument $doc) {
        if (empty($this->xsd_file_name) || empty($this->gateway_name) || empty($this->cpf_type) || empty($this->file_type)) {
            return;
        }
        $xsdDir = APPLICATION_PATH
            . DIRECTORY_SEPARATOR . 'conf'
            . DIRECTORY_SEPARATOR . 'PaymentGateways'
            . DIRECTORY_SEPARATOR . $this->gateway_name
            . DIRECTORY_SEPARATOR . $this->cpf_type
            . DIRECTORY_SEPARATOR . $this->file_type
            . DIRECTORY_SEPARATOR . 'xsd';
        $xsdPath = $xsdDir . DIRECTORY_SEPARATOR . $this->xsd_file_name;
        if (!is_file($xsdPath)) {
            $this->xsd_validation_failed = true;
            $this->xsd_validation_errors[] = 'XSD file not found at ' . $xsdPath . ' - cannot validate file ' . $this->file_name;
            return;
        }
        libxml_use_internal_errors(true);
        if (!$doc->schemaValidate($xsdPath)) {
            $this->xsd_validation_failed = true;
            foreach (libxml_get_errors() as $error) {
                $this->xsd_validation_errors[] = 'XSD validation of file ' . $this->file_name . ': line ' . $error->line . ' - ' . trim($error->message);
            }
            libxml_clear_errors();
            return;
        }
        Billrun_Factory::log('XSD validation of file ' . $this->file_name . ' against ' . $this->xsd_file_name . ' passed', Zend_Log::INFO);
    }

    public function getXSDValidationErrors() {
        return $this->xsd_validation_errors;
    }

    /**
     * Whether the generated file failed the XSD validation (a missing XSD file
     * counts as a failure - the file cannot be validated, so it is not sent).
     *
     * @return bool
     */
    public function isXSDValidationFailed() {
        return $this->xsd_validation_failed;
    }

    /**
     * The function gets an xml node's path (a.b.c...), and return it as array, whose values are the tags. 
     * Also, slice the file's common path, and the segment's repeated tag.
     * @param string $segment - headers/data/trailer.
     * @param string $repeatedTag - the tag that repeats itself in the given segment. 
     * @param int $nodeIndex - the index of the segment's row.
     * @param int $currentDataFieldIndex - current field index.
     * @return the relative path (from the repeated tag) of this field in the file.
     */
    protected function pathAsArray($segment, $repeatedTag, $nodeIndex, $currentDataFieldIndex) {
        $path = $this->workingArray[$segment][$nodeIndex][$currentDataFieldIndex]['path'];
        $path = str_replace($this->commonPath, "", $path);
        $path = ltrim($path, $this->pathDelimiter);
        $pathAsArray = explode($this->pathDelimiter, $path);
        if (!empty($repeatedTag)) {
            for ($i = 0; $i < count($pathAsArray); $i++) {
                if ($pathAsArray[$i] == $repeatedTag) {
                    $pathAsArray = array_slice($pathAsArray, $i, NULL, TRUE);
                    break;
                }
            }
        }
        return $pathAsArray;
    }

    protected function createXmlRoot($doc, &$rootNode) {
        if (count($this->commonPathAsArray) == 1) {
            $currentTag = array_shift($this->commonPathAsArray);
            $element = $doc->createElement($this->name_space . ':' . $currentTag);
            $rootNode->appendChild($element);
        } else {
            if (count($this->commonPathAsArray) == 0) {
                return;
            }
        }
        $this->createXmlRoot($doc, $element);
    }

    protected function set_in_without_override(&$base_array, $addition_array) {
        //adding the "addition_array", aithout overriding nothing in "base_array".
        if (!is_array($addition_array)) {
            return;
        }
        if (!is_array($base_array)) {
            $base_array = $addition_array;
        }
        foreach ($addition_array as $key => $value) {
            if (array_key_exists($key, $base_array) && is_array($value)) {
                $this->set_in_without_override($base_array[$key], $addition_array[$key]);
            } else {
                $base_array[$key] = $value;
            }
        }
    }

    /**
     * The function creates new xml node, according to the array that is given.
     * @param array $arr - xml node as array.
     * @param DomElement $node - xml node, to add the $arr to - as xml node.
     * @param DomDocument $doc - to use Dom's functions.
     * 
     */
    protected function newNode($arr, $node, $doc) {
        if (is_null($node)){
            $node = $this->appendChild($this->name_space . ':' . $doc->createElement("items"));
        }

        foreach ($arr as $element => $value) {
            $element = is_numeric($element) ? "node" : $element;
            $newElement = $doc->createElement($this->name_space . ':' . $element, (is_array($value) ? null : htmlspecialchars($value, ENT_XML1)));
            $node->appendChild($newElement);

            if (is_array($value)) {
                $this->newNode($value, $newElement,$doc);
            }
        }
    }

    /**
     * Preparation function:
     * Function that pulls out all the information from the input data, like attributes,
     * parents tags, repeated tags.
     */
    protected function preXmlBuilding() {
        foreach ($this->input_array as $segment => $indexes) {
            for ($a = 0; $a < count($indexes); $a++) {
                if (isset($this->input_array[$segment][$a])) {
                    $curentPathes = array_keys($this->input_array[$segment][$a]);
                    for ($i = 0; $i < count($curentPathes); $i++) {
                        if ((array_key_exists('attributes', $this->input_array[$segment][$a][$curentPathes[$i]])) && (isset($this->input_array[$segment][$a][$curentPathes[$i]]['attributes']))) {
                            for ($b = 0; $b < count($this->input_array[$segment][$a][$curentPathes[$i]]['attributes']); $b++) {
                                $attributes[] = $this->input_array[$segment][$a][$curentPathes[$i]]['attributes'][$b];
                                $this->attributes[$curentPathes[$i]] = array('key' => $this->input_array[$segment][$a][$curentPathes[$i]]['attributes'][$b]['key'], 'value' => $this->input_array[$segment][$a][$curentPathes[$i]]['attributes'][$b]['value']);
                            }
                        } else {
                            $attributes = array();
                        }
                        $this->workingArray[$segment][$a][] = array('path' => $curentPathes[$i], 'value' => $this->input_array[$segment][$a][$curentPathes[$i]]['value'], 'attributes' => $attributes);
                        unset($attributes);
                        $this->pathes[] = $curentPathes[$i];
                        $this->pathesBySegment[$segment][] = $curentPathes[$i];
                    }
                }
            }
        }
        sort($this->pathes);
        if (count($this->pathes) > 1) {
            $commonPrefix = array_shift($this->pathes);  // take the first item as initial prefix
            $length = strlen($commonPrefix);
            foreach ($this->pathes as $item) {
                // check if there is a match; if not, decrease the prefix by one character at a time
                while ($length && substr($item, 0, $length) !== $commonPrefix) {
                    $length--;
                    $commonPrefix = substr($commonPrefix, 0, -1);
                }
                if (!$length) {
                    break;
                }
            }
            $LastPointPosition = strrpos($commonPrefix, $this->pathDelimiter, 0);
            $commonPrefix = substr($commonPrefix, 0, $LastPointPosition);
            $commonPrefix = rtrim($commonPrefix, $this->pathDelimiter);
            if((count($this->input_array['data']) == 0) || (count($this->input_array['headers']) == 0)){
                $lastDelimiterPos = strrpos($commonPrefix, $this->pathDelimiter, 0);
                $commonPrefix = substr($commonPrefix, 0, $lastDelimiterPos);
                $commonPrefix = rtrim($commonPrefix, $this->pathDelimiter);
            }
            $this->parents = explode($this->pathDelimiter, $commonPrefix);
            $this->commonPath = $commonPrefix;
        }
        foreach ($this->pathesBySegment as $segment => $paths) {
            if (count($this->pathesBySegment[$segment]) > 1) {
                sort($this->pathesBySegment[$segment]);
                $commonPrefix = array_shift($this->pathesBySegment[$segment]);  // take the first item as initial prefix
                $length = strlen($commonPrefix);
                foreach ($this->pathesBySegment[$segment] as $item) {
                    // check if there is a match; if not, decrease the prefix by one character at a time
                    while ($length && substr($item, 0, $length) !== $commonPrefix) {
                        $length--;
                        $commonPrefix = substr($commonPrefix, 0, -1);
                    }
                    if (!$length) {
                        break;
                    }
                }
                $LastPointPosition = strrpos($commonPrefix, $this->pathDelimiter, 0);
                $commonPrefix = substr($commonPrefix, 0, $LastPointPosition);
                $commonPrefix = rtrim($commonPrefix, $this->pathDelimiter);
                $repeatedPrefix = trim(str_replace($this->commonPath, "", $commonPrefix), $this->pathDelimiter);
                $returnedValue[$segment] = ['repeatedTag' => $repeatedPrefix];
            } else {
                if (count($this->pathesBySegment[$segment]) == 1) {
                    $pathWithNoParents = str_replace($this->commonPath, "", $this->pathesBySegment[$segment][0]);
                    $pathWithNoParents = trim($pathWithNoParents, '.');
                    $firstPointPos = strpos($pathWithNoParents, '.');
                    $repeatedPrefix = substr_replace($pathWithNoParents, "", $firstPointPos);
                    if($repeatedPrefix !== $this->commonPath){
                        $returnedValue[$segment] = ['repeatedTag' => $repeatedPrefix];
                    }
                } else {
                        $message = 'Billrun_Generator_PaymentGateway_Xml: No paths in ' . $segment . ' segment.';
                        Billrun_Factory::log($message, Zend_Log::WARN);
                        $this->logFile->updateLogFileField('warnings', $message);
                }
            }
        }
        $this->repeatedTags = $returnedValue;
    }

    
    public function setFileName($fileName){
        $this->file_name = $fileName;
    }
    
    public function setFilePath($dir){
        $this->file_path = $dir . '/' . $this->file_name;
    }
    
    public function setDataRows($data) {
        $this->input_array['data'] = $data;
    }
    
    public function setHeaderRows($header) {
        $this->input_array['headers'] = $header;
    }
    
    public function setTrailerRows($trailer) {
        $this->input_array['trailers'] = $trailer;
    }
    
    public function getTransactionsCounter (){
        return $this->transactionsCounter;
    }
}
