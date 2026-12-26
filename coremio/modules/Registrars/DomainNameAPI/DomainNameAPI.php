<?php

use DomainNameApi\DomainNameAPI_PHPLibrary;

/**
 * DomainNameAPI Registrar Module
 * @package    coremio/modules/Registrars/DomainNameAPI


 * @version    4.0.12
 * @since      File available since Release 7.0.0
 * @license    MIT License https://opensource.org/licenses/MIT
 * @link       https://visecp.com/
 * @author     https://visecp.com/
 * @maintainer Bünyamin AKÇAY<bunyamin@bunyam.in>
 */

class DomainNameAPI {


    public $version = "4.0.12";


    /** @var bool|DomainNameAPI_PHPLibrary  */
    public  $api     = false;
    public  $config  = [];
    public  $lang    = [];
    public  $error   = NULL;
    public  $whidden = [];
    private $order   = [];
    private $username, $password, $tmode;
    private $domainCacheTTL= 1024;
    public  $periodicSync = false;
    private $syncCount=5;
    public $syncCountList=[5,10,15,20];
    private $syncDelay=86400; // 24 hours
    public $syncDelayList= [
        43200, // 12 hours
        86400, // 24 hours
        172800, // 48 hours
        259200, // 72 hours
    ];

    /**
     * Zone record types the gateway can store.
     *
     * Kept as a literal here rather than read from DNARest::ZONE_RECORD_TYPES:
     * arrangeModuleConfig() runs before api.php is included, so the library
     * class does not exist yet at that point. The two lists must stay in sync.
     */
    const DNS_RECORD_TYPES = [
        'A', 'AAAA', 'ALIAS', 'CAA', 'CNAME', 'DS', 'MX', 'NAPTR', 'PTR', 'SRV', 'TLSA', 'TXT',
    ];

    const DEFAULT_CACHE_TTL = 3600;
    const CACHE_KEY_PREFIX    = 'DNA-';
    const CACHE_TABLE = 'mod_dna_cache_elements';
    const QUERY_CACHE_TTL = 300;
    const LOGGING_CONFIG_NAME = 'Registrars';
    
    // Cache Keys
    const CACHE_KEY_DOMAIN_PREFIX = 'dom_';
    const CACHE_KEY_CONTACT_PREFIX = 'cnt_';
    const CACHE_KEY_SYNC_PREFIX = 'sync_';
    const CACHE_KEY_TLD_LIST = 'tld_list';
    const CACHE_KEY_DOMAIN_QUERY = 'domain_query_';
    const CACHE_KEY_DNA_USER = 'dna_user';
    const CACHE_KEY_DOMAINSDT_PREFIX = 'domainsdt_';
    const CACHE_KEY_USER_INFO_PREFIX = 'user_info_short_';

    const PENDING_STATUSES = [
        'waitingfordocument',
        'waitingforregistration',
        'confirmationemailsend',
        'preregistration',
        'pendinghold',
        'modificationpending',
    ];

    function __construct($external = []) {


        $this->arrangeModuleConfig();

        if (is_array($external) && sizeof($external) > 0)
            $this->config = array_merge($this->config, $external);
        if (!isset($this->config["settings"]["username"]) || !isset($this->config["settings"]["password"])) {
            $this->error = $this->lang["error1"];
            return false;
        }


        if (!class_exists("\DomainNameApi\DomainNameAPI_PHPLibrary")) {
            include __DIR__ . DS . "api.php";
        }

        if (isset($this->config["settings"]["whidden-amount"])) {
            $whidden_amount            = $this->config["settings"]["whidden-amount"];
            $whidden_currency          = $this->config["settings"]["whidden-currency"];
            $this->whidden["amount"]   = $whidden_amount;
            $this->whidden["currency"] = $whidden_currency;
        }

        $username = $this->config["settings"]["username"];
        $password = $this->config["settings"]["password"];
        $password = Crypt::decode($password, Config::get("crypt/system"));
        $tmode    = (bool)$this->config["settings"]["test-mode"];
        
        if (isset($this->config["settings"]["dom-cache-ttl"])) {
            $this->domainCacheTTL      = $this->config["settings"]["dom-cache-ttl"];
        }

        $this->username = $username;
        $this->password = $password;
        $this->tmode    = $tmode;


        if(isset($this->config["settings"]["periodic-sync"])){
            $this->periodicSync = $this->config["settings"]["periodic-sync"];
        }

        if(isset($this->config["settings"]["sync-count"])){
            $this->syncCount = (int)$this->config["settings"]["sync-count"];
        }
        if(isset($this->config["settings"]["sync-delay"])){
            $this->syncDelay = (int)$this->config["settings"]["sync-delay"];
        }

    }

    private function arrangeModuleConfig() {
        $config_file = __DIR__ . DS . "config.php";
        $sample_file = __DIR__ . DS . "config.sample.php";

        // Eğer config.php yoksa config.sample.php'den oluştur
        if (!file_exists($config_file) && file_exists($sample_file)) {
            copy($sample_file, $config_file);
        }

        // Mevcut config'i al
        $this->config = Modules::Config(self::LOGGING_CONFIG_NAME, __CLASS__);

        $needsWrite = false;

        // Version değişmişse güncelle ve kaydet
        if(!isset($this->config["meta"]["version"]) || $this->config["meta"]["version"] !== $this->version) {
            $this->config["meta"]["version"] = $this->version;
            $needsWrite = true;
        }

        // Installs predating DNS support have no 'dns-record-types' in their
        // config.php, and WISECP never merges config.sample.php over it. The DNS
        // template does a bare foreach on this key, so a missing list is a fatal
        // on the customer's DNS tab — and the controllers reject every record
        // operation whose type is not in it. Topping it up here means the fix
        // lands the moment the module is instantiated, without waiting for an
        // admin to open the settings page.
        if (empty($this->config["settings"]["dns-record-types"])) {
            $this->config["settings"]["dns-record-types"] = self::DNS_RECORD_TYPES;
            $needsWrite = true;
        }

        if ($needsWrite) {
            $array_export = Utility::array_export($this->config, ['pwith' => true]);
            FileManager::file_write($config_file, $array_export);
        }

         $this->lang   = Modules::Lang(self::LOGGING_CONFIG_NAME, __CLASS__);
    }

    /**
     * Set credentials
     * @return bool
     */
    private function set_credentials()
    {
        if ($this->api instanceof DomainNameAPI_PHPLibrary) {
            return $this->api;
        }
        $this->api = new DomainNameAPI_PHPLibrary($this->username, $this->password,$this->tmode);
        if (method_exists($this->api, 'setClientInfo')) { $this->api->setClientInfo('wisecp', $this->version); }
        return $this->api;
    }


    public function set_order($order = []) {
        $this->order = $order;
        return $this;
    }

    /**
     * Set config
     * @return string
     */
    private function setConfig($username, $password, $tmode) {
        $this->config["settings"]["username"]  = $username;
        $this->config["settings"]["password"]  = $password;
        $this->config["settings"]["test-mode"] = $tmode;

        $this->api = new DomainNameAPI_PHPLibrary($username, $password,$tmode);
        if (method_exists($this->api, 'setClientInfo')) { $this->api->setClientInfo('wisecp', $this->version); }
    }

    /**
     * Test connection
     * @param $config
     * @return bool
     */
    public function testConnection($config = []) {
        $username = $config["settings"]["username"];
        $password = $config["settings"]["password"];

        if (!$username || !$password) {
            $this->error = $this->lang["error8"];
            return false;
        }

        $password = Crypt::decode($password, Config::get("crypt/system"));
        $tmode    = false;
        $this->setConfig($username, $password, $tmode);

            $check   = $this->api->GetResellerDetails();


            if($check["result"] != "OK"){
                $this->error = $check["error"]["Details"];
            return false;
            }

        return true;
    }

    /**
     * Get TLDs
     * @return array
     */
    public function questioning($sld = NULL, $tlds = []) {
        $this->set_credentials();
        if ($sld == '' || empty($tlds)) {
            $this->error = $this->lang["error2"];
            return false;
        }

        if (!is_array($tlds)) {
            $tlds = [$tlds];
        }

        // IDN domains must be queried in punycode form (see WISECP reference implementation)
        if (function_exists('idn_to_ascii')) {
            $sld = idn_to_ascii($sld, 0, INTL_IDNA_VARIANT_UTS46) ?: $sld;
        }

        $cacheKey = self::CACHE_KEY_DOMAIN_QUERY . md5(json_encode([$sld, $tlds]));

        $response = $this->rememberCache($cacheKey, function () use ($sld, $tlds) {
            return $this->api->CheckAvailability([$sld], $tlds, 1, "create");
        }, self::QUERY_CACHE_TTL);

        // WISECP contract: status must be one of available|unavailable|unknown
        $result = [];
        $lookup = [];

        foreach ($tlds as $tld) {
            $result[$tld] = [
                'status'  => 'unknown',
                'premium' => false,
            ];
            $lookup[strtolower(ltrim($tld, '.'))] = $tld;
        }

        // API errors come back as ['result' => 'ERROR', 'error' => [...]] instead of a
        // domain list; report them as unknown and drop them from the cache so a
        // transient failure is not served for QUERY_CACHE_TTL.
        if (!is_array($response) || isset($response['result']) || isset($response['error'])) {
            $this->invalidateCache($cacheKey);

            $error = is_array($response) ? (isset($response['error']) ? $response['error'] : null) : null;
            if (is_array($error)) {
                $this->error = trim((isset($error['Message']) ? $error['Message'] : '') . ' : ' . (isset($error['Details']) ? $error['Details'] : ''), ' :');
            } elseif (is_string($error)) {
                $this->error = $error;
            }
            if (!$this->error) {
                $this->error = 'Unknown error';
            }

            return $result;
        }

        foreach ($response as $domain) {
            if (!is_array($domain) || !isset($domain['TLD'])) {
                continue;
            }

            $tld = isset($lookup[strtolower(ltrim($domain['TLD'], '.'))]) ? $lookup[strtolower(ltrim($domain['TLD'], '.'))] : null;

            if ($tld === null) {
                continue;
            }

            $result[$tld]['status'] = $domain["Status"] == "available" ? "available" : "unavailable";

            if (filter_var(isset($domain["IsFee"]) ? $domain["IsFee"] : false, FILTER_VALIDATE_BOOLEAN)) {
                $result[$tld]['premium']       = true;
                $result[$tld]['premium_price'] = [
                    'amount'   => number_format((float)(isset($domain["Price"]) ? $domain["Price"] : 0), 2, '.', ''),
                    'currency' => $domain["Currency"] ?: 'USD',
                ];
            }
        }

        return $result;

    }


