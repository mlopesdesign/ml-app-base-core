<?php
/**
 * Limite de tentativas das rotas públicas (login, cadastro, códigos por e-mail).
 *
 * @package MLAppBaseCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ML_App_Base_Core_Rate_Limit {

	/** IP de quem chamou (IPv6 agrupado por /64). Atrás de proxy, ajuste pelo filtro ml_app_base_client_ip. */
	public static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = (string) apply_filters( 'ml_app_base_client_ip', $ip );
		$bin = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? inet_pton( $ip ) : false;
		if ( false !== $bin ) {
			// IPv4 entregue no formato ::ffff:a.b.c.d continua sendo um IPv4.
			if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $bin, 0, 12 ) ) {
				return inet_ntop( substr( $bin, 12 ) );
			}
			return inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
		}
		return $ip;
	}

	private static function key( $bucket, $id ) {
		return 'mlab_rl_' . md5( $bucket . '|' . $id );
	}

	/** Roda a função com trava no banco: dois pedidos simultâneos não leem o mesmo contador. */
	public static function locked( $key, $callback ) {
		global $wpdb;
		$name = 'mlab_' . md5( $wpdb->prefix . $key );
		if ( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
			return false;
		}
		try {
			return $callback();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/** Lê o transient sem o cache desta requisição. */
	public static function read( $key ) {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_get( $key, 'transient', true ); // true: ignora a cópia em memória.
		}
		wp_cache_delete( '_transient_' . $key, 'options' );
		wp_cache_delete( '_transient_timeout_' . $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_transient( $key );
	}

	/** True quando o limite da janela já foi atingido (só consulta). */
	public static function exceeded( $bucket, $id, $max ) {
		$max  = (int) apply_filters( 'ml_app_base_rate_limit', $max, $bucket );
		$data = self::read( self::key( $bucket, $id ) );
		return $max > 0 && is_array( $data ) && $data['exp'] > time() && $data['count'] >= $max;
	}

	/**
	 * Reserva uma tentativa ANTES do trabalho. False quando o limite acabou.
	 * A janela começa na primeira e não é empurrada pelas seguintes.
	 */
	public static function attempt( $bucket, $id, $max, $window ) {
		$max = (int) apply_filters( 'ml_app_base_rate_limit', $max, $bucket );
		$key = self::key( $bucket, $id );
		return self::locked(
			$key,
			static function () use ( $key, $max, $window ) {
				$data = self::read( $key );
				if ( ! is_array( $data ) || $data['exp'] <= time() ) {
					$data = array( 'count' => 0, 'exp' => time() + $window );
				}
				if ( $max > 0 && $data['count'] >= $max ) {
					return false;
				}
				$data['count']++;
				set_transient( $key, $data, max( 1, $data['exp'] - time() ) );
				return true;
			}
		);
	}

	/** Devolve uma tentativa que deu certo. */
	public static function refund( $bucket, $id ) {
		$key = self::key( $bucket, $id );
		self::locked(
			$key,
			static function () use ( $key ) {
				$data = self::read( $key );
				if ( is_array( $data ) && $data['count'] > 0 && $data['exp'] > time() ) {
					$data['count']--;
					set_transient( $key, $data, max( 1, $data['exp'] - time() ) );
				}
				return true;
			}
		);
	}

	public static function clear( $bucket, $id ) {
		delete_transient( self::key( $bucket, $id ) );
	}

	public static function response() {
		return ML_App_Base_Core_Response::error( 'too_many_requests', __( 'Muitas tentativas. Aguarde alguns minutos e tente de novo.', 'ml-app-base-core' ), 429 );
	}
}
