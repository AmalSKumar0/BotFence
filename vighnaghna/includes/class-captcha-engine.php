<?php
/**
 * Master Anti-Spam & Security Engine for Vighnaghna.
 *
 * @package Vighnaghna
 */

namespace Vighnaghna;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Captcha_Engine
 */
class Captcha_Engine {

	/**
	 * Token Manager instance.
	 *
	 * @var Token_Manager
	 */
	protected Token_Manager $token_manager;

	/**
	 * Honeypot instance.
	 *
	 * @var Honeypot
	 */
	protected Honeypot $honeypot;

	/**
	 * Rate Limiter instance.
	 *
	 * @var Rate_Limiter
	 */
	protected Rate_Limiter $rate_limiter;

	/**
	 * Risk Engine instance.
	 *
	 * @var Risk_Engine
	 */
	protected Risk_Engine $risk_engine;

	/**
	 * Logger instance.
	 *
	 * @var Logger
	 */
	protected Logger $logger;

	/**
	 * Cloudflare Turnstile instance.
	 *
	 * @var Turnstile
	 */
	protected Turnstile $turnstile;

	/**
	 * Complete diagnostic lifecycle trace for the most recent verification.
	 *
	 * @var array<string, mixed>|null
	 */
	protected ?array $last_verification_trace = null;

	/**
	 * Constructor.
	 *
	 * @param Token_Manager|null $token_manager Token manager.
	 * @param Honeypot|null      $honeypot      Honeypot.
	 * @param Rate_Limiter|null  $rate_limiter  Rate limiter.
	 * @param Risk_Engine|null   $risk_engine   Risk engine.
	 * @param Logger|null        $logger        Logger.
	 * @param Turnstile|null     $turnstile     Turnstile.
	 */
	public function __construct(
		?Token_Manager $token_manager = null,
		?Honeypot $honeypot = null,
		?Rate_Limiter $rate_limiter = null,
		?Risk_Engine $risk_engine = null,
		?Logger $logger = null,
		?Turnstile $turnstile = null
	) {
		$this->token_manager = $token_manager ?? new Token_Manager();
		$this->honeypot      = $honeypot ?? new Honeypot();
		$this->rate_limiter  = $rate_limiter ?? new Rate_Limiter();
		$this->risk_engine   = $risk_engine ?? new Risk_Engine();
		$this->logger        = $logger ?? new Logger();
		$this->turnstile     = $turnstile ?? new Turnstile( $this->token_manager );
	}

