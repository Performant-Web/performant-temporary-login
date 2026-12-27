<?php
/**
 * The input of a create request, before it is validated.
 *
 * @package Performant\TemporaryLogin
 */

namespace Performant\TemporaryLogin\Links;

use Performant\TemporaryLogin\Locale\LocaleChoice;

/**
 * Plain values from the form or WP-CLI. LinkFactory does the validating, so both callers get the same rules.
 */
final class CreateRequest {

	/**
	 * Constructor.
	 *
	 * @param string $name                    Display name for the temporary user.
	 * @param string $role                    Role slug.
	 * @param int    $expiry_seconds          Seconds until the link expires.
	 * @param int    $uses                    1 = once, 0 = until expiry.
	 * @param string $redirect_path           Same-site path, or empty.
	 * @param bool   $administrator_confirmed Whether the Administrator tick-box was ticked.
	 * @param string $locale                  An installed locale, or LocaleChoice::SITE_DEFAULT.
	 */
	public function __construct(
		public string $name,
		public string $role,
		public int $expiry_seconds = DAY_IN_SECONDS,
		public int $uses = 1,
		public string $redirect_path = '',
		public bool $administrator_confirmed = false,
		public string $locale = LocaleChoice::SITE_DEFAULT
	) {}
}
