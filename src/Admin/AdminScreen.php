<?php
/**
 * Users → Temporary Login.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Admin;

use Performant\TemporaryLogin\Lifecycle\KeepData;
use Performant\TemporaryLogin\Lifecycle\Lifecycle;
use Performant\TemporaryLogin\Links\LinkRepository;
use Performant\TemporaryLogin\Locale\LocaleChoice;
use Performant\TemporaryLogin\Roles\RoleGuard;

/**
 * The menu entry, the create form, the list and the notices. Assets load only here.
 */
final class AdminScreen {

	public const SLUG  = 'performant-temporary-login';
	private const HOOK = 'users_page_performant-temporary-login';

	/**
	 * Hook the screen.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'load-' . self::HOOK, array( self::class, 'on_load' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		CreateHandler::register();
		RevokeHandler::register();
		KeepData::register();
	}

	/**
	 * The screen's URL.
	 */
	public static function url(): string {
		return admin_url( 'users.php?page=' . self::SLUG );
	}

	/**
	 * Add the submenu under Users.
	 */
	public static function add_menu(): void {
		add_users_page( __( 'Temporary Login', 'performant-temporary-login' ), __( 'Temporary Login', 'performant-temporary-login' ), 'promote_users', self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * Install the tables once when they are missing.
	 */
	public static function on_load(): void {
		if ( ! Lifecycle::tables_ok() ) {
			Lifecycle::install();
		}
	}

	/**
	 * Enqueue the script on our screen only.
	 *
	 * @param string $hook_suffix Current screen hook.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( self::HOOK !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script( 'perftl-admin', plugins_url( 'assets/admin.js', PERFTL_FILE ), self::is_tab( 'diagnostics' ) ? array( 'wp-a11y' ) : array(), PERFTL_VERSION, true );
	}

	/**
	 * Render the page.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'create_users' ) || ! current_user_can( 'promote_users' ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'performant-temporary-login' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Temporary Login', 'performant-temporary-login' ) . '</h1>';
		self::notices();
		if ( ! Lifecycle::tables_ok() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( "The plugin's tables could not be created, so links can't be made or listed. Deactivate and activate the plugin to try again; if it still fails, check that the database user may create tables.", 'performant-temporary-login' ) . '</p></div></div>';
			return;
		}
		$tab = self::current_tab();
		self::tabs( $tab );
		if ( 'diagnostics' === $tab ) {
			Diagnostics::render_tab();
			echo '</div>';
			return;
		}
		if ( 'log' === $tab ) {
			$table = new LogTable();
			$table->prepare_items();
			$table->display();
			echo '</div>';
			return;
		}
		self::form();
		echo '<h2>' . esc_html__( 'Links', 'performant-temporary-login' ) . '</h2>';
		self::revoke_all_form();
		$table = new LinksTable();
		$table->prepare_items();
		$table->display();
		KeepData::render();
		echo '</div>';
	}

	/**
	 * Whether the given tab is asked for.
	 *
	 * @param string $tab Tab key.
	 */
	private static function is_tab( string $tab ): bool {
		return self::current_tab() === $tab;
	}

	/**
	 * The tab asked for: links, log or diagnostics.
	 */
	private static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects a view only.
		return in_array( $tab, array( 'log', 'diagnostics' ), true ) ? $tab : 'links';
	}

	/**
	 * The Links, Log and Diagnostics tabs.
	 *
	 * @param string $current Current tab key.
	 */
	private static function tabs( string $current ): void {
		$tabs = array(
			'links'       => array( __( 'Links', 'performant-temporary-login' ), self::url() ),
			'log'         => array( __( 'Log', 'performant-temporary-login' ), add_query_arg( 'tab', 'log', self::url() ) ),
			'diagnostics' => array( __( 'Diagnostics', 'performant-temporary-login' ), add_query_arg( 'tab', 'diagnostics', self::url() ) ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $tab ) {
			$is_current = $key === $current;
			echo '<a href="' . esc_url( $tab[1] ) . '" class="nav-tab' . ( $is_current ? ' nav-tab-active' : '' ) . '"' . ( $is_current ? ' aria-current="page"' : '' ) . '>' . esc_html( $tab[0] ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Notices from a redirect: codes only, never a name or token.
	 */
	private static function notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display of a code from our own redirect.
		if ( ! empty( $_GET['perftl_notice'] ) ) {
			$count = isset( $_GET['count'] ) ? absint( $_GET['count'] ) : 0;
			$kind  = sanitize_key( wp_unslash( (string) $_GET['perftl_notice'] ) );
			$info  = array(
				'revoked'     => __( 'Link revoked.', 'performant-temporary-login' ),
				/* translators: %d: number of links */
				'revoked_all' => sprintf( _n( '%d link revoked.', '%d links revoked.', $count, 'performant-temporary-login' ), $count ),
				'keep_saved'  => __( 'Saved.', 'performant-temporary-login' ),
				'not_live'    => __( 'That link had already ended.', 'performant-temporary-login' ),
			);
			if ( isset( $info[ $kind ] ) ) {
				echo '<div class="notice notice-' . ( 'not_live' === $kind ? 'warning' : 'success' ) . '" data-perftl-notice><p>' . esc_html( $info[ $kind ] ) . '</p></div>';
			}
		}
		if ( empty( $_GET['perftl_error'] ) ) {
			return;
		}
		$code = sanitize_key( wp_unslash( (string) $_GET['perftl_error'] ) );
		$role = isset( $_GET['perftl_role'] ) ? sanitize_key( wp_unslash( (string) $_GET['perftl_role'] ) ) : '';
		// phpcs:enable
		$roles    = wp_roles()->role_names;
		$label    = translate_user_role( $roles[ $role ] ?? $role );
		$messages = array(
			'duplicate'     => __( 'That link was already created. It is not shown again; revoke it and create another if you lost it.', 'performant-temporary-login' ),
			'forbidden'     => __( 'You are not allowed to create temporary logins.', 'performant-temporary-login' ),
			'name_empty'    => __( 'Enter a name for the temporary user.', 'performant-temporary-login' ),
			'name_long'     => __( 'The name is too long (250 characters at most).', 'performant-temporary-login' ),
			/* translators: %s: role name */
			'role'          => sprintf( __( "You can't create a link for the %s role: it has capabilities your account doesn't have.", 'performant-temporary-login' ), $label ),
			'admin_confirm' => __( 'Tick the box to confirm a link with the Administrator role.', 'performant-temporary-login' ),
			'expiry'        => __( 'Choose an expiry from 1 hour up to the longest allowed.', 'performant-temporary-login' ),
			'uses'          => __( 'Choose once, or until it expires.', 'performant-temporary-login' ),
			'locale'        => __( 'Choose a language from the Language list.', 'performant-temporary-login' ),
			'redirect'      => __( 'The redirect must be a path on this site, such as /wp-admin/.', 'performant-temporary-login' ),
		);
		$message  = $messages[ $code ] ?? __( 'The temporary login could not be created. Nothing was left behind.', 'performant-temporary-login' );
		$class    = 'duplicate' === $code ? 'notice-warning' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . '" data-perftl-notice><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * The Revoke all button, only when a link is live.
	 */
	private static function revoke_all_form(): void {
		if ( ! ( new LinkRepository() )->live_ids() ) {
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-perftl-confirm="<?php echo esc_attr__( 'Revoke every live link? Their users are signed out and removed now.', 'performant-temporary-login' ); ?>">
			<?php wp_nonce_field( RevokeHandler::ACTION_ALL ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( RevokeHandler::ACTION_ALL ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Revoke all', 'performant-temporary-login' ); ?></button>
		</form>
		<?php
	}

	/**
	 * The create form.
	 */
	private static function form(): void {
		$roles = RoleGuard::allowed_roles( wp_get_current_user() );
		if ( ! $roles ) {
			echo '<p>' . esc_html__( "Your account can't create links for any role.", 'performant-temporary-login' ) . '</p>';
			return;
		}
		$expiry = array(
			HOUR_IN_SECONDS     => __( '1 hour', 'performant-temporary-login' ),
			4 * HOUR_IN_SECONDS => __( '4 hours', 'performant-temporary-login' ),
			8 * HOUR_IN_SECONDS => __( '8 hours', 'performant-temporary-login' ),
			DAY_IN_SECONDS      => __( '24 hours', 'performant-temporary-login' ),
			3 * DAY_IN_SECONDS  => __( '3 days', 'performant-temporary-login' ),
			7 * DAY_IN_SECONDS  => __( '7 days', 'performant-temporary-login' ),
			14 * DAY_IN_SECONDS => __( '14 days', 'performant-temporary-login' ),
		);
		$max    = defined( 'PERFTL_MAX_EXPIRY_DAYS' ) && is_int( PERFTL_MAX_EXPIRY_DAYS ) && PERFTL_MAX_EXPIRY_DAYS >= 1 && PERFTL_MAX_EXPIRY_DAYS <= 13 ? PERFTL_MAX_EXPIRY_DAYS * DAY_IN_SECONDS : 14 * DAY_IN_SECONDS;

		$languages = get_available_languages();
		?>
		<h2><?php esc_html_e( 'Create a link', 'performant-temporary-login' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( CreateHandler::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( CreateHandler::ACTION ); ?>">
			<input type="hidden" name="request_id" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>">
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="perftl-name"><?php esc_html_e( 'Who is it for?', 'performant-temporary-login' ); ?></label></th>
					<td><input type="text" id="perftl-name" name="name" class="regular-text" maxlength="250" required></td></tr>
				<tr><th scope="row"><label for="perftl-role"><?php esc_html_e( 'Role', 'performant-temporary-login' ); ?></label></th>
					<td><select id="perftl-role" name="role" required>
						<option value=""><?php esc_html_e( 'Choose a role', 'performant-temporary-login' ); ?></option>
						<?php foreach ( $roles as $slug => $name ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( translate_user_role( $name ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php if ( isset( $roles['administrator'] ) ) : ?>
						<p><label><input type="checkbox" name="admin_confirm" value="1"> <?php esc_html_e( 'I understand an Administrator link can do anything on this site, including making more administrators.', 'performant-temporary-login' ); ?></label></p>
					<?php endif; ?></td></tr>
				<tr><th scope="row"><label for="perftl-expiry"><?php esc_html_e( 'Expires after', 'performant-temporary-login' ); ?></label></th>
					<td><select id="perftl-expiry" name="expiry">
						<?php foreach ( $expiry as $seconds => $label ) : ?>
							<?php if ( $seconds <= $max ) : ?>
								<option value="<?php echo esc_attr( (string) $seconds ); ?>"<?php selected( DAY_IN_SECONDS, $seconds ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endif; ?>
						<?php endforeach; ?>
					</select></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Uses', 'performant-temporary-login' ); ?></th>
					<td><label><input type="radio" name="uses" value="1" checked> <?php esc_html_e( 'Once (recommended)', 'performant-temporary-login' ); ?></label><br>
					<label><input type="radio" name="uses" value="0"> <?php esc_html_e( 'Until it expires', 'performant-temporary-login' ); ?></label></td></tr>
				<tr><th scope="row"><label for="perftl-locale"><?php esc_html_e( 'Language', 'performant-temporary-login' ); ?></label></th>
					<td><?php echo self::language_select( $languages ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by core's wp_dropdown_languages(). ?>
					<?php if ( ! $languages && 'en_US' === get_locale() ) : ?>
						<p class="description"><?php esc_html_e( 'Install a language under Settings → General to choose one.', 'performant-temporary-login' ); ?></p>
					<?php endif; ?></td></tr>
				<tr><th scope="row"><label for="perftl-redirect"><?php esc_html_e( 'After sign-in, go to (optional)', 'performant-temporary-login' ); ?></label></th>
					<td><input type="text" id="perftl-redirect" name="redirect_path" class="regular-text" placeholder="/wp-admin/">
					<p class="description"><?php esc_html_e( 'A path on this site, such as /wp-admin/edit.php.', 'performant-temporary-login' ); ?></p></td></tr>
			</table>
			<?php submit_button( __( 'Create link', 'performant-temporary-login' ) ); ?>
			<p class="description"><?php esc_html_e( 'The link is shown once. Anyone who has it can sign in until it is used or expires.', 'performant-temporary-login' ); ?></p>
		</form>
		<?php
	}

	/**
	 * The Language select: "Site default" plus the installed languages, by locale code (SPEC §6.7: no
	 * request to fetch native names).
	 *
	 * @param string[] $languages Installed locales.
	 */
	private static function language_select( array $languages ): string {
		return wp_dropdown_languages(
			array(
				'id'                          => 'perftl-locale',
				'name'                        => 'locale',
				'languages'                   => $languages,
				// Core fetches its translation list when this is empty (a request off the site); en_US is always known.
				'translations'                => array(
					'en_US' => array(
						'language'    => 'en_US',
						'native_name' => 'English (United States)',
					),
				),
				'selected'                    => LocaleChoice::SITE_DEFAULT,
				'show_available_translations' => false,
				'show_option_site_default'    => true,
				'show_option_en_us'           => 'en_US' !== get_locale(),
				'explicit_option_en_us'       => true,
				'echo'                        => false,
			)
		);
	}
}
