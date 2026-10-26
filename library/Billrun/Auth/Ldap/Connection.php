<?php

/**
 * Thin wrapper around the native ldap_* functions, so the LDAP auth protocol can be unit tested with a mock.
 */
class Billrun_Auth_Ldap_Connection
{

    protected $link = null;

    /**
     * Opens a connection to the directory (no network traffic until the first bind).
     *
     * @param array $config provider configuration (uri, start_tls, tls_verify, tls_ca_file, timeout)
     * @throws Exception when the connection cannot be initialized
     */
    public function connect($config)
    {
        if (!extension_loaded('ldap')) {
            throw new Exception("PHP ldap extension is not loaded");
        }

        // TLS options are global and must be set before connecting
        if (isset($config['tls_verify']) && !$config['tls_verify']) {
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_NEVER);
        } else {
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
        }
        if (!empty($config['tls_ca_file'])) {
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $config['tls_ca_file']);
        }

        $this->link = ldap_connect($config['uri']);
        if ($this->link === false) {
            throw new Exception("Invalid LDAP uri '{$config['uri']}'");
        }

        $timeout = isset($config['timeout']) ? (int) $config['timeout'] : 5;
        ldap_set_option($this->link, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($this->link, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($this->link, LDAP_OPT_NETWORK_TIMEOUT, $timeout);
        ldap_set_option($this->link, LDAP_OPT_TIMELIMIT, $timeout);

        if (!empty($config['start_tls']) && !@ldap_start_tls($this->link)) {
            throw new Exception("StartTLS failed: " . $this->getError());
        }
    }

    /**
     * @return boolean true when the bind succeeded
     */
    public function bind($dn = null, $password = null)
    {
        return @ldap_bind($this->link, $dn, $password);
    }

    /**
     * Runs a subtree search and returns the entries as a normalized array:
     * [['dn' => string, 'attributes' => ['lowercased_attr' => [values...]]], ...]
     *
     * @return array|false false on search failure
     */
    public function search($baseDn, $filter, $attributes = [])
    {
        $result = @ldap_search($this->link, $baseDn, $filter, $attributes);
        if ($result === false) {
            return false;
        }
        $entries = ldap_get_entries($this->link, $result);
        $ret = [];
        for ($i = 0; $i < $entries['count']; $i++) {
            $attrs = [];
            foreach ($entries[$i] as $key => $value) {
                if (is_string($key) && is_array($value)) {
                    unset($value['count']);
                    $attrs[strtolower($key)] = array_values($value);
                }
            }
            $ret[] = ['dn' => $entries[$i]['dn'], 'attributes' => $attrs];
        }
        return $ret;
    }

    /**
     * @return boolean true when the last operation failed because the server could not be reached
     */
    public function isServerDown()
    {
        // -1 is LDAP_SERVER_DOWN ("Can't contact LDAP server")
        return $this->link && ldap_errno($this->link) === -1;
    }

    public function getError()
    {
        if (!$this->link) {
            return 'not connected';
        }
        $error = ldap_errno($this->link) . ': ' . ldap_error($this->link);
        // e.g. TLS certificate verification details
        if (@ldap_get_option($this->link, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diagnostic) && !empty($diagnostic)) {
            $error .= " ({$diagnostic})";
        }
        return $error;
    }

    public function close()
    {
        if ($this->link) {
            @ldap_unbind($this->link);
            $this->link = null;
        }
    }
}
