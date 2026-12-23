<?php
/**
 * The FunnelKit classes a new contact is created through, with the method
 * names of the real WooFunnels_Contact.
 *
 * Creating contacts needs FunnelKit Pro, which is commercial and not part of
 * this environment.
 *
 * @package ThriveDesk\Tests
 */

if ( ! class_exists( 'BWF_Contacts' ) ) {

	class TD_Test_BWF_Contact {

		/** @var array */
		public $saved = array();

		/** @var array */
		private $fields = array();

		public function get_id() {
			return 0;
		}

		public function set_email( $email ) {
			$this->fields['email'] = $email;
		}

		public function set_f_name( $f_name ) {
			$this->fields['f_name'] = $f_name;
		}

		public function set_l_name( $l_name ) {
			$this->fields['l_name'] = $l_name;
		}

		public function save() {
			$this->saved = $this->fields;
		}
	}

	class BWF_Contacts {

		/** @var TD_Test_BWF_Contact */
		public $contact;

		/** @var BWF_Contacts */
		private static $instance;

		public static function get_instance() {
			if ( ! self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		public function get_contact_by( $field, $value ) {
			$this->contact = new TD_Test_BWF_Contact();

			return $this->contact;
		}
	}

	class BWFCRM_Contact {
	}
}
