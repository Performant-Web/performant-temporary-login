<?php
/**
 * The admin-post handler that creates a link and shows it once.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Admin;

use Performant\TemporaryLogin\Links\CreateRequest;
use Performant\TemporaryLogin\Links\LinkFactory;
use Performant\TemporaryLogin\Locale\LocaleChoice;

/**
 * Handles admin_post_perftl_create. The link is rendered on this response only: carrying it over a
 * redirect would mean storing it (SPEC §6.3).
 */
final class CreateHandler {

	public const ACTION = 'perftl_create';

	/**
	 * Hook the handler.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( new self(), 'handle' ) );
	}

	/**
	 * Handle the POST.
	 */
	public function handle(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'create_users' ) || ! current_user_can( 'promote_users' ) ) {
			wp_die( esc_html__( 'You are not allowed to create temporary logins.', 'performant-temporary-login' ), '', array( 'response' => 403 ) );
		}

		$request_id = isset( $_POST['request_id'] ) ? sanitize_key( wp_unslash( (string) $_POST['request_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		$key        = 'perftl_req_' . md5( $request_id );
		if ( '' !== $request_id && false !== get_transient( $key ) ) {
			$this->redirect( array( 'perftl_error' => 'duplicate' ) );
			return;
		}
		if ( '' !== $request_id ) {
			set_transient( $key, 1, HOUR_IN_SECONDS );
		}

		$request = $this->request_from_post();
		$result  = ( new LinkFactory() )->create( wp_get_current_user(), $request );
		if ( is_wp_error( $result ) ) {
			$code = (string) $result->get_error_code();
			$args = array( 'perftl_error' => (string) preg_replace( '/^perftl_/', '', $code ) );
			if ( 'perftl_role' === $code ) {
				$args['perftl_role'] = sanitize_key( $request->role );
			}
			$this->redirect( $args );
			return;
		}

		$this->show( $result['url'], $request );
	}

	/**
	 * Build the request from the posted form.
	 */
	private function request_from_post(): CreateRequest {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in handle().
		$text = static fn( string $key ): string => isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) ) : '';
		return new CreateRequest(
			$text( 'name' ),
			sanitize_key( $text( 'role' ) ),
			(int) $text( 'expiry' ),
			'0' === $text( 'uses' ) ? 0 : ( '1' === $text( 'uses' ) ? 1 : -1 ),
			$text( 'redirect_path' ),
			'1' === $text( 'admin_confirm' ),
			$this->posted_locale()
		);
		// phpcs:enable
	}

	/**
	 * The posted language, as is: a forged ' ' or 'de_DE ' is refused by LocaleChoice, not repaired.
	 */
	private function posted_locale(): string {
		if ( ! isset( $_POST['locale'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in handle().
			return LocaleChoice::SITE_DEFAULT;
		}
		$value = wp_unslash( $_POST['locale'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with the installed list, never used.
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Redirect (303) to the screen with only codes in the URL, never the name or token (SPEC §6.10).
	 *
	 * @param array<string,string> $args Query args.
	 */
	private function redirect( array $args ): void {
		wp_safe_redirect( add_query_arg( $args, AdminScreen::url() ), 303 );
		exit;
	}

	/**
	 * Render the one-time result page.
	 *
	 * @param string        $url     The link.
	 * @param CreateRequest $request What was asked for.
	 */
	private function show( string $url, CreateRequest $request ): void {
		add_filter(
			'nocache_headers',
			static function ( $headers ) {
				$headers                  = is_array( $headers ) ? $headers : array();
				$headers['Cache-Control'] = 'no-store, no-cache, must-revalidate, max-age=0';
				return $headers;
			},
			99
		);
		nocache_headers();

		$names = wp_roles()->role_names;
		$role  = translate_user_role( $names[ $request->role ] ?? $request->role );
		$until = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), time() + $request->expiry_seconds );
		$uses  = 1 === $request->uses ? __( 'Once', 'performant-temporary-login' ) : __( 'Until it expires', 'performant-temporary-login' );

		ob_start();
		?>
		<h1><?php esc_html_e( 'Temporary link created', 'performant-temporary-login' ); ?></h1>
		<p><?php esc_html_e( "Copy this link now. It is shown only once and can't be recovered.", 'performant-temporary-login' ); ?></p>
		<p>
			<label for="perftl-link"><?php esc_html_e( 'Sign-in link', 'performant-temporary-login' ); ?></label><br>
			<input type="text" id="perftl-link" class="large-text code" readonly value="<?php echo esc_attr( $url ); ?>" onfocus="this.select()">
		</p>
		<p><button type="button" class="button button-primary" id="perftl-copy"><?php esc_html_e( 'Copy link', 'performant-temporary-login' ); ?></button>
		<span id="perftl-copied" aria-live="polite"></span></p>
		<ul>
			<li><?php echo esc_html( sprintf( /* translators: %s: name */ __( 'Name: %s', 'performant-temporary-login' ), $request->name ) ); ?></li>
			<li><?php echo esc_html( sprintf( /* translators: %s: role */ __( 'Role: %s', 'performant-temporary-login' ), $role ) ); ?></li>
			<li><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Expires: %s', 'performant-temporary-login' ), $until ) ); ?></li>
			<li><?php echo esc_html( sprintf( /* translators: %s: uses */ __( 'Uses: %s', 'performant-temporary-login' ), $uses ) ); ?></li>
		</ul>
		<p><a href="<?php echo esc_url( AdminScreen::url() ); ?>"><?php esc_html_e( 'Back to Temporary Login', 'performant-temporary-login' ); ?></a></p>
		<?php
		$copy = 'document.getElementById("perftl-copy").addEventListener("click",function(){var f=document.getElementById("perftl-link"),m=document.getElementById("perftl-copied"),'
			. 'ok=function(){m.textContent=' . wp_json_encode( __( 'Link copied.', 'performant-temporary-login' ) ) . '},'
			. 'fb=function(){f.focus();f.select();try{if(document.execCommand("copy")){ok();}}catch(e){}};'
			. 'if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(f.value).then(ok,fb);}else{fb();}});';
		wp_print_inline_script_tag( $copy );
		$html = (string) ob_get_clean();

		$args = array(
			'response'  => 200,
			'back_link' => false,
		);
		wp_die( $html, esc_html__( 'Temporary link created', 'performant-temporary-login' ), $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}
}
