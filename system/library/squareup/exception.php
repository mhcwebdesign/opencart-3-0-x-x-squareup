<?php

namespace Squareup;

class Exception extends \Exception {
    const ERR_CODE_ACCESS_TOKEN_REVOKED = 'ACCESS_TOKEN_REVOKED';
    const ERR_CODE_ACCESS_TOKEN_EXPIRED = 'ACCESS_TOKEN_EXPIRED';

    private $config;
    private $log;
    private $language;
    private $errors;
    private $isCurlError;
    private $httpStatus;

    private $overrideFields = array(
        'billing_address.country',
        'shipping_address.country',
        'email_address',
        'phone_number'
    );

    public function __construct($registry, $errors, $is_curl_error = false, $http_status = 0) {
        $this->errors = $errors;
        $this->isCurlError = $is_curl_error;
        $this->httpStatus = $http_status;
        $this->config = $registry->get('config');
        $this->log = $registry->get('log');
        $this->language = $registry->get('language');

        $message = $this->concatErrors();

        if ($this->config->get('config_error_log')) {
            $this->log->write('Square API error (HTTP ' . $http_status . ')');
        }

        parent::__construct($message);
    }

    public function isCurlError() {
        return $this->isCurlError;
    }

    public function isDefinitiveCheckoutDecline() {
        if ($this->httpStatus !== 400 || !is_array($this->errors) || count($this->errors) !== 1) {
            return false;
        }
        return in_array($this->errors[0]['code'] ?? '', array(
            'GENERIC_DECLINE', 'INSUFFICIENT_FUNDS', 'CVV_FAILURE', 'ADDRESS_VERIFICATION_FAILURE',
            'EXPIRATION_FAILURE', 'CARD_EXPIRED'
        ), true);
    }

    public function isAccessTokenRevoked() {
        return $this->errorCodeExists(self::ERR_CODE_ACCESS_TOKEN_REVOKED);
    }

    public function isAccessTokenExpired() {
        return $this->errorCodeExists(self::ERR_CODE_ACCESS_TOKEN_EXPIRED);
    }

    protected function errorCodeExists($code) {
        if (is_array($this->errors)) {
            foreach ($this->errors as $error) {
                if (($error['code'] ?? '') === $code) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function overrideError($field) {
        return $this->language->get('squareup_override_error_' . $field);
    }

    protected function parseError($error) {
        if (!empty($error['field']) && in_array($error['field'], $this->overrideFields)) {
            return $this->overrideError($error['field']);
        }

        $message = $error['detail'] ?? 'Square API request failed';

        if (!empty($error['field'])) {
            $message .= sprintf($this->language->get('squareup_error_field'), $error['field']);
        }

        return $message;
    }

    protected function concatErrors() {
        $messages = array();

        if (is_array($this->errors)) {
            foreach ($this->errors as $error) {
                $messages[] = $this->parseError($error);
            }
        } else {
            $messages[] = $this->errors;
        }

        return implode(' ', $messages);
    }
}