    /**
     * Register domain
     * @param $domain
     * @param $sld
     * @param $tld
     * @param $year
     * @param $dns
     * @param $whois
     * @param $wprivacy
     * @param $tcode
     * @return array|array[]|false|string[]
     */
    public function register($domain = '', $sld = '', $tld = '', $year = 1, $dns = [], $whois = [], $wprivacy = false, $tcode = NULL) {
        $this->set_credentials();
        $detail = $this->api->GetDetails($domain);
        if ($detail["result"] == "OK") {

            if ($detail["data"]["Status"] != "Active"){
                return [
                    'status' => "FAIL",
                    //'message' => $this->lang["error6"],
                ];
            }else{
                return ['config' => ["ID" => $detail["data"]["ID"]]];
            }

        }

        $whois = $this->contactProcess($whois);

        $dns = array_values($dns);

        $additional = [];

        if (substr($domain, -3) == ".tr") {
            $additional['TRABISDOMAINCATEGORY'] = $whois['Registrant']['Company'] ? 0 : 1;
            $additional['TRABISCOUNTRYID']      = $whois['Registrant']['Country'] == "TR" ? 215 : 888;
            $additional['TRABISCOUNTRYNAME']    = $whois['Registrant']['Country'];
            $additional['TRABISCITYNAME']       = $whois['Registrant']['City'];
            $additional['TRABISCITIYID']        = 888;

            $user = User::getInfo($this->order["owner_id"], [
                'identity',
                'company_tax_number',
                'company_tax_office'
            ]);

            $identity     = "11111111111";
            $name_surname = $whois["Registrant"]['FirstName'] . ' ' . $whois["Registrant"]['LastName'];
            $tax_number   = '1111111111';
            $tax_office   = 'Bilinmiyor';


            if ($user) {
                if ($user['identity'])
                    $identity = $user['identity'];
                if ($user["company_tax_office"])
                    $tax_office = $user["company_tax_office"];
                if ($user["company_tax_number"])
                    $tax_number = $user["company_tax_number"];
            }

            if ($whois['Registrant']['Company']) {
                $additional['TRABISORGANIZATION'] = $whois["Registrant"]["Company"];
                $additional['TRABISTAXOFFICE']    = $tax_office;
                $additional['TRABISTAXNUMBER']    = $tax_number;
            } else {
                $additional['TRABISCITIZIENID']  = $identity;
                $additional['TRABISNAMESURNAME'] = $name_surname;
            }

        }


        Modules::save_log(self::LOGGING_CONFIG_NAME, __CLASS__, "PreRegister", [
            'domain'   => $domain,
            'year'     => $year,
            'start_at' => date('Y-m-d H:i:s'),
        ], []);

        $response = $this->api->RegisterWithContactInfo($domain, $year, $whois, $dns, false, $wprivacy, $additional, $this->trusteeRequired($domain));

        Modules::save_log(self::LOGGING_CONFIG_NAME, __CLASS__, "Register", [
            'domain'    => $domain,
            'year'      => $year,
            'whois'     => $whois,
            'finish_at' => date('Y-m-d H:i:s'),
        ], $response);


        if ($response["result"] != "OK") {
            $this->error = $response["error"]["Message"] . " : " . $response["error"]["Details"];

            if (stristr($this->error, 'ERR_INVALID_ORGANIZATION'))
                $this->error = $this->lang["error11"];
            return false;
        }

        $status  = "SUCCESS";
        $message = NULL;

        // BUG-10456: API "Success" dönse bile alan adı doküman/onay beklerken
        // aktif değildir. Karşılaştırma küçük harfle yazıldığı ("waitingfordocument")
        // ama API "WaitingForDocument" gönderdiği için bu kontrol hiç tetiklenmiyor,
        // müşteriye "tescil edildi" bildirimi gidiyordu.
        if ($this->isPendingStatus(isset($response["data"]["Status"]) ? $response["data"]["Status"] : '')) {
            $status  = "FAIL";
            $message = $this->lang["error12"];
        }


        return [
            'status'  => $status,
            'message' => $message,
            'config'  => [
                'ID' => $response["data"]["ID"],
            ],
        ];

    }

    /**
     * Renew domain
     * @param $params
     * @param $domain
     * @param $sld
     * @param $tld
     * @param $year
     * @param $oduedate
     * @param $nduedate
     * @return bool
     */
    public function renewal($params = [], $domain = '', $sld = '', $tld = '', $year = 1, $oduedate = '', $nduedate = '') {
        // BUG-11017: the core can hand over $domain as false; an empty name makes the gateway
        // answer "The DomainName field is required", so fall back to the other sources first.
        $domain = is_string($domain) ? trim($domain) : '';
        if ($domain === '' && is_array($params) && is_string(isset($params['domain']) ? $params['domain'] : null)) {
            $domain = trim($params['domain']);
        }
        if ($domain === '' && is_string($sld) && is_string($tld) && $sld !== '' && $tld !== '') {
            $domain = $sld . '.' . ltrim($tld, '.');
        }
        if ($domain === '') {
            $this->error = isset($this->lang["error2"]) ? $this->lang["error2"] : 'Domain and extension information are not present';
            return false;
        }

        $this->set_credentials();
        $OrderDetails = $this->api->getDetails($domain);
        if ($OrderDetails["result"] != "OK") {
            $this->error = $OrderDetails["error"]["Details"];
            return false;
        }

        $handle = $this->api->Renew($domain, $year);

        Modules::save_log(self::LOGGING_CONFIG_NAME, __CLASS__, ucfirst(__FUNCTION__), [
            'domain'    => $domain,
            'year'      => $year,
        ], $handle);

        if ($handle["result"] != "OK") {
            $this->error = $handle["error"]["Details"];
            return false;
        }

        return true;
    }


    /**
     * Transfer domain
     * @param $domain
     * @param $sld
     * @param $tld
     * @param $year
     * @param $dns
     * @param $whois
     * @param $wprivacy
     * @param $tcode
     * @return array|false
     */
    public function transfer($domain = '', $sld = '', $tld = '', $year = 1, $dns = [], $whois = [], $wprivacy = false, $tcode = '') {
        $this->set_credentials();

        $response = $this->api->Transfer($domain, $tcode, $year, [], $this->trusteeRequired($domain));

        Modules::save_log(self::LOGGING_CONFIG_NAME, __CLASS__, ucfirst(__FUNCTION__), [
            'domain'    => $domain,
            'year'      => $year,
        ], $response);


        if ($response["result"] != "OK") {
            $this->error = $response["error"]["Details"];
            return false;
        }

        $this->ModifyDns(['domain' => $domain], $dns);
        $this->ModifyWhois(['domain' => $domain], $whois);

        $returnData = [
            'status'        => "SUCCESS",
            'message'       => NULL,
            'config'        => [
                'ID' => $response["data"]["ID"],
            ],
            'creation_info' => $response,
        ];

        if ($wprivacy) {
            $returnData["whois_privacy"] = [
                'status'  => $this->purchasePrivacyProtection(['domain' => $domain]),
                'message' => $this->error,
            ];
        }

        return $returnData;
    }

    /**
     * Nameserver Details
     * @param $params
     * @return array|false
     */
    public function NsDetails($params = []) {
        $this->set_credentials();
        $domain       = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX.$domain;
        $domainDetail =$this->rememberCache($domainCacheKey,function () use ($domain){
            return $this->api->getDetails($domain);
        },$this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        $returns = [];

        foreach (range(0,5) as $k => $v) {
            if (isset($domainDetail["data"]["NameServers"][$k])) {
                $returns["ns" . ($k + 1)] = $domainDetail["data"]["NameServers"][$k];
            }
        }

        return $returns;
    }

    /**
     * Modify Nameservers
     * @param $params
     * @param $dns
     * @return bool
     */
    public function ModifyDns($params = [], $dns = [])
    {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);

        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        $new_dns = [];

        if ($dns) {
            $dns = array_values($dns);
            foreach ($dns as $k => $dn) {
                $new_dns["ns" . ($k + 1)] = $dn;
            }
        }

        $modifyDns = $this->api->ModifyNameServer($domain, $new_dns);
        if ($modifyDns["result"] != "OK") {
            $this->error = $modifyDns["error"]["Details"];
            return false;
        }
        $this->invalidateCache($domainCacheKey);

        return true;
    }


    /**
     * Child Nameserver Details
     * @param array $params
     * @return bool
     */
    public function CNSList($params = []) {
        $this->set_credentials();
        $domain       = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX.$domain;
        $domainDetail =$this->rememberCache($domainCacheKey,function () use ($domain){
            return $this->api->getDetails($domain);
        },$this->domainCacheTTL);

        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        $childNsList = $domainDetail["data"]["ChildNameServers"] ? $domainDetail["data"]["ChildNameServers"] : [];

        if ($childNsList) {
            $result = [];
            $i      = 0;
            foreach ($childNsList as $v) {
                $i          += 1;
                $result[$i] = [
                    'ns' => $v["ns"],
                    'ip' => $v["ip"]
                ];
            }
            return $result;
        } else {
            return [];
        }
    }


    /**
     * Add Child Nameserver
     * @param $params
     * @param $ns
     * @param $ip
     * @return array|false|string[]
     */
    public function addCNS($params = [], $ns = '', $ip = '')
    {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        $addCNS = $this->api->AddChildNameServer($domain, $ns, $ip);
        if ($addCNS["result"] != "OK") {
            $this->error = $addCNS["error"]["Details"];
            return false;
        }
        $this->invalidateCache($domainCacheKey);

        return [
            'ns' => $ns,
            'ip' => $ip
        ];
    }

