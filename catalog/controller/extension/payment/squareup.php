<?php

class ControllerExtensionPaymentSquareup extends Controller {

	public function index() {
		$this->load->language('extension/payment/squareup');

		$data['action'] = $this->url->link('extension/payment/squareup/checkout', '', true);
		$data['squareup_payment_status'] = $this->url->link('extension/payment/squareup/paymentStatus', '', true);
		$data['text_squareup_check'] = $this->language->get('text_squareup_check');
		$data['text_squareup_reload'] = $this->language->get('text_squareup_reload');
		$data['error_squareup_verify'] = $this->language->get('error_squareup_verify');
		$data['squareup_status_available'] = false;
        
		if ($this->config->get('payment_squareup_enable_sandbox')) {
			$data['sandbox_message'] = $this->language->get('warning_test_mode');
		} else {
			$data['sandbox_message'] = '';
		}

		if ($this->config->get('payment_squareup_quick_pay')) {
			return $this->load->view('extension/payment/squareup', $data);
		}
		$this->response->addHeader('Cache-Control: no-store');

		if ($this->config->get('payment_squareup_enable_sandbox')) {
			$data['application_id'] = $this->config->get('payment_squareup_sandbox_client_id');
			$data['location_id'] = $this->config->get('payment_squareup_sandbox_location_id');
		} else {
			$data['application_id'] = $this->config->get('payment_squareup_client_id');
			$data['location_id'] = $this->config->get('payment_squareup_location_id');
		}
		$data['squareup_process_payment'] = $this->url->link('extension/payment/squareup/processPayment', '', true);
		if ($this->config->get('payment_squareup_delay_capture')) {
			$data['text_payment'] = $this->language->get('text_authorize');
		} else {
			$data['text_payment'] = $this->language->get('text_capture');
		}

		$theme = $this->config->get('theme_' . $this->config->get('config_theme') . '_directory');
		if (!empty($theme) && file_exists(DIR_TEMPLATE . $theme . '/stylesheet/squareup.css')) {
			$this->document->addStyle('catalog/view/theme/' . $theme . '/stylesheet/squareup.css');
		} else {
			$this->document->addStyle('catalog/view/theme/default/stylesheet/squareup.css');
		}

		try {
			$this->attempts()->verifyStorage();
			$order_info = $this->checkoutOrder();
			if (!$order_info) {
				throw new \RuntimeException('No Square checkout order');
			}
			$checkout = $this->findCheckout(true);
			$attempt = $this->attempts()->get($checkout['current_attempt_id']);
			if ($attempt && $attempt['state'] === 'finalised' && $this->ownsAttempt($attempt, $order_info)
				&& $this->attempts()->cartWasCleared($attempt)) {
				$this->attempts()->releaseCheckout($checkout['checkout_id'], $attempt['attempt_id']);
				$checkout = $this->findCheckout(true);
				$attempt = $this->attempts()->get($checkout['current_attempt_id']);
			}
			if (($attempt && $attempt['blocking_order_id'] !== null)
				|| (int)$order_info['order_status_id']
				|| $this->attempts()->forOrder($order_info['store_id'], $order_info['order_id'])
				|| $this->attempts()->historicalPayment($order_info['order_id'])) {
				$data['squareup_status_available'] = true;
				$data['squareup_checkout_error'] = $data['error_squareup_verify'];
				return $this->load->view('extension/payment/squareup_iframe', $data);
			}
			$details = $this->checkoutDetails($order_info);
			$data['squareup_form'] = $this->formBinding($checkout, $order_info, $details);
		} catch (\Throwable $failure) {
			$data['squareup_checkout_error'] = $this->language->get('error_squareup_unavailable');
			return $this->load->view('extension/payment/squareup_iframe', $data);
		}

		$data['given_name'] = $order_info['payment_firstname'];
		$data['family_name'] = $order_info['payment_lastname'];
		$data['email'] = $order_info['email'];
		$data['phone'] = $this->squareup->phoneFormat($order_info['telephone'], $order_info['payment_iso_code_2']);
		$data['address_line_1'] = $order_info['payment_address_1'];
		$data['address_line_2'] = $order_info['payment_address_2'];
		$data['address_line_3'] = '';
		$data['city'] = $order_info['payment_city'];
		$data['state'] = $order_info['payment_zone'];
		$data['postal_code'] = $order_info['payment_postcode'];
		$data['country_code'] = $order_info['payment_iso_code_2'];
		$data['is_sandbox'] = $this->config->get('payment_squareup_enable_sandbox');
		$data['currency'] = $details['currency'];
		$data['amount'] = $details['amount'];
		$data['intent'] = $details['intent'];

		$csp = $this->config->get('payment_squareup_content_security');
		$csp = str_replace("\r", "", str_replace("\n", "", $csp));

		$this->response->addHeader("Content-Security-Policy: " . $csp);

		return $this->load->view('extension/payment/squareup_iframe', $data);
	}


