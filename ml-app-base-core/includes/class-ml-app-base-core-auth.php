<?php
/**
 * Authentication service — register, login, logout, me, delete account.
 *
 * @package MLAppBaseCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ML_App_Base_Core_Auth
 *
 * Handles all authentication flows:
 * - Registration with LGPD consent validation.
 * - Login with opaque bearer token issuance.
 * - Logout via session revocation.
 * - Profile retrieval and update.
 * - Account soft-deletion with LGPD personal data cleanup.
 *
 * Passwords: hashed with wp_hash_password(), verified with wp_check_password().
 * Tokens: opaque, random, stored as SHA-256 hashes only.
 * password_hash is NEVER included in any response.
 */
class ML_App_Base_Core_Auth {

	/**
	 * Validate an incoming request and return the authenticated app user.
	 * Returns WP_REST_Response (401) if authentication fails.
	 *
	 * @param WP_REST_Request $request The incoming REST request.
	 * @return object|WP_REST_Response App user row or 401 response.
	 */
	public static function authenticate( WP_REST_Request $request ) {
		$plain_token = ML_App_Base_Core_Token_Service::extract_token_from_request( $request );

		if ( empty( $plain_token ) ) {
			return ML_App_Base_Core_Response::unauthorized();
		}

		$session = ML_App_Base_Core_Token_Service::validate_token( $plain_token );

		if ( ! $session ) {
			return ML_App_Base_Core_Response::unauthorized();
		}

		$user = ML_App_Base_Core_Users_Repository::find_by_id( $session->user_id );

		if ( ! $user || 'active' !== $user->status ) {
			return ML_App_Base_Core_Response::unauthorized();
		}

		// Attach session to user for downstream use.
		$user->_session_id = (int) $session->id;

		return $user;
	}