    /**
     * Modify Child Nameserver
     * @param $params
     * @param $cns
     * @param $ns
     * @param $ip
     * @return bool
     */
    public function ModifyCNS($params = [], $cns = [], $ns = '', $ip = '') {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail =$this->rememberCache($domainCacheKey,function () use ($domain){
            return $this->api->getDetails($domain);
        },$this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        if ($cns["ip"] != $ip) {
            $cns_ns = $cns["ns"];
            $modify = $this->api->ModifyChildNameServer($domain, $cns_ns, $ip);
            if ($modify["result"] != "OK") {
                $this->error = $modify["error"]["Details"];
                return false;
            }
        }
        $this->invalidateCache($domainCacheKey);

        return true;
    }


    /**
     * Delete Child Nameserver
     * @param $params
     * @param $cns
     * @param $ip
     * @return bool
     */
    public function DeleteCNS($params = [], $cns = '', $ip = '')
    {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        $delete = $this->api->DeleteChildNameServer($domain, $cns);
        if ($delete["result"] != "OK") {
            $this->error = $delete["error"]["Details"];
            return false;
        }
        $this->invalidateCache($domainCacheKey);

        return true;
    }

    /**
     * Resolve the managed domain from the order context WISECP sets via
     * set_order() before calling the DNS record methods.
     * @return string
     */
    private function dnsDomain()
    {
        $domain = isset($this->order["options"]["domain"]) ? $this->order["options"]["domain"] : '';
        return function_exists('idn_to_ascii')
            ? idn_to_ascii($domain, 0, INTL_IDNA_VARIANT_UTS46) ?: $domain
            : $domain;
    }

    /**
     * Turn a gateway FQDN record name ("www.example.com.") into the relative
     * host WISECP shows ("www"); the apex becomes "@".
     * @param string $fqdn
     * @param string $domain
     * @return string
     */
    private function dnsRelativeHost($fqdn, $domain)
    {
        $fqdn   = rtrim((string) $fqdn, '.');
        $domain = rtrim((string) $domain, '.');
        if (strcasecmp($fqdn, $domain) === 0) {
            return '@';
        }
        $suffix = '.' . $domain;
        if (strlen($fqdn) > strlen($suffix) && strcasecmp(substr($fqdn, -strlen($suffix)), $suffix) === 0) {
            return substr($fqdn, 0, -strlen($suffix));
        }
        return $fqdn;
    }

    /**
     * Normalize a WISECP host to what the gateway expects as the record name:
     * a RELATIVE label (the gateway appends the zone domain itself). Apex ("@",
     * empty, or the domain) becomes an empty string.
     * @param string $name
     * @param string $domain
     * @return string
     */
    private function dnsApiHost($name, $domain)
    {
        $name = trim((string) $name);
        if ($name === '' || $name === '@' || strcasecmp(rtrim($name, '.'), $domain) === 0) {
            return '';
        }
        return $this->dnsRelativeHost($name, $domain);
    }

    /**
     * Build the stored FQDN (with trailing dot) used to identify a record for
     * edit/delete, matching how the gateway returns names.
     */
    private function dnsRecordName($host, $domain)
    {
        return $host === '' ? $domain . '.' : $host . '.' . $domain . '.';
    }

    /**
     * Compose the gateway record content, folding MX priority into the value.
     */
    private function dnsContent($type, $value, $priority)
    {
        $value = trim((string) $value);
        if (strtoupper($type) === 'MX' && $priority !== '' && $priority !== null && strtoupper((string) $priority) !== 'N/A') {
            return $priority . ' ' . $value;
        }
        return $value;
    }

    /**
     * Strip the quoting the gateway adds to TXT values, so the panel shows what
     * the customer actually typed (matching the WISECP sample module, which
     * lists TXT unquoted).
     */
    private function dnsDisplayValue($type, $content)
    {
        $content = trim((string) $content);
        if (strtoupper($type) === 'TXT' && strlen($content) > 1
            && $content[0] === '"' && substr($content, -1) === '"') {
            return substr($content, 1, -1);
        }
        return $content;
    }

    /**
     * A stable identity for a zone record.
     *
     * The gateway has no per-record id — a record IS its name+type+value — so
     * the identity is derived from those three. It has to be deterministic:
     * WISECP hands the identity from the listing straight back to update/delete,
     * and those need to find the exact stored value again. A positional counter
     * would point at the wrong record as soon as the zone changed.
     *
     * @return string Numeric string, matching the sample module's id shape.
     */
    private function dnsIdentity($name, $type, $content)
    {
        return sprintf('%u', crc32(strtolower($name) . '|' . strtoupper($type) . '|' . trim((string) $content)));
    }

    /**
     * Resolve an identity coming back from WISECP to the record it was made
     * from, so edit/delete know which value of a multi-value set to touch.
     *
     * @return array|null ['name' => relative host, 'type' => ..., 'content' => stored value]
     */
    private function dnsFindByIdentity($identity)
    {
        $domain = $this->dnsDomain();
        $result = $this->api->GetResourceRecords($domain);
        if ($result["result"] != "OK") {
            $this->error = $result["error"]["Details"];
            return null;
        }

        foreach ($result["data"]["records"] as $rec) {
            $type = strtoupper($rec["Type"]);
            if (in_array($type, ['SOA', 'NS'])) {
                continue;
            }
            $host = $this->dnsRelativeHost($rec["Name"], $domain);
            if ((string) $this->dnsIdentity($host, $type, $rec["Content"]) === (string) $identity) {
                // The identity is built from the display host ("@" for the apex);
                // the caller needs the API host ("") to pass back to the library.
                return [
                    'name'    => $this->dnsApiHost($host, $domain),
                    'type'    => $type,
                    'content' => (string) $rec["Content"],
                ];
            }
        }

        return null;
    }

    /**
     * List DNS zone resource records for the managed domain.
     * @return array|false
     */
    public function getDnsRecords()
    {
        $this->set_credentials();
        $domain = $this->dnsDomain();

        $result = $this->api->GetResourceRecords($domain);
        if ($result["result"] != "OK") {
            $this->error = $result["error"]["Details"];
            return false;
        }

        $records = [];
        foreach ($result["data"]["records"] as $rec) {
            $type = strtoupper($rec["Type"]);
            if (in_array($type, ['SOA', 'NS'])) {
                continue;
            }

            $host     = $this->dnsRelativeHost($rec["Name"], $domain);
            $value    = $this->dnsDisplayValue($type, rtrim((string) $rec["Content"], '.'));
            $priority = '';
            if ($type === 'MX') {
                $parts = preg_split('/\s+/', trim($rec["Content"]), 2);
                if (count($parts) === 2) {
                    $priority = $parts[0];
                    $value    = rtrim($parts[1], '.');
                }
            }

            $records[] = [
                'identity' => $this->dnsIdentity($host, $type, $rec["Content"]),
                'type'     => $type,
                'name'     => $host,
                'value'    => $value,
                'ttl'      => (int) $rec["TTL"],
                'priority' => $priority,
            ];
        }

        return $records;
    }

    /**
     * Add a DNS zone resource record.
     *
     * The gateway stores a name+type as one set and replaces it wholesale on
     * every write, so adding a second MX (or a second A for the same host) has
     * to merge with what is already there — AddResourceRecordValue does that.
     * A plain add would have dropped the sibling records.
     *
     * @return bool
     */
    public function addDnsRecord($type, $name, $value, $ttl, $priority)
    {
        $this->set_credentials();
        $domain  = $this->dnsDomain();
        $host    = $this->dnsApiHost($name, $domain);
        $content = $this->dnsContent($type, $value, $priority);

        $result = $this->api->AddResourceRecordValue($domain, $host, strtoupper($type), $content, (int) $ttl ?: null);
        if ($result["result"] != "OK") {
            $this->error = $result["error"]["Details"];
            return false;
        }

        return true;
    }

    /**
     * Update an existing DNS zone resource record.
     *
     * The identity tells us which value of the set is being edited; only that
     * one is swapped, so the other values under the same name+type survive.
     *
     * @return bool
     */
    public function updateDnsRecord($type, $name, $value, $identity, $ttl, $priority)
    {
        $this->set_credentials();
        $domain  = $this->dnsDomain();
        $host    = $this->dnsApiHost($name, $domain);
        $content = $this->dnsContent($type, $value, $priority);

        $current = $this->dnsFindByIdentity($identity);
        if (!$current) {
            if (!$this->error) {
                $this->error = 'DNS record not found.';
            }
            return false;
        }

        // Renaming or retyping a record is a move: drop the old one, then add
        // the new one, so neither set loses its other values.
        if (strcasecmp($current['name'], $host) !== 0 || strcasecmp($current['type'], $type) !== 0) {
            $removed = $this->api->RemoveResourceRecordValue($domain, $current['name'], $current['type'], $current['content']);
            if ($removed["result"] != "OK") {
                $this->error = $removed["error"]["Details"];
                return false;
            }

            $added = $this->api->AddResourceRecordValue($domain, $host, strtoupper($type), $content, (int) $ttl ?: null);
            if ($added["result"] != "OK") {
                $this->error = $added["error"]["Details"];
                return false;
            }

            return true;
        }

        $result = $this->api->ReplaceResourceRecordValue($domain, $host, strtoupper($type),
            $current['content'], $content, (int) $ttl ?: null);
        if ($result["result"] != "OK") {
            $this->error = $result["error"]["Details"];
            return false;
        }

        return true;
    }

    /**
     * Delete a DNS zone resource record.
     *
     * Removes only this value; the set's remaining values are written back. A
     * bare delete would have taken the whole name+type with it.
     *
     * @return bool
     */
    public function deleteDnsRecord($type, $name, $value, $identity)
    {
        $this->set_credentials();
        $domain = $this->dnsDomain();
        $host   = $this->dnsApiHost($name, $domain);

        // Prefer the stored value behind the identity — what the panel shows is
        // normalized (TXT unquoted, MX priority split out) and would not match.
        $current = $this->dnsFindByIdentity($identity);
        $content = $current ? $current['content'] : $this->dnsContent($type, $value, '');
        if ($current) {
            $host = $current['name'];
            $type = $current['type'];
        }

        $result = $this->api->RemoveResourceRecordValue($domain, $host, strtoupper($type), $content);
        if ($result["result"] != "OK") {
            $this->error = $result["error"]["Details"];
            return false;
        }

        return true;
    }

    /**
     * Get Whois Privacy
     * @param array $params
     * @return string
     */
    public function getWhoisPrivacy($params = [])
    {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        return $domainDetail["data"]["PrivacyProtectionStatus"] ? "active" : "passive";
    }

    /**
     * Modify Whois Privacy
     * @param $params
     * @param $whois
     * @return bool
     */
    public function ModifyWhois($params = [], $whois = [])
    {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        $modifyContact = $this->api->SaveContacts($domain, $this->contactProcess($whois));
        if ($modifyContact["result"] != "OK") {
            $this->error = $modifyContact["error"]["Details"];
            return false;
        }
        $this->invalidateCache($domainCacheKey);
        $this->invalidateCache(self::CACHE_KEY_CONTACT_PREFIX . $domainCacheKey);
        return true;
    }

    /**
     * Set Contact Details
     * @param array $data
     * @param string $type
     * @return array
     */
    public function contactProcess($data = [], $type = 'Contact') {
        $this->set_credentials();

        $formatWhoisData = function ($v) {
            $whois_arr= [
                "FirstName"        => $v["FirstName"],
                "LastName"         => $v["LastName"],
                "Company"          => $v["Company"],
                "EMail"            => $v["EMail"],
                "AddressLine1"     => $v["AddressLine1"],
                "State"            => $v["State"],
                "City"             => $v["City"],
                "Country"          => $v["Country"],
                "Fax"              => $v["Fax"],
                "FaxCountryCode"   => $v["FaxCountryCode"],
                "Phone"            => $v["Phone"],
                "PhoneCountryCode" => $v["PhoneCountryCode"],
                "Type"             => 'Contact',
                "ZipCode"          => $v["ZipCode"],
                "Status"           => '',
            ];

            if(strlen(trim($whois_arr["FirstName"])) == 0){
                $whois_arr["FirstName"]= 'Isimyok' ;
            }
            if(strlen(trim($whois_arr["LastName"])) == 0){
                $whois_arr["LastName"]= $whois_arr["FirstName"] ;
            }
            if(strlen(trim($whois_arr["AddressLine1"])) == 0){
                $whois_arr["AddressLine1"]= 'Addres yok' ;
            }
            if(strlen(trim($whois_arr["City"])) == 0){
                $whois_arr["City"]= 'ISTANBUL' ;
            }
            if(strlen(trim($whois_arr["Country"])) == 0){
                $whois_arr["Country"]= 'TR' ;
            }
            if(strlen(trim($whois_arr["ZipCode"])) == 0){
                $whois_arr["ZipCode"]= '34000' ;
            }
            if(strlen(trim($whois_arr["PhoneCountryCode"])) == 0){
                $whois_arr["PhoneCountryCode"]= '90' ;
            }
            if(strlen(trim($whois_arr["Phone"])) == 0){
                $whois_arr["Phone"]= '5555555555' ;
            }


            return $whois_arr;
        };

        if (isset($data["registrant"])) {
            $whois_data = [];
            foreach ($data as $k => $v) {
                $whois_data[ucfirst($k)] = $formatWhoisData($v);
            }
            return $whois_data;
        } else {
            $whois_data = $formatWhoisData($data);
            return [
                "Administrative" => $whois_data,
                "Billing"        => $whois_data,
                "Technical"      => $whois_data,
                "Registrant"     => $whois_data,
            ];
        }

    }


    /**
     * Get Transfer Lock
     * @param $params
     * @return array
     */
    public function getTransferLock($params = [])
    {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        return $domainDetail["data"]["LockStatus"] == "true";
    }

    /**
     * Check Active
     * @param $params
     * @return bool
     */
    public function isInactive($params = [])
    {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }
        return $domainDetail["data"]["Status"] != "Active";
    }