	// for QuickPay only
	public function checkout() {
		$this->load->language('extension/payment/squareup');

		if (!$this->config->get('payment_squareup_status') || !$this->config->get('payment_squareup_quick_pay')) {
			$this->paymentJson(array('error' => $this->language->get('error_squareup_reload'), 'reload' => true));
			return;
		}
		try {
			$order = $this->checkoutOrder();
			$checkout = $this->findCheckout();
			$attempt = $checkout ? $this->attempts()->get($checkout['current_attempt_id']) : array();
			if (!$order || ($attempt && $attempt['blocking_order_id'] !== null)
				|| $this->attempts()->forOrder($order['store_id'], $order['order_id'])) {
				$this->paymentJson(array('error' => $this->language->get('error_squareup_verify')));
				return;
			}
		} catch (\Throwable $failure) {
			$this->paymentJson(array('error' => $this->language->get('error_squareup_unavailable')));
			return;
		}

		$this->load->model('extension/payment/squareup');
		$this->load->model('checkout/order');
		$this->load->model('localisation/country');

		$this->load->library('squareup');

		if(!isset($this->session->data['order_id'])) {
			return false;
		}

		$order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);

		unset($this->session->data['squareup_payment_link']);
		unset($this->session->data['squareup_payment_ip']);
		unset($this->session->data['squareup_payment_user_agent']);

		$json = array();

