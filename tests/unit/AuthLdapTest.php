<?php

/**
 * In-memory directory used instead of a real LDAP server.
 */
class FakeLdapConnection extends Billrun_Auth_Ldap_Connection
{
    public $passwords = [];    // dn => password
    public $entries = [];      // list of ['dn' => ..., 'attributes' => [...]]
    public $groupEntries = null;
    public $downUris = [];     // uris that cannot be reached
    public $uri = null;
    public $boundAs = false;
    public $binds = [];
    public $searches = [];     // [filter, bound dn]
    public $closed = false;

    public function connect($config)
    {
        $this->uri = $config['uri'];
    }

    public function bind($dn = null, $password = null)
    {
        if ($this->isServerDown()) {
            return false;
        }
        $this->binds[] = $dn;
        if ($dn === null) {
            $this->boundAs = null;
            return true;
        }
        if (array_key_exists($dn, $this->passwords) && $this->passwords[$dn] === $password) {
            $this->boundAs = $dn;
            return true;
        }
        return false;
    }

    public function search($baseDn, $filter, $attributes = [])
    {
        $this->searches[] = [$filter, $this->boundAs];
        if ($this->groupEntries !== null && strpos($filter, 'member=') !== false) {
            return $this->groupEntries;
        }
        if ($filter === '(objectClass=*)') {
            return array_values(array_filter($this->entries, function ($e) use ($baseDn) {
                return $e['dn'] === $baseDn;
            }));
        }
        return $this->entries;
    }

    public function isServerDown()
    {
        return in_array($this->uri, $this->downUris);
    }

    public function getError()
    {
        return $this->isServerDown() ? "-1: Can't contact LDAP server" : '49: Invalid credentials';
    }

    public function close()
    {
        $this->closed = true;
    }
}

class TestableLdapAuth extends Billrun_Auth_Ldap
{
    public $directory;
    public $connections = [];

    public function __construct($config, $directory)
    {
        $this->config = $config;
        $this->directory = $directory;
    }

    protected function getConnection()
    {
        // a fresh connection per server, sharing the same directory data
        $connection = clone $this->directory;
        $this->connections[] = $connection;
        return $connection;
    }
}

class AuthLdapTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    protected $aliceDn = 'uid=alice,ou=people,dc=example,dc=com';
    protected $serviceDn = 'cn=svc,dc=example,dc=com';

    protected function getConfig($overrides = [])
    {
        return array_merge([
            'name' => 'corp',
            'label' => 'Corporate LDAP',
            'uri' => 'ldap://localhost',
            'base_dn' => 'dc=example,dc=com',
            'bind_dn' => $this->serviceDn,
            'bind_password' => 'svcpass',
            'role_mapping' => [
                'cn=billrun-admins,ou=groups,dc=example,dc=com' => ['admin'],
                'billrun-readers' => ['read'],
            ],
        ], $overrides);
    }

    protected function getDirectory($groups = ['cn=billrun-admins,ou=groups,dc=example,dc=com'])
    {
        $directory = new FakeLdapConnection();
        $directory->passwords = [
            $this->serviceDn => 'svcpass',
            $this->aliceDn => 'secret',
        ];
        $directory->entries = [
            ['dn' => $this->aliceDn, 'attributes' => ['memberof' => $groups, 'mail' => ['alice@example.com']]],
        ];
        return $directory;
    }

    public function testSuccessfulLoginMapsRolesByDnAndCn()
    {
        $auth = new TestableLdapAuth($this->getConfig(), $this->getDirectory([
            'CN=BillRun-Admins,OU=Groups,DC=example,DC=com',
            'cn=billrun-readers,ou=groups,dc=example,dc=com',
            'cn=other,ou=groups,dc=example,dc=com',
        ]));
        $user = $auth->authenticate('alice', 'secret');

        $this->assertNotFalse($user);
        $this->assertEquals('alice', $user['username']);
        $this->assertEqualsCanonicalizing(['admin', 'read'], $user['roles']);
        $this->assertEquals('Ldap', $user['protocol']);
        $this->assertEquals('corp', $user['provider']);
        // service search, user bind, back to the service account
        $this->assertEquals([$this->serviceDn, $this->aliceDn, $this->serviceDn], $auth->connections[0]->binds);
        $this->assertTrue($auth->connections[0]->closed);
    }

    public function testEmptyPasswordIsRejectedWithoutBinding()
    {
        $auth = new TestableLdapAuth($this->getConfig(), $this->getDirectory());

        $this->assertFalse($auth->authenticate('alice', ''));
        $this->assertFalse($auth->authenticate('alice', null));
        $this->assertFalse($auth->authenticate('', 'secret'));
        $this->assertEmpty($auth->connections);
    }

    public function testWrongPasswordIsRejected()
    {
        $auth = new TestableLdapAuth($this->getConfig(), $this->getDirectory());
        $this->assertFalse($auth->authenticate('alice', 'wrong'));
        $this->assertTrue($auth->connections[0]->closed);
    }

    public function testFailedServiceBindIsRejected()
    {
        $auth = new TestableLdapAuth($this->getConfig(['bind_password' => 'bad']), $this->getDirectory());
        $this->assertFalse($auth->authenticate('alice', 'secret'));
    }

    public function testMissingConfigIsRejected()
    {
        $auth = new TestableLdapAuth(['name' => 'corp'], $this->getDirectory());
        $this->assertFalse($auth->authenticate('alice', 'secret'));
    }

    public function testNoOrMultipleSearchMatchesAreRejected()
    {
        $directory = $this->getDirectory();
        $directory->entries = [];
        $auth = new TestableLdapAuth($this->getConfig(), $directory);
        $this->assertFalse($auth->authenticate('alice', 'secret'));

        $directory = $this->getDirectory();
        $directory->entries[] = ['dn' => 'uid=alice2,ou=people,dc=example,dc=com', 'attributes' => []];
        $auth = new TestableLdapAuth($this->getConfig(), $directory);
        $this->assertFalse($auth->authenticate('alice', 'secret'));
    }

    public function testUsernameIsEscapedInFilter()
    {
        $directory = $this->getDirectory();
        $directory->entries = [];
        $auth = new TestableLdapAuth($this->getConfig(['user_filter' => '(uid={username})']), $directory);
        $auth->authenticate('*)(uid=*', 'secret');

        $this->assertEquals('(uid=\\2a\\29\\28uid=\\2a)', $auth->connections[0]->searches[0][0]);
    }

    public function testNoMappedRolesReturnsEmptyRoles()
    {
        $auth = new TestableLdapAuth($this->getConfig(), $this->getDirectory(['cn=other,ou=groups,dc=example,dc=com']));
        $user = $auth->authenticate('alice', 'secret');

        // createVirtualSession() refuses users without roles
        $this->assertNotFalse($user);
        $this->assertEmpty($user['roles']);
    }

    public function testDefaultRolesAndListStyleMapping()
    {
        $config = $this->getConfig([
            'default_roles' => ['read'],
            'role_mapping' => [['group' => 'billrun-admins', 'roles' => ['admin']]],
        ]);
        $auth = new TestableLdapAuth($config, $this->getDirectory());
        $user = $auth->authenticate('alice', 'secret');

        $this->assertEqualsCanonicalizing(['read', 'admin'], $user['roles']);
    }

    public function testDirectBindWithDnTemplate()
    {
        $config = $this->getConfig([
            'user_dn_template' => 'uid={username},ou=people,dc=example,dc=com',
            'bind_dn' => null,
            'bind_password' => null,
        ]);
        $auth = new TestableLdapAuth($config, $this->getDirectory());
        $user = $auth->authenticate('alice', 'secret');

        $this->assertNotFalse($user);
        $this->assertEquals(['admin'], $user['roles']);
        $this->assertEquals([$this->aliceDn], $auth->connections[0]->binds);
    }

    public function testDnTemplateEscapesUsername()
    {
        $config = $this->getConfig(['user_dn_template' => 'uid={username},ou=people,dc=example,dc=com']);
        $auth = new TestableLdapAuth($config, $this->getDirectory());
        $auth->authenticate('a,b=c', 'secret');

        $this->assertEquals('uid=a\\2cb\\3dc,ou=people,dc=example,dc=com', strtolower($auth->connections[0]->binds[0]));
    }

    public function testGroupSearchUsesServiceAccountAndUsernameAttribute()
    {
        $directory = $this->getDirectory([]);
        $directory->groupEntries = [
            ['dn' => 'cn=billrun-readers,ou=groups,dc=example,dc=com', 'attributes' => ['cn' => ['billrun-readers']]],
        ];
        $auth = new TestableLdapAuth($this->getConfig([
            'group_filter' => '(&(objectClass=groupOfNames)(member={dn}))',
            'username_attribute' => 'mail',
        ]), $directory);
        $user = $auth->authenticate('alice', 'secret');

        $this->assertEquals(['read'], $user['roles']);
        $this->assertEquals('alice@example.com', $user['username']);
        $groupSearch = end($auth->connections[0]->searches);
        $this->assertEquals('(&(objectClass=groupOfNames)(member=' . $this->aliceDn . '))', $groupSearch[0]);
        $this->assertEquals($this->serviceDn, $groupSearch[1], 'groups are read with the service account');
    }

    public function testFailoverToNextServerWhenUnreachable()
    {
        $directory = $this->getDirectory();
        $directory->downUris = ['ldap://dc1'];
        $auth = new TestableLdapAuth($this->getConfig([
            'servers' => [['uri' => 'ldap://dc1'], ['uri' => 'ldap://dc2']],
        ]), $directory);
        $user = $auth->authenticate('alice', 'secret');

        $this->assertNotFalse($user);
        $this->assertCount(2, $auth->connections);
        $this->assertEquals('ldap://dc2', $auth->connections[1]->uri);
        $this->assertTrue($auth->connections[0]->closed);
    }

    public function testNoFailoverOnWrongPassword()
    {
        $auth = new TestableLdapAuth($this->getConfig([
            'servers' => [['uri' => 'ldap://dc1'], ['uri' => 'ldap://dc2']],
        ]), $this->getDirectory());

        $this->assertFalse($auth->authenticate('alice', 'wrong'));
        $this->assertCount(1, $auth->connections);
    }

    public function testAllServersDownIsRejected()
    {
        $directory = $this->getDirectory();
        $directory->downUris = ['ldap://dc1', 'ldap://dc2'];
        $auth = new TestableLdapAuth($this->getConfig([
            'servers' => [['uri' => 'ldap://dc1'], ['uri' => 'ldap://dc2']],
        ]), $directory);

        $this->assertFalse($auth->authenticate('alice', 'secret'));
        $this->assertCount(2, $auth->connections);
    }
}
