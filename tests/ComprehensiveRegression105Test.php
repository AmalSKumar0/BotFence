<?php
/**
 * Comprehensive 1.0.5 Regression and Hardening Test Suite.
 *
 * Verifies all 18 mandatory regression scenarios covering security, timing,
 * timezone conversions, Turnstile, moderation mode, rate limiting, and integrations.
 *
 * @package Vighnaghna\Tests
 */

namespace Vighnaghna\Tests;

use PHPUnit\Framework\TestCase;
use Vighnaghna\Captcha_Engine;
use Vighnaghna\Token_Manager;
use Vighnaghna\Honeypot;
use Vighnaghna\Rate_Limiter;
use Vighnaghna\Risk_Engine;
use Vighnaghna\Logger;
use Vighnaghna\Turnstile;
use Vighnaghna\Database;
use Vighnaghna\Admin;
use Vighnaghna\Form_Detector;
use Vighnaghna\Integrations\Contact_Form_7;
use WPCF7_ContactForm;
use WPCF7_Submission;

class ComprehensiveRegression105Test extends TestCase {

	protected Captcha_Engine $engine;
	protected Token_Manager $token_manager;
	protected Honeypot $honeypot;
	protected Rate_Limiter $rate_limiter;
	protected Risk_Engine $risk_engine;
	protected Logger $logger;
	protected Turnstile $turnstile;
	protected Contact_Form_7 $cf7;

	protected function setUp(): void {
		parent::setUp();
		global $kl_test_options, $kl_test_transients, $wpdb, $wp_test_http_responses;

		$kl_test_options = array(
			'vighnaghna_enabled'                  => 1,
			'vighnaghna_secret_key'               => 'test_suite_hmac_secret_key_105',
			'vighnaghna_honeypot_enabled'         => 1,
			'vighnaghna_adaptive_challenge'       => 0,
			'vighnaghna_risk_threshold_challenge' => 30,
			'vighnaghna_risk_threshold_block'     => 60,
			'vighnaghna_min_submission_time'      => 2.5,
			'vighnaghna_rate_limit_ip_per_minute' => 5,
			'vighnaghna_rate_limit_ip_per_hour'   => 30,
			'vighnaghna_quarantine_duration'      => 900,
			'vighnaghna_turnstile_enabled'        => 0,
			'vighnaghna_turnstile_site_key'       => '1x00000000000000000000AA',
			'vighnaghna_turnstile_secret_key'     => '1x0000000000000000000000000000000AA',
			'vighnaghna_turnstile_strict_mode'    => 0,
			'vighnaghna_moderation_mode'          => 0,
			'vighnaghna_enable_cf7'               => 1,
		);

		$kl_test_transients     = array();
		$wpdb->logs_table       = array();
		$wpdb->rates_table      = array();
		$wp_test_http_responses = array();

		$this->token_manager = new Token_Manager();
		$this->token_manager->set_secret_key( 'test_suite_hmac_secret_key_105' );
		$this->honeypot     = new Honeypot();
		$this->rate_limiter = new Rate_Limiter();
		$this->risk_engine  = new Risk_Engine();
		$this->logger       = new Logger();
		$this->turnstile    = new Turnstile();

		$this->engine = new Captcha_Engine(
			$this->token_manager,
			$this->honeypot,
			$this->rate_limiter,
			$this->risk_engine,
			$this->logger,
			$this->turnstile
		);

		$this->cf7 = new Contact_Form_7( $this->engine );
		$this->cf7->register_hooks();

		$_SERVER['REMOTE_ADDR'] = '198.51.100.42';
		$_POST                  = array();
		Contact_Form_7::clear_cache();
	}

	protected function tearDown(): void {
		Contact_Form_7::clear_cache();
		parent::tearDown();
	}