	/**
	 * Verifies a form submission across all detection layers.
	 *
	 * @param array<string, mixed> $submission_data POST data or submission payload.
	 * @param string               $form_type       Form builder type (cf7, wpforms, etc.).
	 * @param string               $form_id         Form ID or name.
	 * @return array{
	 *     is_valid: bool,
	 *     action: string,
	 *     score: int,
	 *     error_message: string,
	 *     signals: array<int, array{code: string, name: string, points: int, details: string}>
	 * }
	 */
	public function verify_submission( array $submission_data, string $form_type = 'generic', string $form_id = '' ): array {
		// 0. Check if global protection is disabled or form is explicitly excluded.
		// Diagnostic simulation requests bypass global disable toggle so admins can test rules.
		if ( 'test_simulation' !== $form_type ) {
			$is_enabled = get_option( 'vighnaghna_enabled' );
			if ( false === $is_enabled || null === $is_enabled ) {
				$is_enabled = get_option( 'botfence_enabled' );
			}
			if ( false === $is_enabled || null === $is_enabled ) {
				$is_enabled = get_option( 'kl_antispam_enabled', 1 );
			}

			if ( ! (bool) $is_enabled || $this->is_form_excluded( $form_type, $form_id ) ) {
				return array(
					'is_valid'      => true,
					'action'        => 'allow',
					'score'         => 0,
					'error_message' => '',
					'signals'       => array(),
				);
			}
		}

		$client_ip = $this->rate_limiter->get_client_ip();
		$ip_hash   = $this->rate_limiter->hash_ip( $client_ip );
		$masked_ip = $this->rate_limiter->mask_ip( $client_ip );

		// 1. Telemetry Extraction.
		$possible_telemetry_keys = array(
			'vighnaghna_telemetry',
			'_vighnaghna_telemetry',
			'botfence_telemetry',
			'botfence_anti_spam_telemetry',
			'kl_anti_spam_telemetry',
			'_kl_as_telemetry',
			'_botfence_telemetry',
		);
		$telemetry_raw           = null;
		foreach ( $possible_telemetry_keys as $tk ) {
			if ( isset( $submission_data[ $tk ] ) ) {
				$telemetry_raw = $submission_data[ $tk ];
				break;
			}
		}

		$telemetry = array();
		if ( is_string( $telemetry_raw ) && ! empty( $telemetry_raw ) ) {
			$decoded   = json_decode( base64_decode( $telemetry_raw ), true );
			$telemetry = is_array( $decoded ) ? $decoded : array();
		} elseif ( is_array( $telemetry_raw ) ) {
			$telemetry = $telemetry_raw;
		}

		// Distinct interaction duration reported by browser telemetry (nullable).
		$interaction_duration = null;
		if ( isset( $telemetry['elapsed_time'] ) && is_numeric( $telemetry['elapsed_time'] ) ) {
			$interaction_duration = (float) $telemetry['elapsed_time'];
		}

		$interaction_ms = null;
		if ( isset( $telemetry['duration_ms'] ) && is_numeric( $telemetry['duration_ms'] ) ) {
			$interaction_ms = (int) round( (float) $telemetry['duration_ms'] );
		} elseif ( null !== $interaction_duration ) {
			$interaction_ms = (int) round( $interaction_duration * 1000 );
		}

		// 2. Honeypot Check (client-controlled telemetry cannot bypass trap).
		$hp_result = $this->honeypot->check_submission( $submission_data, $telemetry );

		// 3. Cryptographic Token & Server-Side Timing Check.
		$possible_token_keys = array(
			'vighnaghna_token',
			'_vighnaghna_token',
			'botfence_token',
			'botfence_anti_spam_token',
			'kl_anti_spam_token',
			'_kl_as_token',
			'_botfence_token',
		);
		$raw_token           = '';
		foreach ( $possible_token_keys as $k ) {
			if ( ! empty( $submission_data[ $k ] ) ) {
				$raw_token = is_string( $submission_data[ $k ] ) ? $submission_data[ $k ] : '';
				break;
			}
		}

		$token_res = $this->token_manager->validate_token( $raw_token, $form_id, $client_ip );

		// Server-side signed-token age in seconds and duration in milliseconds.
		$token_age            = isset( $token_res['age'] ) ? (float) $token_res['age'] : null;
		$verified_duration_ms = $token_res['duration_ms'] ?? null;
		$timing_status        = $token_res['timing_status'] ?? ( $token_res['status'] ?? 'unknown' );

		if ( $token_res['is_valid'] ) {
			if ( null !== $interaction_ms ) {
				$timing_status = ( $interaction_ms < 0 ) ? 'negative_duration' : 'valid';
			} elseif ( null !== $verified_duration_ms ) {
				$timing_status = ( $verified_duration_ms < 0 ) ? 'negative_duration' : 'valid';
			} else {
				$timing_status = 'missing';
			}
		}

		$effective_duration_ms = $interaction_ms ?? $verified_duration_ms;
		if ( null !== $interaction_ms && null !== $verified_duration_ms ) {
			$effective_duration_ms = min( $interaction_ms, $verified_duration_ms );
		}
		$elapsed_time          = null !== $interaction_duration ? $interaction_duration : ( null !== $verified_duration_ms ? (float) ( $verified_duration_ms / 1000.0 ) : null );

		// 4. Content Analysis (Excessive URLs & Duplicate Message).
		$text_fields = $this->extract_text_content( $submission_data );
		$url_count   = $this->count_urls( $text_fields );

		// 5. Rate Limiting Check (bypassed in diagnostic simulation).
		if ( 'test_simulation' === $form_type ) {
			$rate_res = array(
				'rate_exceeded'    => false,
				'is_quarantined'   => false,
				'reason'           => '',
				'repeated_message' => false,
			);
		} else {
			$rate_res = $this->rate_limiter->check_submission( $form_id, $text_fields, $client_ip );
		}

		// 6. Cloudflare Turnstile Verification.
		// Runs after cheap local checks (honeypot, token validity, rate limiter).
		$possible_turnstile_keys = array(
			'cf-turnstile-response',
			'vighnaghna_turnstile_response',
			'botfence_turnstile_response',
			'kl_turnstile_response',
		);
		$turnstile_token         = '';
		foreach ( $possible_turnstile_keys as $ttk ) {
			if ( ! empty( $submission_data[ $ttk ] ) ) {
				$turnstile_token = is_string( $submission_data[ $ttk ] ) ? $submission_data[ $ttk ] : '';
				break;
			}
		}

		$turnstile_res = array(
			'success'       => true,
			'status'        => 'disabled',
			'error_message' => '',
			'error_codes'   => array(),
			'hostname'      => '',
			'action'        => '',
		);

		if ( $this->turnstile->is_enabled() ) {
			$turnstile_res = $this->turnstile->verify( $turnstile_token, $client_ip, $form_id );
		}

		// 7. Check for Adaptive / Fallback Challenge Solution.
		$challenge_solved = false;
		$challenge_token  = $submission_data['vighnaghna_challenge_token'] ?? $submission_data['botfence_challenge_token'] ?? $submission_data['kl_challenge_token'] ?? '';
		$challenge_answer = $submission_data['vighnaghna_challenge_answer'] ?? $submission_data['botfence_challenge_answer'] ?? $submission_data['kl_challenge_answer'] ?? '';
		if ( is_string( $challenge_token ) && is_scalar( $challenge_answer ) && '' !== (string) $challenge_answer ) {
			if ( $this->verify_adaptive_challenge( $challenge_token, $challenge_answer, $form_id ) ) {
				$challenge_solved = true;
			}
		}

		// 8. Assemble context for Risk Engine.
		$context = array(
			'honeypot_triggered'   => $hp_result['triggered'],
			'honeypot_field'       => $hp_result['field'],
			'token_status'         => $token_res['status'],
			'token_age'            => $token_age,
			'duration_ms'          => $effective_duration_ms,
			'verified_duration_ms' => $verified_duration_ms,
			'timing_status'        => $timing_status,
			'elapsed_time'         => $elapsed_time,
			'rate_exceeded'        => $rate_res['rate_exceeded'],
			'is_quarantined'       => $rate_res['is_quarantined'],
			'rate_reason'          => $rate_res['reason'],
			'repeated_message'     => $rate_res['repeated_message'],
			'url_count'            => $url_count,
			'telemetry'            => $telemetry,
			'text_length'          => strlen( $text_fields ),
			'turnstile_status'     => $turnstile_res['status'],
			'turnstile_strict'     => $this->turnstile->is_strict(),
		);

		// 9. Calculate Risk Score.
		$evaluation = $this->risk_engine->evaluate( $context );

		// Adaptive challenge can NEVER convert a hard-block failure into allow.
		$is_hard_blocked = (
			$hp_result['triggered'] ||
			! $token_res['is_valid'] ||
			$rate_res['rate_exceeded'] ||
			$rate_res['is_quarantined'] ||
			( $this->turnstile->is_enabled() && $this->turnstile->is_strict() && 'pass' !== $turnstile_res['status'] )
		);

		if ( $challenge_solved && 'challenge' === $evaluation['action'] && ! $is_hard_blocked ) {
			$evaluation['action']  = 'allow';
			$evaluation['is_spam'] = false;
		}

		// Distinct error messaging for expired tokens vs. malicious bot spam vs. Turnstile failures.
		$error_message = '';
		if ( 'expired' === $token_res['status'] && ! $hp_result['triggered'] ) {
			$error_message = __( 'Your form session has expired. Please refresh the page and try again.', 'vighnaghna' );
		} elseif ( 'unconfigured' === $turnstile_res['status'] && $this->turnstile->is_strict() ) {
			$error_message = $turnstile_res['error_message'];
		} elseif ( $this->turnstile->is_enabled() && $this->turnstile->is_strict() && 'pass' !== $turnstile_res['status'] ) {
			$error_message = __( 'Cloudflare Turnstile verification failed. Please complete the security check and try again.', 'vighnaghna' );
		} elseif ( 'block' === $evaluation['action'] ) {
			$error_message = __( 'Your submission was flagged as potential spam. If you believe this is an error, please try again or contact the site administrator.', 'vighnaghna' );
		} elseif ( 'challenge' === $evaluation['action'] ) {
			$error_message = __( 'Additional human verification is required before your submission can be accepted.', 'vighnaghna' );
		}

		// Determine mail-eligibility status (including moderation-before-email mode).
		$moderation_mode = (bool) ( get_option( 'vighnaghna_moderation_mode' ) ?: get_option( 'botfence_moderation_mode' ) ?: 0 );
		$mail_status     = 'sent';
		if ( 'allow' === $evaluation['action'] ) {
			$mail_status = $moderation_mode ? 'held' : 'sent';
		} else {
			$mail_status = 'blocked';
		}

		// Record complete submission lifecycle trace for diagnostic logging without logging PII.
		$this->last_verification_trace = array(
			'form_id'                  => $form_id,
			'form_type'                => $form_type,
			'token_status'             => $token_res['status'],
			'token_age'                => $token_age,
			'duration_ms'              => $effective_duration_ms,
			'interaction_duration'     => $interaction_duration,
			'timing_status'            => $timing_status,
			'is_token_expired'         => 'expired' === $token_res['status'],
			'is_token_replayed'        => 'replayed' === $token_res['status'],
			'honeypot_triggered'       => $hp_result['triggered'],
			'honeypot_autofill'        => ! empty( $hp_result['autofill_detected'] ),
			'telemetry_validated'      => ! empty( $telemetry ),
			'elapsed_time'             => $interaction_duration,
			'risk_score'               => $evaluation['score'],
			'challenge_solved'         => $challenge_solved,
			'rate_limit_exceeded'      => $rate_res['rate_exceeded'],
			'is_quarantined'           => $rate_res['is_quarantined'],
			'turnstile_result'         => $turnstile_res['status'],
			'mail_status'              => $mail_status,
			'security_decision'        => $evaluation['action'],
			'is_valid'                 => ( 'allow' === $evaluation['action'] ),
			'other_plugin_aborted'     => false,
		);

		// 10. Log the verification attempt (skip simulation to avoid skewing real analytics).
		if ( 'test_simulation' !== $form_type ) {
			$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

			$this->logger->log(
				array(
					'form_type'        => $form_type,
					'form_id'          => $form_id,
					'risk_score'       => $evaluation['score'],
					'action_taken'     => $evaluation['action'],
					'reasons'          => $evaluation['signals'],
					'ip_hash'          => $ip_hash,
					'masked_ip'        => $masked_ip,
					'user_agent'       => $user_agent,
					'submission_time'  => $interaction_duration, // nullable
					'token_age'        => $token_age,            // nullable
					'timing_status'    => $timing_status,
					'turnstile_result' => $turnstile_res['status'],
					'mail_status'      => $mail_status,
					'is_spam'          => $evaluation['is_spam'],
				)
			);
		}

		return array(
			'is_valid'      => ( 'allow' === $evaluation['action'] ),
			'action'        => $evaluation['action'],
			'score'         => $evaluation['score'],
			'error_message' => $error_message,
			'signals'       => $evaluation['signals'],
		);
	}

