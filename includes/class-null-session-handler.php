<?php
/**
 * Ephemeral in-memory WC_Session implementation for isolated admin rate calculation.
 *
 * Prevents carrier plugins or debug helpers that call wc_add_notice() or WC()->session
 * from throwing null-pointer errors or polluting the admin user's real session/cookies.
 *
 * @package WooAdminShippingRates
 */

declare(strict_types=1);

namespace WooAdminShippingRates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Session' ) && defined( 'WC_ABSPATH' ) ) {
	include_once WC_ABSPATH . 'includes/abstracts/abstract-wc-session.php';
}

/**
 * In-memory no-op session handler.
 */
class Null_Session_Handler extends \WC_Session {

	/**
	 * Constructor.
	 *
	 * @param string|int $customer_id Customer identifier for the temporary session.
	 */
	public function __construct( $customer_id = '' ) {
		$this->_customer_id = '' !== (string) $customer_id ? (string) $customer_id : 'wasr_admin_calc';
		$this->_data        = array();
		$this->_dirty       = false;
	}

	/**
	 * Initialize session (no-op).
	 *
	 * @return void
	 */
	public function init() {}

	/**
	 * Whether a session exists.
	 *
	 * @return bool
	 */
	public function has_session(): bool {
		return true;
	}

	/**
	 * Set session cookie (no-op).
	 *
	 * @param bool $set Whether to set cookie.
	 * @return void
	 */
	public function set_customer_session_cookie( $set ): void {}

	/**
	 * Return session cookie data (always false for ephemeral session).
	 *
	 * @return false
	 */
	public function get_session_cookie() {
		return false;
	}

	/**
	 * Persist session data (no-op).
	 *
	 * @return void
	 */
	public function save_data(): void {
		$this->_dirty = false;
	}

	/**
	 * Destroy ephemeral session data.
	 *
	 * @return void
	 */
	public function destroy_session(): void {
		$this->_data  = array();
		$this->_dirty = false;
	}

	/**
	 * Forget session data.
	 *
	 * @return void
	 */
	public function forget_session(): void {
		$this->destroy_session();
	}
}
