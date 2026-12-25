<?php
/**
 * Códigos de 6 dígitos enviados por e-mail (recuperar senha e confirmar e-mail).
 * Guardados só como hash, valem 15 minutos e aceitam no máximo 5 erros.
 *
 * @package MLAppBaseCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ML_App_Base_Core_Codes {

	const TTL      = 900;
	const MAX_TRIES = 5;

	private static function key( $purpose, $email ) {
		return 'mlab_code_' . md5( $purpose . '|' . ML_App_Base_Core_Users_Repository::normalize_email( $email ) );
	}

	/**
	 * Gera o código, guarda o hash e envia por e-mail.
	 * Com $depois, o envio fica para depois da resposta: o tempo não revela se há conta.
	 */
	public static function send( $purpose, $email, $user_id, $depois = false ) {
		$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		$key  = self::key( $purpose, $email );
		$data = array( 'hash' => wp_hash_password( $code ), 'user' => (int) $user_id, 'tries' => 0, 'exp' => time() + self::TTL );
		ML_App_Base_Core_Rate_Limit::locked(
			$key,
			static function () use ( $key, $data ) {
				return set_transient( $key, $data, self::TTL );
			}
		);

		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject = 'reset' === $purpose
			/* translators: %s: site name */
			? sprintf( __( '[%s] Código para trocar a senha', 'ml-app-base-core' ), $site )
			/* translators: %s: site name */
			: sprintf( __( '[%s] Código para confirmar o e-mail', 'ml-app-base-core' ), $site );
		$body    = sprintf(
			/* translators: %s: 6 digit code */
			__( "Seu código é: %s\n\nEle vale por 15 minutos. Se você não pediu, ignore esta mensagem.", 'ml-app-base-core' ),
			$code
		);

		if ( $depois ) {
			add_action(
				'shutdown',
				static function () use ( $email, $subject, $body ) {
					if ( function_exists( 'fastcgi_finish_request' ) ) {
						fastcgi_finish_request();
					}
					wp_mail( $email, $subject, $body );
				},
				1000
			);
			return true;
		}

		return wp_mail( $email, $subject, $body );
	}

	/** Confere o código. Código certo é consumido. Conferências em fila: o limite de 5 não se fura. */
	public static function check( $purpose, $email, $code, $user_id ) {
		$key = self::key( $purpose, $email );
		return ML_App_Base_Core_Rate_Limit::locked(
			$key,
			static function () use ( $key, $code, $user_id ) {
				$data = ML_App_Base_Core_Rate_Limit::read( $key );
				if ( ! is_array( $data ) || $data['exp'] <= time() || $data['tries'] >= self::MAX_TRIES
					|| (int) $data['user'] !== (int) $user_id ) {
					return false;
				}
				if ( ! wp_check_password( (string) $code, $data['hash'] ) ) {
					$data['tries']++;
					set_transient( $key, $data, max( 1, $data['exp'] - time() ) );
					return false;
				}
				delete_transient( $key );
				return true;
			}
		);
	}
}
