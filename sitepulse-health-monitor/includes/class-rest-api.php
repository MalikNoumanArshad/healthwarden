<?php
/**
 * REST API (sitepulse/v1).
 *
 * @package SitePulse
 */

namespace SitePulse;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * All routes require the SitePulse capability. With cookie authentication, WordPress
 * core additionally requires a valid wp_rest nonce (CSRF protection), otherwise the
 * request is treated as unauthenticated and fails the permission check.
 */
final class Rest_Api {

	public const NAMESPACE = 'sitepulse/v1';

	/**
	 * Register routes.
	 */
	public static function register_routes(): void {
		$permission = array( __CLASS__, 'permission' );

		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_status' ),
				'permission_callback' => $permission,
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/scans',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'start_scan' ),
				'permission_callback' => $permission,
				'args'                => array(
					'modules' => array(
						'type'     => 'array',
						'items'    => array(
							'type' => 'string',
							'enum' => Settings::MODULES,
						),
						'required' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/scans/process',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'process' ),
				'permission_callback' => $permission,
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/scans/(?P<id>\d+)/cancel',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'cancel_scan' ),
				'permission_callback' => $permission,
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/issues/(?P<id>\d+)/recheck',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'recheck_issue' ),
				'permission_callback' => $permission,
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/issues/status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'update_status' ),
				'permission_callback' => $permission,
				'args'                => array(
					'ids'    => array(
						'type'     => 'array',
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'required' => true,
						'maxItems' => 500,
					),
					'status' => array(
						'type'     => 'string',
						'enum'     => Issues::STATUSES,
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/vitals',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'record_vitals' ),
				'permission_callback' => $permission,
				'args'                => array(
					'path' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 500,
					),
					'lcp'  => array( 'type' => 'number' ),
					'cls'  => array( 'type' => 'number' ),
					'inp'  => array( 'type' => 'number' ),
				),
			)
		);
	}

	/**
	 * Permission check.
	 *
	 * @return bool|WP_Error
	 */
	public static function permission() {
		if ( Security::current_user_can() ) {
			return true;
		}
		return new WP_Error( 'rest_forbidden', __( 'You are not allowed to use SitePulse.', 'sitepulse-health-monitor' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * GET /status.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_status(): WP_REST_Response {
		return rest_ensure_response( Reports::dashboard_data() );
	}

	/**
	 * POST /scans.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function start_scan( WP_REST_Request $request ) {
		$modules = $request->get_param( 'modules' );
		$result  = Scanner::instance()->start( 'manual', is_array( $modules ) && ! empty( $modules ) ? $modules : null );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 409 ) );
			return $result;
		}
		return rest_ensure_response(
			array(
				'scan' => Scanner::instance()->progress( Scanner::instance()->get_scan( $result ) ),
			)
		);
	}

	/**
	 * POST /scans/process – run one batch from the browser (works when WP-Cron does not).
	 *
	 * @return WP_REST_Response
	 */
	public static function process(): WP_REST_Response {
		$result = Scanner::instance()->process_batch( min( 15, Scanner::default_time_budget() ) );
		return rest_ensure_response( $result );
	}

	/**
	 * POST /scans/{id}/cancel.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel_scan( WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( ! Scanner::instance()->cancel( $id ) ) {
			return new WP_Error( 'sitepulse_not_running', __( 'This scan is not running.', 'sitepulse-health-monitor' ), array( 'status' => 409 ) );
		}
		return rest_ensure_response( array( 'scan' => Scanner::instance()->progress( Scanner::instance()->get_scan( $id ) ) ) );
	}

	/**
	 * POST /issues/{id}/recheck.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function recheck_issue( WP_REST_Request $request ) {
		$result = Scanner::instance()->recheck_issue( (int) $request->get_param( 'id' ) );
		if ( 'error' === $result['result'] ) {
			return new WP_Error( 'sitepulse_recheck_failed', $result['message'], array( 'status' => 400 ) );
		}
		$issue = Issues::get( (int) $request->get_param( 'id' ) );
		return rest_ensure_response(
			array_merge(
				$result,
				array(
					'status'       => $issue ? $issue->status : null,
					'last_checked' => $issue ? $issue->last_checked : null,
				)
			)
		);
	}

	/**
	 * POST /issues/status.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function update_status( WP_REST_Request $request ): WP_REST_Response {
		$updated = Issues::set_status( (array) $request->get_param( 'ids' ), (string) $request->get_param( 'status' ), get_current_user_id() );
		return rest_ensure_response( array( 'updated' => $updated ) );
	}

	/**
	 * POST /vitals – sample from an administrator's browser.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function record_vitals( WP_REST_Request $request ) {
		if ( ! Settings::get( 'web_vitals' ) ) {
			return new WP_Error( 'sitepulse_disabled', __( 'Browser metrics collection is disabled.', 'sitepulse-health-monitor' ), array( 'status' => 403 ) );
		}
		$stored = Web_Vitals::record(
			(string) $request->get_param( 'path' ),
			array(
				'lcp' => $request->get_param( 'lcp' ),
				'cls' => $request->get_param( 'cls' ),
				'inp' => $request->get_param( 'inp' ),
			)
		);
		return rest_ensure_response( array( 'stored' => $stored ) );
	}
}