	/**
	 * Register a new app user.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function register( WP_REST_Request $request ) {
		$params = self::params( $request );

		// --- Required field validation ---
		$name  = isset( $params['name'] ) ? sanitize_text_field( $params['name'] ) : '';
		$email = sanitize_email( self::text( $params, 'email' ) );

		if ( empty( $name ) ) {
			return ML_App_Base_Core_Response::error( 'name_required', __( 'Informe seu nome.', 'ml-app-base-core' ), 400 );
		}

		if ( empty( $email ) || ! is_email( $email ) ) {
			return ML_App_Base_Core_Response::error( 'invalid_email', __( 'Informe um e-mail válido.', 'ml-app-base-core' ), 400 );
		}

		$password = self::text( $params, 'password' );
		if ( strlen( $password ) < 8 ) {
			return ML_App_Base_Core_Response::error( 'password_too_short', __( 'A senha precisa ter pelo menos 8 caracteres.', 'ml-app-base-core' ), 400 );
		}

		// LGPD: terms and privacy must both be accepted.
		if ( empty( $params['accepts_terms'] ) ) {
			return ML_App_Base_Core_Response::error( 'terms_required', __( 'Aceite os termos de uso para se cadastrar.', 'ml-app-base-core' ), 400 );
		}
		if ( empty( $params['accepts_privacy'] ) ) {
			return ML_App_Base_Core_Response::error( 'lgpd_consent_required', __( 'Aceite a política de privacidade para se cadastrar.', 'ml-app-base-core' ), 400 );
		}

		// Birthday validation.
		$birth_day   = isset( $params['birth_day'] ) ? (int) $params['birth_day'] : null;
		$birth_month = isset( $params['birth_month'] ) ? (int) $params['birth_month'] : null;
		$birth_year  = isset( $params['birth_year'] ) ? (int) $params['birth_year'] : null;

		if ( null !== $birth_day && ( $birth_day < 1 || $birth_day > 31 ) ) {
			return ML_App_Base_Core_Response::error( 'invalid_birth_day', __( 'O dia do aniversário vai de 1 a 31.', 'ml-app-base-core' ), 400 );
		}
		if ( null !== $birth_month && ( $birth_month < 1 || $birth_month > 12 ) ) {
			return ML_App_Base_Core_Response::error( 'invalid_birth_month', __( 'O mês do aniversário vai de 1 a 12.', 'ml-app-base-core' ), 400 );
		}

		// Limite por IP: 10 contas criadas e 15 recusas por hora.
		$ip = ML_App_Base_Core_Rate_Limit::ip();
		if ( ML_App_Base_Core_Rate_Limit::exceeded( 'register_ok', $ip, 10 ) || ML_App_Base_Core_Rate_Limit::exceeded( 'register_refused', $ip, 15 ) ) {
			return ML_App_Base_Core_Rate_Limit::response();
		}

		if ( ML_App_Base_Core_Users_Repository::is_email_blocked( $email ) ) {
			if ( ! ML_App_Base_Core_Rate_Limit::attempt( 'register_refused', $ip, 15, HOUR_IN_SECONDS ) ) {
				return ML_App_Base_Core_Rate_Limit::response();
			}
			return ML_App_Base_Core_Response::error( 'email_blocked', __( 'Este e-mail está bloqueado neste app.', 'ml-app-base-core' ), 403 );
		}

		// Duplicate email check.
		if ( ML_App_Base_Core_Users_Repository::email_exists( $email ) ) {
			if ( ! ML_App_Base_Core_Rate_Limit::attempt( 'register_refused', $ip, 15, HOUR_IN_SECONDS ) ) {
				return ML_App_Base_Core_Rate_Limit::response();
			}
			return ML_App_Base_Core_Response::error( 'email_already_exists', __( 'Este e-mail já está cadastrado.', 'ml-app-base-core' ), 409 );
		}

		if ( ! ML_App_Base_Core_Rate_Limit::attempt( 'register_ok', $ip, 10, HOUR_IN_SECONDS ) ) {
			return ML_App_Base_Core_Rate_Limit::response();
		}

		// Hash password — never store plain text.
		$password_hash = wp_hash_password( $password );

		$user_id = ML_App_Base_Core_Users_Repository::create( array(
			'name'            => $name,
			'email'           => $email,
			'password_hash'   => $password_hash,
			'phone'           => isset( $params['phone'] ) ? sanitize_text_field( $params['phone'] ) : null,
			'birth_day'       => $birth_day,
			'birth_month'     => $birth_month,
			'birth_year'      => $birth_year,
			'accepts_terms'   => true,
			'accepts_privacy' => true,
		) );

		if ( ! $user_id ) {
			return ML_App_Base_Core_Response::server_error( __( 'Não foi possível criar a conta. Tente de novo.', 'ml-app-base-core' ) );
		}

		// Create initial notification consents.
		$notification_prefs = array();
		if ( isset( $params['notification_preferences'] ) && is_array( $params['notification_preferences'] ) ) {
			$notification_prefs = $params['notification_preferences'];
		}
		ML_App_Base_Core_Consents_Repository::create( $user_id, $notification_prefs, 'registration' );

		// Create session and return plain token (only time the token is returned).
		$plain_token = ML_App_Base_Core_Token_Service::create_session( $user_id );
		if ( ! $plain_token ) {
			return ML_App_Base_Core_Response::server_error( __( 'Conta criada. Entre com seu e-mail e senha.', 'ml-app-base-core' ) );
		}

		$user = ML_App_Base_Core_Users_Repository::find_by_id( $user_id );

		return ML_App_Base_Core_Response::success(
			array(
				'user'  => ML_App_Base_Core_Users_Repository::format_public( $user ),
				'token' => array(
					'plain_token' => $plain_token,
					'token_type'  => 'Bearer',
					'expires_in'  => ML_App_Base_Core_Token_Service::TOKEN_LIFETIME,
				),
			),
			201
		);
	}

	/**
	 * Login an existing user.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function login( WP_REST_Request $request ) {
		$params = self::params( $request );

		$email    = sanitize_email( self::text( $params, 'email' ) );
		$password = self::text( $params, 'password' );
		$invalid  = ML_App_Base_Core_Response::error( 'invalid_credentials', __( 'E-mail ou senha incorretos.', 'ml-app-base-core' ), 401 );

		if ( empty( $email ) || '' === $password ) {
			return $invalid;
		}

		// Limite: 5 erros por e-mail e IP, 20 por e-mail e 30 por IP, em 15 minutos.
		$ip      = ML_App_Base_Core_Rate_Limit::ip();
		$mail    = ML_App_Base_Core_Users_Repository::normalize_email( $email );
		$buckets = array(
			array( 'login_email_ip', $mail . '|' . $ip, 5 ),
			array( 'login_email', $mail, 20 ),
			array( 'login_ip', $ip, 30 ),
		);
		foreach ( $buckets as $bucket ) {
			if ( ! ML_App_Base_Core_Rate_Limit::attempt( $bucket[0], $bucket[1], $bucket[2], 15 * MINUTE_IN_SECONDS ) ) {
				return ML_App_Base_Core_Rate_Limit::response();
			}
		}

		// A senha é conferida antes: bloqueio só é revelado a quem sabe a senha.
		$hash = ML_App_Base_Core_Users_Repository::get_any_password_hash_by_email( $email );
		if ( ! $hash || ! wp_check_password( $password, $hash ) ) {
			return $invalid;
		}
		ML_App_Base_Core_Rate_Limit::refund( 'login_ip', $ip );
		ML_App_Base_Core_Rate_Limit::clear( 'login_email_ip', $mail . '|' . $ip );
		ML_App_Base_Core_Rate_Limit::clear( 'login_email', $mail );

		if ( ML_App_Base_Core_Users_Repository::is_email_blocked( $email ) ) {
			return ML_App_Base_Core_Response::error( 'email_blocked', __( 'Este e-mail está bloqueado neste app.', 'ml-app-base-core' ), 403 );
		}

		$user_id = ML_App_Base_Core_Users_Repository::get_id_by_email( $email );
		$user    = ML_App_Base_Core_Users_Repository::find_by_id( $user_id );

		if ( $user && 'blocked' === $user->status ) {
			return ML_App_Base_Core_Response::error( 'account_blocked', __( 'Esta conta está bloqueada.', 'ml-app-base-core' ), 403 );
		}
		if ( ! $user || 'active' !== $user->status ) {
			return ML_App_Base_Core_Response::error( 'account_inactive', __( 'Esta conta não está mais ativa.', 'ml-app-base-core' ), 403 );
		}

		if ( ! empty( $user->reset_hold_until ) ) {
			ML_App_Base_Core_Users_Repository::clear_reset_hold( $user->id );
		}

		// Issue new session token.
		$plain_token = ML_App_Base_Core_Token_Service::create_session( $user_id );
		if ( ! $plain_token ) {
			return ML_App_Base_Core_Response::server_error();
		}

		return ML_App_Base_Core_Response::success( array(
			'user'  => ML_App_Base_Core_Users_Repository::format_public( $user ),
			'token' => array(
				'plain_token' => $plain_token,
				'token_type'  => 'Bearer',
				'expires_in'  => ML_App_Base_Core_Token_Service::TOKEN_LIFETIME,
			),
		) );
	}

	/**
	 * Logout — revoke current session.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function logout( WP_REST_Request $request ) {
		$user = self::authenticate( $request );
		if ( $user instanceof WP_REST_Response ) {
			return $user;
		}

		ML_App_Base_Core_Token_Service::revoke_session( $user->_session_id );

		return ML_App_Base_Core_Response::success( array( 'message' => __( 'Você saiu da conta.', 'ml-app-base-core' ) ) );
	}

	/**
	 * GET /me — return authenticated user profile and notification preferences.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function get_me( WP_REST_Request $request ) {
		$user = self::authenticate( $request );
		if ( $user instanceof WP_REST_Response ) {
			return $user;
		}

		$consent = ML_App_Base_Core_Consents_Repository::get_for_user( $user->id );

		return ML_App_Base_Core_Response::success( array(
			'user'                     => ML_App_Base_Core_Users_Repository::format_public( $user ),
			'notification_preferences' => ML_App_Base_Core_Consents_Repository::format_public( $consent ),
		) );
	}

	/**
	 * PATCH /me — update permitted profile fields.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function update_me( WP_REST_Request $request ) {
		$user = self::authenticate( $request );
		if ( $user instanceof WP_REST_Response ) {
			return $user;
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = array();
		}

		if ( array_key_exists( 'email', $params ) ) {
			$email = sanitize_email( self::text( $params, 'email' ) );
			if ( empty( $email ) || ! is_email( $email ) ) {
				return ML_App_Base_Core_Response::error( 'invalid_email', __( 'Informe um e-mail válido.', 'ml-app-base-core' ), 400 );
			}

			if ( ML_App_Base_Core_Users_Repository::email_exists_for_other_user( $email, $user->id ) ) {
				return ML_App_Base_Core_Response::error( 'email_already_exists', __( 'Este e-mail já está cadastrado.', 'ml-app-base-core' ), 409 );
			}

			if ( ML_App_Base_Core_Users_Repository::is_email_blocked( $email ) ) {
				return ML_App_Base_Core_Response::error( 'email_blocked', __( 'Este e-mail está bloqueado neste app.', 'ml-app-base-core' ), 403 );
			}

			$params['email'] = $email;
		}

		// Validate birth fields if provided.
		if ( isset( $params['birth_day'] ) && null !== $params['birth_day'] ) {
			$bd = (int) $params['birth_day'];
			if ( $bd < 1 || $bd > 31 ) {
				return ML_App_Base_Core_Response::error( 'invalid_birth_day', __( 'O dia do aniversário vai de 1 a 31.', 'ml-app-base-core' ), 400 );
			}
		}
		if ( isset( $params['birth_month'] ) && null !== $params['birth_month'] ) {
			$bm = (int) $params['birth_month'];
			if ( $bm < 1 || $bm > 12 ) {
				return ML_App_Base_Core_Response::error( 'invalid_birth_month', __( 'O mês do aniversário vai de 1 a 12.', 'ml-app-base-core' ), 400 );
			}
		}

		$changed = isset( $params['email'] ) && 0 !== strcasecmp( $params['email'], $user->email );
		$extra   = array();
		if ( $changed ) {
			// Token roubado não pode virar dono da conta: sem a senha atual, a recuperação por
			// código fica parada até alguém entrar com a senha. Senha conferida antes de gravar.
			$current = self::text( $params, 'current_password' );
			$hash    = ML_App_Base_Core_Users_Repository::get_any_password_hash_by_email( $user->email );
			$proved  = '' !== $current && $hash
				&& ML_App_Base_Core_Rate_Limit::attempt( 'current_password', $user->id, 5, 15 * MINUTE_IN_SECONDS )
				&& wp_check_password( $current, $hash );
			$extra   = array(
				'email_verified_at' => null,
				'reset_hold_until'  => $proved ? null : '9999-12-31 00:00:00',
			);
		}

		$updated = ML_App_Base_Core_Users_Repository::update( $user->id, $params, $extra );

		if ( ! $updated ) {
			return ML_App_Base_Core_Response::server_error();
		}

		// Aviso ao e-mail antigo, com limite para não virar disparador de mensagens.
		if ( $changed
			&& ML_App_Base_Core_Rate_Limit::attempt( 'email_notice_user', $user->id, 3, HOUR_IN_SECONDS )
			&& ML_App_Base_Core_Rate_Limit::attempt( 'email_notice_ip', ML_App_Base_Core_Rate_Limit::ip(), 10, HOUR_IN_SECONDS ) ) {
			wp_mail(
				$user->email,
				sprintf( /* translators: %s: site name */ __( '[%s] O e-mail da sua conta foi trocado', 'ml-app-base-core' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
				__( "O e-mail da sua conta no aplicativo foi trocado.\n\nSe não foi você, fale com o suporte.", 'ml-app-base-core' )
			);
		}

		$refreshed = ML_App_Base_Core_Users_Repository::find_by_id( $user->id );

		return ML_App_Base_Core_Response::success( ML_App_Base_Core_Users_Repository::format_public( $refreshed ) );
	}

	/**
	 * DELETE /me — soft-delete account with LGPD data cleanup.
	 * Requires body: { "confirmation": "DELETE" }
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function delete_me( WP_REST_Request $request ) {
		$user = self::authenticate( $request );
		if ( $user instanceof WP_REST_Response ) {
			return $user;
		}

		$confirmation = $request->get_param( 'confirmation' );

		if ( 'DELETE' !== $confirmation ) {
			return ML_App_Base_Core_Response::error(
				'confirmation_required',
				__( 'Envie { "confirmation": "DELETE" } para confirmar a exclusão da conta.', 'ml-app-base-core' ),
				400
			);
		}

		// Revoke all sessions.
		ML_App_Base_Core_Token_Service::revoke_all_user_sessions( $user->id );

		// Disable all devices.
		ML_App_Base_Core_Devices_Repository::delete_all_for_user( $user->id );

		// Delete favorites.
		ML_App_Base_Core_Favorites_Repository::delete_all_for_user( $user->id );

		// Delete consent records.
		ML_App_Base_Core_Consents_Repository::delete_for_user( $user->id );

		// Soft-delete user.
		ML_App_Base_Core_Users_Repository::soft_delete( $user->id );

		return ML_App_Base_Core_Response::success( array( 'message' => __( 'Conta excluída.', 'ml-app-base-core' ) ) );
	}

	/**
	 * POST /auth/password/forgot — envia o código. A resposta é a mesma com ou sem conta.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function forgot_password( WP_REST_Request $request ) {
		$params = self::params( $request );
		$email  = sanitize_email( self::text( $params, 'email' ) );
		if ( empty( $email ) || ! is_email( $email ) ) {
			return ML_App_Base_Core_Response::error( 'invalid_email', __( 'Informe um e-mail válido.', 'ml-app-base-core' ), 400 );
		}

		$ip   = ML_App_Base_Core_Rate_Limit::ip();
		$mail = ML_App_Base_Core_Users_Repository::normalize_email( $email );
		if ( ! ML_App_Base_Core_Rate_Limit::attempt( 'forgot_ip', $ip, 10, HOUR_IN_SECONDS )
			|| ! ML_App_Base_Core_Rate_Limit::attempt( 'forgot_email_ip', $mail . '|' . $ip, 3, HOUR_IN_SECONDS )
			|| ! ML_App_Base_Core_Rate_Limit::attempt( 'forgot_email', $mail, 6, HOUR_IN_SECONDS ) ) {
			return ML_App_Base_Core_Rate_Limit::response();
		}

		$user = ML_App_Base_Core_Users_Repository::find_by_email( $email );
		if ( self::can_reset( $user, $email ) ) {
			ML_App_Base_Core_Codes::send( 'reset', $user->email, $user->id, true );
		} else {
			wp_hash_password( 'sem-conta' ); // Mesmo tempo de resposta com ou sem conta.
		}

		return ML_App_Base_Core_Response::success( array( 'message' => __( 'Se este e-mail tiver uma conta, enviamos um código para ele.', 'ml-app-base-core' ) ) );
	}

	/**
	 * POST /auth/password/reset — troca a senha com o código e encerra as sessões.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function reset_password( WP_REST_Request $request ) {
		$params   = self::params( $request );
		$email    = sanitize_email( self::text( $params, 'email' ) );
		$code     = trim( self::text( $params, 'code' ) );
		$password = self::text( $params, 'password' );

		if ( strlen( $password ) < 8 ) {
			return ML_App_Base_Core_Response::error( 'password_too_short', __( 'A senha precisa ter pelo menos 8 caracteres.', 'ml-app-base-core' ), 400 );
		}

		$ip = ML_App_Base_Core_Rate_Limit::ip();
		if ( ! ML_App_Base_Core_Rate_Limit::attempt( 'reset_ip', $ip, 20, 15 * MINUTE_IN_SECONDS ) ) {
			return ML_App_Base_Core_Rate_Limit::response();
		}

		$user = $email ? ML_App_Base_Core_Users_Repository::find_by_email( $email ) : null;
		if ( ! self::can_reset( $user, $email ) || ! ML_App_Base_Core_Codes::check( 'reset', $user->email, $code, $user->id ) ) {
			return ML_App_Base_Core_Response::error( 'invalid_code', __( 'Código inválido ou vencido. Peça um novo.', 'ml-app-base-core' ), 400 );
		}

		if ( ! ML_App_Base_Core_Users_Repository::set_password_hash( $user->id, wp_hash_password( $password ) ) ) {
			return ML_App_Base_Core_Response::server_error();
		}
		ML_App_Base_Core_Token_Service::revoke_all_user_sessions( $user->id );
		ML_App_Base_Core_Users_Repository::set_email_verified( $user->id, true );
		$mail = ML_App_Base_Core_Users_Repository::normalize_email( $email );
		ML_App_Base_Core_Rate_Limit::clear( 'login_email', $mail );
		ML_App_Base_Core_Rate_Limit::clear( 'login_email_ip', $mail . '|' . $ip );

		return ML_App_Base_Core_Response::success( array( 'message' => __( 'Senha trocada. Entre com a senha nova.', 'ml-app-base-core' ) ) );
	}

	/**
	 * POST /auth/email/send-code — confirmação de e-mail (opcional, não impede o uso do app).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function send_email_code( WP_REST_Request $request ) {
		$user = self::authenticate( $request );
		if ( $user instanceof WP_REST_Response ) {
			return $user;
		}

		if ( ! ML_App_Base_Core_Rate_Limit::attempt( 'verify_send', $user->id, 3, HOUR_IN_SECONDS ) ) {
			return ML_App_Base_Core_Rate_Limit::response();
		}

		if ( ! ML_App_Base_Core_Codes::send( 'verify', $user->email, $user->id ) ) {
			return ML_App_Base_Core_Response::server_error( __( 'Não foi possível enviar o e-mail agora. Tente mais tarde.', 'ml-app-base-core' ) );
		}

		return ML_App_Base_Core_Response::success( array( 'message' => __( 'Enviamos um código para o seu e-mail.', 'ml-app-base-core' ) ) );
	}

	/**
	 * POST /auth/email/verify — confere o código.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public static function verify_email( WP_REST_Request $request ) {
		$user = self::authenticate( $request );
		if ( $user instanceof WP_REST_Response ) {
			return $user;
		}

		$params = self::params( $request );
		if ( ! ML_App_Base_Core_Codes::check( 'verify', $user->email, trim( self::text( $params, 'code' ) ), $user->id ) ) {
			return ML_App_Base_Core_Response::error( 'invalid_code', __( 'Código inválido ou vencido. Peça um novo.', 'ml-app-base-core' ), 400 );
		}
		ML_App_Base_Core_Users_Repository::set_email_verified( $user->id, true );

		return ML_App_Base_Core_Response::success( array( 'message' => __( 'E-mail confirmado.', 'ml-app-base-core' ) ) );
	}

	/** Pode recuperar a senha: conta ativa, sem bloqueio e sem troca de e-mail sem a senha. */
	private static function can_reset( $user, $email ) {
		return $user && 'active' === $user->status
			&& ! ML_App_Base_Core_Users_Repository::is_email_blocked( $email )
			&& property_exists( $user, 'reset_hold_until' ) // Banco ainda não atualizado: não libera.
			&& ( empty( $user->reset_hold_until ) || strtotime( $user->reset_hold_until . ' UTC' ) <= time() );
	}

	/** Corpo JSON sempre como lista. */
	private static function params( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		return is_array( $params ) ? $params : array();
	}

	/** Campo de texto cru (senha, código): lista ou objeto viram vazio. */
	private static function text( array $params, $key ) {
		return isset( $params[ $key ] ) && is_scalar( $params[ $key ] ) ? (string) $params[ $key ] : '';
	}
}