	/**
	 * Returns the diagnostic lifecycle trace for the most recent verification.
	 *
	 * @return array<string, mixed>|null
	 */
	public function get_last_verification_trace(): ?array {
		return $this->last_verification_trace;
	}

	/**
	 * Checks if a form is in the exclusion list.
	 *
	 * @param string $form_type Form builder slug.
	 * @param string $form_id   Form ID.
	 * @return bool True if excluded.
	 */
	public function is_form_excluded( string $form_type, string $form_id ): bool {
		$excluded_raw = (string) ( get_option( 'vighnaghna_excluded_forms' ) ?: get_option( 'botfence_excluded_forms' ) ?: get_option( 'kl_antispam_excluded_forms', '' ) );
		if ( empty( trim( $excluded_raw ) ) ) {
			return false;
		}

		$lines = array_filter( array_map( 'trim', explode( "\n", $excluded_raw ) ) );
		foreach ( $lines as $line ) {
			if ( $line === $form_id || $line === ( $form_type . ':' . $form_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extracts all text values from the submission payload for content scanning.
	 *
	 * @param array<string, mixed> $data Submission data.
	 * @return string Concatenated text content.
	 */
	public function extract_text_content( array $data ): string {
		$text_parts = array();
		$skip_keys  = array(
			'_wpnonce',
			'cf-turnstile-response',
			'_botfence_token',
			'_botfence_telemetry',
			'action',
			'vighnaghna_token',
			'_vighnaghna_token',
			'botfence_token',
			'botfence_anti_spam_token',
			'kl_anti_spam_token',
			'_kl_as_token',
			'vighnaghna_telemetry',
			'_vighnaghna_telemetry',
			'botfence_telemetry',
			'botfence_anti_spam_telemetry',
			'kl_anti_spam_telemetry',
			'_kl_as_telemetry',
			'vighnaghna_challenge_token',
			'vighnaghna_challenge_answer',
			'botfence_challenge_token',
			'botfence_challenge_answer',
			'kl_challenge_token',
			'kl_challenge_answer',
			'_wpcf7',
			'_wpcf7_version',
			'_wpcf7_locale',
			'_wpcf7_unit_tag',
			'_wpcf7_container_post',
			'_wpcf7_posted_data_hash',
			'wpa_initiator',
			'wpa_field',
			'wpa_uuid',
		);

		foreach ( $data as $k => $v ) {
			$key_str = (string) $k;
			if (
				in_array( $key_str, $skip_keys, true ) ||
				str_starts_with( $key_str, 'vighnaghna_' ) ||
				str_starts_with( $key_str, 'botfence_' ) ||
				str_starts_with( $key_str, 'kl_' ) ||
				str_starts_with( $key_str, 'wpa_' ) ||
				str_starts_with( $key_str, 'akismet_' ) ||
				str_starts_with( $key_str, '_wpcf7' )
			) {
				continue;
			}
			if ( is_string( $v ) ) {
				$text_parts[] = $v;
			} elseif ( is_array( $v ) ) {
				$text_parts[] = $this->extract_text_content( $v );
			}
		}

		return implode( ' ', $text_parts );
	}

	/**
	 * Counts URLs found within text content.
	 *
	 * @param string $text Text to scan.
	 * @return int Number of URLs found.
	 */
	public function count_urls( string $text ): int {
		if ( empty( $text ) ) {
			return 0;
		}

		$pattern = '/\b(?:https?:\/\/|www\.)[^\s<>"\'\)]+/i';
		$matches = array();
		preg_match_all( $pattern, $text, $matches );

		return isset( $matches[0] ) ? count( $matches[0] ) : 0;
	}

	/**
	 * Generates an accessible adaptive / fallback verification challenge.
	 *
	 * @param string $form_id Form identifier.
	 * @return array{
	 *     question: string,
	 *     challenge_token: string,
	 *     expires_at: int
	 * }
	 */
	public function generate_adaptive_challenge( string $form_id = '' ): array {
		$num1   = wp_rand( 2, 9 );
		$num2   = wp_rand( 1, 9 );
		$answer = (string) ( $num1 + $num2 );

		$secret     = (string) ( get_option( 'vighnaghna_secret_key' ) ?: get_option( 'botfence_secret_key' ) ?: get_option( 'kl_antispam_secret_key', 'vighnaghna_secret' ) );
		$expires_at = time() + 900; // 15 minutes validity
		$nonce      = wp_generate_password( 16, false );

		// Cryptographic payload contains NO plaintext answer.
		// The answer is sealed in the HMAC signature.
		$payload     = $form_id . '|' . $expires_at . '|' . $nonce;
		$answer_hash = hash_hmac( 'sha256', $form_id . '|' . $answer . '|' . $expires_at . '|' . $nonce, $secret );
		$token       = base64_encode( $payload ) . '.' . $answer_hash;

		return array(
			'question'        => sprintf(
				/* translators: 1: first number, 2: second number */
				__( 'Please solve this simple verification: What is %1$d + %2$d?', 'vighnaghna' ),
				$num1,
				$num2
			),
			'challenge_token' => $token,
			'expires_at'      => $expires_at,
		);
	}

	/**
	 * Verifies an adaptive challenge solution.
	 *
	 * @param string $token   Challenge token.
	 * @param string $answer  User provided answer.
	 * @param string $form_id Form identifier.
	 * @return bool True if solution is correct and token valid.
	 */
	public function verify_adaptive_challenge( string $token, string $answer, string $form_id = '' ): bool {
		$parts = explode( '.', trim( $token ) );
		if ( count( $parts ) !== 2 ) {
			return false;
		}

		list( $encoded_payload, $provided_hash ) = $parts;
		$secret  = (string) ( get_option( 'vighnaghna_secret_key' ) ?: get_option( 'botfence_secret_key' ) ?: get_option( 'kl_antispam_secret_key', 'vighnaghna_secret' ) );
		$payload = base64_decode( $encoded_payload );

		$data = explode( '|', $payload );
		if ( count( $data ) !== 3 ) {
			return false;
		}

		list( $token_form_id, $expires_at, $nonce ) = $data;

		// Form binding validation.
		if ( ! empty( $form_id ) && ! empty( $token_form_id ) && $token_form_id !== $form_id && ! in_array( $token_form_id, array( 'generic', 'cached_page' ), true ) ) {
			return false;
		}

		if ( time() > (int) $expires_at ) {
			return false;
		}

		// Atomic single-use consumption of challenge nonce.
		$nonce_hash = hash( 'sha256', 'challenge_' . $nonce );
		$now_dt     = gmdate( 'Y-m-d H:i:s' );
		$exp_dt     = gmdate( 'Y-m-d H:i:s', (int) $expires_at + 120 );
		$consumed   = $this->token_manager->consume_token_atomically( $nonce_hash, $token_form_id, $now_dt, $exp_dt );
		if ( ! $consumed ) {
			return false;
		}

		// Recompute sealed answer HMAC.
		$clean_answer  = trim( (string) $answer );
		$expected_hash = hash_hmac( 'sha256', $token_form_id . '|' . $clean_answer . '|' . $expires_at . '|' . $nonce, $secret );

		return hash_equals( $expected_hash, $provided_hash );
	}

	/**
	 * Getter for token manager.
	 *
	 * @return Token_Manager
	 */
	public function get_token_manager(): Token_Manager {
		return $this->token_manager;
	}

	/**
	 * Getter for honeypot.
	 *
	 * @return Honeypot
	 */
	public function get_honeypot(): Honeypot {
		return $this->honeypot;
	}

	/**
	 * Getter for rate limiter.
	 *
	 * @return Rate_Limiter
	 */
	public function get_rate_limiter(): Rate_Limiter {
		return $this->rate_limiter;
	}

	/**
	 * Getter for risk engine.
	 *
	 * @return Risk_Engine
	 */
	public function get_risk_engine(): Risk_Engine {
		return $this->risk_engine;
	}

	/**
	 * Getter for logger.
	 *
	 * @return Logger
	 */
	public function get_logger(): Logger {
		return $this->logger;
	}

	/**
	 * Getter for Cloudflare Turnstile.
	 *
	 * @return Turnstile
	 */
	public function get_turnstile(): Turnstile {
		return $this->turnstile;
	}
}

// Backwards compatibility aliases.
if ( ! class_exists( '\BotFence\Captcha_Engine', false ) ) {
	class_alias( '\Vighnaghna\Captcha_Engine', '\BotFence\Captcha_Engine' );
}
if ( ! class_exists( '\KL_Anti_Spam\Captcha_Engine', false ) ) {
	class_alias( '\Vighnaghna\Captcha_Engine', '\KL_Anti_Spam\Captcha_Engine' );
}
