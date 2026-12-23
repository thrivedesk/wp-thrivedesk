<?php
/**
 * The name a new FunnelKit contact is saved under.
 *
 * @package ThriveDesk\Tests
 */

use ThriveDesk\Plugins\Autonami;

require_once __DIR__ . '/stubs/funnelkit-contacts.php';

class AutonamiNewContactTest extends WP_UnitTestCase {

	/**
	 * The last name was written over the first, so "Jane Smith" became "Smith".
	 *
	 * @dataProvider names
	 */
	public function test_a_new_contact_keeps_both_names( string $name, array $expected ) {
		$plugin                 = Autonami::instance();
		$plugin->customer_email = 'jane@example.com';

		$plugin->create_new_contact( $name );

		$this->assertSame( array( 'email' => 'jane@example.com' ) + $expected, \BWF_Contacts::get_instance()->contact->saved );
	}

	public function names(): array {
		return array(
			'two names'   => array( 'Jane Smith', array( 'f_name' => 'Jane', 'l_name' => 'Smith' ) ),
			'three names' => array( 'Mary Jane Smith', array( 'f_name' => 'Mary Jane', 'l_name' => 'Smith' ) ),
			'one name'    => array( 'Jane', array( 'f_name' => 'Jane' ) ),
			'no name'     => array( '', array() ),
		);
	}
}
