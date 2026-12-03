<?php
/**
 * Cloudflare Turnstile Integration for Vighnaghna.
 *
 * @package Vighnaghna
 */

namespace Vighnaghna;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Turnstile
 */
class Turnstile {

	/**
	 * Cloudflare Turnstile siteverify endpoint.
	 */
	public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

	/**
	 * Token Manager instance for replay protection.
	 *
	 * @var Token_Manager|null
	 */
	protected ?Token_Manager $token_manager;

	/**
	 * Mock verify callback for automated testing.
	 *
	 * @var callable|null
	 */
	protected static $mock_verifier = null;

	/**
	 * Constructor.
	 *
	 * @param Token_Manager|null $token_manager Token manager.
	 */
	public function __construct( ?Token_Manager $token_manager = null ) {
		$this->token_manager = $token_manager;
	}

	/**
	 * Sets a mock verifier callback for automated unit and regression testing.
	 *
	 * @param callable|null $callback Callback receiving ($token, $client_ip, $form_id).
	 */
	public static function set_mock_verifier( ?callable $callback ): void {
		self::$mock_verifier = $callback;
	}

	/**
	 * Checks whether Cloudflare Turnstile integration is enabled.
	 *
	 * @return bool True if enabled in settings.
	 */
	public function is_enabled(): bool {
		$enabled = get_option( 'vighnaghna_turnstile_enabled' );
		if ( false === $enabled || null === $enabled ) {
			$enabled = get_option( 'botfence_turnstile_enabled' );
		}
		if ( false === $enabled || null === $enabled ) {
			$enabled = get_option( 'kl_antispam_turnstile_enabled', 0 );
		}

		return (bool) $enabled;
	}

	/**
	 * Checks whether strict Turnstile verification is enabled.
	 *
	 * When enabled, every accepted submission MUST have passed server-side Turnstile verification.
	 *
	 * @return bool True if strict verification is required.
	 */
	public function is_strict(): bool {
		$strict = get_option( 'vighnaghna_turnstile_strict_mode' );
		if ( false === $strict || null === $strict ) {
			$strict = get_option( 'vighnaghna_turnstile_strict' );
		}
		if ( false === $strict || null === $strict ) {
			$strict = get_option( 'botfence_turnstile_strict_mode' );
		}
		if ( false === $strict || null === $strict ) {
			$strict = get_option( 'botfence_turnstile_strict' );
		}
		if ( false === $strict || null === $strict ) {
			$strict = get_option( 'kl_antispam_turnstile_strict_mode' );
		}
		if ( false === $strict || null === $strict ) {
			$strict = get_option( 'kl_antispam_turnstile_strict', 0 );
		}

		return (bool) $strict;
	}

	/**
	 * Retrieves the configured Turnstile Site Key.
	 *
	 * @return string Public site key.
	 */
	public function get_site_key(): string {
		$key = get_option( 'vighnaghna_turnstile_site_key' );
		if ( false === $key || null === $key || '' === trim( (string) $key ) ) {
			$key = get_option( 'botfence_turnstile_site_key' );
		}
		if ( false === $key || null === $key || '' === trim( (string) $key ) ) {
			$key = get_option( 'kl_antispam_turnstile_site_key', '' );
		}

		return trim( (string) $key );
	}

	/**
	 * Retrieves the configured Turnstile Secret Key.
	 *
	 * @return string Secret key.
	 */
	public function get_secret_key(): string {
		$key = get_option( 'vighnaghna_turnstile_secret_key' );
		if ( false === $key || null === $key || '' === trim( (string) $key ) ) {
			$key = get_option( 'botfence_turnstile_secret_key' );
		}
		if ( false === $key || null === $key || '' === trim( (string) $key ) ) {
			$key = get_option( 'kl_antispam_turnstile_secret_key', '' );
		}

		return trim( (string) $key );
	}