		try {
			$billing_address = $this->model_extension_payment_squareup->getBillingAddress($order_info);
			list($amount,$currency) = $this->model_extension_payment_squareup->getAmountAndCurrency($order_info['total']);

			if ($this->config->get('payment_squareup_enable_sandbox')) {
				$access_token = $this->config->get('payment_squareup_sandbox_token');
			} else {
				$access_token = $this->config->get('payment_squareup_access_token');
			}

			$redirect_url = $this->url->link('extension/payment/squareup/success', '', true);
			$email = $order_info['email'];
			$phone = $this->squareup->phoneFormat($order_info['telephone'], $order_info['payment_iso_code_2']);
			$item_summary = $this->language->get('text_order_id').'='.$order_info['order_id'];

			// use new Square quick_pay
			$result = $this->squareup->createPaymentLink($access_token, $amount, $currency, $redirect_url, $billing_address, $email, $phone, $item_summary);

			$json['payment_link'] = $result['payment_link']['long_url'];

			if (isset($this->request->server['HTTP_USER_AGENT'])) {
				$user_agent = $this->request->server['HTTP_USER_AGENT'];
			} else {
				$user_agent = '';
			}

			if (isset($this->request->server['REMOTE_ADDR'])) {
				$ip = $this->request->server['REMOTE_ADDR'];
			} else {
				$ip = '';
			}

			$this->session->data['squareup_payment_link'] = $result;
			$this->session->data['squareup_payment_ip'] = $order_info['ip'];
			$this->session->data['squareup_payment_user_agent'] = $order_info['user_agent'];


		} catch (\Squareup\Exception $e) {
			if ($e->isCurlError()) {
				$json['error'] = $this->language->get('text_token_issue_customer_error');
			} else if ($e->isAccessTokenRevoked()) {
				// Send reminder e-mail to store admin to refresh the token
				$this->model_extension_payment_squareup->tokenRevokedEmail();

				$json['error'] = $this->language->get('text_token_issue_customer_error');
			} else if ($e->isAccessTokenExpired()) {
				// Send reminder e-mail to store admin to refresh the token
				$this->model_extension_payment_squareup->tokenExpiredEmail();

				$json['error'] = $this->language->get('text_token_issue_customer_error');
			} else {
				$json['error'] = $e->getMessage();
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}


	// for QuickPay only
    public function success() {
		$this->load->language('extension/payment/squareup');
		$this->load->library('squareup');
		if (empty($this->session->data['squareup_payment_link'])) {
			$this->session->data['error'] = $this->language->get('error_missing_payment_link');
			$this->response->redirect($this->url->link('checkout/checkout', '', true));
		}

		$square_payment_link = $this->session->data['squareup_payment_link'];
		if ($this->config->get('payment_squareup_enable_sandbox')) {
			$access_token = $this->config->get('payment_squareup_sandbox_token');
		} else {
			$access_token = $this->config->get('payment_squareup_access_token');
		}
		if (!isset($square_payment_link['payment_link']['order_id'])) {
			$this->response->redirect($this->url->link('checkout/checkout', '', true));
		}

		$order_id = $square_payment_link['payment_link']['order_id'];
		$order = $this->squareup->retrieveOrder($access_token,$order_id);
		if (!isset($order['order']['tenders'][0]['id'])) {
			$this->session->data['error'] = $this->language->get('error_missing_order_tender_id');
			$this->response->redirect($this->url->link('checkout/checkout', '', true));
		}

		$payment_id = $order['order']['tenders'][0]['id'];
		$payment = $this->squareup->getPayment($access_token,$payment_id);
		if (!isset($payment['payment']['status'])) {
			$this->session->data['error'] = $this->language->get('error_missing_payment_status');
			$this->response->redirect($this->url->link('checkout/checkout', '', true));
		}
		$status = $payment['payment']['status'];
		if ($status != 'COMPLETED' && $status != 'PENDING' && $status != 'APPROVED') {
			$this->session->data['error'] = str_replace('%1',$status,$this->language->get('error_payment_status'));
			$this->response->redirect($this->url->link('checkout/checkout', '', true));
		}

		// update OpenCart order history
		$this->load->model('checkout/order');
		if ($status=='PENDING') {
			$order_status_id = $this->config->get('config_order_status_id');
		} elseif ($status=='APPROVED') {
			$order_status_id = $this->config->get('payment_squareup_status_authorized');
		} else {
			$order_status_id = $this->config->get('payment_squareup_status_captured');
		}
		$this->model_checkout_order->addOrderHistory($this->session->data['order_id'], $order_status_id);

		// add squareup payment details to database
		$user_agent = $this->session->data['squareup_payment_user_agent'];
		$ip = $this->session->data['squareup_payment_ip'];
		$this->load->model('extension/payment/squareup');
		$this->model_extension_payment_squareup->addPayment($payment, $this->config->get('payment_squareup_merchant_id'), $this->session->data['order_id'], $user_agent, $ip);

		$this->response->redirect($this->url->link('checkout/success', '', true));
	}


	public function processPayment() {
		$this->load->language('extension/payment/squareup');
		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST'
			|| !$this->config->get('payment_squareup_status') || $this->config->get('payment_squareup_quick_pay')) {
			$this->paymentJson(array('error' => $this->language->get('error_squareup_reload')));
			return;
		}

		try {
			$order = $this->checkoutOrder();
			$checkout = $this->findCheckout();
			$form = $this->request->post['squareup_form'] ?? '';
			if (!$checkout || !$order || !is_string($form)) {
				$this->paymentJson(array('error' => $this->language->get('error_squareup_reload'), 'reload' => true));
				return;
			}

			$attempt = $this->attempts()->get($checkout['current_attempt_id']);
			if (($attempt && $attempt['blocking_order_id'] !== null)
				|| (int)$order['order_status_id']
				|| $this->attempts()->forOrder($order['store_id'], $order['order_id'])
				|| $this->attempts()->historicalPayment($order['order_id'])) {
				$this->paymentJson($this->paymentResult($attempt, $order));
				return;
			}

			$details = $this->checkoutDetails($order);
			if (!hash_equals($this->formBinding($checkout, $order, $details), $form)) {
				$this->paymentJson(array('error' => $this->language->get('error_squareup_reload'), 'reload' => true));
				return;
			}
			$source = $this->request->post['source_id'] ?? '';
			$verification = $this->request->post['verification_token'] ?? '';
			if (!is_string($source) || !preg_match('/\A[a-z]+non:[^\s]+\z/', $source)
				|| !is_string($verification)) {
				$this->paymentJson(array('error' => $this->language->get('error_missing_source_id'), 'retry' => true));
				return;
			}
			if ($details['intent'] === 'STORE') {
				// A free trial stores a card and creates a profile without a Square charge.
				$status = $this->config->get('payment_squareup_status_captured');
				$this->model_checkout_order->addOrderHistory($order['order_id'], $status);
				$error = $this->initRecurringPayments($details['access_token'], $source, trim($verification), $order);
				if ($error) {
					$this->paymentJson(array('error' => $this->language->get('error_payment')));
				} else {
					$this->paymentJson(array('redirect' => $this->url->link('checkout/success', '', true)));
				}
				return;
			}

			$billing = $this->model_extension_payment_squareup->getBillingAddress($order);
			$statement = $this->language->get('text_order_id') . '=' . $order['order_id'];
			$attempt = $this->attempts()->claim($checkout, $order['order_id'], $details);
			if (!$attempt) {
				$this->paymentJson($this->paymentResult());
				return;
			}

			try {
				$result = $this->squareup->createCheckoutPayment($details['access_token'], $attempt, $billing,
					$order['email'], $source, $statement, trim($verification));
			} catch (\Squareup\Exception $failure) {
				$this->attempts()->recordError($attempt['attempt_id'], $failure->isDefinitiveCheckoutDecline());
				if ($failure->isAccessTokenRevoked()) {
					$this->model_extension_payment_squareup->tokenRevokedEmail();
				} elseif ($failure->isAccessTokenExpired()) {
					$this->model_extension_payment_squareup->tokenExpiredEmail();
				}
				$this->paymentJson($this->paymentResult($this->attempts()->get($attempt['attempt_id'])));
				return;
			}

			$payment = $result['payment'] ?? array();
			if (!$this->attempts()->matches($attempt, $payment)) {
				$this->attempts()->recordError($attempt['attempt_id'], false);
				$this->paymentJson($this->paymentResult());
				return;
			}
			$attempt = $this->attempts()->observe($attempt['attempt_id'], $payment);
			$attempt = $this->finalisePayment($attempt, $payment, $details['access_token'], trim($verification), true);
			$this->paymentJson($this->paymentResult($attempt, $order));
		} catch (\Throwable $failure) {
			$this->log->write('Square checkout could not complete. Review the payment attempt before retrying.');
			$this->paymentJson($this->paymentResult());
		}
	}

