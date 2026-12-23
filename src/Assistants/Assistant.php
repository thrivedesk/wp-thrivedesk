<?php

namespace ThriveDesk\Assistants;

use ThriveDesk\Services\TDApiService;

if (!defined('ABSPATH')) {
    exit;
}

class Assistant {

    private static $instance = null;

    public function __construct()
    {
        add_action('wp_head', [$this, 'load_assistant_script']);
	    // ajax call for verifying the helpdesk setting
	    add_action('wp_ajax_thrivedesk_load_assistants', [$this, 'thrivedesk_load_assistants']);
    }

	public function thrivedesk_load_assistants(  ): void {
		if (
			! isset( $_POST['nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'thrivedesk-nonce' )
			|| ! current_user_can( 'manage_options' )
		) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized', 'thrivedesk' ) ], 403 );
		}

		$apiKey = sanitize_text_field( wp_unslash( $_POST['data']['td_helpdesk_api_key'] ?? '' ) );

		if (empty($apiKey)) {
			echo wp_json_encode( [ 'status' => 'false', 'data' => [] ] );
			die();
		}

		$key = 'thrivedesk_assistants_' . md5( $apiKey );
		$assistants = get_transient( $key );
		
		if ( $assistants ) {
			echo wp_json_encode( [ 'status' => 'true', 'data' => $assistants ] );
			die();
		}

		$assistants = $this->get_assistants( $apiKey );

		if ( isset($assistants) and $assistants['assistants'] ) {
			set_transient( $key, $assistants, 60 * 30 );
			echo wp_json_encode( [ 'status' => 'true', 'data' => $assistants ] );
		} else {
			echo wp_json_encode( [ 'status' => 'false', 'data' => [] ] );
		}
		die();
	}

    public static function instance(): Assistant
    {
        if (!isset(self::$instance) && !(self::$instance instanceof Assistant)) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function load_assistant_script()
    {
		$assistant_id = get_td_helpdesk_settings()['td_helpdesk_assistant_id'] ?? '';
		$td_assistant_route_list = (array) (get_td_helpdesk_settings()['td_assistant_route_list'] ?? []);
		
		if (empty($assistant_id)) {
			return;
		}

		if ($this->is_hidden_here($td_assistant_route_list)) {
			return;
		}

	$current_user = wp_get_current_user();
        $assistant_script = '
        <script>
            !function(t,e,n){function s(){
                var t=e.getElementsByTagName("script")[0],n=e.createElement("script");
                n.type="text/javascript",n.async=!0,n.src="'.esc_url_raw(THRIVEDESK_ASSISTANT_URL).'/bootloader.js?"+Date.now(),
                t.parentNode.insertBefore(n,t)}if(t.Assistant=n=function(e,n,s){t.Assistant.readyQueue.push({method:e,options:n,data:s})},
                n.readyQueue=[],"complete"===e.readyState)return s();
            t.attachEvent?t.attachEvent("onload",s):t.addEventListener("load",s,!1)}
            (window,document,window.Assistant||function(){}),window.Assistant("init","'.esc_js($assistant_id).'");

            Assistant("identify", {
                name: "'.esc_js($current_user->display_name).'",
                email: "'.esc_js($current_user->user_email).'"})
        </script>
        ';

        echo wp_kses($assistant_script, array(
            'script' => array('src' => array(), 'type' => array()),
            'div' => array('id' => array(), 'class' => array()),
        ));
    }

	private function is_hidden_here(array $routes): bool
	{
		$current_page = $this->page_identity(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')));

		return in_array($current_page, array_map([$this, 'page_identity'], array_filter($routes)), true);
	}

	/**
	 * The parts of a URL that decide which page WordPress serves.
	 *
	 * Campaign parameters such as utm_source or fbclid are left out. The ones
	 * WordPress itself reads stay, because on plain permalinks ?page_id= is the
	 * only thing telling two pages apart.
	 */
	private function page_identity(string $url): string
	{
		global $wp;

		wp_parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
		$query = array_intersect_key($query, array_flip($wp->public_query_vars));

		return untrailingslashit(rawurldecode((string) wp_parse_url($url, PHP_URL_PATH))) . '?' . http_build_query($query);
	}

	public function get_assistants(  $apiKey = '' ) {
		$apiService = new TDApiService();
		if ( $apiKey ) {
			$apiService->setApiKey( $apiKey );
		}

		return $apiService->getRequest( THRIVEDESK_API_URL . '/v1/assistants' );
	}


	/**
	 * retrieve the assistant list
	 * @return array|mixed|object
	 */
	public static function assistants()
	{
		$api_key = get_option('td_helpdesk_settings')['td_helpdesk_api_key'] ?? '';
		if ( empty( $api_key ) ) {
			return [];
		}

		$key = 'thrivedesk_assistants_' . md5( $api_key );
		$assistants = get_transient( $key );

		if ( $assistants ) {
			return $assistants['assistants'] ?? [];
		}

		$assistants = ( new Assistant )->get_assistants();

		if ( isset($assistants['assistants'] )) {
			set_transient( $key, $assistants, 60 * 30 );
		}

		return $assistants['assistants'] ?? [];
	}

	public static function get_assistant_settings()
	{
		$assistant_settings = get_option('td_assistant_settings');

		return $assistant_settings ?? [];
	}
}
