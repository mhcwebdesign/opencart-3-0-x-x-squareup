<?php

namespace Squareup;

class PaymentAttempt {
	private $db;
	private $checkout;
	private $attempt;

	public function __construct($db) {
		$this->db = $db;
		$this->checkout = "`" . DB_PREFIX . "squareup_checkout`";
		$this->attempt = "`" . DB_PREFIX . "squareup_payment_attempt`";
	}

	public function install() {
		$this->query("CREATE TABLE IF NOT EXISTS " . $this->checkout . " (
			checkout_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			store_id INT NOT NULL,
			browser_binding CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
			cart_binding CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
			current_attempt_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (checkout_id),
			UNIQUE KEY active_browser (store_id, browser_binding),
			UNIQUE KEY active_cart (store_id, cart_binding)
		) ENGINE=InnoDB");
		$this->query("CREATE TABLE IF NOT EXISTS " . $this->attempt . " (
			attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			checkout_id BIGINT UNSIGNED NOT NULL,
			store_id INT NOT NULL,
			order_id INT NOT NULL,
			blocking_order_id INT DEFAULT NULL,
			sandbox TINYINT(1) NOT NULL,
			merchant_id VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			location_id VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			currency CHAR(3) CHARACTER SET ascii NOT NULL,
			amount BIGINT NOT NULL,
			intent VARCHAR(16) CHARACTER SET ascii NOT NULL,
			autocomplete TINYINT(1) NOT NULL,
			request_fingerprint CHAR(64) CHARACTER SET ascii NOT NULL,
			purchase_fingerprint CHAR(64) CHARACTER SET ascii NOT NULL,
			order_fingerprint CHAR(64) CHARACTER SET ascii NOT NULL,
			cart_ids TEXT CHARACTER SET ascii NOT NULL,
			idempotency_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			reference_id CHAR(35) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			square_order_id VARCHAR(192) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
			payment_id VARCHAR(192) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
			local_payment_id INT DEFAULT NULL,
			state VARCHAR(16) CHARACTER SET ascii NOT NULL,
			history_stage TINYINT NOT NULL DEFAULT 0,
			recurring_stage TINYINT NOT NULL DEFAULT 0,
			handoff_at DATETIME DEFAULT NULL,
			diagnostic VARCHAR(32) CHARACTER SET ascii NOT NULL DEFAULT '',
			recovered_by INT DEFAULT NULL,
			recovered_at DATETIME DEFAULT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (attempt_id),
			UNIQUE KEY blocking_order (store_id, blocking_order_id),
			UNIQUE KEY idempotency_key (idempotency_key),
			UNIQUE KEY reference_id (reference_id),
			UNIQUE KEY remote_payment (sandbox, merchant_id, payment_id),
			KEY checkout_id (checkout_id),
			KEY store_order (store_id, order_id)
		) ENGINE=InnoDB");
	}

	public function verifyStorage() {
		$names = array(DB_PREFIX . 'squareup_checkout', DB_PREFIX . 'squareup_payment_attempt', DB_PREFIX . 'squareup_payment');
		$tables = $this->query("SELECT ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME IN (" . implode(',', array_map(array($this, 'quote'), $names)) . ")")->rows;
		if (count($tables) !== count($names) || array_column($tables, 'ENGINE') !== array_fill(0, count($names), 'InnoDB')) {
			throw new \RuntimeException('Square payment tables require InnoDB');
		}
	}

	private function quote($value) {
		return "'" . $this->db->escape((string)$value) . "'";
	}

	private function query($sql) {
		// OpenCart's MySQLi driver emits a warning before throwing a query exception.
		$result = @$this->db->query($sql);
		if ($result === false) {
			throw new \RuntimeException('Square payment storage query failed');
		}
		return $result;
	}