	/**
	 * Verifies a Cloudflare Turnstile response token.
	 *
	 * Executes cheap local checks (format, length, replay) before making the external API request.
	 *
	 * @param string|null $token     Visitor's cf-turnstile-response token.
	 * @param string      $client_ip Visitor IP.
	 * @param string      $form_id   Form ID.
	 * @return array{
	 *     success: bool,
	 *     status: string,
	 *     error_message: string,
	 *     error_codes: array<int, string>,
	 *     hostname: string,
	 *     action: string
	 * }
	 */
	public function verify( ?string $token, string $client_ip = '', string $form_id = '' ): array {
		if ( ! $this->is_enabled() ) {
			return array(
				'success'       => true,
				'status'        => 'disabled',
				'error_message' => '',
				'error_codes'   => array(),
				'hostname'      => '',
				'action'        => '',
			);
		}

		if ( '' === $this->get_site_key() || '' === $this->get_secret_key() ) {
			return array(
				'success'       => false,
				'status'        => 'unconfigured',
				'error_message' => __( 'Security verification is temporarily unavailable.', 'vighnaghna' ),
				'error_codes'   => array( 'missing-credentials' ),
				'hostname'      => '',
				'action'        => '',
			);
		}

		// 1. Cheap local check: Missing token.
		$clean_token = is_string( $token ) ? trim( $token ) : '';
		if ( empty( $clean_token ) ) {
			return array(
				'success'       => false,
				'status'        => 'missing',
				'error_message' => __( 'Cloudflare Turnstile verification response is missing.', 'vighnaghna' ),
				'error_codes'   => array( 'missing-input-response' ),
				'hostname'      => '',
				'action'        => '',
			);
		}

		// 2. Cheap local check: Malformed token length.
		if ( strlen( $clean_token ) < 10 || strlen( $clean_token ) > 4096 ) {
			return array(
				'success'       => false,
				'status'        => 'malformed',
				'error_message' => __( 'Cloudflare Turnstile token is invalid or malformed.', 'vighnaghna' ),
				'error_codes'   => array( 'invalid-input-response' ),
				'hostname'      => '',
				'action'        => '',
			);
		}

		// 3. Cheap local check: Single-use Replay Prevention.
		$token_hash = hash( 'sha256', 'turnstile_' . $clean_token );
		if ( $this->token_manager ) {
			$now_dt   = gmdate( 'Y-m-d H:i:s' );
			$exp_dt   = gmdate( 'Y-m-d H:i:s', time() + 3600 );
			$consumed = $this->token_manager->consume_token_atomically( $token_hash, $form_id, $now_dt, $exp_dt );
			if ( ! $consumed ) {
				return array(
					'success'       => false,
					'status'        => 'replayed',
					'error_message' => __( 'Cloudflare Turnstile token has already been consumed (replay detected).', 'vighnaghna' ),
					'error_codes'   => array( 'token-replayed' ),
					'hostname'      => '',
					'action'        => '',
				);
			}
		}

		// Allow test mocks to simulate verification outcomes.
		if ( null !== self::$mock_verifier && is_callable( self::$mock_verifier ) ) {
			$mock_result = call_user_func( self::$mock_verifier, $clean_token, $client_ip, $form_id );
			if ( is_array( $mock_result ) ) {
				return $mock_result;
			}
		}

		// 4. Server-Side Verification Request to Cloudflare.
		$secret_key = $this->get_secret_key();
		$body_args  = array(
			'secret'   => $secret_key,
			'response' => $clean_token,
		);

		if ( ! empty( $client_ip ) && filter_var( $client_ip, FILTER_VALIDATE_IP ) ) {
			$body_args['remoteip'] = $client_ip;
		}

		$request_args = array(
			'body'        => $body_args,
			'timeout'     => 5, // 5 seconds maximum to prevent blocking form submission.
			'redirection' => 2,
			'httpversion' => '1.1',
			'user-agent'  => 'Vighnaghna-AntiSpam/' . ( defined( 'VIGHNAGHNA_VERSION' ) ? VIGHNAGHNA_VERSION : '1.0.5' ),
			'headers'     => array(
				'Accept' => 'application/json',
			),
		);

		$response = wp_remote_post( self::VERIFY_URL, $request_args );

		if ( is_wp_error( $response ) ) {
			$error_code = $response->get_error_code();
			$is_timeout = 'http_request_failed' === $error_code && str_contains( strtolower( $response->get_error_message() ), 'timed out' );
			$status     = $is_timeout ? 'timeout' : 'outage';

			return array(
				'success'       => false,
				'status'        => $status,
				'error_message' => __( 'Could not contact Cloudflare Turnstile verification server.', 'vighnaghna' ),
				'error_codes'   => array( $status ),
				'hostname'      => '',
				'action'        => '',
			);
		}

		$response_code = (int) wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );

		if ( $response_code < 200 || $response_code >= 300 || empty( $response_body ) ) {
			return array(
				'success'       => false,
				'status'        => 'outage',
				'error_message' => sprintf(
					/* translators: %d: HTTP status code */
					__( 'Cloudflare Turnstile verification server returned error status %d.', 'vighnaghna' ),
					$response_code
				),
				'error_codes'   => array( 'http-' . $response_code ),
				'hostname'      => '',
				'action'        => '',
			);
		}

		$data = json_decode( $response_body, true );
		if ( ! is_array( $data ) ) {
			return array(
				'success'       => false,
				'status'        => 'outage',
				'error_message' => __( 'Cloudflare Turnstile verification returned an invalid response.', 'vighnaghna' ),
				'error_codes'   => array( 'invalid-json' ),
				'hostname'      => '',
				'action'        => '',
			);
		}

		$is_success  = true === ( $data['success'] ?? false );
		$error_codes = isset( $data['error-codes'] ) && is_array( $data['error-codes'] ) ? $data['error-codes'] : array();
		$hostname    = sanitize_text_field( (string) ( $data['hostname'] ?? '' ) );
		$action      = sanitize_text_field( (string) ( $data['action'] ?? '' ) );

		if ( ! $is_success ) {
			return array(
				'success'       => false,
				'status'        => 'fail',
				'error_message' => __( 'Cloudflare Turnstile verification failed.', 'vighnaghna' ),
				'error_codes'   => $error_codes,
				'hostname'      => $hostname,
				'action'        => $action,
			);
		}

		// Optional hostname matching check.
		$expected_hostname = get_option( 'vighnaghna_turnstile_hostname' );
		if ( ! empty( $expected_hostname ) && is_string( $expected_hostname ) ) {
			if ( strtolower( trim( $expected_hostname ) ) !== strtolower( trim( $hostname ) ) ) {
				return array(
					'success'       => false,
					'status'        => 'hostname_mismatch',
					'error_message' => __( 'Turnstile verification hostname does not match expected site domain.', 'vighnaghna' ),
					'error_codes'   => array( 'hostname-mismatch' ),
					'hostname'      => $hostname,
					'action'        => $action,
				);
			}
		}

		// Optional action matching check.
		$expected_action = get_option( 'vighnaghna_turnstile_action' );
		if ( ! empty( $expected_action ) && is_string( $expected_action ) ) {
			if ( trim( $expected_action ) !== trim( $action ) ) {
				return array(
					'success'       => false,
					'status'        => 'action_mismatch',
					'error_message' => __( 'Turnstile verification action does not match expected form action.', 'vighnaghna' ),
					'error_codes'   => array( 'action-mismatch' ),
					'hostname'      => $hostname,
					'action'        => $action,
				);
			}
		}

		return array(
			'success'       => true,
			'status'        => 'pass',
			'error_message' => '',
			'error_codes'   => array(),
			'hostname'      => $hostname,
			'action'        => $action,
		);
	}

	/**
	 * Renders the Cloudflare Turnstile widget HTML markup.
	 *
	 * @param string $form_id Form identifier.
	 * @return string HTML markup or empty string if disabled.
	 */
	public function render_widget( string $form_id = '' ): string {
		if ( ! $this->is_enabled() || '' === $this->get_site_key() || '' === $this->get_secret_key() ) {
			return '';
		}

		$site_key = esc_attr( $this->get_site_key() );
		$expected = get_option( 'vighnaghna_turnstile_action' );
		$action   = is_string( $expected ) && '' !== $expected ? $expected : substr( sanitize_key( $form_id ), 0, 32 );
		$action   = esc_attr( '' !== $action ? $action : 'vighnaghna_form' );
		wp_enqueue_script( 'vighnaghna-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true );

		$html  = "\n<!-- Vighnaghna Cloudflare Turnstile -->\n";
		$html .= '<div class="cf-turnstile vighnaghna-turnstile-widget" data-sitekey="' . $site_key . '" data-action="' . $action . '" data-theme="auto"></div>' . "\n";
		$html .= "<!-- End Vighnaghna Cloudflare Turnstile -->\n";

		return $html;
	}
}

// Backwards compatibility aliases.
if ( ! class_exists( '\BotFence\Turnstile', false ) ) {
	class_alias( '\Vighnaghna\Turnstile', '\BotFence\Turnstile' );
}
if ( ! class_exists( '\KL_Anti_Spam\Turnstile', false ) ) {
	class_alias( '\Vighnaghna\Turnstile', '\KL_Anti_Spam\Turnstile' );
}