    /**
     * Modify Transfer Lock
     * @param $params
     * @param $type
     * @return bool
     */
    public function ModifyTransferLock($params = [], $type = '')
    {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        $modify = $type == "enable" ? $this->api->EnableTheftProtectionLock($domain) : $this->api->DisableTheftProtectionLock($domain);

        if ($modify["result"] != "OK") {
            $this->error = $modify["error"]["Details"];
            return false;
        }
        $this->invalidateCache($domainCacheKey);

        return true;
    }


    /**
     * Modify Privacy Protection
     * @param $params
     * @param $staus
     * @return bool
     */
    public function modifyPrivacyProtection($params = [], $staus = false)
    {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        $modify = $this->api->ModifyPrivacyProtectionStatus($domain, $staus);
        if ($modify["result"] != "OK") {
            $this->error = $modify["error"]["Details"];
            return false;
        }
        $this->invalidateCache($domainCacheKey);

        return true;
    }

    /**
     * Enable Privacy Protection
     * @param $params
     * @return bool
     */
    public function purchasePrivacyProtection($params = []) {
        return $this->modifyPrivacyProtection($params, true);
    }

    public function getAuthCode($params = []) {
        $this->set_credentials();
        $domain       = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX.$domain;
        $domainDetail =$this->rememberCache($domainCacheKey,function () use ($domain){
            return $this->api->getDetails($domain);
        },$this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }
        return $domainDetail["data"]["AuthCode"];
    }

    public function sync($params = []) {
        $this->set_credentials();
        $domain       = $params["domain"];
        $OrderDetails =$this->rememberCache(self::CACHE_KEY_SYNC_PREFIX.trim($domain),function () use ($domain){
            return $this->api->getDetails($domain);
        },rand((int)$this->domainCacheTTL*0.8,(int)$this->domainCacheTTL*2.5));

        if ($OrderDetails["result"] != "OK") {
            // API hatası (ör. "not found" / ERR_DOMAIN_NOT_FOUND) bir transfer sinyali DEĞİLDİR.
            // Geçici API kararsızlığında geçerli alan adları için de "not found" dönebilir;
            // bunu "transferred" saymak WISECP'in aktif alan adlarını hatalı iptal etmesine yol açar.
            // Gerçek transfer-out yalnızca aşağıdaki Status == "TransferredOut" (API kodu 4) ile tespit edilir.
            $this->error = isset($OrderDetails["error"]["Details"]) ? $OrderDetails["error"]["Details"] : (isset($OrderDetails["error"]["Message"]) ? $OrderDetails["error"]["Message"] : '');
            return false;
        }

        $endtime       = isset($OrderDetails["data"]["Dates"]["Expiration"]) ? DateManager::format("Y-m-d", $OrderDetails["data"]["Dates"]["Expiration"]) : false;
        $currentstatus = isset($OrderDetails["data"]["Status"]) ? $OrderDetails["data"]["Status"] : false;

        $return_data = [
            'status' => 'unknown',
        ];

        if ($endtime) {
            $return_data["endtime"] = $endtime;
        }

        if ($currentstatus == "Active") {
            $return_data["status"] = "active";
        } elseif ($currentstatus == "Expired") {
            $return_data["status"] = "expired";
        } elseif (in_array($currentstatus, ["TransferredOut", "Deleted", "PendingDelete"], true)) { // Domain no longer exists on this registrar (transferred out or deleted); must be cancelled. BUG-10238.
            $return_data["status"] = "transferred";
        } elseif ($this->isPendingStatus($currentstatus)) {

            $return_data["status"] = "unknown";

            Modules::save_log(self::LOGGING_CONFIG_NAME, __CLASS__, ucfirst(__FUNCTION__), [
                'domain' => $domain,
            ], [
                'status'  => $currentstatus,
                'message' => $this->lang["error12"],
            ]);
        }

        return $return_data;
    }

    public function transfer_sync($params = []) {
        $this->set_credentials();
        $domain       = $params["domain"];
        $OrderDetails =$this->rememberCache(self::CACHE_KEY_SYNC_PREFIX.trim($domain),function () use ($domain){
            return $this->api->getDetails($domain);
        },rand((int)$this->domainCacheTTL*0.8,(int)$this->domainCacheTTL*2.5));

        if ($OrderDetails["result"] != "OK") {
            // API hatası (ör. "not found" / ERR_DOMAIN_NOT_FOUND) bir transfer sinyali DEĞİLDİR.
            // Geçici API kararsızlığında geçerli alan adları için de "not found" dönebilir;
            // bunu "transferred" saymak WISECP'in aktif alan adlarını hatalı iptal etmesine yol açar.
            // Gerçek transfer-out yalnızca aşağıdaki Status == "TransferredOut" (API kodu 4) ile tespit edilir.
            $this->error = isset($OrderDetails["error"]["Details"]) ? $OrderDetails["error"]["Details"] : (isset($OrderDetails["error"]["Message"]) ? $OrderDetails["error"]["Message"] : '');
            return false;
        }

        $endtime       = isset($OrderDetails["data"]["Dates"]["Expiration"]) ? DateManager::format("Y-m-d", $OrderDetails["data"]["Dates"]["Expiration"]) : false;
        $currentstatus = isset($OrderDetails["data"]["Status"]) ? $OrderDetails["data"]["Status"] : false;

        $return_data = [
            'status' => 'unknown',
        ];

        if ($endtime)
            $return_data["endtime"] = $endtime;

        if ($currentstatus == "Active") {
            $dns = [];


            $return_data["status"] = "active";
        } elseif ($currentstatus == "Expired") {
            $return_data["status"] = "expired";
        } elseif (in_array($currentstatus, ["TransferredOut", "Deleted", "PendingDelete"], true)) { // Domain no longer exists on this registrar (transferred out or deleted); must be cancelled. BUG-10238.
            $return_data["status"] = "transferred";
        } elseif ($this->isPendingStatus($currentstatus)) {
            // BUG-10456: transfer sonrası alan adı hâlâ doküman/onay bekliyor olabilir; aktif saymadan loga yaz.
            $return_data["status"] = "unknown";

            Modules::save_log(self::LOGGING_CONFIG_NAME, __CLASS__, ucfirst(__FUNCTION__), [
                'domain' => $domain,
            ], [
                'status'  => $currentstatus,
                'message' => $this->lang["error12"],
            ]);
        }

        return $return_data;
    }

