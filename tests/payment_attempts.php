<?php

// Runs against a disposable loopback MariaDB/MySQL instance. No Square calls are made.
require_once __DIR__ . '/../system/library/squareup/payment_attempt.php';

class TestDatabase {
	private $connection;

	public function __construct($name = '') {
		$this->connection = new mysqli('127.0.0.1', getenv('SQUAREUP_TEST_DB_USER') ?: 'root',
			getenv('SQUAREUP_TEST_DB_PASSWORD') ?: '', $name, (int)getenv('SQUAREUP_TEST_DB_PORT'));
		$this->connection->set_charset('utf8mb4');
	}

	public function query($sql) {
		$result = $this->connection->query($sql);
		if ($result instanceof mysqli_result) {
			$rows = $result->fetch_all(MYSQLI_ASSOC);
			return (object)array('row' => $rows[0] ?? array(), 'rows' => $rows, 'num_rows' => count($rows));
		}
		return $result;
	}

	public function escape($value) { return $this->connection->real_escape_string($value); }
	public function getLastId() { return $this->connection->insert_id; }
	public function countAffected() { return $this->connection->affected_rows; }
}

class Model {
	public $db;
}

function check($condition, $message) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function details($overrides = array()) {
	return array_replace(array('sandbox' => true, 'merchant_id' => 'test-merchant', 'location_id' => 'test-location',
		'currency' => 'AUD', 'amount_minor' => 1234, 'intent' => 'CHARGE', 'autocomplete' => true,
		'fingerprint' => hash('sha256', 'request'), 'purchase_fingerprint' => hash('sha256', 'purchase'),
		'order_fingerprint' => hash('sha256', 'order'),
		'cart_ids' => array(100, 101)), $overrides);
}

function payment($attempt, $status = 'COMPLETED', $id = 'test-payment') {
	return array('id' => $id, 'reference_id' => $attempt['reference_id'], 'location_id' => $attempt['location_id'],
		'amount_money' => array('amount' => (int)$attempt['amount'], 'currency' => $attempt['currency']),
		'status' => $status, 'created_at' => '2026-12-02T00:00:00Z', 'updated_at' => '2026-12-02T00:00:00Z');
}

