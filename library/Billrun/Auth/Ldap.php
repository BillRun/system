<?php

/**
 * LDAP / Active Directory authentication.
 * Credentials are posted to BillRun's login form, verified by binding to the directory,
 * and the user's directory groups are mapped to BillRun roles.
 *
 * Provider configuration (auth.ldap[]):
 *   name, label             - provider identifier and login-form label
 *   uri                     - ldaps://host:636 or ldap://host:389
 *   servers                 - optional list of per-server overrides (e.g. [{uri: ...}, {uri: ...}]), tried in order when a server is unreachable
 *   start_tls, tls_verify, tls_ca_file, timeout
 *   base_dn                 - where users are searched
 *   user_filter             - search filter, {username} is replaced (escaped)
 *   user_dn_template        - optional direct bind, e.g. uid={username},ou=people,dc=example,dc=com
 *   bind_dn, bind_password  - optional service account used for the user search and for reading groups
 *   group_attribute         - user attribute that lists group DNs (default memberOf)
 *   group_base_dn, group_filter, group_name_attribute - optional group search, {dn} and {username} are replaced
 *   role_mapping            - {group: [roles]} or [{group, roles}], group is a DN or CN (case insensitive)
 *   default_roles           - roles granted to every authenticated user
 *   username_attribute      - optional user attribute to use as the BillRun username
 */
class Billrun_Auth_Ldap extends Billrun_Auth_Abstract
{
    protected $protocolName = 'ldap';

    const DEFAULT_USER_FILTER = '(&(objectClass=person)(|(uid={username})(sAMAccountName={username})(userPrincipalName={username})(mail={username})))';

    /**
     * Exception code for an unreachable server, the next configured server is tried
     */
    const SERVER_DOWN = 1001;

    public function login()
    {
        $params = array_merge($this->request->getRequest(), $this->request->getPost());
        $username = isset($params['username']) ? trim($params['username']) : '';
        $password = isset($params['password']) ? $params['password'] : '';
        unset($params['password']);

        $userData = $this->authenticate($username, $password);
        if ($userData === false || !$this->createVirtualSession($userData)) {
            return array(
                'status' => 0,
                'desc' => 'Incorrect username or password, please try again.',
                'details' => false,
                'input' => $params,
            );
        }

        $user = Billrun_Factory::user();
        return array(
            'status' => 1,
            'desc' => 'success',
            'details' => array(
                'user' => $user->getUsername(),
                'permissions' => $user->getPermissions(),
                'last_login' => $user->getLastLogin(),
                'protocol' => $user->getProtocol(),
            ),
            'input' => $params,
        );
    }

    public function logout()
    {
        $result = $this->performLocalLogout();
        return array(
            'status' => $result ? 1 : 0,
            'desc' => 'success',
            'details' => $result
        );
    }

    /**
     * Verifies the credentials against the directory and resolves the user's roles.
     *
     * @return array|false user data for createVirtualSession, or false on any failure
     */
    public function authenticate($username, $password)
    {
        $providerName = isset($this->config['name']) ? $this->config['name'] : 'unknown';
        if (empty($this->config) || (empty($this->config['uri']) && empty($this->config['servers']))) {
            Billrun_Factory::log("AuthLdap: Missing or invalid configuration for provider '{$providerName}'.", Zend_Log::ERR);
            return false;
        }
        // an empty password results in an unauthenticated (anonymous) bind that "succeeds"
        if ($username === '' || $password === '' || $password === null) {
            Billrun_Factory::log("AuthLdap: Empty username or password for provider '{$providerName}'.", Zend_Log::NOTICE);
            return false;
        }

        foreach ($this->getServerConfigs() as $config) {
            $connection = $this->getConnection();
            try {
                $connection->connect($config);
                $user = $this->bindUser($connection, $config, $username, $password);
                if ($user === false) {
                    return false;
                }
                $groups = $this->getUserGroups($connection, $config, $user, $username);
                $roles = $this->mapGroupsToRoles($groups);
                Billrun_Factory::log("AuthLdap: User '{$username}' authenticated via '{$providerName}' ({$config['uri']}) with roles [" . implode(',', $roles) . "].", Zend_Log::INFO);
                return [
                    'username' => $this->getBillrunUsername($user, $username),
                    'roles'    => $roles,
                    'protocol' => 'Ldap',
                    'provider' => $providerName,
                ];
            } catch (Throwable $e) {
                // message only - a trace may contain the password as an argument
                Billrun_Factory::log("AuthLdap: Error for user '{$username}' via '{$providerName}' ({$config['uri']}): " . $e->getMessage(), Zend_Log::ERR);
                if ($e->getCode() !== static::SERVER_DOWN) {
                    return false;
                }
            } finally {
                $connection->close();
            }
        }
        return false;
    }