    /**

     * @param string|false $status
     * @return bool
     */
    private function isPendingStatus($status) {
        return in_array(strtolower(trim((string)$status)), self::PENDING_STATUSES, true);
    }

    public function get_info($params = []) {
        $this->set_credentials();
        $domain         = trim($params["domain"]);
        $domainCacheKey = self::CACHE_KEY_DOMAIN_PREFIX . $domain;
        $domainDetail   = $this->rememberCache($domainCacheKey, function () use ($domain) {
            return $this->api->getDetails($domain);
        }, $this->domainCacheTTL);
        if ($domainDetail["result"] != "OK") {
            $this->invalidateCache($domainCacheKey);
            $this->error = $domainDetail["error"]["Details"];
            return false;
        }

        $data = $domainDetail["data"];

        $result = [];

        $cdate   = DateManager::format("Y-m-d H:i:s", $data["Dates"]["Start"]);
        $duedate = DateManager::format("Y-m-d H:i:s", $data["Dates"]["Expiration"]);

        $wprivacy = $data["PrivacyProtectionStatus"];

        $nameservers = isset($data["NameServers"][0]) ? $data["NameServers"] : [];

        $ns1      = isset($nameservers[0]) ? $nameservers[0] : false;
        $ns2      = isset($nameservers[1]) ? $nameservers[1] : false;
        $ns3      = isset($nameservers[2]) ? $nameservers[2] : false;
        $ns4      = isset($nameservers[3]) ? $nameservers[3] : false;


         $contacts  =$this->rememberCache(self::CACHE_KEY_CONTACT_PREFIX.$domainCacheKey,function () use ($domain){
            return $this->api->GetContacts($domain);
        },$this->domainCacheTTL);

        $whois_data = $contacts["data"]["contacts"];

        if ($whois_data) {
            $types = [
                'Registrant',
                'Administrative',
                'Technical',
                'Billing',
            ];

            $whois = [];

            foreach ($types as $ct) {
                $s_k = strtolower($ct);

                $w_data = isset($whois_data[$ct]) ? $whois_data[$ct] : $whois_data["Registrant"];

                if (!$w_data["Address"]["State"])
                    $w_data["Address"]["State"] = 'N/A';

                $whois[$s_k] = [
                    'FirstName'        => $w_data["FirstName"],
                    'LastName'         => $w_data["LastName"],
                    'Name'             => $w_data["FirstName"] . ($w_data["LastName"] ? ' ' : '') . $w_data["LastName"],
                    'Company'          => $w_data["Company"],
                    'EMail'            => $w_data["EMail"],
                    'AddressLine1'     => $w_data["Address"]["Line1"],
                    'City'             => $w_data["Address"]["City"],
                    'State'            => $w_data["Address"]["State"],
                    'ZipCode'          => $w_data["Address"]["ZipCode"],
                    'Country'          => $w_data["Address"]["Country"],
                    'PhoneCountryCode' => $w_data["Phone"]["Phone"]["CountryCode"],
                    'Phone'            => $w_data["Phone"]["Phone"]["Number"],
                    'FaxCountryCode'   => isset($w_data["Phone"]["Fax"]["CountryCode"]) ? $w_data["Phone"]["Fax"]["CountryCode"] : "",
                    'Fax'              => isset($w_data["Phone"]["Fax"]["Number"]) ? $w_data["Phone"]["Fax"]["Number"] : "",
                ];
            }
        }

        $result["whois_privacy"] = ['status' => $wprivacy ? "enable" : "disable"];

        if ($cdate)
            $result["creation_time"] = $cdate;
        if ($duedate)
            $result["end_time"] = $duedate;

        if (isset($ns1) && $ns1)
            $result["ns1"] = $ns1;
        if (isset($ns2) && $ns2)
            $result["ns2"] = $ns2;
        if (isset($ns3) && $ns3)
            $result["ns3"] = $ns3;
        if (isset($ns4) && $ns4)
            $result["ns4"] = $ns4;
        if (isset($whois) && $whois)
            $result["whois"] = $whois;

        $result["transferlock"] = $data["LockStatus"] == "true";

        return $result;

    }

    /**
     * Get Domain List , deprecated!
     * @param $test
     * @return array|bool
     */
    public function domains($test = false) {
        if (!$test)
            $this->set_credentials();
        Helper::Load(["User"]);

        $response = $this->api->GetList();
        if ($response["result"] != "OK") {
            $this->error = $response["error"]["Message"] . " : " . $response["error"]["Details"];
            return false;
        }
        if ($test)
            return true;

        $result = [];

        if (isset($response["data"]["Domains"]) && $response["data"]["Domains"]) {
            foreach ($response["data"]["Domains"] as $res) {
                $cdate  = isset($res["Dates"]["Start"]) ? DateManager::format("Y-m-d H:i", $res["Dates"]["Start"]) : '';
                $edate  = isset($res["Dates"]["Expiration"]) ? DateManager::format("Y-m-d H:i", $res["Dates"]["Expiration"]) : '';
                $domain = isset($res["DomainName"]) ? $res["DomainName"] : '';
                if ($domain) {
                    $order_id    = 0;
                    $user_data   = [];
                    $is_imported = Models::$init->db->select("id,owner_id AS user_id")
                                                    ->from("users_products");
                    $is_imported->where("type", '=', "domain", "&&");
                    $is_imported->where("options", 'LIKE', '%"domain":"' . $domain . '"%');
                    $is_imported = $is_imported->build() ? $is_imported->getAssoc() : false;
                    if ($is_imported) {
                        $order_id  = $is_imported["id"];
                        $user_data = User::getData($is_imported["user_id"], "id,full_name,company_name", "array");
                    }

                    if ($res["Status"] == "Active")
                        $result[] = [
                            'domain'        => $domain,
                            'creation_date' => $cdate,
                            'end_date'      => $edate,
                            'order_id'      => $order_id,
                            'user_data'     => $user_data,
                        ];
                }
            }
        }
        return $result;
    }

    public function domainsdt($pageNumber, $pageLength,$search,$invalidation=0) {
        $this->set_credentials();
        Helper::Load(["User"]);

       if ($invalidation==1){
           $this->invalidateCache([self::CACHE_KEY_DOMAINSDT_PREFIX,self::CACHE_KEY_USER_INFO_PREFIX]);
       }

        $listParams = [
            'PageNumber' => $pageNumber,
            'PageSize'   => $pageLength,
            'OrderColumn'=>'Id',
            'OrderDirection'=>'DESC',
        ];

        if(strlen($search)>1){
            $listParams['DomainName']=$search;
        }

        $response = $this->rememberCache(self::CACHE_KEY_DOMAINSDT_PREFIX . $pageNumber . "_" . $pageLength.'_'.md5($search), function () use ($listParams) {
            return $this->api->GetList($listParams);
        }, 180);


        if ($response["result"] != "OK") {
            $this->error = $response["error"]["Message"] . " : " . $response["error"]["Details"];
            return false;
        }

        $result    = [
            'data'  => [],
            'total' => 0,
        ];
        $user_data = [];

        if (isset($response["data"]["Domains"]) && $response["data"]["Domains"]) {

            $result['total'] = $response["TotalCount"];

            foreach ($response["data"]["Domains"] as $res) {
                $user_data[$res["DomainName"]] = [];

                $user_data[$res["DomainName"]]['user_info'] = $this->rememberCache(self::CACHE_KEY_USER_INFO_PREFIX . $res["DomainName"],
                    function () use ($res) {
                        $is_imported = Models::$init->db->select("id,owner_id AS user_id")
                                                        ->from("users_products");
                        $is_imported->where("type", '=', "domain", "&&");
                        $is_imported->where("options", 'LIKE', '%"domain":"' . $res["DomainName"] . '"%');
                        $is_imported = $is_imported->build() ? $is_imported->getAssoc() : false;
                        if ($is_imported) {
                            $user_data= User::getData($is_imported["user_id"], "id,full_name,company_name", "array");
                            $user_data['order_id']=$is_imported["id"];
                            return $user_data;
                        }
                        return [];
                    },180);
            }


            foreach ($response["data"]["Domains"] as $res) {
                $cdate  = isset($res["Dates"]["Start"]) ? DateManager::format("Y-m-d H:i", $res["Dates"]["Start"]) : '';
                $edate  = isset($res["Dates"]["Expiration"]) ? DateManager::format("Y-m-d H:i", $res["Dates"]["Expiration"]) : '';
                $domain = isset($res["DomainName"]) ? $res["DomainName"] : '';
                if ($domain) {
                    $order_id = isset($user_data[$domain]['user_info']['order_id']) ? $user_data[$domain]['user_info']['order_id'] : 0;
                    if ($res["Status"] == "Active")
                        $result['data'][] = [
                            'domain'        => $domain,
                            'creation_date' => $cdate,
                            'end_date'      => $edate,
                            'order_id'      => $order_id,
                            'user_data'     => $user_data[$domain]['user_info'],
                        ];
                }
            }
        }
        return $result;
    }