if (!getenv('SQUAREUP_TEST_DB_PORT')) {
	fwrite(STDERR, "Set SQUAREUP_TEST_DB_PORT for a disposable database on 127.0.0.1.\n");
	exit(1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
define('DB_PREFIX', 'test_oc_');

$mode = $argv[1] ?? '';
if ($mode === 'claim' || $mode === 'install') {
	$db = new TestDatabase($argv[2]);
	if ($mode === 'install') {
		require __DIR__ . '/../admin/model/extension/payment/squareup.php';
		$model = new ModelExtensionPaymentSquareup();
		$model->db = $db;
		$model->createTables();
		exit;
	}
	$attempts = new \Squareup\PaymentAttempt($db);
	$checkout = $attempts->checkout(0, hash('sha256', 'concurrent'), '');
	echo "ready\n";
	$attempt = $attempts->claim($checkout, (int)$argv[3], details());
	echo $attempt ? $attempt['idempotency_key'] : 'blocked';
	exit;
}

function startWorker($mode, $name, $order_id = 0) {
	$pipes = array();
	$process = proc_open(array(PHP_BINARY, __FILE__, $mode, $name, (string)$order_id),
		array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	check(is_resource($process), 'Could not start PHP worker');
	fclose($pipes[0]);
	return array($process, $pipes[1], $pipes[2]);
}

function finishWorker($worker) {
	list($process, $stdout, $stderr) = $worker;
	$result = stream_get_contents($stdout);
	$failure = stream_get_contents($stderr);
	fclose($stdout);
	fclose($stderr);
	check(proc_close($process) === 0, 'Worker failed: ' . $failure);
	return $result;
}

require __DIR__ . '/../catalog/model/extension/payment/squareup.php';
require __DIR__ . '/../system/library/squareup/exception.php';

define('DIR_SYSTEM', __DIR__ . '/../system/');
define('DIR_TEMPLATE', __DIR__ . '/../catalog/view/theme/');

class Controller {
	private $services;
	public function __construct($services) { $this->services = $services; }
	public function __get($key) { return $this->services[$key]; }
}

require __DIR__ . '/../system/library/squareup.php';
require __DIR__ . '/../catalog/controller/extension/payment/squareup.php';

function checkoutControllerTest($db, $attempts, $model) {
	$db->query('CREATE TABLE test_oc_order_history (order_history_id INT AUTO_INCREMENT PRIMARY KEY, order_id INT, comment TEXT) ENGINE=MyISAM');
	$db->query('CREATE TABLE test_oc_cart (cart_id INT PRIMARY KEY) ENGINE=InnoDB');
	$db->query('INSERT INTO test_oc_cart VALUES (1), (2)');
	$cart = new class {
		public $items = array();
		public function getProducts() { return $this->items; }
		public function hasProducts() { return (bool)$this->items; }
		public function hasRecurringProducts() { return false; }
	};
	$cart->items = array(array('cart_id' => 1, 'product_id' => 11, 'quantity' => 1, 'option' => array(), 'recurring' => array()));
	$session = new class {
		public $data = array('order_id' => 30);
		public $id = 'fixture-checkout-session';
		public function getId() { return $this->id; }
	};
	$request = (object)array('server' => array('REQUEST_METHOD' => 'POST'), 'cookie' => array(), 'post' => array());
	$response = new class {
		public $result;
		public function setOutput($output) { $this->result = json_decode($output, true); }
		public function addHeader($header) {}
	};
	$order_model = new class($db) {
		private $db;
		public $status = array();
		public $totals = array();
		public function __construct($db) { $this->db = $db; }
		public function getOrder($id) {
			return array('order_id' => $id, 'store_id' => 0, 'customer_id' => 0, 'email' => 'fixture@example.test',
				'total' => $this->totals[$id] ?? '12.3400', 'payment_code' => 'squareup', 'currency_code' => 'AUD', 'user_agent' => 'test',
				'ip' => '127.0.0.1', 'order_status_id' => $this->status[$id] ?? 0, 'payment_firstname' => 'Test',
				'payment_lastname' => 'Fixture', 'telephone' => '', 'payment_iso_code_2' => 'AU', 'payment_address_1' => '',
				'payment_address_2' => '', 'payment_city' => '', 'payment_zone' => '', 'payment_postcode' => '');
		}
		public function addOrderHistory($id, $status, $comment) {
			$this->status[$id] = $status;
			$this->db->query("INSERT INTO test_oc_order_history SET order_id=" . (int)$id . ", comment='" . $this->db->escape($comment) . "'");
		}
		public function getOrderProducts($id) { return array(); }
	};
	$loader = new class($session, $cart, $db) {
		private $session;
		private $cart;
		private $db;
		public $completed;
		public function __construct($session, $cart, $db) { $this->session = $session; $this->cart = $cart; $this->db = $db; }
		public function language($route) {}
		public function model($route) {}
		public function library($route) {}
		public function view($route, $data) { return $data; }
		public function controller($route) {
			$this->completed = $this->session->data['order_id'];
			unset($this->session->data['order_id']);
			$this->db->query('DELETE FROM test_oc_cart WHERE cart_id=' . (int)$this->cart->items[0]['cart_id']);
			$this->cart->items = array();
		}
	};
	$mock_registry = new class {
		public function get($key) { return $this; }
		public function write($message) {}
	};
	$square = new class($mock_registry) extends Squareup {
		private $fixtureRegistry;
		public $requests = array();
		public $payment;
		public $loseResponse = true;
		public function __construct($registry) { $this->fixtureRegistry = $registry; }
		public function phoneFormat($number, $country) { return ''; }
		public function attemptAccessToken($attempt, $settings = null) { return 'test-token'; }
		public function api($request) {
			if ($request['endpoint'] === 'locations/test-location') {
				return array('location' => array('id' => 'test-location', 'merchant_id' => 'test-merchant', 'currency' => 'AUD'));
			}
			if ($request['method'] === 'GET') {
				return array('payment' => $this->payment);
			}
			$body = $request['parameters'];
			$this->requests[] = $body;
			$this->payment = array('id' => 'controller-payment-' . count($this->requests), 'status' => 'COMPLETED',
				'reference_id' => $body['reference_id'], 'location_id' => $body['location_id'], 'amount_money' => $body['amount_money'],
				'created_at' => '2026-12-02T00:00:00Z', 'updated_at' => '2026-12-02T00:00:00Z');
			if ($this->loseResponse) {
				throw new \Squareup\Exception($this->fixtureRegistry, 'Test response lost', true);
			}
			return array('payment' => $this->payment);
		}
	};
	$config = new class {
		public function get($key) {
			return array('payment_squareup_status' => 1, 'payment_squareup_enable_sandbox' => 1,
				'payment_squareup_sandbox_location_id' => 'test-location', 'payment_squareup_sandbox_token' => 'test-token',
				'payment_squareup_status_captured' => 5, 'payment_squareup_content_security' => '',
				'config_encryption' => 'test-signing-key')[$key] ?? null;
		}
	};
	$catalog_model = new class($model) {
		private $model;
		public function __construct($model) { $this->model = $model; }
		public function getAmountAndCurrency($amount, $location) { return array($amount, 'AUD'); }
		public function getBillingAddress($order) { return array(); }
		public function addPayment(...$args) { return $this->model->addPayment(...$args); }
	};
	$controller = new ControllerExtensionPaymentSquareup(array(
		'db' => $db, 'cart' => $cart, 'config' => $config, 'request' => $request, 'response' => $response, 'session' => $session,
		'load' => $loader, 'squareup' => $square, 'model_checkout_order' => $order_model, 'model_extension_payment_squareup' => $catalog_model,
		'log' => $mock_registry, 'language' => new class { public function get($key) { return $key; } },
		'customer' => new class {
			public function getId() { return 0; }
			public function isLogged() { return false; }
		},
		'url' => new class { public function link($route, $query, $secure) { return 'https://shop.example.test/index.php?route=' . $route; } },
		'document' => new class { public function addStyle($style) {} },
		'currency' => new class {
			public function format($amount, $code, $value, $format) { return number_format($amount, 2, '.', ''); }
			public function getDecimalPlace($code) { return 2; }
		},
	));
	$form = $controller->index();
	check(!empty($form['squareup_form']), 'Direct checkout form was unavailable');
	$request->post = array('source_id' => 'cnon:fixture-1', 'verification_token' => 'test-verification');
	$controller->processPayment();
	check(count($square->requests) === 0, 'A request without a server-issued form was sent to Square');
	$request->post['squareup_form'] = $form['squareup_form'];
	$db->query("CREATE TRIGGER fail_attempt BEFORE INSERT ON test_oc_squareup_payment_attempt FOR EACH ROW
		SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected storage failure'");
	$controller->processPayment();
	check(count($square->requests) === 0 && !$attempts->forOrder(0, 30), 'A failed pre-charge claim reached Square');
	$db->query('DROP TRIGGER fail_attempt');
	$controller->processPayment();
	$attempt = $attempts->forOrder(0, 30);
	check(!empty($response->result['processing']) && $attempt['state'] === 'unknown' && count($square->requests) === 1,
		'Lost checkout response did not preserve its original attempt');
	check($square->requests[0]['idempotency_key'] === $attempt['idempotency_key'] && $square->requests[0]['amount_money']['amount'] === 1234,
		'CreatePayment did not use the durably recorded request');
	$cookie_browser = hash_hmac('sha256', 'squareup_checkout_0', $session->getId());
	$request->cookie['squareup_checkout_0'] = $cookie_browser . '.' . hash_hmac('sha256', 'squareup_checkout_0' . $cookie_browser, 'test-signing-key');
	$session->id = 'fixture-resumed-session';
	$session->data['order_id'] = 31;
	check(!empty($controller->index()['squareup_checkout_error']), 'Replacement confirmation exposed a new card form');
	$request->post['source_id'] = 'cnon:fixture-2';
	$controller->processPayment();
	check(count($square->requests) === 1, 'Replacement order charged after a lost response');
	$attempts->observe($attempt['attempt_id'], $square->payment, 7);
	$order_model->totals[30] = '20.00';
	$controller->paymentStatus();
	check(!empty($response->result['processing']) && !$order_model->status, 'A modified original order was finalised automatically');
	unset($order_model->totals[30]);
	$controller->paymentStatus();
	check(strpos($response->result['redirect'] ?? '', 'completePaymentCheckout') !== false, 'Verified checkout did not resume');
	$controller->paymentStatus();
	$controller->completePaymentCheckout();
	check((int)$loader->completed === 30 && $order_model->status === array(30 => 5)
		&& $db->query('SELECT * FROM test_oc_order_history WHERE order_id=30')->num_rows === 1,
		'Recovery did not finalise the original OpenCart order exactly once');

	$cart->items = array(array('cart_id' => 2, 'product_id' => 11, 'quantity' => 1, 'option' => array(), 'recurring' => array()));
	$session->data['order_id'] = 32;
	$request->post['source_id'] = 'cnon:fixture-3';
	$request->post['squareup_form'] = $controller->index()['squareup_form'];
	$square->loseResponse = false;
	$controller->processPayment();
	check(count($square->requests) === 2 && strpos($response->result['redirect'] ?? '', 'completePaymentCheckout') !== false,
		'A new genuine purchase could not complete after the recovered order');
}

// The name is generated here and used only for these test fixtures.
$name = 'squareup_test_' . bin2hex(random_bytes(8));
$server = new TestDatabase();
$server->query("CREATE DATABASE $name");
try {
	finishWorker(startWorker('install', $name));
	$db = new TestDatabase($name);
	$model = new ModelExtensionPaymentSquareup();
	$model->db = $db;
	$attempts = new \Squareup\PaymentAttempt($db);
	$attempts->install();
	$attempts->install();
	$attempts->verifyStorage();

	$legacy = payment(array('reference_id' => 'legacy-ref', 'location_id' => 'test-location', 'amount' => 1234, 'currency' => 'AUD'));
	$legacy['id'] = 'legacy-payment';
	$legacy['refunded_money'] = array('amount' => 1234, 'currency' => 'AUD');
	$model->addPayment(array('payment' => $legacy), 'test-merchant', 9, 'test', '127.0.0.1');
	$model->addPayment(array('payment' => $legacy), 'test-merchant', 9, 'test', '127.0.0.1');
	$attempts->install();
	$legacy_checkout = $attempts->checkout(0, hash('sha256', 'legacy'), '', true);
	check(!$attempts->claim($legacy_checkout, 9, details())
		&& $db->query('SELECT * FROM test_oc_squareup_payment WHERE opencart_order_id=9 AND refunded_amount=1234')->num_rows === 2,
		'Historical duplicate rows or a refund changed the charge guard');

	$browser_binding = hash('sha256', 'concurrent');
	$checkout = $attempts->checkout(0, $browser_binding, '', true);
	$db->query("START TRANSACTION");
	$db->query("SELECT * FROM test_oc_squareup_checkout WHERE checkout_id=" . (int)$checkout['checkout_id'] . " FOR UPDATE");
	$first_worker = startWorker('claim', $name, 10);
	$second_worker = startWorker('claim', $name, 11);
	check(trim(fgets($first_worker[1])) === 'ready', 'First worker did not start');
	check(trim(fgets($second_worker[1])) === 'ready', 'Second worker did not start');
	$db->query("COMMIT");
	$claims = array(finishWorker($first_worker), finishWorker($second_worker));
	sort($claims);
	check(count(array_filter($claims, function($claim) { return preg_match('/\A[a-f0-9]{32}\z/', $claim); })) === 1
		&& in_array('blocked', $claims, true), 'Concurrent replacement orders did not produce one charge claim');

	$checkout = $attempts->checkout(0, $browser_binding, '');
	$attempt = $attempts->get($checkout['current_attempt_id']);
	check($attempt['state'] === 'submitting', 'Claim must be recoverable before contacting Square');
	check(!$attempts->claim($checkout, 12, details(array('amount_minor' => 1400, 'merchant_id' => 'new-merchant'))),
		'A replacement order or configuration change bypassed a stale submitting attempt');
	$attempts->recordError($attempt['attempt_id'], false);
	check($attempts->get($attempt['attempt_id'])['state'] === 'unknown', 'Lost response should be unknown');
	check(!$attempts->claim($checkout, 12, details()), 'Unknown payment must block replacement');
	$remote_payment = payment($attempt);
	$bad_payment = $remote_payment;
	$bad_payment['reference_id'] = 'unrelated-reference';
	try {
		$attempts->observe($attempt['attempt_id'], $bad_payment, 7);
		throw new LogicException('Unrelated payment accepted');
	} catch (RuntimeException $expected) {
		check($attempts->get($attempt['attempt_id'])['state'] === 'unknown', 'Bad recovery changed attempt state');
	}
	$attempt = $attempts->observe($attempt['attempt_id'], $remote_payment, 7);
	check($attempt['state'] === 'completed' && (int)$attempt['recovered_by'] === 7, 'Verified recovery was not recorded');
	$inserts = 0;
	try {
		$attempts->recordLocalPayment($attempt['attempt_id'], $remote_payment, function() use ($model, $attempt, $remote_payment) {
			$model->addPayment(array('payment' => $remote_payment), $attempt['merchant_id'], $attempt['order_id'], 'test', '127.0.0.1');
			throw new RuntimeException('Injected database interruption');
		});
		throw new LogicException('Injected payment storage interruption did not propagate');
	} catch (RuntimeException $expected) {
		check($db->query('SELECT * FROM test_oc_squareup_payment WHERE opencart_order_id=' . (int)$attempt['order_id'])->num_rows === 0,
			'Interrupted insert was not rolled back');
	}
	$insert = function() use ($model, $attempt, $remote_payment, &$inserts) {
		$inserts++;
		return $model->addPayment(array('payment' => $remote_payment), $attempt['merchant_id'], $attempt['order_id'], 'test', '127.0.0.1');
	};
	$local = $attempts->recordLocalPayment($attempt['attempt_id'], $remote_payment, $insert);
	$attempts->recordLocalPayment($attempt['attempt_id'], $remote_payment, $insert);
	check($inserts === 1 && $local['local_payment_id'], 'Repeated reconciliation must insert once');
	check($attempts->advanceStage($attempt['attempt_id'], 'history_stage', 0, 1), 'History claim failed');
	check(!$attempts->advanceStage($attempt['attempt_id'], 'history_stage', 0, 1), 'History claim was replayed');
	check($attempts->finish($attempt['attempt_id'])['state'] === 'completed', 'An interrupted history stage was silently finalised');
	check($attempts->advanceStage($attempt['attempt_id'], 'history_stage', 1, 2), 'History checkpoint failed');
	check($attempts->finish($attempt['attempt_id'])['state'] === 'finalised', 'Checkout did not finish');
	check($attempts->beginHandoff($attempt['attempt_id']), 'Cart handoff claim failed');
	check(!$attempts->beginHandoff($attempt['attempt_id']), 'Cart handoff ran concurrently');
	$attempts->releaseCheckout($checkout['checkout_id'], $attempt['attempt_id']);

	$next_checkout = $attempts->checkout(0, $browser_binding, '', true);
	check(!$attempts->claim($next_checkout, $attempt['order_id'], details()), 'Completed order accepted a replacement charge');
	$next = $attempts->claim($next_checkout, 20, details());
	check($next && $next['idempotency_key'] !== $attempt['idempotency_key'], 'Independent same-price purchase was blocked');
	$attempts->recordError($next['attempt_id'], true);
	check(!$attempts->claim($next_checkout, 20, details()), 'Stale form was accepted after a decline');
	$next_checkout = $attempts->checkout(0, $browser_binding, '');
	$retry = $attempts->claim($next_checkout, 20, details());
	check($retry && $retry['idempotency_key'] !== $next['idempotency_key'], 'Verified decline did not permit a fresh attempt');
	$pending = $attempts->observe($retry['attempt_id'], payment($retry, 'PENDING', 'test-pending'));
	check($pending['state'] === 'pending', 'Pending payment was not recognised');
	$next_checkout = $attempts->checkout(0, $browser_binding, '');
	check(!$attempts->claim($next_checkout, 21, details()), 'Pending payment did not block replacement');
	$approved = $attempts->observe($retry['attempt_id'], payment($retry, 'APPROVED', 'test-pending'));
	check($approved['state'] === 'approved', 'Approval was not preserved');
	check(!$attempts->claim($next_checkout, 21, details()), 'Approved payment did not block replacement');
	$canceled = $attempts->observe($retry['attempt_id'], payment($retry, 'CANCELED', 'test-pending'));
	check($canceled['state'] === 'canceled' && $canceled['blocking_order_id'] === null, 'Confirmed cancellation did not resolve the attempt');

	$cart_binding = hash('sha256', 'account-cart');
	$cart_checkout = $attempts->checkout(0, hash('sha256', 'old-browser'), $cart_binding, true);
	$other_session = $attempts->checkout(0, hash('sha256', 'new-browser'), $cart_binding, true);
	$other_store = $attempts->checkout(1, hash('sha256', 'old-browser'), $cart_binding, true);
	check($other_session['checkout_id'] === $cart_checkout['checkout_id'] && $other_store['checkout_id'] !== $cart_checkout['checkout_id'],
		'Cart recovery or store isolation failed');

	$registry = new class {
		public function get($key) { return $this; }
		public function write($message) {}
	};
	$errors = array(array('code' => 'GENERIC_DECLINE', 'detail' => 'fixture'));
	foreach (array(0, 429, 503) as $http_status) {
		check(!(new \Squareup\Exception($registry, $errors, false, $http_status))->isDefinitiveCheckoutDecline(), 'Uncertain HTTP response allowed a retry');
	}
	check((new \Squareup\Exception($registry, $errors, false, 400))->isDefinitiveCheckoutDecline(), 'Definitive card decline was ignored');
	checkoutControllerTest($db, $attempts, $model);
	echo "Payment attempt and checkout integration tests passed.\n";
} finally {
	$server->query("DROP DATABASE $name");
}