	public function paymentStatus() {
		$this->load->language('extension/payment/squareup');
		$attempt = array();
		$order = array();
		try {
			if (($this->request->server['REQUEST_METHOD'] ?? '') === 'POST') {
				$checkout = $this->findCheckout();
				if ($checkout) {
					$attempt = $this->attempts()->get($checkout['current_attempt_id']);
					$order = $this->checkoutOrder();
					if ($order && !$attempt && !(int)$order['order_status_id']
						&& !$this->attempts()->forOrder($order['store_id'], $order['order_id'])
						&& !$this->attempts()->historicalPayment($order['order_id'])) {
						$this->paymentJson(array('error' => $this->language->get('error_squareup_reload'), 'reload' => true));
						return;
					}
					if (!$order || !$this->ownsAttempt($attempt, $order)) {
						$attempt = array();
					} else {
						$attempt = $this->resumePayment($attempt, $order);
					}
				}
			}
		} catch (\Throwable $failure) {
			$this->log->write('Square payment status requires operator review.');
		}
		$this->paymentJson($this->paymentResult($attempt, $order));
	}

	public function recoverPayment() {
		if (PHP_SAPI !== 'cli' || !defined('SQUAREUP_RECOVERY_ATTEMPT')) {
			$this->response->addHeader('HTTP/1.1 404 Not Found');
			return;
		}
		try {
			$this->attempts()->verifyStorage();
			$attempt = $this->attempts()->get(SQUAREUP_RECOVERY_ATTEMPT);
			if (!$attempt || (int)$attempt['store_id'] !== (int)$this->config->get('config_store_id')) {
				throw new \RuntimeException('Attempt does not belong to this store');
			}
			$attempt = $this->resumePayment($attempt);
			fwrite(STDOUT, 'Square attempt #' . $attempt['attempt_id'] . ' is ' . $attempt['state'] . ".\n");
			exit($attempt['state'] === 'finalised' ? 0 : 1);
		} catch (\Throwable $failure) {
			fwrite(STDERR, "Square recovery could not finish the attempt. Review the order and stored Square outcome.\n");
			exit(1);
		}
	}

	public function completePaymentCheckout() {
		$this->response->addHeader('Cache-Control: no-store');
		try {
			$checkout = $this->findCheckout();
			$attempt = $checkout ? $this->attempts()->get($checkout['current_attempt_id']) : array();
			$order = $this->checkoutOrder();
			if ($order && $this->ownsAttempt($attempt, $order) && $attempt['state'] === 'finalised'
				&& hash_equals($attempt['purchase_fingerprint'], $this->purchaseFingerprint($this->orderFingerprint($order)))
				&& $this->attempts()->beginHandoff($attempt['attempt_id'])) {
				$this->session->data['order_id'] = (int)$attempt['order_id'];
				$this->load->controller('checkout/success');
				if (!isset($this->session->data['order_id']) && !$this->cart->hasProducts()) {
					$this->attempts()->releaseCheckout($checkout['checkout_id'], $attempt['attempt_id']);
				}
				return;
			}
		} catch (\Throwable $failure) {
			$this->log->write('Square checkout could not clear the completed cart.');
		}
		$this->load->language('extension/payment/squareup');
		$this->session->data['error'] = $this->language->get('error_squareup_verify');
		$this->response->redirect($this->url->link('checkout/checkout', '', true));
	}

	private function attempts() {
		require_once DIR_SYSTEM . 'library/squareup/payment_attempt.php';
		return new \Squareup\PaymentAttempt($this->db);
	}

	private function checkoutOrder() {
		$this->load->model('checkout/order');
		$order = empty($this->session->data['order_id']) ? array() : $this->model_checkout_order->getOrder($this->session->data['order_id']);
		if (!$order || $order['payment_code'] !== 'squareup' || (int)$order['store_id'] !== (int)$this->config->get('config_store_id')
			|| (int)$order['customer_id'] !== (int)$this->customer->getId()) {
			return array();
		}
		return $order;
	}