	private function transaction($work) {
		$this->query("START TRANSACTION");
		try {
			$result = $work();
			$this->query("COMMIT");
			return $result;
		} catch (\Throwable $failure) {
			$this->query("ROLLBACK");
			throw $failure;
		}
	}

	public function checkout($store_id, $browser, $cart, $create = false) {
		$store_id = (int)$store_id;
		$browser = $this->quote($browser);
		$cart = $cart === '' ? 'NULL' : $this->quote($cart);
		if ($create) {
			$this->query("INSERT INTO " . $this->checkout . " SET store_id=$store_id, browser_binding=$browser, cart_binding=$cart
				ON DUPLICATE KEY UPDATE checkout_id=checkout_id");
		}
		$rows = $this->query("SELECT * FROM " . $this->checkout . " WHERE store_id=$store_id
			AND (browser_binding=$browser OR cart_binding=$cart)")->rows;
		if (count($rows) > 1) {
			throw new \RuntimeException('Conflicting Square checkout bindings');
		}
		if ($create && $cart !== 'NULL' && $rows && $rows[0]['cart_binding'] === null) {
			$this->query("UPDATE " . $this->checkout . " SET cart_binding=$cart WHERE checkout_id=" . (int)$rows[0]['checkout_id'] . " AND cart_binding IS NULL");
		}
		return $rows ? $rows[0] : array();
	}

	public function get($attempt_id, $lock = false) {
		return $this->query("SELECT * FROM " . $this->attempt . " WHERE attempt_id=" . (int)$attempt_id . ($lock ? ' FOR UPDATE' : ''))->row;
	}

	public function forOrder($store_id, $order_id) {
		return $this->query("SELECT * FROM " . $this->attempt . " WHERE store_id=" . (int)$store_id . " AND blocking_order_id=" . (int)$order_id)->row;
	}

	public function historicalPayment($order_id) {
		return (bool)$this->query("SELECT squareup_payment_id FROM `" . DB_PREFIX . "squareup_payment`
			WHERE opencart_order_id=" . (int)$order_id . " AND status NOT IN ('FAILED','CANCELED') LIMIT 1")->num_rows;
	}

	public function claim($checkout, $order_id, $details) {
		$this->verifyStorage();
		return $this->transaction(function() use ($checkout, $order_id, $details) {
			$checkout_id = (int)$checkout['checkout_id'];
			$store_id = (int)$checkout['store_id'];
			$order_id = (int)$order_id;
			$current = $this->query("SELECT * FROM " . $this->checkout . " WHERE checkout_id=$checkout_id FOR UPDATE")->row;
			if (!$current || $current['browser_binding'] === null || $current['current_attempt_id'] !== $checkout['current_attempt_id']) {
				return array();
			}
			$prior = $this->get($current['current_attempt_id'], true);
			if (($prior && $prior['blocking_order_id'] !== null) || $this->forOrder($store_id, $order_id) || $this->historicalPayment($order_id)) {
				return array();
			}
			$key = bin2hex(random_bytes(16));
			$reference = 'oc-' . bin2hex(random_bytes(16));
			$this->query("INSERT INTO " . $this->attempt . " SET checkout_id=$checkout_id, store_id=$store_id, order_id=$order_id,
				blocking_order_id=$order_id, sandbox=" . (int)$details['sandbox'] . ", merchant_id=" . $this->quote($details['merchant_id']) .
				", location_id=" . $this->quote($details['location_id']) . ", currency=" . $this->quote($details['currency']) .
				", amount=" . (int)$details['amount_minor'] . ", intent=" . $this->quote($details['intent']) .
				", autocomplete=" . (int)$details['autocomplete'] . ", request_fingerprint=" . $this->quote($details['fingerprint']) .
				", purchase_fingerprint=" . $this->quote($details['purchase_fingerprint']) .
				", order_fingerprint=" . $this->quote($details['order_fingerprint']) .
				", cart_ids=" . $this->quote(implode(',', $details['cart_ids'])) .
				", idempotency_key=" . $this->quote($key) . ", reference_id=" . $this->quote($reference) .
				", state='submitting', created_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP()");
			$id = $this->db->getLastId();
			$this->query("UPDATE " . $this->checkout . " SET current_attempt_id=" . (int)$id . " WHERE checkout_id=$checkout_id");
			return $this->get($id);
		});
	}

	public function recordError($attempt_id, $declined) {
		$state = $declined ? "state='failed', blocking_order_id=NULL, diagnostic='declined'" : "state='unknown', diagnostic='request_uncertain'";
		$this->query("UPDATE " . $this->attempt . " SET $state, updated_at=UTC_TIMESTAMP() WHERE attempt_id=" . (int)$attempt_id . " AND state='submitting'");
	}

	public function matches($attempt, $payment) {
		return !empty($payment['id'])
			&& ($attempt['payment_id'] === null || $attempt['payment_id'] === $payment['id'])
			&& ($payment['reference_id'] ?? '') === $attempt['reference_id']
			&& ($payment['location_id'] ?? '') === $attempt['location_id']
			&& (string)($payment['amount_money']['amount'] ?? '') === (string)$attempt['amount']
			&& ($payment['amount_money']['currency'] ?? '') === $attempt['currency']
			&& ($attempt['square_order_id'] === null || ($payment['order_id'] ?? '') === $attempt['square_order_id']);
	}

	public function observe($attempt_id, $payment, $operator_id = 0) {
		return $this->transaction(function() use ($attempt_id, $payment, $operator_id) {
			$attempt = $this->get($attempt_id, true);
			$status = $payment['status'] ?? '';
			if (!$attempt || !$this->matches($attempt, $payment) || !in_array($status, array('APPROVED', 'PENDING', 'COMPLETED', 'FAILED', 'CANCELED'), true)) {
				throw new \RuntimeException('Square payment does not match the attempt');
			}
			$current = $attempt['state'];
			if (in_array($current, array('completed', 'canceled', 'failed', 'review', 'finalised'), true)) {
				return $attempt;
			}
			$state = strtolower($status);
			$blocking_order = (int)$attempt['order_id'];
			if ($state === 'failed' || $state === 'canceled') {
				if ($attempt['local_payment_id'] === null && !(int)$attempt['history_stage']) {
					$blocking_order = 'NULL';
				} else {
					$state = 'review';
				}
			}
			$audit = $operator_id ? ", recovered_by=" . (int)$operator_id . ", recovered_at=UTC_TIMESTAMP()" : '';
			$this->query("UPDATE " . $this->attempt . " SET state=" . $this->quote($state) .
				", blocking_order_id=$blocking_order, payment_id=" . $this->quote($payment['id']) .
				", square_order_id=" . (empty($payment['order_id']) ? 'NULL' : $this->quote($payment['order_id'])) .
				", updated_at=UTC_TIMESTAMP(), diagnostic=''" . $audit . " WHERE attempt_id=" . (int)$attempt_id);
			return $this->get($attempt_id);
		});
	}

	public function recordLocalPayment($attempt_id, $payment, $insert) {
		$this->verifyStorage();
		return $this->transaction(function() use ($attempt_id, $payment, $insert) {
			$attempt = $this->get($attempt_id, true);
			if (!in_array($attempt['state'], array('approved', 'pending', 'completed'), true)
				|| strtolower($payment['status'] ?? '') !== $attempt['state'] || !$this->matches($attempt, $payment)) {
				throw new \RuntimeException('Square payment is no longer ready to finalise');
			}
			if ($attempt['local_payment_id'] === null) {
				$rows = $this->query("SELECT squareup_payment_id, opencart_order_id FROM `" . DB_PREFIX . "squareup_payment`
					WHERE opencart_order_id=" . (int)$attempt['order_id'] . " AND BINARY payment_id=" . $this->quote($payment['id']) .
					" AND BINARY merchant_id=" . $this->quote($attempt['merchant_id']))->rows;
				if (count($rows) > 1) {
					throw new \RuntimeException('Multiple matching local Square payments');
				}
				$id = $rows ? $rows[0]['squareup_payment_id'] : $insert();
				$this->query("UPDATE " . $this->attempt . " SET local_payment_id=" . (int)$id . ", updated_at=UTC_TIMESTAMP() WHERE attempt_id=" . (int)$attempt_id);
			}
			return $this->get($attempt_id);
		});
	}

	public function advanceStage($attempt_id, $stage, $from, $to, $operator_id = 0) {
		// 0 is unstarted, 1 is claimed, and 2 records reconciled local effects.
		if (!in_array($stage, array('history_stage', 'recurring_stage'), true)) {
			throw new \InvalidArgumentException('Invalid Square finalisation stage');
		}
		$audit = $operator_id ? ", recovered_by=" . (int)$operator_id . ", recovered_at=UTC_TIMESTAMP()" : '';
		$this->query("UPDATE " . $this->attempt . " SET $stage=" . (int)$to . ", updated_at=UTC_TIMESTAMP()" . $audit .
			" WHERE attempt_id=" . (int)$attempt_id . " AND $stage=" . (int)$from .
			" AND state IN ('approved','pending','completed')");
		return (int)$this->db->countAffected() === 1;
	}

	public function finish($attempt_id) {
		$this->query("UPDATE " . $this->attempt . " SET state='finalised', updated_at=UTC_TIMESTAMP()
			WHERE attempt_id=" . (int)$attempt_id . " AND state IN ('approved','pending','completed')
			AND local_payment_id IS NOT NULL AND history_stage=2 AND (intent='CHARGE' OR recurring_stage=2)");
		return $this->get($attempt_id);
	}

	public function releaseCheckout($checkout_id, $attempt_id) {
		$this->query("UPDATE " . $this->checkout . " AS c INNER JOIN " . $this->attempt . " AS a ON c.current_attempt_id=a.attempt_id
			SET c.browser_binding=NULL, c.cart_binding=NULL WHERE c.checkout_id=" . (int)$checkout_id .
			" AND a.attempt_id=" . (int)$attempt_id . " AND a.state='finalised'");
	}

	public function beginHandoff($attempt_id) {
		$this->query("UPDATE " . $this->attempt . " SET handoff_at=UTC_TIMESTAMP() WHERE attempt_id=" . (int)$attempt_id .
			" AND state='finalised' AND (handoff_at IS NULL OR handoff_at < UTC_TIMESTAMP() - INTERVAL 2 MINUTE)");
		return (int)$this->db->countAffected() === 1;
	}

	public function cartWasCleared($attempt) {
		if (!$attempt['cart_ids']) {
			return false;
		}
		$ids = array_map('intval', explode(',', $attempt['cart_ids']));
		return !$this->query("SELECT cart_id FROM `" . DB_PREFIX . "cart` WHERE cart_id IN (" . implode(',', $ids) . ") LIMIT 1")->num_rows;
	}

	public function hasHistoryMarker($order_id, $comment) {
		return (bool)$this->query("SELECT order_history_id FROM `" . DB_PREFIX . "order_history`
			WHERE order_id=" . (int)$order_id . " AND BINARY comment=" . $this->quote($comment) . " LIMIT 1")->num_rows;
	}

	public function recoveryList($store_id, $order_id = 0) {
		$filter = $order_id ? ' AND order_id=' . (int)$order_id : " AND state NOT IN ('finalised','failed','canceled')";
		return $this->query("SELECT attempt_id, order_id, reference_id, payment_id, state, intent, history_stage, recurring_stage, sandbox, location_id, created_at
			FROM " . $this->attempt . " WHERE store_id=" . (int)$store_id . $filter . " ORDER BY attempt_id DESC LIMIT 50")->rows;
	}
}
