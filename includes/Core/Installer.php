<?php
/**
 * Activation / deactivation.
 *
 * @package CatCodeCzechPayWC
 */

namespace CatCode\CzechPayWC\Core;

defined( 'ABSPATH' ) || exit;

class Installer {


	public static function activate() {
		// Nothing is switched on here: both gateways stay disabled until the merchant
		// saves the credentials of the provider and enables the method.
	}

	public static function deactivate() {
	}
}