    public function import_domain($data = []) {
        $this->set_credentials();
        $config = $this->config;

        $imports = $results = [];

        Helper::Load([
            "Orders",
            "Products",
            "Money"
        ]);

        foreach ($data as $domain => $datum) {

            $domain_parse = Utility::domain_parser("http://" . $domain);
            $sld          = $domain_parse["host"];
            $tld          = $domain_parse["tld"];
            $user_id      = (int)$datum["user_id"];
            if (!$user_id){
                continue;
            }

            $info = $this->get_info([
                'domain' => $domain,
                'name'   => $sld,
                'tld'    => $tld,
            ]);

            if (!$info){
                // Surface the real API error (set by get_info) instead of a
                // generic string, so the import UI shows why it actually failed.
                $results[$domain] = $this->error ?: 'domain info not found';
                continue;
            }


            $user_data = User::getData($user_id, "id,lang", "array");
            $ulang     = $user_data["lang"];
            $locallang = Config::get("general/local");
            $productID = Models::$init->db->select("id")
                                          ->from("tldlist")
                                          ->where("name", "=", $tld);

            $productID = $productID->build() ? $productID->getObject()->id : false;
            if (!$productID){
                $results[$domain] = 'TLD is not supported';
                 continue;
            }

            $productPrice     = Products::get_price("register", "tld", $productID);
            $productPrice_amt = $productPrice["amount"];
            $productPrice_cid = $productPrice["cid"];
            $start_date       = $info["creation_time"];
            $end_date         = $info["end_time"];

            $options = [
                "established"      => true,
                "group_name"       => Bootstrap::$lang->get_cm("website/account_products/product-type-names/domain", false, $ulang),
                "local_group_name" => Bootstrap::$lang->get_cm("website/account_products/product-type-names/domain", false, $locallang),
                "category_id"      => 0,
                "domain"           => $domain,
                "name"             => $sld,
                "tld"              => $tld,
                "dns_manage"       => true,
                "whois_manage"     => true,
                "transferlock"     => $info["transferlock"],
                "cns_list"         => isset($info["cns"]) ? $info["cns"] : [],
                "whois"            => isset($info["whois"]) ? $info["whois"] : [],
            ];

            if (isset($info["whois_privacy"]) && $info["whois_privacy"]) {
                $options["whois_privacy"] = $info["whois_privacy"]["status"] == "enable";
                if (isset($info["whois_privacy"]["end_time"]) && $info["whois_privacy"]["end_time"]) {
                    $wprivacy_endtime                 = $info["whois_privacy"]["end_time"];
                    $options["whois_privacy_endtime"] = $wprivacy_endtime;
                }
            }

            if (isset($info["ns1"]) && $info["ns1"]) {
                $options["ns1"] = $info["ns1"];
            }
            if (isset($info["ns2"]) && $info["ns2"]) {
                $options["ns2"] = $info["ns2"];
            }
            if (isset($info["ns3"]) && $info["ns3"]) {
                $options["ns3"] = $info["ns3"];
            }
            if (isset($info["ns4"]) && $info["ns4"]) {
                $options["ns4"] = $info["ns4"];
            }


            $order_data = [
                "owner_id"     => (int)$user_id,
                "type"         => "domain",
                "product_id"   => (int)$productID,
                "name"         => $domain,
                "period"       => "year",
                "period_time"  => 1,
                "amount"       => (float)$productPrice_amt,
                "total_amount" => (float)$productPrice_amt,
                "amount_cid"   => (int)$productPrice_cid,
                "status"       => "active",
                "cdate"        => $start_date,
                "duedate"      => $end_date,
                "renewaldate"  => DateManager::Now(),
                "module"       => 'DomainNameAPI',
                "options"      => Utility::jencode($options),
                "unread"       => 1,
            ];

            $insert = Orders::insert($order_data);
            if (!$insert){
                $results[$domain] = 'order insert failed';
                continue;
            }

            $imports[] = $order_data["name"] . " (#" . $insert . ")";
        }

        if ($imports) {
            // Freshly imported domains now have an order; drop the cached import
            // list pages and per-domain user_info so the list reflects them
            // immediately instead of serving stale "not imported" rows.
            $this->invalidateCache([self::CACHE_KEY_DOMAINSDT_PREFIX, self::CACHE_KEY_USER_INFO_PREFIX]);

            $adata = UserManager::LoginData("admin");
            User::addAction($adata["id"], "alteration", "domain-imported", [
                'module'   => $config["meta"]["name"],
                'imported' => implode(", ", $imports),
            ]);
        }

        return $results;
    }

    public function syncronisation(){

        if($this->periodicSync===false){
            return null;
        }
        
        $totalDomains = Models::$init->db->select("COUNT(id) AS total")->from("users_products")
            ->where("module", "=", "DomainNameAPI", "&&")
            ->where("type", "=", "domain")
            ->build() ? Models::$init->db->getObject()->total : 0;
        
        if ($totalDomains <= 0) {
            $totalDomains = 2000;
        }

        foreach(range(1,$this->syncCount) as $syncKey){

            sleep(2);

            $product = $this->findNextDomain();

            if (!$product) {
                return null;
            }

            $domain        = $product["name"];
            $domainOptions = Utility::jdecode($product["options"], true);

            if (!is_array($domainOptions)) {
                $domainOptions = [];
            }

            $domain_parse = Utility::domain_parser("http://" . $domain);
            $sld          = $domain_parse["host"];
            $tld          = $domain_parse["tld"];

            $start_at = date('Y-m-d H:i:s');

            $info = $this->get_info([
                'domain' => $domain,
                'name'   => $sld,
                'tld'    => $tld,
            ]);

            // next_check must be written on failure too, otherwise findNextDomain()
            // returns the same row forever and blocks the whole sync queue.
            $domainOptions["next_check"] = time() + abs($totalDomains / $this->syncCount * 60) + $this->syncDelay;

            if (isset($info['transferlock'])) {
                $options = [
                    "domain"       => $domain,
                    "name"         => $sld,
                    "tld"          => $tld,
                    "dns_manage"   => true,
                    "whois_manage" => true,
                    "transferlock" => $info["transferlock"],
                ];

                if (isset($info["cns"])) {
                    $options['cns_list'] = $info["cns"];
                }
                if (isset($info["whois"])) {
                    $options['whois'] = $info["whois"];
                }

                if (isset($info["whois_privacy"]) && $info["whois_privacy"]) {
                    $options["whois_privacy"] = $info["whois_privacy"]["status"] == "enable";
                    if (isset($info["whois_privacy"]["end_time"]) && $info["whois_privacy"]["end_time"]) {
                        $wprivacy_endtime                 = $info["whois_privacy"]["end_time"];
                        $options["whois_privacy_endtime"] = $wprivacy_endtime;
                    }
                }

                foreach (range(1, 5) as $k => $v) {
                    if (isset($info["ns{$v}"]) && $info["ns{$v}"]) {
                        $options["ns{$v}"] = $info["ns{$v}"];
                    } else {
                        unset($domainOptions["ns{$v}"]);
                    }
                }

                foreach ($options as $k => $v) {
                    $domainOptions[$k] = $v;
                }

                unset($domainOptions["sync_fail_count"], $domainOptions["sync_last_error"]);
            } else {
                $domainOptions["sync_fail_count"] = (int)(isset($domainOptions["sync_fail_count"]) ? $domainOptions["sync_fail_count"] : 0) + 1;
                $domainOptions["sync_last_error"] = $this->error ?: 'Unknown error';
            }

            Modules::save_log(self::LOGGING_CONFIG_NAME, __CLASS__, "Syncronisation", [
                'domain'   => $domain,
                'start_at' => $start_at,
            ], [
                'status'    => isset($info['transferlock']) ? 'success' : 'error',
                'error'     => isset($info['transferlock']) ? null : ($this->error ?: 'Unknown error'),
                'finish_at' => date('Y-m-d H:i:s'),
            ]);

            Models::$init->db->update("users_products", [
                    'options' => Utility::jencode($domainOptions),
                ])
             ->where("id", '=', $product['id'])
             ->save();

        }
    }

    private function findNextDomain()
    {
        $stmt = Models::$init->db->select("id,name,options")->from("users_products");

        $stmt->where("status", "=", "active", "&&");
        $stmt->where("module", "=", "DomainNameAPI", "&&");
        $stmt->where("type", "=", "domain" , "&&");
        $stmt->where("(");
        $stmt->where('JSON_EXTRACT(options, "$.next_check")', "IS NULL", "", "||");
        $stmt->where('CAST(JSON_UNQUOTE(JSON_EXTRACT(options, "$.next_check")) AS UNSIGNED)', "<", time());
        $stmt->where(")", "", "");

        $stmt->order_by("id DESC");
        $stmt->limit(1);

        return $stmt->build() ? $stmt->getAssoc() : false;
    }

    /**
     * Whether the TLD can only be sold with the trustee service (currently .ru and .su). The API
     * refuses a registration or transfer on these TLDs without it, and refuses a transfer with it
     * on any other. When the TLD list cannot be read, false is returned and the API decides.
     */
    private function trusteeRequired($domain)
    {
        // Everything after the first dot: example.com.ru is not a .ru domain.
        $tld      = strtolower(trim((string) strstr($domain, '.'), ' .'));
        $response = $this->rememberCache(self::CACHE_KEY_TLD_LIST, function () {
            return $this->api->GetTldList(999);
        }, 180);

        // Do not serve a transient failure from the cache.
        if ((isset($response['result']) ? $response['result'] : '') != 'OK') {
            $this->invalidateCache(self::CACHE_KEY_TLD_LIST);
        }

        foreach (isset($response['data']) ? $response['data'] : [] as $row) {
            if (!empty($row['trusteerequired']) && strtolower(trim($row['tld'], ' .')) === $tld) {
                return true;
            }
        }

        return false;
    }

    /**
     * Adds the trustee fee to the registration, renewal and transfer prices of a TLD that can
     * only be sold with the trustee service (currently .ru and .su). The API charges the fee on
     * top of those prices, and WISECP has no separate price for it. Any other TLD, including
     * those where the service is optional, comes back unchanged.
     *
     * Returns null when the fee is missing or in another currency than the price: importing the
     * price without it would sell the domain at a loss.
     */
    private function withTrusteeFee($row)
    {
        if (empty($row['trusteerequired'])) {
            return $row;
        }

        $fees = isset($row['pricing']['trustee']) ? $row['pricing']['trustee'] : [];
        if (!$fees) {
            return null;
        }

        foreach (['registration', 'renew', 'transfer'] as $type) {
            foreach (isset($row['pricing'][$type]) ? $row['pricing'][$type] : [] as $period => $price) {
                if ($price <= 0) {
                    continue; // a price of 0 means the operation is not sold
                }
                if ((isset($row['currencies'][$type]) ? $row['currencies'][$type] : '') !== (isset($row['currencies']['trustee']) ? $row['currencies']['trustee'] : '')) {
                    return null;
                }

                // For a term that is not listed the API multiplies the shortest term's fee.
                // The list is sorted by term, so that is the first one.
                $fee = isset($fees[$period]) ? $fees[$period] : reset($fees) * $period;

                $row['pricing'][$type][$period] = number_format($price + $fee, 4, '.', '');
            }
        }

        return $row;
    }