	/**
	 * Scenario 1: Both historical false-negative scenarios (#3 and #7 from logs).
	 */
	public function test_scenario_01_historical_false_negatives_3_and_7(): void {
		// False Negative #3 (2026-11-17 00:32:48, 0s duration, previously score 0 and allow):
		// Bot submits instantly with 0ms duration.
		$now      = microtime( true );
		$tok_fn3  = $this->token_manager->generate_token( '1365', '212.30.36.42', $now );
		$res_fn3  = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_fn3['token'],
			'your-name'        => 'Instant Scraper Bot',
			'your-message'     => 'Spam advertisement content',
		), 'cf7', '1365' );

		$this->assertFalse( $res_fn3['is_valid'], 'FN #3: 0s bot submission must NOT be allowed' );
		$this->assertSame( 'block', $res_fn3['action'] );
		$this->assertSame( 100, $res_fn3['score'], 'FN #3: Instant bot must receive 100 risk score' );

		Contact_Form_7::clear_cache();

		// False Negative #7 (2026-11-18 08:52:44, 2.466s burst submission, repeated message):
		// First submission arrives from 31.171.130.42 with repeated text.
		$tok_fn7_1 = $this->token_manager->generate_token( '1365', '31.171.130.42', $now - 2.466 );
		$res_fn7_1 = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_fn7_1['token'],
			'your-name'        => 'Burst Bot User',
			'your-message'     => 'Identical burst attack message payload',
		), 'cf7', '1365' );

		Contact_Form_7::clear_cache();

		// Immediate second submission (same second, record #8 in log) with repeated identical message:
		$tok_fn7_2 = $this->token_manager->generate_token( '1365', '31.171.130.42', $now - 2.466 );
		$res_fn7_2 = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_fn7_2['token'],
			'your-name'        => 'Burst Bot User',
			'your-message'     => 'Identical burst attack message payload',
		), 'cf7', '1365' );

		$this->assertFalse( $res_fn7_2['is_valid'] );
		$this->assertSame( 'block', $res_fn7_2['action'] );
		$this->assertGreaterThanOrEqual( 60, $res_fn7_2['score'] );
	}

	/**
	 * Scenario 2: Valid legitimate CF7 submission (mail sent).
	 */
	public function test_scenario_02_valid_legitimate_cf7_submission(): void {
		$form_id  = '1365';
		$tok_data = $this->token_manager->generate_token( $form_id, '198.51.100.42', microtime( true ) - 4.2 );

		$_POST = array(
			'_wpcf7'                 => $form_id,
			'vighnaghna_token'       => $tok_data['token'],
			'your-name'              => 'Legitimate User',
			'your-email'             => 'user@example.com',
			'your-message'           => 'Hello, this is a clean human inquiry.',
			'vighnaghna_telemetry'   => base64_encode( (string) wp_json_encode( array(
				'elapsed_time' => 4.2,
				'mouse_moves'  => 25,
				'keystrokes'   => 40,
				'is_trusted'   => true,
			) ) ),
		);

		$is_spam   = $this->cf7->filter_spam( false );
		$skip_mail = $this->cf7->filter_skip_mail( false );

		$this->assertFalse( $is_spam, 'Legitimate submission must not be spam' );
		$this->assertFalse( $skip_mail, 'Mail delivery must not be skipped for legitimate submissions' );

		$trace = $this->engine->get_last_verification_trace();
		$this->assertSame( 'sent', $trace['mail_status'] );
		$this->assertSame( 'allow', $trace['security_decision'] );
	}

	/**
	 * Scenario 3: Missing, expired, tampered, and replayed tokens (rejected).
	 */
	public function test_scenario_03_missing_expired_tampered_and_replayed_tokens(): void {
		$form_id = 'test_tokens';

		// Missing token.
		$res_missing = $this->engine->verify_submission( array( 'your-name' => 'No Token' ), 'cf7', $form_id );
		$this->assertFalse( $res_missing['is_valid'] );
		$this->assertSame( 'block', $res_missing['action'] );
		$this->assertSame( 100, $res_missing['score'] );

		Contact_Form_7::clear_cache();

		// Expired token (issued 700s ago, lifetime is 600s).
		$tok_exp = $this->token_manager->generate_token( $form_id, '198.51.100.42', microtime( true ) - 700 );
		$res_exp = $this->engine->verify_submission( array( 'vighnaghna_token' => $tok_exp['token'] ), 'cf7', $form_id );
		$this->assertFalse( $res_exp['is_valid'] );
		$this->assertSame( 'block', $res_exp['action'] );
		$this->assertSame( 80, $res_exp['score'] );

		Contact_Form_7::clear_cache();

		// Tampered token.
		$tok_valid = $this->token_manager->generate_token( $form_id, '198.51.100.42', microtime( true ) - 5.0 );
		$res_tamper = $this->engine->verify_submission( array( 'vighnaghna_token' => $tok_valid['token'] . 'forged' ), 'cf7', $form_id );
		$this->assertFalse( $res_tamper['is_valid'] );
		$this->assertSame( 'block', $res_tamper['action'] );
		$this->assertSame( 100, $res_tamper['score'] );

		Contact_Form_7::clear_cache();

		// Replayed token (submitted twice).
		$tok_replay = $this->token_manager->generate_token( $form_id, '198.51.100.42', microtime( true ) - 5.0 );
		$first_use  = $this->engine->verify_submission( array( 'vighnaghna_token' => $tok_replay['token'] ), 'cf7', $form_id );
		$this->assertTrue( $first_use['is_valid'] );

		Contact_Form_7::clear_cache();

		$second_use = $this->engine->verify_submission( array( 'vighnaghna_token' => $tok_replay['token'] ), 'cf7', $form_id );
		$this->assertFalse( $second_use['is_valid'] );
		$this->assertSame( 'block', $second_use['action'] );
		$this->assertSame( 100, $second_use['score'] );
	}

	/**
	 * Scenario 4: Cross-form token reuse (rejected).
	 */
	public function test_scenario_04_cross_form_token_reuse(): void {
		$tok_form_a = $this->token_manager->generate_token( 'contact_us', '198.51.100.42', microtime( true ) - 5.0 );

		// Attacker attempts to reuse token from contact_us on checkout_form.
		$res = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_form_a['token'],
			'amount'           => '500',
		), 'cf7', 'checkout_form' );

		$this->assertFalse( $res['is_valid'], 'Cross-form token reuse must be rejected' );
		$this->assertSame( 'block', $res['action'] );
		$this->assertSame( 100, $res['score'] );
	}

	/**
	 * Scenario 5: Zero-duration and missing-duration cases.
	 */
	public function test_scenario_05_zero_duration_and_missing_duration_cases(): void {
		// Zero duration.
		$tok_zero = $this->token_manager->generate_token( 'zero_test', '198.51.100.42', microtime( true ) );
		$res_zero = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_zero['token'],
		), 'cf7', 'zero_test' );

		$this->assertFalse( $res_zero['is_valid'] );
		$this->assertSame( 'block', $res_zero['action'] );
		$this->assertSame( 100, $res_zero['score'] );

		// Missing duration in risk engine.
		$res_missing = $this->risk_engine->evaluate( array(
			'token_status'  => 'valid',
			'timing_status' => 'missing',
			'duration_ms'   => null,
		) );
		$this->assertSame( 'block', $res_missing['action'] );
		$this->assertGreaterThanOrEqual( 60, $res_missing['score'] );
	}

	/**
	 * Scenario 6: Fast legitimate submissions (autofill/assistive allowed).
	 */
	public function test_scenario_06_fast_legitimate_submissions_autofill_assistive(): void {
		$form_id  = 'fast_autofill';
		$tok_data = $this->token_manager->generate_token( $form_id, '198.51.100.42', microtime( true ) - 2.5 );

		$telemetry = base64_encode( (string) wp_json_encode( array(
			'elapsed_time' => 0.85, // Fast interaction via browser autofill
			'autofill'     => true,
			'paste_count'  => 1,
			'is_trusted'   => true,
		) ) );

		$res = $this->engine->verify_submission( array(
			'vighnaghna_token'     => $tok_data['token'],
			'vighnaghna_telemetry' => $telemetry,
			'your-name'            => 'Autofill User',
			'your-email'           => 'autofill@example.com',
		), 'cf7', $form_id );

		$this->assertTrue( $res['is_valid'], 'Fast submission with browser autofill and aged token must not be blocked' );
		$this->assertSame( 'allow', $res['action'] );
	}

	/**
	 * Scenario 7: Slow, low-frequency automated submissions (honeypot/signals caught).
	 */
	public function test_scenario_07_slow_low_frequency_automated_submission(): void {
		$form_id    = 'slow_bot_form';
		$tok_data   = $this->token_manager->generate_token( $form_id, '198.51.100.42', microtime( true ) - 15.0 );
		$trap_field = $this->honeypot->get_dynamic_field_name( 0 );

		$res = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_data['token'],
			$trap_field        => 'Automated scraper bot crawling form',
			'your-message'     => 'Slow bot message after 15 seconds',
		), 'cf7', $form_id );

		$this->assertFalse( $res['is_valid'], 'Slow bot filling honeypot must be blocked' );
		$this->assertSame( 'block', $res['action'] );
		$this->assertSame( 100, $res['score'] );
	}

	/**
	 * Scenario 8: Successful and failed Turnstile verification.
	 */
	public function test_scenario_08_successful_and_failed_turnstile_verification(): void {
		global $wp_test_http_responses;
		update_option( 'vighnaghna_turnstile_enabled', 1 );
		update_option( 'vighnaghna_turnstile_strict_mode', 1 );

		// Case A: Successful Turnstile verification.
		$wp_test_http_responses[ Turnstile::VERIFY_URL ] = array(
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'body'     => (string) json_encode( array( 'success' => true, 'hostname' => 'example.com' ) ),
		);

		$tok_data = $this->token_manager->generate_token( 'turnstile_form', '198.51.100.42', microtime( true ) - 5.0 );
		$res_pass = $this->engine->verify_submission( array(
			'vighnaghna_token'              => $tok_data['token'],
			'cf-turnstile-response'         => 'valid_turnstile_response_token_abc123',
			'your-message'                  => 'Human inquiry with valid Turnstile',
		), 'cf7', 'turnstile_form' );

		$this->assertTrue( $res_pass['is_valid'] );
		$this->assertSame( 'allow', $res_pass['action'] );

		Contact_Form_7::clear_cache();

		// Case B: Failed Turnstile verification with strict mode -> Hard block.
		$wp_test_http_responses[ Turnstile::VERIFY_URL ] = array(
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'body'     => (string) json_encode( array( 'success' => false, 'error-codes' => array( 'invalid-input-response' ) ) ),
		);

		$tok_data2 = $this->token_manager->generate_token( 'turnstile_form', '198.51.100.42', microtime( true ) - 5.0 );
		$res_fail  = $this->engine->verify_submission( array(
			'vighnaghna_token'      => $tok_data2['token'],
			'cf-turnstile-response' => 'invalid_turnstile_token',
		), 'cf7', 'turnstile_form' );

		$this->assertFalse( $res_fail['is_valid'] );
		$this->assertSame( 'block', $res_fail['action'] );
		$this->assertSame( 100, $res_fail['score'] );

		update_option( 'vighnaghna_turnstile_enabled', 0 );
		update_option( 'vighnaghna_turnstile_strict_mode', 0 );
	}

	public function test_strict_verification_with_incomplete_credentials(): void {
		update_option( 'vighnaghna_turnstile_enabled', 1 );
		update_option( 'vighnaghna_turnstile_strict_mode', 1 );
		update_option( 'vighnaghna_turnstile_secret_key', '' );

		$token = $this->token_manager->generate_token( 'contact', '198.51.100.42', time() - 5 );
		$result = $this->engine->verify_submission( array( 'vighnaghna_token' => $token['token'] ), 'cf7', 'contact' );
		$this->assertSame( 'block', $result['action'] );
		$this->assertStringContainsString( 'temporarily unavailable', $result['error_message'] );
	}

	public function test_expired_token_with_low_advisory_weight(): void {
		update_option( 'vighnaghna_weight_expired_token', 1 );
		$token = $this->token_manager->generate_token( 'contact', '198.51.100.42', time() - 7200 );
		$result = $this->engine->verify_submission( array( 'vighnaghna_token' => $token['token'] ), 'cf7', 'contact' );
		$this->assertSame( 'block', $result['action'] );
		$this->assertStringContainsString( 'refresh the page', $result['error_message'] );
	}

	/**
	 * Scenario 9: Provider timeout and outage.
	 */
	public function test_scenario_09_turnstile_provider_timeout_and_outage(): void {
		global $wp_test_http_responses;
		update_option( 'vighnaghna_turnstile_enabled', 1 );

		// Simulate cURL timeout / network error.
		$wp_test_http_responses[ Turnstile::VERIFY_URL ] = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );

		// In non-strict mode: provider timeout must fail open (advisory) rather than breaking human form.
		update_option( 'vighnaghna_turnstile_strict_mode', 0 );
		$tok_data = $this->token_manager->generate_token( 'outage_form', '198.51.100.42', microtime( true ) - 5.0 );
		$res_open = $this->engine->verify_submission( array(
			'vighnaghna_token'      => $tok_data['token'],
			'cf-turnstile-response' => 'valid_looking_token_during_outage',
			'your-message'          => 'Submitting while Cloudflare is experiencing an outage',
		), 'cf7', 'outage_form' );

		$this->assertTrue( $res_open['is_valid'], 'Non-strict mode must fail open on provider outage' );
		$this->assertSame( 'allow', $res_open['action'] );

		Contact_Form_7::clear_cache();

		// In strict mode: provider timeout must hard-block.
		update_option( 'vighnaghna_turnstile_strict_mode', 1 );
		$tok_data2 = $this->token_manager->generate_token( 'outage_form', '198.51.100.42', microtime( true ) - 5.0 );
		$res_strict = $this->engine->verify_submission( array(
			'vighnaghna_token'      => $tok_data2['token'],
			'cf-turnstile-response' => 'valid_looking_token_during_outage',
		), 'cf7', 'outage_form' );

		$this->assertFalse( $res_strict['is_valid'], 'Strict mode must block on provider outage' );
		$this->assertSame( 'block', $res_strict['action'] );

		update_option( 'vighnaghna_turnstile_enabled', 0 );
		update_option( 'vighnaghna_turnstile_strict_mode', 0 );
	}

	/**
	 * Scenario 10: Rate-limit enforcement (hard blocks).
	 */
	public function test_scenario_10_rate_limit_enforcement(): void {
		$form_id   = 'rate_limit_form';
		$client_ip = '198.51.100.99';
		$_SERVER['REMOTE_ADDR'] = $client_ip;

		// Exceed per-minute limit (limit is 5).
		for ( $i = 0; $i < 5; $i++ ) {
			$tok = $this->token_manager->generate_token( $form_id, $client_ip, microtime( true ) - 5.0 );
			Contact_Form_7::clear_cache();
			$this->engine->verify_submission( array(
				'vighnaghna_token' => $tok['token'],
				'msg'              => 'Submission ' . $i,
			), 'cf7', $form_id );
		}

		Contact_Form_7::clear_cache();

		// 6th submission should exceed limit and be hard-blocked.
		$tok_6 = $this->token_manager->generate_token( $form_id, $client_ip, microtime( true ) - 5.0 );
		$res_6 = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_6['token'],
			'msg'              => 'Submission 6',
		), 'cf7', $form_id );

		$this->assertFalse( $res_6['is_valid'] );
		$this->assertSame( 'block', $res_6['action'] );
		$this->assertSame( 100, $res_6['score'] );
	}

	/**
	 * Scenario 11: Attempted mail delivery after rejection and moderation.
	 */
	public function test_scenario_11_attempted_mail_delivery_after_rejection_and_moderation(): void {
		$form_id = 'mail_check_form';

		// Case A: Spam submission -> mail skipped cleanly.
		$_POST = array(
			'_wpcf7'           => $form_id,
			'vighnaghna_token' => 'invalid_tampered_token',
		);
		$skip_mail = $this->cf7->filter_skip_mail( false );
		$this->assertTrue( $skip_mail, 'Spam must skip mail delivery' );

		Contact_Form_7::clear_cache();

		// Case B: Clean human with Moderation-Before-Email mode enabled -> mail held!
		update_option( 'vighnaghna_moderation_mode', 1 );
		$tok_data = $this->token_manager->generate_token( $form_id, '198.51.100.42', microtime( true ) - 5.0 );
		$_POST = array(
			'_wpcf7'           => $form_id,
			'vighnaghna_token' => $tok_data['token'],
			'your-message'     => 'Clean inquiry during moderation mode',
		);

		$is_spam   = $this->cf7->filter_spam( false );
		$skip_mail = $this->cf7->filter_skip_mail( false );

		$this->assertFalse( $is_spam, 'Clean submission in moderation mode must NOT be flagged as spam' );
		$this->assertTrue( $skip_mail, 'Mail delivery must be held/skipped when moderation mode is active' );

		$trace = $this->engine->get_last_verification_trace();
		$this->assertSame( 'held', $trace['mail_status'] );

		update_option( 'vighnaghna_moderation_mode', 0 );
	}

	/**
	 * Scenario 12: Repeated AJAX submissions.
	 */
	public function test_scenario_12_repeated_ajax_submissions(): void {
		$form_id  = 'ajax_form';
		$tok_data = $this->token_manager->generate_token( $form_id, '198.51.100.42', microtime( true ) - 5.0 );

		// First AJAX request.
		$res1 = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_data['token'],
			'your-name'        => 'Ajax User',
		), 'cf7', $form_id );
		$this->assertTrue( $res1['is_valid'] );

		Contact_Form_7::clear_cache();

		// Second AJAX request with exact same token -> replay failure.
		$res2 = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_data['token'],
			'your-name'        => 'Ajax User',
		), 'cf7', $form_id );
		$this->assertFalse( $res2['is_valid'] );
		$this->assertSame( 'block', $res2['action'] );

		Contact_Form_7::clear_cache();

		// Third AJAX request after fetching fresh token -> succeeds!
		$tok_fresh = $this->token_manager->generate_token( $form_id, '198.51.100.42', microtime( true ) - 3.0 );
		$res3      = $this->engine->verify_submission( array(
			'vighnaghna_token' => $tok_fresh['token'],
			'your-name'        => 'Ajax User',
		), 'cf7', $form_id );
		$this->assertTrue( $res3['is_valid'] );
	}

	/**
	 * Scenario 13: Token refresh on cached pages.
	 */
	public function test_scenario_13_token_refresh_on_cached_pages(): void {
		// Tokens generated with 'cached_page' form ID can be validated for specific forms.
		$cached_token = $this->token_manager->generate_token( 'cached_page', '198.51.100.42', microtime( true ) - 4.0 );
		$val_result   = $this->token_manager->validate_token( $cached_token['token'], 'contact_form_10', '198.51.100.42' );

		$this->assertTrue( $val_result['is_valid'] );
		$this->assertSame( 'valid', $val_result['status'] );
	}

	/**
	 * Scenario 14: UTC-to-IST conversion (+5:30 offset).
	 */
	public function test_scenario_14_utc_to_ist_conversion(): void {
		$utc_midnight = '2026-11-20 00:00:00';
		$ist_expected = '2026-11-20 05:30:00 IST';
		$this->assertSame( $ist_expected, Logger::to_ist( $utc_midnight ) );

		// FN #7 timestamp in UTC:
		$utc_fn7 = '2026-11-18 08:52:44';
		$ist_fn7 = '2026-11-18 14:22:44 IST';
		$this->assertSame( $ist_fn7, Logger::to_ist( $utc_fn7 ) );
	}

	/**
	 * Scenario 15: Daylight-saving timezone conversions.
	 */
	public function test_scenario_15_daylight_saving_timezone_conversions(): void {
		// Summer: EDT is UTC-4.
		$summer_utc = '2026-07-01 12:00:00';
		$summer_ny  = Logger::convert_tz( $summer_utc, 'America/New_York' );
		$this->assertSame( '2026-07-01 08:00:00 EDT', $summer_ny );

		// Winter: EST is UTC-5.
		$winter_utc = '2026-01-01 12:00:00';
		$winter_ny  = Logger::convert_tz( $winter_utc, 'America/New_York' );
		$this->assertSame( '2026-01-01 07:00:00 EST', $winter_ny );
	}

	/**
	 * Scenario 16: Legacy database records with unknown timezone.
	 */
	public function test_scenario_16_legacy_database_records_with_unknown_timezone(): void {
		$db = new Database();
		$db->create_tables();

		// Formatting a historical timestamp marked as legacy.
		$display = Logger::format_display( '2026-11-17 00:32:48', true );
		$this->assertIsArray( $display );
		$this->assertArrayHasKey( 'utc', $display );
		$this->assertStringContainsString( '2026-11-17 00:32:48', $display['utc'] );
	}

	/**
	 * Scenario 17: Settings saved from different dashboard tabs (unrelated options preserved).
	 */
	public function test_scenario_17_settings_saved_from_different_dashboard_tabs(): void {
		$detector = new Form_Detector( $this->engine );
		$admin    = new Admin( $this->engine, $detector );

		// Initialize baseline options.
		update_option( 'vighnaghna_enabled', 1 );
		update_option( 'vighnaghna_risk_threshold_block', 65 );
		update_option( 'vighnaghna_rate_limit_ip_per_minute', 7 );
		update_option( 'vighnaghna_enable_cf7', 1 );

		// Simulate saving Integrations tab:
		$_POST = array(
			'vighnaghna_save_settings'       => '1',
			'vighnaghna_save_settings_nonce' => wp_create_nonce( 'vighnaghna_save_settings_action' ),
			'vighnaghna_current_tab'         => 'integrations',
			'vighnaghna_enable_cf7'          => '1',
			'vighnaghna_excluded_forms'      => 'cf7:999',
		);

		// Reflection to invoke protected save_settings.
		$ref = new \ReflectionMethod( $admin, 'save_settings' );
		$ref->invoke( $admin );

		// Crucial verification: options from other tabs must remain UNCHANGED!
		$this->assertSame( 1, (int) get_option( 'vighnaghna_enabled' ), 'Engine master switch must NOT be reset to 0' );
		$this->assertSame( 65, (int) get_option( 'vighnaghna_risk_threshold_block' ), 'Risk block threshold must NOT be wiped' );
		$this->assertSame( 7, (int) get_option( 'vighnaghna_rate_limit_ip_per_minute' ), 'Rate limit must NOT be wiped' );
		$this->assertSame( 'cf7:999', get_option( 'vighnaghna_excluded_forms' ) );

		// Simulate saving Rates tab:
		$_POST = array(
			'vighnaghna_save_settings'            => '1',
			'vighnaghna_save_settings_nonce'      => wp_create_nonce( 'vighnaghna_save_settings_action' ),
			'vighnaghna_current_tab'              => 'rates',
			'vighnaghna_rate_limit_ip_per_minute' => '9',
		);

		$ref->invoke( $admin );

		$this->assertSame( 9, (int) get_option( 'vighnaghna_rate_limit_ip_per_minute' ) );
		$this->assertSame( 1, (int) get_option( 'vighnaghna_enabled' ), 'Engine switch still preserved' );
		$this->assertSame( 'cf7:999', get_option( 'vighnaghna_excluded_forms' ), 'Excluded forms still preserved' );
	}

	/**
	 * Scenario 18: Normal WordPress transactional mail unaffected by CF7 protection.
	 */
	public function test_scenario_18_normal_wordpress_transactional_mail_unaffected(): void {
		// Vighnaghna only hooks CF7-specific filters (wpcf7_skip_mail, wpcf7_before_send_mail).
		// Standard wp_mail filter remains untouched.
		$mail_args = array(
			'to'      => 'admin@example.com',
			'subject' => 'Password Reset',
			'message' => 'Click here to reset your password.',
		);

		$filtered_mail = apply_filters( 'wp_mail', $mail_args );
		$this->assertSame( $mail_args, $filtered_mail, 'Transactional wp_mail must not be modified or blocked by form adapters' );
	}
}