	private function ownsAttempt($attempt, $order) {
		if (!$attempt) {
			return false;
		}
		$original = $this->model_checkout_order->getOrder($attempt['order_id']);
		return $original && (int)$original['store_id'] === (int)$order['store_id']
			&& (int)$original['customer_id'] === (int)$order['customer_id']
			&& ((int)$order['customer_id'] || $original['email'] === $order['email']);
	}

	private function findCheckout($create = false) {
		$store_id = (int)$this->config->get('config_store_id');
		$cookie_name = 'squareup_checkout_' . $store_id;
		$cookie = $this->request->cookie[$cookie_name] ?? '';
		$parts = is_string($cookie) ? explode('.', $cookie, 2) : array();
		$browser = $parts[0] ?? '';
		$signing_key = (string)$this->config->get('config_encryption');
		if (!preg_match('/\A[a-f0-9]{64}\z/', $browser)
			|| !hash_equals(hash_hmac('sha256', $cookie_name . $browser, $signing_key), $parts[1] ?? '')) {
			// Concurrent initial renders in one OpenCart session must issue the same binding.
			$browser = hash_hmac('sha256', $cookie_name, $this->session->getId());
			$cookie = $browser . '.' . hash_hmac('sha256', $cookie_name . $browser, $signing_key);
		}
		if ($create) {
			setcookie($cookie_name, $cookie, array('expires' => time() + 30 * 86400, 'path' => '/',
				'secure' => parse_url($this->url->link('checkout/checkout', '', true), PHP_URL_SCHEME) === 'https',
				'httponly' => true, 'samesite' => 'Lax'));
		}
		$cart_ids = $this->cartIds();
		$cart = $this->customer->isLogged() && $cart_ids ? hash('sha256', $this->customer->getId() . ':' . implode(',', $cart_ids)) : '';
		return $this->attempts()->checkout($store_id, hash('sha256', $browser), $cart, $create);
	}

	private function cartIds() {
		$ids = array_column($this->cart->getProducts(), 'cart_id');
		sort($ids, SORT_NUMERIC);
		return $ids;
	}

	private function orderFingerprint($order) {
		$fields = array('store_id', 'customer_id', 'email', 'telephone', 'total', 'currency_code', 'payment_code', 'shipping_code',
			'shipping_firstname', 'shipping_lastname', 'shipping_company', 'shipping_address_1', 'shipping_address_2',
			'shipping_city', 'shipping_postcode', 'shipping_zone_id', 'shipping_country_id',
			'payment_firstname', 'payment_lastname', 'payment_company', 'payment_address_1', 'payment_address_2',
			'payment_city', 'payment_postcode', 'payment_zone_id', 'payment_country_id', 'comment');
		$products = array();
		foreach ($this->model_checkout_order->getOrderProducts($order['order_id']) as $product) {
			$options = $this->model_checkout_order->getOrderOptions($order['order_id'], $product['order_product_id']);
			foreach ($options as &$option) {
				unset($option['order_id'], $option['order_product_id'], $option['order_option_id']);
			}
			unset($option);
			sort($options);
			unset($product['order_id'], $product['order_product_id']);
			$product['options'] = $options;
			$products[] = $product;
		}
		sort($products);
		return hash_hmac('sha256', serialize(array(array_intersect_key($order, array_flip($fields)), $products)),
			(string)$this->config->get('config_encryption'));
	}

	private function purchaseFingerprint($order_fingerprint) {
		$items = array();
		foreach ($this->cart->getProducts() as $item) {
			$options = array();
			foreach ($item['option'] as $option) {
				$options[] = array_intersect_key($option, array_flip(array('product_option_id', 'product_option_value_id', 'value', 'type')));
			}
			$items[(int)$item['cart_id']] = array($item['product_id'], $item['quantity'], $options, $item['recurring']);
		}
		ksort($items);
		return hash_hmac('sha256', serialize(array($order_fingerprint,
			$this->session->data['vouchers'] ?? array(), $items)), (string)$this->config->get('config_encryption'));
	}

