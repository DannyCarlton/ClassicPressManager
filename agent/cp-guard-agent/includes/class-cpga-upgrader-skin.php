<?php
/**
 * ClassicPress Guard Agent: a quiet upgrader skin that passes WordPress's update
 * messages ("Downloading update…", "Unpacking the update…") to the agent's progress,
 * so ClassicPress Manager can show them while a plugin updates.
 *
 * Loaded only after WordPress, because it extends WP_Upgrader_Skin.
 *
 * @package ClassicPressGuardAgent
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'CPGA_Upgrader_Skin' ) ) :

class CPGA_Upgrader_Skin extends WP_Upgrader_Skin {

	/** @var CPGA_Core */
	private $core;
	/** @var string[] */
	public $errors = array();

	public function __construct( $core ) {
		$this->core = $core;
		parent::__construct();
	}

	private static function plain( $text ) {
		return trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	public function feedback( $feedback, ...$args ) {
		if ( isset( $this->upgrader->strings[ $feedback ] ) ) {
			$feedback = $this->upgrader->strings[ $feedback ];
		}
		if ( $args && false !== strpos( (string) $feedback, '%' ) ) {
			$feedback = vsprintf( $feedback, $args );
		}
		$text = self::plain( $feedback );
		if ( '' !== $text ) {
			$this->core->note( $text );
		}
	}

	public function error( $errors ) {
		if ( is_string( $errors ) && isset( $this->upgrader->strings[ $errors ] ) ) {
			$errors = $this->upgrader->strings[ $errors ];
		}
		$list = is_wp_error( $errors ) ? $errors->get_error_messages() : array( $errors );
		foreach ( $list as $message ) {
			$message = self::plain( $message );
			if ( '' !== $message ) {
				$this->errors[] = $message;
				$this->core->note( 'Error: ' . $message );
			}
		}
	}

	public function header() {}
	public function footer() {}
	public function before() {}
	public function after() {}
	public function bulk_header() {}
	public function bulk_footer() {}
	public function decrement_update_count( $type ) {}
}

endif;
