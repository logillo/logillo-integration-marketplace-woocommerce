<?php
namespace Logillo\Shipping;

use Logillo\Marketplace\TerminalLists;

defined( 'ABSPATH' ) || exit;

/**
 * The parcel terminal lists of the shop's region (the library's
 * TerminalLists), kept in transients and the last index in an option.
 */
final class Terminals {
	const INDEX_CACHE = TerminalLists::INDEX_CACHE;
	const INDEX_KEPT  = TerminalLists::INDEX_KEPT;
	const LIST_CACHE  = TerminalLists::LIST_CACHE;

	/** @var TerminalLists|null */
	private static $lists;
	/** @var string */
	private static $base = '';

	public static function lists() {
		$base = (string) Settings::get()['lists_base'];
		if ( ! self::$lists || self::$base !== $base ) {
			$store       = new WpStore();
			self::$lists = new TerminalLists( $base, new WpTransport(), $store, $store, array( Plugin::class, 'log' ) );
			self::$base  = $base;
		}
		return self::$lists;
	}

	public static function networks( $country ) {
		return self::lists()->networks( $country );
	}

	public static function all_networks() {
		return self::lists()->all_networks();
	}

	public static function points( $country, $key ) {
		return self::lists()->points( $country, $key );
	}

	public static function fitting( $country, $key, array $packages ) {
		return self::lists()->fitting( $country, $key, $packages );
	}

	public static function point( $country, $key, $id ) {
		return self::lists()->point( $country, $key, $id );
	}

	public static function describe( array $point ) {
		return TerminalLists::describe( $point );
	}
}