	private function checkoutDetails($order) {
		$this->load->library('squareup');
		$this->load->model('extension/payment/squareup');
		$sandbox = (bool)$this->config->get('payment_squareup_enable_sandbox');
		$location_id = $this->config->get($sandbox ? 'payment_squareup_sandbox_location_id' : 'payment_squareup_location_id');
		$access_token = $this->config->get($sandbox ? 'payment_squareup_sandbox_token' : 'payment_squareup_access_token');
		if (!$location_id || !$access_token) {
			throw new \RuntimeException('Square payment credentials are unavailable');
		}
		$location = $this->squareup->retrieveLocation($access_token, $location_id, $sandbox);
		$merchant_id = $location['location']['merchant_id'] ?? '';
		if (!$merchant_id || ($location['location']['id'] ?? '') !== $location_id
			|| (!$sandbox && $merchant_id !== $this->config->get('payment_squareup_merchant_id'))) {
			throw new \RuntimeException('Square merchant or location could not be verified');
		}
		list($amount, $currency) = $this->model_extension_payment_squareup->getAmountAndCurrency($this->firstPayment($order), $location);
		if ($currency !== ($location['location']['currency'] ?? '') || $amount < 0) {
			throw new \RuntimeException('Square checkout currency is unavailable');
		}
		$amount = $this->currency->format($amount, $currency, 1, false);
		$amount_minor = (int)round((float)$amount * pow(10, $this->currency->getDecimalPlace($currency)));
		$intent = $this->cart->hasRecurringProducts() ? ($amount_minor > 0 ? 'CHARGE_AND_STORE' : 'STORE') : 'CHARGE';
		if ($amount_minor === 0 && $intent === 'CHARGE') {
			throw new \RuntimeException('Square card payment requires a positive amount');
		}
		$autocomplete = !$this->config->get('payment_squareup_delay_capture');
		$order_fingerprint = $this->orderFingerprint($order);
		$purchase_fingerprint = $this->purchaseFingerprint($order_fingerprint);
		$cart_ids = $this->cartIds();
		$fingerprint = hash('sha256', serialize(array($purchase_fingerprint, $order['order_id'], $sandbox,
			$merchant_id, $location_id, $amount_minor, $currency, $intent, $autocomplete)));
		return compact('sandbox', 'location_id', 'access_token', 'merchant_id', 'amount', 'currency', 'amount_minor',
			'intent', 'autocomplete', 'purchase_fingerprint', 'order_fingerprint', 'fingerprint', 'cart_ids');
	}

	private function formBinding($checkout, $order, $details) {
		return hash_hmac('sha256', implode(':', array($checkout['checkout_id'], $checkout['current_attempt_id'],
			$order['order_id'], $details['fingerprint'])), $this->session->getId());
	}

	private function resumePayment($attempt, $current_order = array()) {
		if (empty($attempt['payment_id']) || !in_array($attempt['state'], array('approved', 'pending', 'completed'), true)) {
			return $attempt;
		}
		$this->load->library('squareup');
		$access_token = $this->squareup->attemptAccessToken($attempt);
		$result = $this->squareup->getPayment($access_token, $attempt['payment_id'], (bool)$attempt['sandbox']);
		$payment = $result['payment'] ?? array();
		$attempt = $this->attempts()->observe($attempt['attempt_id'], $payment);
		$same_purchase = $current_order && hash_equals($attempt['purchase_fingerprint'], $this->purchaseFingerprint($this->orderFingerprint($current_order)));
		return $this->finalisePayment($attempt, $payment, $access_token, '', $same_purchase);
	}

	private function finalisePayment($attempt, $payment, $access_token, $verification_token, $can_setup_recurring) {
		if (!in_array($attempt['state'], array('approved', 'pending', 'completed'), true)) {
			return $attempt;
		}
		$this->load->model('checkout/order');
		$this->load->model('extension/payment/squareup');
		$this->load->model('localisation/country');
		$order = $this->model_checkout_order->getOrder($attempt['order_id']);
		if (!$order || (int)$order['store_id'] !== (int)$attempt['store_id'] || $order['payment_code'] !== 'squareup') {
			throw new \RuntimeException('Original Square checkout order is unavailable');
		}

		$attempt_id = $attempt['attempt_id'];
		$attempt = $this->attempts()->recordLocalPayment($attempt_id, $payment, function() use ($attempt, $order, $payment) {
			return $this->model_extension_payment_squareup->addPayment(array('payment' => $payment), $attempt['merchant_id'],
				$order['order_id'], $order['user_agent'], $order['ip']);
		});
		if (!hash_equals($attempt['order_fingerprint'], $this->orderFingerprint($order))) {
			throw new \RuntimeException('Original Square checkout order changed after submission');
		}

		$comment = 'Square payment attempt #' . $attempt_id;
		if ((int)$attempt['history_stage'] === 0) {
			$status = array('pending' => 'config_order_status_id', 'approved' => 'payment_squareup_status_authorized',
				'completed' => 'payment_squareup_status_captured');
			$status_id = (int)$this->config->get($status[$attempt['state']]);
			if ($status_id && $this->attempts()->advanceStage($attempt_id, 'history_stage', 0, 1)) {
				$order = $this->model_checkout_order->getOrder($attempt['order_id']);
				if ($order && !(int)$order['order_status_id']
					&& hash_equals($attempt['order_fingerprint'], $this->orderFingerprint($order))) {
					$this->model_checkout_order->addOrderHistory($order['order_id'], $status_id, $comment);
				}
			}
		}

		$attempt = $this->attempts()->get($attempt_id);
		if ((int)$attempt['history_stage'] === 1 && $this->attempts()->hasHistoryMarker($attempt['order_id'], $comment)) {
			$this->attempts()->advanceStage($attempt_id, 'history_stage', 1, 2);
			$attempt = $this->attempts()->get($attempt_id);
		}
		if ((int)$attempt['history_stage'] === 2 && $attempt['intent'] === 'CHARGE_AND_STORE' && $can_setup_recurring
			&& $attempt['state'] !== 'pending' && $this->attempts()->advanceStage($attempt_id, 'recurring_stage', 0, 1)) {
			$error = $this->initRecurringPayments($access_token, $payment['id'], $verification_token, $order, array('payment' => $payment));
			if (!$error) {
				$this->attempts()->advanceStage($attempt_id, 'recurring_stage', 1, 2);
			}
		}
		return $this->attempts()->finish($attempt_id);
	}

