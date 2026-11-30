<?php

class AuthController extends ApiController {

    public function loginAction() {
        $protocolType = $this->getRequest()->get('protocol', 'internal');
        $authProvider = $this->getAuthProvider($protocolType);

        if ($authProvider) {
            $result = $authProvider->login();
            if (is_array($result)) {
                $this->setOutput($result);
                
            }
        } else {
            header("HTTP/1.0 400 Bad Request");
            die("Authentication protocol '{$protocolType}' is not supported.");
        }
    }

    public function logoutAction() {
        $protocolType = $this->getRequest()->get('protocol', 'internal');
        $authProvider = $this->getAuthProvider($protocolType);
        
        if ($authProvider) {
            $result = $authProvider->logout();
            $this->setOutput($result);
        }

    }

    protected function getAuthProvider($type) {
        $cleanType = preg_replace('/[^a-zA-Z0-9]/', '', $type);
        $className = 'Billrun_Auth_' . ucfirst($cleanType);

        if (class_exists($className)) {
            return new $className($this->getRequest());
        }

        return null;
    }

    public function optionsAction()
    {
        $allowedProtocols = Billrun_Factory::config()->getConfigValue('auth.protocols', []);
        $options = [];

        foreach ($allowedProtocols as $protocol) {
            $providers = Billrun_Factory::config()->getConfigValue('auth.' . strtolower($protocol), []);
            if (is_array($providers)) {
                foreach ($providers as $provider) {
                    $options[] = [
                        'type' => $protocol,
                        'label' => isset($provider['label']) ? $provider['label'] : $protocol,
                        'name' => isset($provider['name']) ? $provider['name'] : uniqid($protocol . '_'),
                        // credentials: username/password posted to BillRun, redirect: browser goes to the identity provider
                        'flow' => in_array(strtolower($protocol), ['internal', 'ldap']) ? 'credentials' : 'redirect',
                    ];
                }
            }
        }

        $this->setOutput(array(
            'status' => 1,
            'desc' => 'success',
            'details' => array(
                'protocols' => $options
            )
        ));
    }

}