    /**
     * The ids of the currencies active in WISECP, and of the given one, by currency code.
     */
    private function currencyIds($cid)
    {
        $cid_by_code = [];
        foreach (Money::getCurrencies($cid) as $currency) {
            if (isset($currency['code'])) {
                $cid_by_code[strtoupper($currency['code'])] = (int) $currency['id'];
            }
        }

        return $cid_by_code;
    }

    /**
     * Converts the registration, renewal and transfer prices of a TLD to the given WISECP
     * currency. The API converts the list to USD, but a price it has no exchange rate for comes
     * back in its own currency, e.g. TRY for the .tr family.
     *
     * Returns null when the currency of a price is not active in WISECP: there is no rate to
     * convert it with, and importing the amount as it is would set a wrong cost.
     */
    private function withPricesIn($row, $target_cid, $cid_by_code)
    {
        foreach (['registration', 'renew', 'transfer'] as $type) {
            if (empty($row['pricing'][$type])) {
                continue;
            }

            $code       = isset($row['currencies'][$type]) ? strtoupper($row['currencies'][$type]) : '';
            $source_cid = isset($cid_by_code[$code]) ? $cid_by_code[$code] : null;

            foreach ($row['pricing'][$type] as $period => $price) {
                if ($price <= 0) {
                    continue; // a price of 0 means the operation is not sold
                }
                if ($source_cid === null) {
                    return null;
                }
                if ($source_cid !== (int) $target_cid) {
                    $row['pricing'][$type][$period] = Money::exChange($price, $source_cid, $target_cid);
                }
            }
        }

        return $row;
    }

    public function cost_prices($type = 'domain')
    {
        $this->set_credentials();
        $config = $this->config;
        if (!isset($this->config["settings"]["adp"]) || !$this->config["settings"]["adp"]) {
            return false;
        }

        $response = $this->rememberCache(self::CACHE_KEY_TLD_LIST, function () {
            return $this->api->GetTldList(999);
        }, 180);


        if ($response["result"] != "OK" && isset($response["error"]["Details"]) && strlen($response["error"]["Details"]) >= 3) {
            $this->error = $response["error"]["Message"] . " : " . $response["error"]["Details"];
            return false;
        }

        Helper::Load(["Money"]);

        // WISECP reads these amounts in the cost currency of the module settings.
        $cost_cid    = isset($this->config["settings"]["cost-currency"]) ? $this->config["settings"]["cost-currency"] : 4;
        $cid_by_code = $this->currencyIds($cost_cid);

        $result = [];

        $excluded_tlds = $config['settings']['exclude'] ? explode(',', $config['settings']['exclude']) : [];

        foreach ($response["data"] as $row) {
            if ($row["status"] != "Active") {
                continue;
            }
            if (in_array($row["tld"], $excluded_tlds)) {
                continue;
            }

            if (!isset($row["pricing"]["registration"][1])) {
                continue;
            }

            $row = $this->withTrusteeFee($row);
            if ($row === null) {
                continue;
            }

            $row = $this->withPricesIn($row, $cost_cid, $cid_by_code);
            if ($row === null) {
                continue;
            }

            $result[$row["tld"]] = [
                'register' => number_format((isset($row["pricing"]["registration"][1]) ? $row["pricing"]["registration"][1] : 0), 2, '.', ''),
                'transfer' => number_format((isset($row["pricing"]["transfer"][1]) ? $row["pricing"]["transfer"][1] : 0), 2, '.', ''),
                'renewal'  => number_format((isset($row["pricing"]["renew"][1]) ? $row["pricing"]["renew"][1] : 0), 2, '.', ''),
            ];
        }

        return $result;
    }

    public function list_tlds() {
        $this->set_credentials();
        $config = $this->config;

        $response = $this->rememberCache(self::CACHE_KEY_TLD_LIST, function () {
            return $this->api->GetTldList(999);
        }, 180);


        if ($response["result"] != "OK") {
            $this->error = $response["error"]["Message"] . " : " . $response["error"]["Details"];
            return false;
        }

        Helper::Load([
            "Products",
            "Money"
        ]);

        $cost_cid    =  4;
        $cid_by_code = $this->currencyIds($cost_cid);
        $profit_rate = Config::get("options/domain-profit-rate");
        $excluded_tlds = $config['settings']['exclude'] ? explode(',',$config['settings']['exclude']) : [];

        $tld_arr = [];


        foreach ($response["data"] as $row) {


            if ($row["status"] != "Active")
                continue;
            if (!isset($row["pricing"]["registration"][1]))
                continue;
            $row = $this->withTrusteeFee($row);
            if ($row === null)
                continue;
            $row = $this->withPricesIn($row, $cost_cid, $cid_by_code);
            if ($row === null)
                continue;
            $name = Utility::strtolower(trim($row["tld"]));

            $tld_obj = [
                'tld'                     => $name,
                'module'                  => null,
                'register_cost'           => number_format($row["pricing"]["registration"][1], 2),
                'renewal_cost'            => number_format($row["pricing"]["renew"][1], 2),
                'transfer_cost'           => number_format($row["pricing"]["transfer"][1], 2),
                'register_current'        => null,
                'renewal_current'         => null,
                'transfer_current'        => null,
                'register_margin'         => null,
                'renewal_margin'          => null,
                'transfer_margin'         => null,
                'register_margin_percent' => null,
                'renewal_margin_percent'  => null,
                'transfer_margin_percent' => null,
            ];


            $check = Models::$init->db->select()->from("tldlist")->where("name", "=", $name);

            if ($check->build()) {
                $tld = $check->getAssoc();
                $pid = $tld["id"];

                $tld_obj['module'] = $tld["module"];

                $reg_price = Products::get_price("register", "tld", $pid);
                $ren_price = Products::get_price("renewal", "tld", $pid);
                $tra_price = Products::get_price("transfer", "tld", $pid);

                //currency_id
                $reg_currency = $reg_price["cid"];
                $ren_currency = $ren_price["cid"];
                $tra_currency = $tra_price["cid"];
                //amount
                $reg_amount= $reg_price["amount"];
                $ren_amount= $ren_price["amount"];
                $tra_amount= $tra_price["amount"];

                $tld_obj['register_current'] = number_format((Money::exChange($reg_amount, $reg_currency, $cost_cid)),2);
                $tld_obj['renewal_current'] = number_format((Money::exChange($ren_amount, $ren_currency, $cost_cid)),2);
                $tld_obj['transfer_current'] = number_format((Money::exChange($tra_amount, $tra_currency, $cost_cid)),2);

            }

            //calculate margin between current and cost as percentage
            if (is_numeric($tld_obj['register_current']) && is_numeric($tld_obj['register_cost']) && $tld_obj['register_cost'] != 0) {
                $tld_obj['register_margin'] = floatval(number_format(($tld_obj['register_current'] - $tld_obj['register_cost']), 2));
                $tld_obj['register_margin_percent'] = intval(number_format((($tld_obj['register_margin'] / $tld_obj['register_cost']) * 100), 0));
            }
            if (is_numeric($tld_obj['renewal_current']) && is_numeric($tld_obj['renewal_cost']) && $tld_obj['renewal_cost'] != 0) {
                $tld_obj['renewal_margin'] = floatval(number_format(($tld_obj['renewal_current'] - $tld_obj['renewal_cost']), 2));
                $tld_obj['renewal_margin_percent'] = intval(number_format((($tld_obj['renewal_margin'] / $tld_obj['renewal_cost']) * 100), 0));
            }
            if (is_numeric($tld_obj['transfer_current']) && is_numeric($tld_obj['transfer_cost']) && $tld_obj['transfer_cost'] != 0) {
                $tld_obj['transfer_margin'] = floatval(number_format(($tld_obj['transfer_current'] - $tld_obj['transfer_cost']), 2));
                $tld_obj['transfer_margin_percent'] = intval(number_format((($tld_obj['transfer_margin'] / $tld_obj['transfer_cost']) * 100), 0));
            }

            $tld_obj['excluded'] =in_array($name,$excluded_tlds);

            $tld_arr[] = $tld_obj;


        }

        return ['tlds'          => $tld_arr];
    }