	private function paymentResult($attempt = array(), $order = array()) {
		switch ($attempt['state'] ?? '') {
			case 'finalised':
				if ($order && $this->ownsAttempt($attempt, $order)) {
					if (hash_equals($attempt['purchase_fingerprint'], $this->purchaseFingerprint($this->orderFingerprint($order)))) {
						return array('redirect' => $this->url->link('extension/payment/squareup/completePaymentCheckout', '', true));
					}
					return array('error' => sprintf($this->language->get('error_squareup_order_recorded'), $attempt['order_id']));
				}
				return array('error' => $this->language->get('error_squareup_verify'), 'processing' => true);
			case 'failed':
			case 'canceled':
				return array('error' => $this->language->get('error_squareup_declined'), 'reload' => true);
			default:
				return array('error' => $this->language->get('error_squareup_verify'), 'processing' => true);
		}
	}

	private function paymentJson($result) {
		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput(json_encode($result));
	}

	protected function initRecurringPayments($access_token, $source_id, $verification_token, $order_info, $payment=null) {
		$card_fingerprint = isset($payment['payment']['card_details']['card']['fingerprint']) ? $payment['payment']['card_details']['card']['fingerprint'] : '';
		$billing_address = $this->model_extension_payment_squareup->getBillingAddress($order_info);
		$email = $order_info['email'];
		$phone = $this->squareup->phoneFormat($order_info['telephone'], $order_info['payment_iso_code_2']);

		$error = '';
		if ($email=='') {
			$error .= $this->language->get('error_missing_email');
		}
		if ($phone=='') {
			if ($error) {
				$error += "<br>\n";
			}
			$error .= $this->language->get('error_missing_phone');
		}

		if ($error) {
			return $error;
		}

		try {
			$customers = $this->squareup->searchCustomers($access_token, $email, $phone);
			if (!empty($customers['customers'][0])) {
				$customer = array('customer' => $customers['customers'][0]);
			} else {
				$customer = $this->squareup->createCustomer($access_token, $billing_address, $email, $phone);
			}

			if (empty($customer['customer']['id'])) {
				// this should never happen
				$error = str_replace('%2',$phone,str_replace('%1',$email,$this->language->get('error_customer')));
				return $error;
			}

			$customer_id = $customer['customer']['id'];

			$payment_card = null;
			if ($card_fingerprint) {
				$cards = $this->squareup->listCards($access_token, $customer['customer']['id']);
				if (!empty($cards['cards'])) {
					foreach ($cards['cards'] as $card) {
						if ($card['fingerprint'] == $card_fingerprint) {
							$payment_card = array('card' => $card);
							break;
						}
					}
				}
				if (empty($payment_card['card'])) {
					$payment_card = $this->squareup->createCard($access_token, $source_id, $verification_token, $customer['customer']['id'], $billing_address);
				}
			} else {
				$new_card = $this->squareup->createCard($access_token, $source_id, $verification_token, $customer['customer']['id'], $billing_address);
				if ($new_card) {
					$new_card_fingerprint = $new_card['card']['fingerprint'];
					$new_card_id = $new_card['card']['id'];
					$cards = $this->squareup->listCards($access_token, $customer['customer']['id']);
					if (!empty($cards['cards'])) {
						foreach ($cards['cards'] as $card) {
							if ($card['id'] == $new_card_id) {
								continue;
							}
							if ($card['fingerprint'] == $new_card_fingerprint) {
								$this->squareup->disableCard($access_token,$new_card['card']['id']);
								$new_card = array('card'=>$card);
								break;
							}
						}
					}
					$payment_card = $new_card;
				}
			}

			if (empty($payment_card['card'])) {
				// this should never happen
				$error = str_replace('%1',$email,$this->language->get('error_card'));
				return $error;
			}
			$payment_card_id = $payment_card['card']['id'];

			// we now know the card and customer details for future recurring payments
			// do the OpenCart-specific storing of recurring payments into the database
			foreach ($this->cart->getRecurringProducts() as $item) {
				if ($item['recurring']['trial']) {
					$trial_price = $this->tax->calculate($item['recurring']['trial_price'] * $item['quantity'], $item['tax_class_id']);
					$trial_amt = $this->currency->format($trial_price, $this->session->data['currency']);
					$trial_text =  sprintf($this->language->get('text_trial'), $trial_amt, $item['recurring']['trial_cycle'], $item['recurring']['trial_frequency'], $item['recurring']['trial_duration']);
					$item['recurring']['trial_price'] = $trial_price;
				} else {
					$trial_text = '';
				}

				$recurring_price = $this->tax->calculate($item['recurring']['price'] * $item['quantity'], $item['tax_class_id']);
				$recurring_amt = $this->currency->format($recurring_price, $this->session->data['currency']);
				$recurring_description = $trial_text . sprintf($this->language->get('text_recurring'), $recurring_amt, $item['recurring']['cycle'], $item['recurring']['frequency']);

				$item['recurring']['price'] = $recurring_price;

				if ($item['recurring']['duration'] > 0) {
					$recurring_description .= sprintf($this->language->get('text_length'), $item['recurring']['duration']);
				}

				if (!$item['recurring']['trial']) {
					// We need to override this value for the proper calculation in updateRecurringExpired
					$item['recurring']['trial_duration'] = 0;
				}

				$customer_id = $customer['customer']['id'];

				$payment_id = empty($payment['payment']['id']) ? '' : $payment['payment']['id'];
				if ($payment_id) {
					$this->model_extension_payment_squareup->updatePaymentCustomerId($payment_id, $customer_id);
				}
				$order_recurring_id = $this->model_extension_payment_squareup->createRecurring($item, $order_info['order_id'], $recurring_description, $payment_card_id);
				if ($item['recurring']['trial']) {
					$amount = $item['recurring']['trial_price'];
				} else {
					$amount = $item['recurring']['price'];
				}
				$reference = $payment_card_id;
				$this->model_extension_payment_squareup->addRecurringTransaction($order_recurring_id, $reference, $amount, true);
			}
		} catch (\Squareup\Exception $e) {
			if ($e->isCurlError()) {
				$error = $this->language->get('text_token_issue_customer_error');
			} else if ($e->isAccessTokenRevoked()) {
				// Send reminder e-mail to store admin to refresh the token
				$this->model_extension_payment_squareup->tokenRevokedEmail();

				$error = $this->language->get('text_token_issue_customer_error');
			} else if ($e->isAccessTokenExpired()) {
				// Send reminder e-mail to store admin to refresh the token
				$this->model_extension_payment_squareup->tokenExpiredEmail();

				$error = $this->language->get('text_token_issue_customer_error');
			} else {
				$error = $e->getMessage();
			}
		}

		return $error;
	}