    protected function getConnection()
    {
        return new Billrun_Auth_Ldap_Connection();
    }

    /**
     * @return array one provider configuration per server, in the order they should be tried
     */
    protected function getServerConfigs()
    {
        if (empty($this->config['servers'])) {
            return [$this->config];
        }
        $ret = [];
        foreach ($this->config['servers'] as $server) {
            $ret[] = array_merge($this->config, $server);
        }
        return $ret;
    }

    /**
     * Throws SERVER_DOWN when the server cannot be reached, so the next server is tried.
     */
    protected function assertServerUp($connection)
    {
        if ($connection->isServerDown()) {
            throw new Exception("Server unreachable: " . $connection->getError(), static::SERVER_DOWN);
        }
    }

    /**
     * Binds as the user, either directly (user_dn_template) or by search-then-bind.
     *
     * @return array|false the user entry ['dn' => ..., 'attributes' => [...]]
     */
    protected function bindUser($connection, $config, $username, $password)
    {
        if (!empty($config['user_dn_template'])) {
            $dn = str_replace('{username}', static::escapeDn($username), $config['user_dn_template']);
            if (!$connection->bind($dn, $password)) {
                $this->assertServerUp($connection);
                Billrun_Factory::log("AuthLdap: Bind failed for '{$dn}': " . $connection->getError(), Zend_Log::NOTICE);
                return false;
            }
            $this->bindServiceAccount($connection, $config);
            $entries = $connection->search($dn, '(objectClass=*)', $this->getUserAttributes($config));
            return !empty($entries) ? $entries[0] : ['dn' => $dn, 'attributes' => []];
        }

        if (!$this->bindServiceAccount($connection, $config, true)) {
            $this->assertServerUp($connection);
            throw new Exception("Service bind failed: " . $connection->getError());
        }

        $filterTemplate = !empty($config['user_filter']) ? $config['user_filter'] : static::DEFAULT_USER_FILTER;
        $filter = str_replace('{username}', static::escapeFilter($username), $filterTemplate);
        $entries = $connection->search($config['base_dn'], $filter, $this->getUserAttributes($config));
        if ($entries === false) {
            throw new Exception("User search failed: " . $connection->getError());
        }
        if (count($entries) !== 1) {
            Billrun_Factory::log("AuthLdap: User search for '{$username}' returned " . count($entries) . " entries.", Zend_Log::NOTICE);
            return false;
        }

        $user = $entries[0];
        if (!$connection->bind($user['dn'], $password)) {
            Billrun_Factory::log("AuthLdap: Bind failed for '{$user['dn']}': " . $connection->getError(), Zend_Log::NOTICE);
            return false;
        }
        // users are often not allowed to read group membership - continue with the service account when there is one
        $this->bindServiceAccount($connection, $config);
        return $user;
    }

    /**
     * Binds with the configured service account.
     *
     * @param boolean $anonymous bind anonymously when no service account is configured
     * @return boolean false when the bind failed (true when nothing was done)
     */
    protected function bindServiceAccount($connection, $config, $anonymous = false)
    {
        if (empty($config['bind_dn'])) {
            return $anonymous ? $connection->bind() : true;
        }
        $bindPassword = isset($config['bind_password']) ? $config['bind_password'] : null;
        return $connection->bind($config['bind_dn'], $bindPassword);
    }

    protected function getUserAttributes($config)
    {
        $attributes = [$this->getGroupAttribute($config)];
        if (!empty($config['username_attribute'])) {
            $attributes[] = $config['username_attribute'];
        }
        return $attributes;
    }

    protected function getGroupAttribute($config)
    {
        return strtolower(!empty($config['group_attribute']) ? $config['group_attribute'] : 'memberOf');
    }

