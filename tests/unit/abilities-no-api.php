<?php
/**
 * WordPress Abilities bridge without the Abilities API (WordPress < 6.9) — plain PHP, no WordPress.
 *
 * Run: php tests/unit/abilities-no-api.php
 *
 * Loads the bridge with minimal stubs and no wp_register_ability(): init() must add no hook,
 * register nothing and not fail. Also checks the switch-off path and the ability names.
 *
 * @package GoldtWebMCP
 */

// phpcs:disable -- CLI test script with WordPress stubs.
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['stub_actions'] = array();
	$GLOBALS['stub_options'] = array();
	function add_action( $hook, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['stub_actions'][] = $hook;
		return true;
	}
	function apply_filters( $hook, $value ) {
		return $value;
	}
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['stub_options'] ) ? $GLOBALS['stub_options'][ $name ] : $default;
	}
	function __( $s ) {
		return $s;
	}
	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
	}
	require dirname( __DIR__, 2 ) . '/includes/core/class-read-only-mode.php';
	require dirname( __DIR__, 2 ) . '/includes/core/class-tool-gateway.php';
	require dirname( __DIR__, 2 ) . '/includes/core/class-abilities-bridge.php';
}

namespace GoldtWebMCPTests {
	use GoldtWebMCP\Core\Abilities_Bridge;
	use GoldtWebMCP\Core\Tool_Gateway;

	$fail  = 0;
	$check = static function ( $ok, $label ) use ( &$fail ) {
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		$ok || ++$fail;
	};

	$gateway = ( new \ReflectionClass( Tool_Gateway::class ) )->newInstanceWithoutConstructor();
	$bridge  = new Abilities_Bridge( null, $gateway );

	$check( ! function_exists( 'wp_register_ability' ), 'no Abilities API in this run' );
	$check( false === Abilities_Bridge::api_available(), 'api_available() = false' );
	$bridge->init();
	$check( array() === $GLOBALS['stub_actions'], 'init(): no hook added, no fatal' );
	$check( array() === $bridge->registered(), 'nothing registered' );

	$GLOBALS['stub_options'][ Abilities_Bridge::OPT_ENABLED ] = '0';
	$check( false === Abilities_Bridge::enabled(), 'switch off is read' );
	unset( $GLOBALS['stub_options'][ Abilities_Bridge::OPT_ENABLED ] );
	$check( true === Abilities_Bridge::enabled(), 'default on' );

	// Read tools only by default (no stored setting), "all" only when stored exactly so.
	$check( Abilities_Bridge::MODE_READ === Abilities_Bridge::mode() && Abilities_Bridge::read_only(), 'mode: read_only when nothing is stored' );
	$check( Abilities_Bridge::offers( array( 'required_scope' => 'read' ) ) && ! Abilities_Bridge::offers( array( 'required_scope' => 'write' ) ) && ! Abilities_Bridge::offers( array() ), 'read_only: only a read tool is offered (undeclared scope = write)' );
	$GLOBALS['stub_options'][ Abilities_Bridge::OPT_MODE ] = 'ALL';
	$check( Abilities_Bridge::MODE_READ === Abilities_Bridge::mode(), 'mode: an unknown stored value is read_only' );
	$GLOBALS['stub_options'][ Abilities_Bridge::OPT_MODE ] = 'all';
	$check( Abilities_Bridge::MODE_ALL === Abilities_Bridge::mode() && Abilities_Bridge::offers( array( 'required_scope' => 'delete' ) ), 'mode: "all" offers every tool' );
	unset( $GLOBALS['stub_options'][ Abilities_Bridge::OPT_MODE ] );

	$check( 'goldnat/wordpress-get-post' === Abilities_Bridge::ability_name( 'wordpress.getPost' ), 'name: wordpress.getPost' );
	$check( 'goldnat/wordpress-admin-list-plugins' === Abilities_Bridge::ability_name( 'wordpress_admin.listPlugins' ), 'name: wordpress_admin.listPlugins' );
	$check( 'goldnat/elementor-list-acf-fields' === Abilities_Bridge::ability_name( 'elementor.listACFFields' ), 'name: elementor.listACFFields' );

	$schema = Abilities_Bridge::input_schema(
		array(
			'type'       => 'object',
			'properties' => array(
				'value' => array( 'description' => 'any' ),
				'url'   => array(
					'type'   => 'string',
					'format' => 'uri',
				),
			),
		),
		true
	);
	$check( 'object' === $schema['type'] && array() === $schema['default'], 'schema: object root, default {}' );
	$check( is_array( $schema['properties']['value']['type'] ) && ! isset( $schema['properties']['url']['format'] ), 'schema: untyped property gets every type, format removed' );
	$check( isset( $schema['properties']['confirmation_id'], $schema['properties']['confirmation_new'] ), 'schema: gated tool gets confirmation_id / confirmation_new' );
	$empty = Abilities_Bridge::input_schema( array( 'type' => 'object', 'properties' => array() ), false );
	$check( ! isset( $empty['properties'] ), 'schema: empty properties dropped' );

	$err = Abilities_Bridge::to_ability_result(
		array(
			'success'      => false,
			'status'       => 202,
			'confirmation' => array(
				'confirm_url'     => 'https://example.test/wp-admin/profile.php?page=x&confirmation_id=conf_1',
				'confirmation_id' => 'conf_1',
				'summary'         => 'Delete tag',
			),
		)
	);
	$check( $err instanceof \WP_Error && 'confirmation_required' === $err->code && 202 === $err->data['status'] && false !== strpos( $err->message, 'confirmation_id=conf_1' ), 'confirmation: WP_Error confirmation_required, 202, confirm URL in the message' );
	echo "\nNo-API unit: " . ( $fail ? "{$fail} failed" : 'all passed' ) . "\n";
	exit( $fail ? 1 : 0 );
}