	protected function firstPayment($order_info) {
		// the first payment includes the regular items price plus first recurring prices
		if ($this->cart->hasRecurringProducts()) {
			$total = (float)$order_info['total'];
			foreach ($this->cart->getProducts() as $product) {
				if (!empty($product['recurring'])) {
					if ($product['recurring']['trial']) {
						$recurring_price = $this->tax->calculate($product['recurring']['trial_price'] * $product['quantity'], $product['tax_class_id']);
						$total += $recurring_price;
					} else {
						$recurring_price = $this->tax->calculate($product['recurring']['price'] * $product['quantity'], $product['tax_class_id']);
						$total += $recurring_price;
					}
				}
			}
		} else {
			$total = (float)$order_info['total'];
		}

		return $total;
	}

	// event handler for catalog/view/checkout/confirm/after
	public function eventViewCheckoutConfirmAfter( &$route, &$data, &$output ) {
		if (!$this->config->get('payment_squareup_status')) {
			return null;
		}

		if ($route != 'checkout/confirm') {
			return null;
		}

		if (!isset($this->session->data['payment_method']['code'])) {
			return null;
		}

		if ($this->session->data['payment_method']['code'] != 'squareup') {
			return null;
		}

		if ($this->config->get('payment_squareup_quick_pay')) {
			return null;
		}

		$csp = $this->config->get('payment_squareup_content_security');
		$csp = str_replace("\r", "", str_replace("\n", "", $csp));

		$this->response->addHeader("Content-Security-Policy: " . $csp);

		return null;
	}
}