    /**
     * @return array group DNs / names the user belongs to
     */
    protected function getUserGroups($connection, $config, $user, $username)
    {
        if (!empty($config['group_filter'])) {
            $baseDn = !empty($config['group_base_dn']) ? $config['group_base_dn'] : $config['base_dn'];
            $nameAttribute = strtolower(!empty($config['group_name_attribute']) ? $config['group_name_attribute'] : 'cn');
            $filter = str_replace(
                ['{dn}', '{username}'],
                [static::escapeFilter($user['dn']), static::escapeFilter($username)],
                $config['group_filter']
            );
            $entries = $connection->search($baseDn, $filter, [$nameAttribute]);
            if ($entries === false) {
                throw new Exception("Group search failed: " . $connection->getError());
            }
            $groups = [];
            foreach ($entries as $entry) {
                $groups[] = $entry['dn'];
                if (!empty($entry['attributes'][$nameAttribute])) {
                    $groups = array_merge($groups, $entry['attributes'][$nameAttribute]);
                }
            }
            return $groups;
        }

        $groupAttribute = $this->getGroupAttribute($config);
        return isset($user['attributes'][$groupAttribute]) ? $user['attributes'][$groupAttribute] : [];
    }

    /**
     * Maps directory groups to BillRun roles. A group matches a mapping entry by full DN or by its CN.
     */
    protected function mapGroupsToRoles($groups)
    {
        $candidates = [];
        foreach ($groups as $group) {
            $candidates[] = strtolower(trim($group));
            if (preg_match('/^\s*cn=((?:\\\\.|[^,])+)/i', $group, $matches)) {
                $candidates[] = strtolower(trim($matches[1]));
            }
        }

        $roles = isset($this->config['default_roles']) ? (array) $this->config['default_roles'] : [];
        foreach ($this->getRoleMapping() as $group => $groupRoles) {
            if (in_array(strtolower(trim($group)), $candidates, true)) {
                $roles = array_merge($roles, (array) $groupRoles);
            }
        }
        return array_values(array_unique($roles));
    }

    /**
     * Supports both {group: roles} and [{group, roles}] (the latter is safer for DB-stored config keys).
     */
    protected function getRoleMapping()
    {
        $mapping = isset($this->config['role_mapping']) ? $this->config['role_mapping'] : [];
        $ret = [];
        foreach ($mapping as $key => $value) {
            if (is_array($value) && isset($value['group'])) {
                $ret[$value['group']] = isset($value['roles']) ? $value['roles'] : [];
            } else {
                $ret[$key] = $value;
            }
        }
        return $ret;
    }

    protected function getBillrunUsername($user, $username)
    {
        if (!empty($this->config['username_attribute'])) {
            $attribute = strtolower($this->config['username_attribute']);
            if (!empty($user['attributes'][$attribute][0])) {
                return $user['attributes'][$attribute][0];
            }
        }
        return $username;
    }

    /**
     * RFC 4515 filter value escaping
     */
    public static function escapeFilter($value)
    {
        if (function_exists('ldap_escape')) {
            return ldap_escape($value, '', LDAP_ESCAPE_FILTER);
        }
        return str_replace(['\\', '*', '(', ')', "\0"], ['\\5c', '\\2a', '\\28', '\\29', '\\00'], $value);
    }

    /**
     * RFC 4514 DN value escaping
     */
    public static function escapeDn($value)
    {
        if (function_exists('ldap_escape')) {
            return ldap_escape($value, '', LDAP_ESCAPE_DN);
        }
        $escaped = str_replace(
            ['\\', ',', '+', '"', '<', '>', ';', '=', "\0"],
            ['\\5c', '\\2c', '\\2b', '\\22', '\\3c', '\\3e', '\\3b', '\\3d', '\\00'],
            $value
        );
        if (isset($escaped[0]) && ($escaped[0] === ' ' || $escaped[0] === '#')) {
            $escaped = '\\' . bin2hex($escaped[0]) . substr($escaped, 1);
        }
        if (substr($escaped, -1) === ' ') {
            $escaped = substr($escaped, 0, -1) . '\\20';
        }
        return $escaped;
    }
}