    public function apply_import_tlds($selected_tlds=[]) {
        $this->set_credentials();

        $response = $this->rememberCache(self::CACHE_KEY_TLD_LIST, function () {
            return $this->api->GetTldList(999);
        }, 180);
        if ($response["result"] != "OK") {
            $this->error = $response["error"]["Message"] . " : " . $response["error"]["Details"];
            return false;
        }

        Helper::Load([
            "Products",
            "Money"
        ]);

        $cost_cid    = isset($this->config["settings"]["cost-currency"]) ? $this->config["settings"]["cost-currency"] : 4;
        $profit_rate = Config::get("options/domain-profit-rate");

        // The registrar returns each TLD's prices in its own currency: the .tr
        // family is billed in TRY while the rest are in USD. Map the API currency
        // code (e.g. "USD", "TRY") to the local WISECP currency id so each cost is
        // converted FROM its real source currency instead of being blindly treated
        // as the configured cost-currency, which inflated .tr prices ~30x.
        $currencyCidByCode = [];
        foreach (Money::getCurrencies($cost_cid) as $cur) {
            if (isset($cur["code"])) {
                $currencyCidByCode[strtoupper($cur["code"])] = (int)$cur["id"];
            }
        }

        foreach ($response["data"] as $row) {
            if(is_array($selected_tlds) && count($selected_tlds)>0){
                if($row["tld"]!='' && !in_array($row["tld"],$selected_tlds)){
                    continue;
                }
            }

            if ($row["status"] != "Active"){
                continue;
            }

            if (!isset($row["pricing"]["registration"][1])){
                continue;
            }

            $row = $this->withTrusteeFee($row);
            if ($row === null) {
                continue;
            }

            $name = Utility::strtolower(trim($row["tld"]));

            $maxPeriod = $row['maxperiod'];
            if($row["pricing"]["registration"][1] < $row["pricing"]["registration"][2]/2){
                $maxPeriod = 1;
            }

            $api_cost_prices = [
                'register' => number_format((isset($row["pricing"]["registration"][1]) ? $row["pricing"]["registration"][1] : 0), 2, '.', ''),
                'transfer' => number_format((isset($row["pricing"]["transfer"][1]) ? $row["pricing"]["transfer"][1] : 0), 2, '.', ''),
                'renewal'  => number_format((isset($row["pricing"]["renew"][1]) ? $row["pricing"]["renew"][1] : 0), 2, '.', ''),
            ];

            $paperwork     = $row["IsDocumentRequired"] ? 1 : 0;
            $epp_code      = $row["IsTransferable"] ? 1 : 0;
            $dns_manage    = 1;
            $whois_privacy = 1;
            $module        = "DomainNameAPI";

            // A price in a currency that is not active in WISECP cannot be converted.
            if ($this->withPricesIn($row, $cost_cid, $currencyCidByCode) === null) {
                continue;
            }

            // Resolve the real source currency id for each price type. The fallback only
            // concerns prices of 0, which may come without a currency.
            $reg_src_cid = isset($currencyCidByCode[strtoupper(isset($row["currencies"]["registration"]) ? $row["currencies"]["registration"] : '')]) ? $currencyCidByCode[strtoupper(isset($row["currencies"]["registration"]) ? $row["currencies"]["registration"] : '')] : $cost_cid;
            $ren_src_cid = isset($currencyCidByCode[strtoupper(isset($row["currencies"]["renew"]) ? $row["currencies"]["renew"] : '')]) ? $currencyCidByCode[strtoupper(isset($row["currencies"]["renew"]) ? $row["currencies"]["renew"] : '')] : $cost_cid;
            $tra_src_cid = isset($currencyCidByCode[strtoupper(isset($row["currencies"]["transfer"]) ? $row["currencies"]["transfer"] : '')]) ? $currencyCidByCode[strtoupper(isset($row["currencies"]["transfer"]) ? $row["currencies"]["transfer"] : '')] : $cost_cid;

            $check = Models::$init->db->select()
                                      ->from("tldlist")
                                      ->where("name", "=", $name);

            if ($check->build()) {
                $tld = $check->getAssoc();
                $pid = $tld["id"];

                $reg_price = Products::get_price("register", "tld", $pid);
                $ren_price = Products::get_price("renewal", "tld", $pid);
                $tra_price = Products::get_price("transfer", "tld", $pid);

                $tld_cid = $reg_price["cid"];


                $register_cost = Money::deformatter($api_cost_prices["register"]);
                $renewal_cost  = Money::deformatter($api_cost_prices["renewal"]);
                $transfer_cost = Money::deformatter($api_cost_prices["transfer"]);

                // ExChanges — convert from each price's real source currency
                // (USD for most, TRY for .tr) into the TLD's local price currency.
                $register_cost = Money::exChange($register_cost, $reg_src_cid, $tld_cid);
                $renewal_cost  = Money::exChange($renewal_cost, $ren_src_cid, $tld_cid);
                $transfer_cost = Money::exChange($transfer_cost, $tra_src_cid, $tld_cid);


                $reg_profit = Money::get_discount_amount($register_cost, $profit_rate);
                $ren_profit = Money::get_discount_amount($renewal_cost, $profit_rate);
                $tra_profit = Money::get_discount_amount($transfer_cost, $profit_rate);

                $register_sale = $register_cost + $reg_profit;
                $renewal_sale  = $renewal_cost + $ren_profit;
                $transfer_sale = $transfer_cost + $tra_profit;

                Products::set("domain", $pid, [
                    'paperwork'     => $paperwork,
                    'epp_code'      => $epp_code,
                    'dns_manage'    => $dns_manage,
                    'whois_privacy' => $whois_privacy,
                    'register_cost' => $register_cost,
                    'renewal_cost'  => $renewal_cost,
                    'transfer_cost' => $transfer_cost,
                    'module'        => $module,
                    'max_years'     => $maxPeriod
                ]);

                Models::$init->db->update("prices", [
                    'amount' => $register_sale,
                    'cid'    => $tld_cid,
                ])
                 ->where("id", "=", $reg_price["id"])
                 ->save();


                Models::$init->db->update("prices", [
                    'amount' => $renewal_sale,
                    'cid'    => $tld_cid,
                ])
                 ->where("id", "=", $ren_price["id"])
                 ->save();


                Models::$init->db->update("prices", [
                    'amount' => $transfer_sale,
                    'cid'    => $tld_cid,
                ])
                 ->where("id", "=", $tra_price["id"])
                 ->save();

            } else {

                $tld_cid = $cost_cid;


                $register_cost = Money::deformatter($api_cost_prices["register"]);
                $renewal_cost  = Money::deformatter($api_cost_prices["renewal"]);
                $transfer_cost = Money::deformatter($api_cost_prices["transfer"]);

                // Store the cost in the cost-currency, converting from the real
                // source currency first (no-op when they already match, e.g. USD).
                $register_cost = Money::exChange($register_cost, $reg_src_cid, $tld_cid);
                $renewal_cost  = Money::exChange($renewal_cost, $ren_src_cid, $tld_cid);
                $transfer_cost = Money::exChange($transfer_cost, $tra_src_cid, $tld_cid);


                $reg_profit = Money::get_discount_amount($register_cost, $profit_rate);
                $ren_profit = Money::get_discount_amount($renewal_cost, $profit_rate);
                $tra_profit = Money::get_discount_amount($transfer_cost, $profit_rate);

                $register_sale = $register_cost + $reg_profit;
                $renewal_sale  = $renewal_cost + $ren_profit;
                $transfer_sale = $transfer_cost + $tra_profit;

                $insert = Models::$init->db->insert("tldlist", [
                    'status'        => "inactive",
                    'cdate'         => DateManager::Now(),
                    'name'          => $name,
                    'paperwork'     => $paperwork,
                    'epp_code'      => $epp_code,
                    'dns_manage'    => $dns_manage,
                    'whois_privacy' => $whois_privacy,
                    'currency'      => $tld_cid,
                    'register_cost' => $register_cost,
                    'renewal_cost'  => $renewal_cost,
                    'transfer_cost' => $transfer_cost,
                    'module'        => $module,
                    'max_years'     => $maxPeriod,
                ]);

                if ($insert) {
                    $tld_id = Models::$init->db->lastID();

                    Models::$init->db->insert("prices", [
                        'owner'    => "tld",
                        'owner_id' => $tld_id,
                        'type'     => 'register',
                        'amount'   => $register_sale,
                        'cid'      => $tld_cid,
                        'setup'    => 0,
                    ]);


                    Models::$init->db->insert("prices", [
                        'owner'    => "tld",
                        'owner_id' => $tld_id,
                        'type'     => 'renewal',
                        'amount'   => $renewal_sale,
                        'cid'      => $tld_cid,
                        'setup'    => 0,
                    ]);


                    Models::$init->db->insert("prices", [
                        'owner'    => "tld",
                        'owner_id' => $tld_id,
                        'type'     => 'transfer',
                        'amount'   => $transfer_sale,
                        'cid'      => $tld_cid,
                        'setup'    => 0,
                    ]);
                }

            }


        }


        return true;
    }

    public function getDNAUser()
    {
        $this->set_credentials();

        $response =$this->rememberCache(self::CACHE_KEY_DNA_USER, function () {
            return $this->api->GetResellerDetails();
        }, 180);

        return $response;
    }


    public function rememberCache($key, $function, $ttl = self::DEFAULT_CACHE_TTL)
    {
        // Güvenli bir hash algoritması kullanın
        $keyUtf = preg_replace('/[^A-Za-z0-9\-]/', '',  $key);
        $cache_key = self::CACHE_KEY_PREFIX . substr($keyUtf, 0, 10) . '_' . md5($this->username .'-'. $this->password . '-'.($this->tmode?'test':'') . $key);

        $cache_object = Models::$init->db->select("name,content,updated_at")
                                         ->from(self::CACHE_TABLE)
                                         ->where("name", '=', $cache_key);

        $cache_object = $cache_object->build() ? $cache_object->getAssoc() : false;

        if (!$cache_object || time() > strtotime($cache_object["updated_at"]) + $ttl) {
            $response = $function();

            if (!isset($cache_object["name"])) {
                Models::$init->db->insert(self::CACHE_TABLE, [
                    'name'       => $cache_key,
                    'content'    => base64_encode(serialize($response)),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            } else {
                Models::$init->db->update(self::CACHE_TABLE, [
                    'content'    => base64_encode(serialize($response)),
                    'updated_at' => date('Y-m-d H:i:s'),
                ])
                                 ->where("name", '=', $cache_key)
                                 ->save();
            }
        } else {
            $response = unserialize(base64_decode($cache_object["content"]));
        }
        return $response;
    }

    public function invalidateCache($key)
    {
        $invalidations = [];
        if(is_string($key) ){
            $invalidations[] = $key;
        }elseif (is_array($key)){
            $invalidations = $key;
        }else{
            return false;
        }
        if(count($invalidations) == 0){
            return false;
        }

        foreach ($invalidations as $k => $v) {
             // Mirror the sanitization rememberCache() applies when building the
             // stored name; otherwise the LIKE prefix never matches keys that
             // contain stripped characters (e.g. "_"/".") and nothing is deleted.
             $keyUtf    = preg_replace('/[^A-Za-z0-9\-]/', '', $v);
             $cache_key = self::CACHE_KEY_PREFIX . substr($keyUtf, 0, 10);
             Models::$init->db->delete(self::CACHE_TABLE)->where("name", "LIKE", "{$cache_key}%")->run();
        }

    }

}

Hook::add("PerMinuteCronJob", 1, function () {

    Modules::Load("Registrars", 'DomainNameAPI');
    $module = new DomainNameAPI();
    $module->syncronisation();

});
