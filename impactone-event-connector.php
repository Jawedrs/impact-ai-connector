<?php
/**
 * Plugin Name: ImpactOne Event Connector
 * Description: Provides a normalized, public event feed for ImpactOne AI from EventPrime, The Events Calendar or Events Manager.
 * Version: 0.12.8
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: ImpactOne AI
 * License: GPL-2.0-or-later
 * Text Domain: impactone-event-connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'IMPACTONE_EVENT_CONNECTOR_VERSION', '0.12.8' );
define( 'IMPACTONE_EVENT_CONNECTOR_OPTION', 'impactone_event_connector_settings' );

final class ImpactOne_Event_Connector {
	const REST_NAMESPACE = 'impactone-events/v1';
	const CACHE_VERSION_OPTION = 'impactone_event_connector_cache_version';
	const CACHE_TTL = 60;
	const DEFAULT_PER_PAGE = 20;
	const MAX_PER_PAGE = 50;

	/** @var ImpactOne_Event_Connector|null */
	private static $instance = null;

	/** @return ImpactOne_Event_Connector */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'save_post_em_event', array( $this, 'invalidate_event_cache' ) );
		// A booking changes the seats left, so the cached feed is rebuilt after one too.
		add_action( 'save_post_em_booking', array( $this, 'invalidate_event_cache' ) );
		// The Events Calendar: events, venues and organizers are posts.
		add_action( 'save_post_tribe_events', array( $this, 'invalidate_event_cache' ) );
		add_action( 'save_post_tribe_venue', array( $this, 'invalidate_event_cache' ) );
		add_action( 'save_post_tribe_organizer', array( $this, 'invalidate_event_cache' ) );
		// Event Tickets: a ticket or an order changes what can be booked.
		add_action( 'save_post_tec_tc_ticket', array( $this, 'invalidate_event_cache' ) );
		add_action( 'save_post_tec_tc_order', array( $this, 'invalidate_event_cache' ) );
		// Events Manager: events and locations are posts; bookings live in its own tables.
		add_action( 'save_post_event', array( $this, 'invalidate_event_cache' ) );
		add_action( 'save_post_location', array( $this, 'invalidate_event_cache' ) );
		add_action( 'em_bookings_added', array( $this, 'invalidate_event_cache' ) );
		add_action( 'em_booking_status_changed', array( $this, 'invalidate_event_cache' ) );
		add_action( 'deleted_post', array( $this, 'invalidate_deleted_event_cache' ) );
		add_action( 'updated_post_meta', array( $this, 'invalidate_event_meta_cache' ), 10, 2 );
		add_action( 'added_post_meta', array( $this, 'invalidate_event_meta_cache' ), 10, 2 );
		add_action( 'deleted_post_meta', array( $this, 'invalidate_event_meta_cache' ), 10, 2 );
		add_action( 'update_option_' . IMPACTONE_EVENT_CONNECTOR_OPTION, array( $this, 'invalidate_settings_cache' ), 10, 2 );
		add_filter( 'ep_filter_booking_conditions', array( $this, 'allow_verified_booking_page' ), 10, 4 );
		add_filter( 'ep_filter_booking_inner_conditions', array( $this, 'allow_verified_booking_inner_conditions' ), 10, 5 );
	}

	public function register_routes() {
		register_rest_route( self::REST_NAMESPACE, '/contact', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'send_contact' ),
			'permission_callback' => array( $this, 'authorize_api_request' ),
		) );
		register_rest_route( self::REST_NAMESPACE, '/bookings', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'create_booking' ),
			'permission_callback' => array( $this, 'authorize_api_request' ),
		) );
		register_rest_route( self::REST_NAMESPACE, '/bookings/quote', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'quote_booking' ),
			'permission_callback' => array( $this, 'authorize_api_request' ),
		) );
		register_rest_route( self::REST_NAMESPACE, '/bookings/otp/start', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'start_booking_otp' ),
			'permission_callback' => array( $this, 'authorize_api_request' ),
		) );
		register_rest_route( self::REST_NAMESPACE, '/bookings/otp/verify', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'verify_booking_otp' ),
			'permission_callback' => array( $this, 'authorize_api_request' ),
		) );
		register_rest_route( self::REST_NAMESPACE, '/bookings/cancel/check', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'check_verified_booking_cancel' ),
			'permission_callback' => array( $this, 'authorize_api_request' ),
		) );
		register_rest_route( self::REST_NAMESPACE, '/bookings/cancel', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'cancel_verified_booking' ),
			'permission_callback' => array( $this, 'authorize_api_request' ),
		) );
		register_rest_route( self::REST_NAMESPACE, '/bookings/otp/cancel', array(
			'methods' => WP_REST_Server::CREATABLE,
			'callback' => array( $this, 'cancel_booking_otp' ),
			'permission_callback' => array( $this, 'authorize_api_request' ),
		) );
		register_rest_route( self::REST_NAMESPACE, '/bookings/access', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'open_verified_booking_page' ),
			'permission_callback' => '__return_true',
		) );
		register_rest_route(
			self::REST_NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => array( $this, 'authorize_api_request' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/events',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_events' ),
				'permission_callback' => array( $this, 'authorize_api_request' ),
				'args'                => array(
					'page'     => array(
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
					'per_page' => array(
						'default'           => self::DEFAULT_PER_PAGE,
						'sanitize_callback' => 'absint',
					),
					'search'   => array(
						'sanitize_callback' => 'sanitize_text_field',
					),
					'after'    => array(
						'sanitize_callback' => 'sanitize_text_field',
					),
					'before'   => array(
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/events/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_event' ),
				'permission_callback' => array( $this, 'authorize_api_request' ),
				'args'                => array(
					'id' => array(
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	public function authorize_api_request( WP_REST_Request $request ) {
		$settings = $this->get_settings();
		if ( empty( $settings['public_feed_enabled'] ) ) {
			return new WP_Error( 'impactone_event_feed_disabled', esc_html__( 'The event feed is disabled.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		$legacy_credentials_configured = ! empty( $settings['api_key'] ) && ! empty( $settings['secret_key'] );
		$workspace_credentials_configured = ! empty( $settings['workspace_api_key'] ) && ! empty( $settings['workspace_secret_key'] );
		if ( ! $legacy_credentials_configured && ! $workspace_credentials_configured ) {
			return new WP_Error( 'impactone_event_credentials_missing', esc_html__( 'Configure the ImpactOne API credentials first.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		$api_key = trim( (string) $request->get_header( 'x-impact-one-api-key' ) );
		$secret  = trim( (string) $request->get_header( 'x-impact-one-secret-key' ) );
		$legacy_match = $legacy_credentials_configured && hash_equals( (string) $settings['api_key'], $api_key ) && hash_equals( (string) $settings['secret_key'], $secret );
		$workspace_match = $workspace_credentials_configured && hash_equals( (string) $settings['workspace_api_key'], $api_key ) && hash_equals( (string) $settings['workspace_secret_key'], $secret );
		if ( ! $legacy_match && ! $workspace_match ) {
			return new WP_Error( 'impactone_event_auth_failed', esc_html__( 'The API credentials are invalid.', 'impactone-event-connector' ), array( 'status' => 401 ) );
		}
		return true;
	}

	public function get_status() {
		$settings = $this->get_settings();
		if ( 'the-events-calendar' === $this->active_provider() ) {
			return rest_ensure_response( $this->tec_status( $settings ) );
		}
		if ( 'events-manager' === $this->active_provider() ) {
			return rest_ensure_response( $this->em_status( $settings ) );
		}
		$active   = $this->is_eventprime_available();

		return rest_ensure_response(
			array(
				'connector'        => 'impactone-event-connector',
				'connectorVersion' => IMPACTONE_EVENT_CONNECTOR_VERSION,
				'enabled'          => ! empty( $settings['public_feed_enabled'] ),
				'provider'         => $active ? 'eventprime' : null,
				'providerDetected' => $active,
				'capabilities'     => array(
					'events.read'       => $active && ! empty( $settings['public_feed_enabled'] ),
					'events.search'     => $active && ! empty( $settings['public_feed_enabled'] ),
					'events.dateFilter' => $active && ! empty( $settings['public_feed_enabled'] ),
					'events.compare'    => $active && ! empty( $settings['public_feed_enabled'] ),
					'contact.send'      => $active && ! empty( $settings['public_feed_enabled'] ) && ! empty( $settings['contact_enabled'] ),
					'booking.create'    => $active && ! empty( $settings['public_feed_enabled'] ) && ! empty( $settings['booking_create_enabled'] ) && class_exists( 'EventPrime_Rest_Booking' ) && class_exists( 'EventPrime_Capacity' ),
					'booking.lookup'    => $active && ! empty( $settings['public_feed_enabled'] ) && ! empty( $settings['booking_lookup_enabled'] ),
					'booking.redirect'  => true,
				),
				'bookingMode'      => 'Use the event page and its configured EventPrime checkout.',
			)
		);
	}

	/** Submit a confirmed visitor enquiry. The recipient is always chosen by the site administrator. */
	public function send_contact( WP_REST_Request $request ) {
		$settings = $this->get_settings();
		if ( empty( $settings['contact_enabled'] ) ) {
			return new WP_Error( 'impactone_contact_disabled', __( 'Contact enquiries are disabled.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		$is_tec = 'the-events-calendar' === $this->active_provider();
		$is_em  = 'events-manager' === $this->active_provider();
		if ( ! $is_tec && ! $is_em && ! $this->is_eventprime_available() ) {
			return new WP_Error( 'impactone_event_provider_unavailable', __( 'EventPrime is not active.', 'impactone-event-connector' ), array( 'status' => 424 ) );
		}
		$id = $request->get_param( 'eventId' );
		$name = $request->get_param( 'name' );
		$email = $request->get_param( 'email' );
		$message = $request->get_param( 'message' );
		$request_id = $request->get_param( 'requestId' );
		if ( ! is_scalar( $id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ) || ! is_string( $name ) || ! is_string( $email ) || ! is_string( $message ) || ! is_string( $request_id ) || ! preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $request_id ) || strlen( $name ) > 200 || strlen( $email ) > 254 || strlen( $message ) > 5000 || preg_match( '/[\r\n]/', $name . $email ) ) {
			return new WP_Error( 'impactone_contact_invalid', __( 'Invalid enquiry details.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		$name = sanitize_text_field( $name );
		$email = sanitize_email( $email );
		$message = sanitize_textarea_field( $message );
		if ( '' === $name || ! is_email( $email ) || '' === trim( $message ) ) {
			return new WP_Error( 'impactone_contact_invalid', __( 'Name, valid email and message are required.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		// Events Manager ids are its own event ids: some dates of a recurring event have no WordPress post.
		$em_event = $is_em ? $this->em_public_event( absint( $id ) ) : null;
		$post     = $is_em ? null : get_post( absint( $id ) );
		if ( $is_em ? ! $em_event : ( ! $post || ( $is_tec ? 'tribe_events' : 'em_event' ) !== $post->post_type || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) ) {
			return new WP_Error( 'rest_event_not_found', __( 'Event not found.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		$event_title = $is_em ? (string) $em_event->event_name : get_the_title( $post );
		$event_url   = $is_em ? (string) $em_event->get_permalink() : get_permalink( $post );
		$event_id    = $is_em ? (int) $em_event->event_id : $post->ID;
		$recipient = $this->contact_recipient( $settings );
		if ( ! $recipient ) {
			return new WP_Error( 'impactone_contact_recipient_missing', __( 'The contact recipient is not configured.', 'impactone-event-connector' ), array( 'status' => 503 ) );
		}
		$key = 'impactone_contact_' . hash( 'sha256', $request_id );
		$fingerprint = hash( 'sha256', wp_json_encode( array( (string) $id, $name, $email, $message ) ) );
		$record = array( 'fingerprint' => $fingerprint, 'status' => 'processing', 'created' => time() );
		if ( ! add_option( $key, $record, '', false ) ) {
			$existing = get_option( $key );
			if ( is_array( $existing ) && isset( $existing['fingerprint'], $existing['status'] ) && hash_equals( $existing['fingerprint'], $fingerprint ) && 'accepted' === $existing['status'] ) {
				return rest_ensure_response( array( 'status' => 'accepted', 'requestId' => $request_id ) );
			}
			return new WP_Error( 'impactone_contact_duplicate', __( 'This request is already being processed or has different details.', 'impactone-event-connector' ), array( 'status' => 409 ) );
		}
		$subject = sprintf( __( 'Event enquiry: %s', 'impactone-event-connector' ), sanitize_text_field( $event_title ) );
		$body = sprintf( "Event: %s\nEvent page: %s\n\nName: %s\nEmail: %s\n\nMessage:\n%s", wp_strip_all_tags( $event_title ), $event_url, $name, $email, $message );
		$sent = wp_mail( $recipient, $subject, $body, array( 'Reply-To: ' . $email, 'Content-Type: text/plain; charset=UTF-8' ) );
		if ( ! $sent ) {
			delete_option( $key );
			return new WP_Error( 'impactone_contact_send_failed', __( 'WordPress could not send the enquiry.', 'impactone-event-connector' ), array( 'status' => 502 ) );
		}
		$record['status'] = 'accepted';
		update_option( $key, $record, false );
		$this->send_organizer_copy( $event_id, $recipient, $subject, $body, $email );
		return rest_ensure_response( array( 'status' => 'accepted', 'requestId' => $request_id ) );
	}

	/**
	 * One extra copy of an accepted enquiry to the event's own organizer, when the organizer has an email.
	 * It is sent after the response has gone out, so a slow or failing send never changes what the visitor sees.
	 */
	private function send_organizer_copy( $event_id, $recipient, $subject, $body, $reply_to ) {
		$organizer_email = $this->event_organizer_email( $event_id );
		if ( '' === $organizer_email || 0 === strcasecmp( $organizer_email, $recipient ) ) {
			return;
		}
		add_action( 'shutdown', static function () use ( $organizer_email, $subject, $body, $reply_to ) {
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			} elseif ( function_exists( 'litespeed_finish_request' ) ) {
				litespeed_finish_request();
			}
			try {
				wp_mail( $organizer_email, $subject, $body, array( 'Reply-To: ' . $reply_to, 'Content-Type: text/plain; charset=UTF-8' ) );
			} catch ( Throwable $error ) {
				return;
			}
		}, 100 );
	}

	/** The first valid email saved on the event's organizers, as EventPrime's own Contact Organizer link uses. */
	private function event_organizer_email( $event_id ) {
		if ( 'events-manager' === $this->active_provider() ) {
			return $this->em_organizer_email( $event_id );
		}
		if ( 'tribe_events' === get_post_type( $event_id ) ) {
			return $this->tec_organizer_email( $event_id );
		}
		foreach ( $this->normalize_id_list( get_post_meta( $event_id, 'em_organizer', true ) ) as $organizer_id ) {
			foreach ( (array) get_term_meta( $organizer_id, 'em_organizer_emails', true ) as $candidate ) {
				if ( is_string( $candidate ) && is_email( trim( $candidate ) ) ) {
					return sanitize_email( trim( $candidate ) );
				}
			}
		}
		return '';
	}

	/** The price EventPrime would save for this order, with its offers and extra fees. Nothing is created. */
	public function quote_booking( WP_REST_Request $request ) {
		$settings = $this->get_settings();
		if ( empty( $settings['booking_create_enabled'] ) ) {
			return new WP_Error( 'impactone_booking_create_disabled', __( 'Booking creation is disabled.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		if ( 'the-events-calendar' === $this->active_provider() ) {
			return $this->tec_quote_booking( $request );
		}
		if ( 'events-manager' === $this->active_provider() ) {
			return $this->em_quote_booking( $request );
		}
		if ( ! $this->is_eventprime_available() || ! class_exists( 'EventPrime_Rest_Booking' ) ) {
			return new WP_Error( 'impactone_event_provider_unavailable', __( 'EventPrime booking is not available.', 'impactone-event-connector' ), array( 'status' => 424 ) );
		}
		$event_id  = $request->get_param( 'eventId' );
		$ticket_id = $request->get_param( 'ticketId' );
		$quantity  = $request->get_param( 'quantity' );
		if ( ! is_scalar( $event_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $event_id ) || ! is_scalar( $ticket_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $ticket_id ) || ! is_scalar( $quantity ) || ! preg_match( '/^[1-9][0-9]?$/D', (string) $quantity ) ) {
			return new WP_Error( 'impactone_booking_invalid', __( 'Invalid booking details.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		$event_id = absint( $event_id );
		$post     = get_post( $event_id );
		if ( ! $post || 'em_event' !== $post->post_type || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			return new WP_Error( 'rest_event_not_found', __( 'Event not found.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		try {
			$helper = new EventPrime_Rest_Booking();
			$lines  = $helper->parse_lines( array( 'ticket_id' => absint( $ticket_id ), 'quantity' => absint( $quantity ) ), $event_id );
			if ( is_wp_error( $lines ) ) {
				return $lines;
			}
			$order_info = $helper->build_order_info( $event_id, $lines, array( 'event_id' => $event_id, 'booking_source' => 'impactone' ) );
			$price      = 0.0;
			$fees       = (float) ( $this->normalize_number( $order_info['event_fixed_price'] ?? null ) ?? 0 );
			$offers     = 0.0;
			foreach ( isset( $order_info['tickets'] ) && is_array( $order_info['tickets'] ) ? $order_info['tickets'] : array() as $ticket ) {
				$ticket  = $this->to_array( $ticket );
				$price  += (float) ( $this->normalize_number( $ticket['price'] ?? null ) ?? 0 ) * absint( $ticket['qty'] ?? 0 );
				$offers += (float) ( $this->normalize_number( $ticket['offer'] ?? null ) ?? 0 );
				foreach ( isset( $ticket['additional_fee'] ) && is_array( $ticket['additional_fee'] ) ? $ticket['additional_fee'] : array() as $fee ) {
					$fee   = $this->to_array( $fee );
					$fees += (float) ( $this->normalize_number( $fee['price'] ?? null ) ?? 0 );
				}
			}
			return rest_ensure_response( array(
				'status'       => 'quoted',
				'total'        => round( (float) ( $order_info['booking_total'] ?? 0 ), 2 ),
				'ticketsPrice' => round( $price, 2 ),
				'fees'         => round( $fees, 2 ),
				'offers'       => round( $offers, 2 ),
			) );
		} catch ( Throwable $error ) {
			return new WP_Error( 'impactone_booking_quote_failed', __( 'The price could not be calculated.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Create a confirmed booking for FREE tickets only, reusing EventPrime's own ticket, limit and
	 * capacity code. Paid orders always stay on EventPrime's checkout. Whether an email without a
	 * WordPress account may book is the site owner's setting (booking_create_account_mode).
	 */
	public function create_booking( WP_REST_Request $request ) {
		$settings = $this->get_settings();
		if ( empty( $settings['booking_create_enabled'] ) ) {
			return new WP_Error( 'impactone_booking_create_disabled', __( 'Booking creation is disabled.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		$is_tec = 'the-events-calendar' === $this->active_provider();
		$is_em  = 'events-manager' === $this->active_provider();
		if ( $is_em ? ! $this->is_em_booking_available() : ( $is_tec ? ! $this->is_tec_ticketing_available() : ( ! $this->is_eventprime_available() || ! class_exists( 'EventPrime_Rest_Booking' ) || ! class_exists( 'EventPrime_Capacity' ) || ! class_exists( 'Eventprime_Basic_Functions' ) ) ) ) {
			return new WP_Error( 'impactone_event_provider_unavailable', __( 'Booking is not available on this website.', 'impactone-event-connector' ), array( 'status' => 424 ) );
		}
		$event_id   = $request->get_param( 'eventId' );
		$ticket_id  = $request->get_param( 'ticketId' );
		$quantity   = $request->get_param( 'quantity' );
		$name       = $request->get_param( 'name' );
		$email      = $request->get_param( 'email' );
		$request_id = $request->get_param( 'requestId' );
		if ( ! is_scalar( $event_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $event_id ) || ! is_scalar( $ticket_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $ticket_id ) || ! is_scalar( $quantity ) || ! preg_match( '/^[1-9][0-9]{0,2}$/D', (string) $quantity ) || ! is_string( $name ) || ! is_string( $email ) || ! is_string( $request_id ) || ! preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $request_id ) || strlen( $name ) > 200 || strlen( $email ) > 254 || preg_match( '/[\r\n]/', $name . $email ) ) {
			return new WP_Error( 'impactone_booking_invalid', __( 'Invalid booking details.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		$event_id = absint( $event_id );
		$quantity = absint( $quantity );
		$name     = sanitize_text_field( $name );
		$email    = sanitize_email( $email );
		if ( '' === $name || ! is_email( $email ) || $quantity < 1 || $quantity > 20 ) {
			return new WP_Error( 'impactone_booking_invalid', __( 'A name, a valid email and a quantity from 1 to 20 are required.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		$post = $is_em ? null : get_post( $event_id );
		if ( $is_em ? ! $this->em_public_event( $event_id ) : ( ! $post || ( $is_tec ? 'tribe_events' : 'em_event' ) !== $post->post_type || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) ) {
			return new WP_Error( 'rest_event_not_found', __( 'Event not found.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		if ( ! $this->consume_booking_lookup_limit( 'create-email:' . strtolower( $email ), 3 ) || ! $this->consume_booking_lookup_limit( 'create-all', 60 ) ) {
			return new WP_Error( 'impactone_booking_rate_limited', __( 'Too many booking attempts. Please try again later.', 'impactone-event-connector' ), array( 'status' => 429 ) );
		}

		// Idempotency: the same request id with the same details returns the same booking.
		$key         = 'impactone_booking_create_' . hash( 'sha256', $request_id );
		$fingerprint = hash( 'sha256', wp_json_encode( array( $event_id, (string) $ticket_id, $quantity, $name, strtolower( $email ) ) ) );
		$record      = array( 'fingerprint' => $fingerprint, 'status' => 'processing', 'created' => time() );
		if ( ! add_option( $key, $record, '', false ) ) {
			$existing = get_option( $key );
			if ( is_array( $existing ) && isset( $existing['fingerprint'], $existing['status'], $existing['response'] ) && hash_equals( $existing['fingerprint'], $fingerprint ) && 'created' === $existing['status'] ) {
				return rest_ensure_response( $existing['response'] );
			}
			return new WP_Error( 'impactone_booking_duplicate', __( 'This request is already being processed or has different details.', 'impactone-event-connector' ), array( 'status' => 409 ) );
		}

		if ( $is_em ) {
			$result = $this->create_free_em_booking( $settings, $event_id, absint( $ticket_id ), $quantity, $name, $email );
		} else {
			$result = $is_tec
				? $this->create_free_tec_booking( $event_id, absint( $ticket_id ), $quantity, $name, $email, $request->get_param( 'attendees' ) )
				: $this->create_free_eventprime_booking( $settings, $event_id, absint( $ticket_id ), $quantity, $name, $email );
		}
		if ( is_wp_error( $result ) ) {
			delete_option( $key );
			return $result;
		}
		if ( ! $is_tec && ! $is_em ) {
			$this->save_attendee_names( absint( $result['bookingId'] ), absint( $ticket_id ), $quantity, $name, $request->get_param( 'attendees' ) );
		}
		$record['status']   = 'created';
		$record['response'] = $result;
		update_option( $key, $record, false );
		return rest_ensure_response( $result );
	}

	/**
	 * Save attendee names in the shape EventPrime checkout uses, when the visitor gave extra names.
	 * The booker is the first attendee. Without extra names the booking is left as before.
	 */
	private function save_attendee_names( $booking_id, $ticket_id, $quantity, $booker, $attendees ) {
		if ( ! $booking_id || ! is_string( $attendees ) || '' === trim( $attendees ) ) {
			return;
		}
		$names = array( $booker );
		foreach ( preg_split( '/\r\n|\r|\n/', $attendees ) as $line ) {
			$line = trim( sanitize_text_field( $line ) );
			if ( '' !== $line ) {
				$names[] = substr( $line, 0, 200 );
			}
		}
		$rows = array();
		foreach ( array_slice( $names, 0, max( 1, (int) $quantity ) ) as $index => $name ) {
			$parts              = preg_split( '/\s+/', trim( $name ), 2 );
			$rows[ $index + 1 ] = array(
				'name' => array(
					'first_name' => $parts[0],
					'last_name'  => isset( $parts[1] ) ? $parts[1] : '',
				),
			);
		}
		update_post_meta( $booking_id, 'em_attendee_names', array( (int) $ticket_id => $rows ) );
	}

	/** EventPrime allows cancelling only when the event says so and the booking is still active. */
	private function can_cancel_booking( $booking ) {
		if ( $booking && 'tec_tc_order' === $booking->post_type ) {
			return $this->can_cancel_tec_booking( $booking );
		}
		if ( ! $booking || 'em_booking' !== $booking->post_type || ! class_exists( 'EventPrime_Bookings' ) ) {
			return false;
		}
		$event_id = absint( get_post_meta( $booking->ID, 'em_event', true ) );
		return $event_id && 1 === (int) get_post_meta( $event_id, 'em_allow_cancellations', true ) && in_array( get_post_meta( $booking->ID, 'em_status', true ), array( 'completed', 'pending' ), true );
	}

	private function booking_cancel_key( $visitor_id, $conversation_id ) {
		return 'impactone_booking_cancel_' . hash_hmac( 'sha256', $visitor_id . ':' . $conversation_id, wp_salt( 'auth' ) );
	}

	/** Say whether the verified booking may be cancelled. Nothing is changed. */
	public function check_verified_booking_cancel( WP_REST_Request $request ) {
		$booking = $this->verified_cancellable_booking( $request );
		return is_wp_error( $booking ) ? $booking : rest_ensure_response( array( 'status' => 'allowed' ) );
	}

	/** Cancel the booking this chat verified with its one-time code, the way EventPrime cancels it. */
	public function cancel_verified_booking( WP_REST_Request $request ) {
		$booking = $this->verified_cancellable_booking( $request );
		if ( is_wp_error( $booking ) ) {
			return $booking;
		}
		if ( $booking instanceof EM_Booking ) {
			delete_transient( $this->booking_cancel_key( $request->get_param( 'visitorId' ), $request->get_param( 'conversationId' ) ) );
			return $this->cancel_em_booking( $booking );
		}
		$verified = (int) $booking->ID;
		delete_transient( $this->booking_cancel_key( $request->get_param( 'visitorId' ), $request->get_param( 'conversationId' ) ) );
		if ( 'tec_tc_order' === $booking->post_type ) {
			return $this->cancel_tec_booking( $verified );
		}
		try {
			$controller = new EventPrime_Bookings();
			$details    = $controller->load_booking_detail( $verified );
			update_post_meta( $verified, 'em_status', 'cancelled' );
			$controller->update_status( $verified, 'cancelled' );
			do_action( 'ep_after_booking_cancelled', $details ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- EventPrime public hook.
			if ( class_exists( 'EventPrime_Capacity' ) ) {
				EventPrime_Capacity::flush_cache();
			}
		} catch ( Throwable $error ) {
			return new WP_Error( 'impactone_booking_cancel_failed', __( 'The booking could not be cancelled.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response( array( 'status' => 'cancelled', 'bookingId' => (string) $verified ) );
	}

	/** The booking this chat verified, when it is the one named and EventPrime allows cancelling it. */
	private function verified_cancellable_booking( WP_REST_Request $request ) {
		$settings = $this->get_settings();
		if ( empty( $settings['booking_lookup_enabled'] ) ) {
			return new WP_Error( 'impactone_booking_lookup_disabled', __( 'Booking lookup is disabled.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		$visitor_id      = $request->get_param( 'visitorId' );
		$conversation_id = $request->get_param( 'conversationId' );
		$booking_id      = $request->get_param( 'bookingId' );
		if ( ! $this->valid_public_uuid( $visitor_id ) || ! $this->valid_public_uuid( $conversation_id ) || ! is_scalar( $booking_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $booking_id ) ) {
			return new WP_Error( 'impactone_booking_cancel_invalid', __( 'Invalid booking verification session.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		$key      = $this->booking_cancel_key( $visitor_id, $conversation_id );
		$verified = absint( get_transient( $key ) );
		if ( ! $verified || absint( $booking_id ) !== $verified ) {
			return new WP_Error( 'impactone_booking_cancel_expired', __( 'Please verify the booking again before cancelling it.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		if ( 'events-manager' === $this->active_provider() ) {
			$em_booking = $this->em_booking( $verified );
			if ( ! $em_booking || ! $this->can_cancel_em_booking( $em_booking ) ) {
				return new WP_Error( 'impactone_booking_cancel_not_allowed', __( 'This booking cannot be cancelled.', 'impactone-event-connector' ), array( 'status' => 409 ) );
			}
			return $em_booking;
		}
		$booking = get_post( $verified );
		if ( ! $this->can_cancel_booking( $booking ) ) {
			return new WP_Error( 'impactone_booking_cancel_not_allowed', __( 'This booking cannot be cancelled.', 'impactone-event-connector' ), array( 'status' => 409 ) );
		}
		return $booking;
	}

	/** The EventPrime part of booking creation, following EventPrime's own REST booking routine. */
	private function create_free_eventprime_booking( $settings, $event_id, $ticket_id, $quantity, $name, $email ) {
		try {
			$helper = new EventPrime_Rest_Booking();
			$lines  = $helper->parse_lines( array( 'ticket_id' => $ticket_id, 'quantity' => $quantity ), $event_id );
			if ( is_wp_error( $lines ) ) {
				return $lines;
			}
			$order_info = $helper->build_order_info( $event_id, $lines, array( 'event_id' => $event_id, 'booking_source' => 'impactone' ) );
			// Like EventPrime's own REST booking, a booking for a paid ticket is saved as "pending" until the site owner marks it paid.
			$total   = (float) ( isset( $order_info['booking_total'] ) ? $order_info['booking_total'] : 0 );
			$is_paid = $total > 0;

			$user = get_user_by( 'email', $email );
			if ( ! $user ) {
				if ( 'create' !== ( isset( $settings['booking_create_account_mode'] ) ? $settings['booking_create_account_mode'] : 'existing' ) ) {
					return new WP_Error( 'impactone_booking_account_required', __( 'This email does not have an account on this site.', 'impactone-event-connector' ), array( 'status' => 403 ) );
				}
				$base     = sanitize_user( current( explode( '@', $email ) ), true );
				$username = '' !== $base ? $base : 'guest';
				$suffix   = 1;
				while ( username_exists( $username ) && $suffix < 50 ) {
					$username = $base . $suffix;
					$suffix++;
				}
				$user_id = wp_create_user( $username, wp_generate_password( 24, true, true ), $email );
				if ( is_wp_error( $user_id ) ) {
					return new WP_Error( 'impactone_booking_account_failed', __( 'An account could not be created for this email.', 'impactone-event-connector' ), array( 'status' => 400 ) );
				}
				wp_update_user( array( 'ID' => $user_id, 'display_name' => $name ) );
			} else {
				$user_id = (int) $user->ID;
			}

			$capacity     = new EventPrime_Capacity();
			$ep_functions = new Eventprime_Basic_Functions();
			$total_qty    = 0;
			$context      = array();
			foreach ( $lines as $line ) {
				$total_qty += $line['qty'];
				$context[]  = array( 'id' => $line['ticket_id'], 'qty' => $line['qty'] );
			}
			$restrictions = $ep_functions->ep_check_event_restrictions( $ep_functions->get_single_event( $event_id ), $user_id );
			if ( is_array( $restrictions ) && false === $restrictions[0] ) {
				return new WP_Error( 'ep_booking_limit_reached', wp_strip_all_tags( (string) $restrictions[1] ), array( 'status' => 403 ) );
			}
			if ( is_array( $restrictions ) && is_numeric( $restrictions[0] ) && $total_qty > (int) $restrictions[0] ) {
				return new WP_Error( 'ep_booking_limit_exceeded', wp_strip_all_tags( (string) $restrictions[1] ), array( 'status' => 409 ) );
			}
			$locked = false;
			if ( $capacity->is_enforced( $event_id, 'rest', $lines ) ) {
				$locked = true;
				$capacity->acquire_lock( $event_id );
				$checked = $capacity->check_cart( $event_id, $lines, array( 'context' => 'rest', 'fresh' => true ) );
				if ( is_wp_error( $checked ) ) {
					$capacity->release_lock( $event_id );
					return $checked;
				}
			}

			// Created as "failed" (never counted) until every meta is saved, then given its real status.
			$booking_id = wp_insert_post( array( 'post_title' => get_the_title( $event_id ), 'post_status' => 'failed', 'post_type' => 'em_booking', 'post_author' => $user_id ) );
			if ( is_wp_error( $booking_id ) || ! $booking_id ) {
				if ( $locked ) {
					$capacity->release_lock( $event_id );
				}
				return new WP_Error( 'impactone_booking_failed', __( 'The booking could not be created.', 'impactone-event-connector' ), array( 'status' => 500 ) );
			}
			update_post_meta( $booking_id, 'em_id', $booking_id );
			update_post_meta( $booking_id, 'em_event', $event_id );
			update_post_meta( $booking_id, 'em_date', current_time( 'timestamp', true ) );
			update_post_meta( $booking_id, 'em_user', $user_id );
			update_post_meta( $booking_id, 'em_name', get_the_title( $event_id ) );
			update_post_meta( $booking_id, 'em_payment_method', $is_paid ? 'offline' : 'none' );
			update_post_meta( $booking_id, 'em_order_info', $helper->build_order_info( $event_id, $lines, array( 'event_id' => $event_id, 'booking_source' => 'impactone', 'ep_event_booking_ticket_data' => wp_json_encode( $context ) ) ) );
			update_post_meta( $booking_id, 'em_notes', array() );
			update_post_meta( $booking_id, 'em_payment_log', $is_paid ? array( 'offline_status' => 'pending' ) : array() );
			update_post_meta( $booking_id, 'em_booked_seats', array() );
			update_post_meta( $booking_id, 'em_attendee_names', array() );
			update_post_meta( $booking_id, 'eventprime_updated_pattern', 1 );
			update_post_meta( $booking_id, 'ep_order_key', $ep_functions->ep_encrypt_decrypt_pass( 'encrypt', 'ep_order_' . $booking_id ) );
			update_post_meta( $booking_id, 'impactone_booking_source', 'chat' );
			update_post_meta( $booking_id, 'impactone_booking_name', $name );
			$final_status = $is_paid ? 'pending' : 'completed';
			update_post_meta( $booking_id, 'em_status', $final_status );
			wp_update_post( array( 'ID' => $booking_id, 'post_status' => $final_status ) );
			EventPrime_Capacity::flush_cache();
			if ( $locked ) {
				$capacity->release_lock( $event_id );
			}
			do_action( 'ep_api_booking_created', $booking_id, array( 'event_id' => $event_id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- EventPrime's own public hook.

			$stored = get_post_meta( $booking_id, 'em_order_info', true );
			return array(
				'status'    => $is_paid ? 'pending_payment' : 'confirmed',
				'bookingId' => (string) $booking_id,
				'eventId'   => (string) $event_id,
				'tickets'   => $helper->summarise_tickets( is_array( $stored ) ? $stored : array() ),
				'total'     => $total,
			);
		} catch ( Throwable $error ) {
			return new WP_Error( 'impactone_booking_failed', __( 'The booking could not be created.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}
	}

	/** Begin a private booking lookup. The supplied email is only a match check; OTP goes to the stored booking email. */
	public function start_booking_otp( WP_REST_Request $request ) {
		$settings = $this->get_settings();
		if ( empty( $settings['booking_lookup_enabled'] ) ) {
			return new WP_Error( 'impactone_booking_lookup_disabled', __( 'Booking lookup is disabled.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		$is_tec = 'the-events-calendar' === $this->active_provider();
		$is_em  = 'events-manager' === $this->active_provider();
		if ( $is_em ? ! $this->is_em_booking_available() : ( $is_tec ? ! $this->is_tec_ticketing_available() : ! $this->is_eventprime_available() ) ) {
			return new WP_Error( 'impactone_event_provider_unavailable', __( 'Booking lookup is not available on this website.', 'impactone-event-connector' ), array( 'status' => 424 ) );
		}
		$booking_id = $request->get_param( 'bookingId' );
		$email = $request->get_param( 'email' );
		$visitor_id = $request->get_param( 'visitorId' );
		$conversation_id = $request->get_param( 'conversationId' );
		if ( ! is_scalar( $booking_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $booking_id ) || ! is_string( $email ) || strlen( $email ) > 254 || ! is_email( $email ) || ! $this->valid_public_uuid( $visitor_id ) || ! $this->valid_public_uuid( $conversation_id ) ) {
			return new WP_Error( 'impactone_booking_lookup_invalid', __( 'Invalid booking lookup details.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		$booking_id = absint( $booking_id );
		$email = strtolower( sanitize_email( $email ) );
		$visitor_hash = hash_hmac( 'sha256', $visitor_id, wp_salt( 'auth' ) );
		$email_hash = hash_hmac( 'sha256', $email, wp_salt( 'auth' ) );
		if ( ! $this->consume_booking_lookup_limit( 'visitor:' . $visitor_hash, 5 ) || ! $this->consume_booking_lookup_limit( 'email:' . $email_hash, 3 ) || ! $this->consume_booking_lookup_limit( 'booking:' . $booking_id . ':' . $email_hash, 3 ) ) {
			return new WP_Error( 'impactone_booking_lookup_limited', __( 'Please wait before trying again.', 'impactone-event-connector' ), array( 'status' => 429 ) );
		}

		if ( $is_em ) {
			$em_booking   = $this->em_booking( $booking_id );
			$stored_email = $em_booking ? $this->em_booking_email( $em_booking ) : '';
			$matches      = $em_booking && is_email( $stored_email ) && hash_equals( hash_hmac( 'sha256', strtolower( $stored_email ), wp_salt( 'auth' ) ), $email_hash );
		} else {
			$booking = get_post( $booking_id );
			$stored_email = $this->booking_email( $booking );
			$matches = $booking && $this->booking_post_type() === $booking->post_type && is_email( $stored_email ) && hash_equals( hash_hmac( 'sha256', strtolower( $stored_email ), wp_salt( 'auth' ) ), $email_hash );
		}
		$code = (string) random_int( 100000, 999999 );
		$challenge_key = $this->booking_challenge_key( $visitor_id, $conversation_id );
		$challenge = array(
			'booking_id' => $booking_id,
			'email_hash' => $email_hash,
			'code_hash' => hash_hmac( 'sha256', $code, wp_salt( 'auth' ) ),
			'valid' => (bool) $matches,
			'attempts' => 0,
			'expires' => time() + 300,
		);
		set_transient( $challenge_key, $challenge, 300 );
		if ( $matches ) {
			$sent = wp_mail(
				$stored_email,
				__( 'Your booking verification code', 'impactone-event-connector' ),
				sprintf( __( 'Your ImpactOne verification code is %1$s. It expires in 5 minutes. If you did not request this, you can ignore this email.', 'impactone-event-connector' ), $code ),
				array( 'Content-Type: text/plain; charset=UTF-8' )
			);
			if ( ! $sent ) {
				$challenge['valid'] = false;
				set_transient( $challenge_key, $challenge, 300 );
			}
		}
		return rest_ensure_response( array( 'status' => 'challenge_sent' ) );
	}

	/** Verify one OTP and return a deliberately small, normalized booking view once. */
	public function verify_booking_otp( WP_REST_Request $request ) {
		$settings = $this->get_settings();
		if ( empty( $settings['booking_lookup_enabled'] ) ) {
			return new WP_Error( 'impactone_booking_lookup_disabled', __( 'Booking lookup is disabled.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		$visitor_id = $request->get_param( 'visitorId' );
		$conversation_id = $request->get_param( 'conversationId' );
		$code = $request->get_param( 'code' );
		if ( ! $this->valid_public_uuid( $visitor_id ) || ! $this->valid_public_uuid( $conversation_id ) || ! is_string( $code ) || ! preg_match( '/^[0-9]{6}$/D', $code ) ) {
			return new WP_Error( 'impactone_booking_code_invalid', __( 'That code could not be verified. Please request a new code.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		$key = $this->booking_challenge_key( $visitor_id, $conversation_id );
		$challenge = get_transient( $key );
		if ( ! is_array( $challenge ) || empty( $challenge['expires'] ) || (int) $challenge['expires'] < time() || ! empty( $challenge['attempts'] ) && (int) $challenge['attempts'] >= 5 ) {
			delete_transient( $key );
			return new WP_Error( 'impactone_booking_code_invalid', __( 'That code could not be verified. Please request a new code.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		if ( ! empty( $challenge['email_hash'] ) && ! $this->consume_booking_lookup_limit( 'verify:' . $challenge['email_hash'], 5 ) ) {
			delete_transient( $key );
			return new WP_Error( 'impactone_booking_code_invalid', __( 'That code could not be verified. Please request a new code.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		$challenge['attempts'] = (int) $challenge['attempts'] + 1;
		$expected = hash_hmac( 'sha256', $code, wp_salt( 'auth' ) );
		if ( empty( $challenge['valid'] ) || ! isset( $challenge['code_hash'] ) || ! hash_equals( (string) $challenge['code_hash'], $expected ) ) {
			if ( $challenge['attempts'] >= 5 ) {
				delete_transient( $key );
			} else {
				set_transient( $key, $challenge, max( 1, (int) $challenge['expires'] - time() ) );
			}
			return new WP_Error( 'impactone_booking_code_invalid', __( 'That code could not be verified. Please request a new code.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		delete_transient( $key );
		if ( 'events-manager' === $this->active_provider() ) {
			return $this->em_verified_booking_response( absint( $challenge['booking_id'] ), (string) $challenge['email_hash'], $request, $visitor_id, $conversation_id );
		}
		$booking = get_post( absint( $challenge['booking_id'] ) );
		$stored_email = $this->booking_email( $booking );
		if ( ! $booking || $this->booking_post_type() !== $booking->post_type || ! is_email( $stored_email ) || ! hash_equals( (string) $challenge['email_hash'], hash_hmac( 'sha256', strtolower( $stored_email ), wp_salt( 'auth' ) ) ) ) {
			return new WP_Error( 'impactone_booking_unavailable', __( 'Booking details are unavailable.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		if ( 'tec_tc_order' === $booking->post_type ) {
			return $this->tec_verified_booking_response( $booking, $request, $visitor_id, $conversation_id );
		}
		$view = $this->normalized_booking_details( $booking );
		// Extra fields only when asked for, so an older ImpactOne release keeps receiving the shape it expects.
		if ( 'full' === $request->get_param( 'include' ) ) {
			$view = array_merge( $view, $this->full_booking_details( $booking ) );
		}
		// The venue address for the Directions action, again only for a release that asks for it.
		if ( '1' === $request->get_param( 'venueAddress' ) ) {
			$event_id             = absint( get_post_meta( $booking->ID, 'em_event', true ) );
			$venue                = $event_id ? $this->resolve_relations( $event_id, null, 'em_venue', 'em_venue', true ) : null;
			$view['venueAddress'] = is_array( $venue ) && ! empty( $venue['address'] ) ? sanitize_text_field( $venue['address'] ) : '';
		}
		if ( '1' === $request->get_param( 'attendees' ) ) {
			$view['attendees'] = $this->booking_attendee_names( $booking->ID );
		}
		// Remember the verified booking for ten minutes and only for this chat. Cancelling still checks that EventPrime allows it.
		if ( '1' === $request->get_param( 'cancellable' ) ) {
			$view['cancellable'] = $this->can_cancel_booking( $booking );
			set_transient( $this->booking_cancel_key( $visitor_id, $conversation_id ), (int) $booking->ID, 10 * MINUTE_IN_SECONDS );
		}
		return rest_ensure_response( array( 'status' => 'verified', 'booking' => $view ) );
	}

	public function cancel_booking_otp( WP_REST_Request $request ) {
		$visitor_id = $request->get_param( 'visitorId' );
		$conversation_id = $request->get_param( 'conversationId' );
		if ( ! $this->valid_public_uuid( $visitor_id ) || ! $this->valid_public_uuid( $conversation_id ) ) {
			return new WP_Error( 'impactone_booking_cancel_invalid', __( 'Invalid booking verification session.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		delete_transient( $this->booking_challenge_key( $visitor_id, $conversation_id ) );
		return rest_ensure_response( array( 'status' => 'cancelled' ) );
	}

	private function valid_public_uuid( $value ) {
		return is_string( $value ) && (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $value );
	}

	private function booking_challenge_key( $visitor_id, $conversation_id ) {
		return 'impactone_booking_otp_' . hash_hmac( 'sha256', $visitor_id . ':' . $conversation_id, wp_salt( 'auth' ) );
	}

	private function consume_booking_lookup_limit( $scope, $maximum ) {
		$key = 'impactone_booking_rl_' . hash_hmac( 'sha256', $scope, wp_salt( 'auth' ) );
		$count = (int) get_transient( $key );
		if ( $count >= $maximum ) {
			return false;
		}
		set_transient( $key, $count + 1, 15 * MINUTE_IN_SECONDS );
		return true;
	}

	private function booking_email( $booking ) {
		if ( $booking && 'tec_tc_order' === $booking->post_type ) {
			$email = (string) get_post_meta( $booking->ID, '_tec_tc_order_purchaser_email', true );
			return is_email( $email ) ? sanitize_email( $email ) : '';
		}
		if ( ! $booking || 'em_booking' !== $booking->post_type ) {
			return '';
		}
		$order_info = get_post_meta( $booking->ID, 'em_order_info', true );
		if ( is_array( $order_info ) && ! empty( $order_info['user_email'] ) && is_email( $order_info['user_email'] ) ) {
			return sanitize_email( $order_info['user_email'] );
		}
		$user_id = absint( get_post_meta( $booking->ID, 'em_user', true ) );
		$user = $user_id ? get_userdata( $user_id ) : false;
		return $user && is_email( $user->user_email ) ? sanitize_email( $user->user_email ) : '';
	}

	/** What EventPrime's booking details page shows in addition to the short view. Returned only after OTP verification. */
	private function full_booking_details( $booking ) {
		$order_info = get_post_meta( $booking->ID, 'em_order_info', true );
		$order_info = is_array( $order_info ) ? $order_info : array();
		$event_id   = absint( get_post_meta( $booking->ID, 'em_event', true ) );
		$start      = $event_id ? $this->first_value( array( 'a' => get_post_meta( $event_id, 'em_start_date_time', true ), 'b' => get_post_meta( $event_id, 'em_start_date', true ) ), array( 'a', 'b' ) ) : null;
		$end        = $event_id ? $this->first_value( array( 'a' => get_post_meta( $event_id, 'em_end_date_time', true ), 'b' => get_post_meta( $event_id, 'em_end_date', true ) ), array( 'a', 'b' ) ) : null;
		$venues     = $event_id ? get_the_terms( $event_id, 'em_venue' ) : false;
		$price      = 0.0;
		$fees       = 0.0;
		$offers     = 0.0;
		foreach ( isset( $order_info['tickets'] ) && is_array( $order_info['tickets'] ) ? $order_info['tickets'] : array() as $ticket ) {
			$ticket = $this->to_array( $ticket );
			$price += (float) ( $this->normalize_number( $ticket['price'] ?? null ) ?? 0 ) * absint( $ticket['qty'] ?? 0 );
			$offers += (float) ( $this->normalize_number( $ticket['offer'] ?? null ) ?? 0 );
			foreach ( isset( $ticket['additional_fee'] ) && is_array( $ticket['additional_fee'] ) ? $ticket['additional_fee'] : array() as $fee ) {
				$fee   = $this->to_array( $fee );
				$fees += (float) ( $this->normalize_number( $fee['price'] ?? null ) ?? 0 );
			}
		}
		$user_id = absint( get_post_meta( $booking->ID, 'em_user', true ) );
		$user    = $user_id ? get_userdata( $user_id ) : false;
		$name    = (string) get_post_meta( $booking->ID, 'impactone_booking_name', true );
		$payment  = get_post_meta( $booking->ID, 'em_payment_log', true );
		$currency = is_array( $payment ) && ! empty( $payment['currency'] ) ? sanitize_text_field( (string) $payment['currency'] ) : (string) $this->site_currency();
		return array(
			// In the website time zone, and with a currency even when no payment was recorded.
			'bookingDate'    => (string) $this->normalize_datetime( get_post_time( 'U', true, $booking ) ),
			'currency'       => $currency,
			'eventStart'     => (string) $this->normalize_datetime( $start ),
			'eventEnd'       => (string) $this->normalize_datetime( $end ),
			'venue'          => is_array( $venues ) && ! empty( $venues ) ? sanitize_text_field( $venues[0]->name ) : '',
			'bookingName'    => sanitize_text_field( '' !== $name ? $name : ( $user ? $user->display_name : '' ) ),
			'username'       => $user ? sanitize_text_field( $user->user_login ) : '',
			'email'          => $this->booking_email( $booking ),
			'ticketsPrice'   => round( $price, 2 ),
			'additionalFees' => round( $fees, 2 ),
			'offers'         => round( $offers, 2 ),
		);
	}

	/** Every attendee name saved on a booking, in ticket order. */
	private function booking_attendee_names( $booking_id ) {
		$saved = get_post_meta( $booking_id, 'em_attendee_names', true );
		$names = array();
		foreach ( is_array( $saved ) ? $saved : array() as $rows ) {
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$parts = is_array( $row ) && isset( $row['name'] ) && is_array( $row['name'] ) ? $row['name'] : array();
				$name  = trim( sanitize_text_field( implode( ' ', array_filter( array( $parts['first_name'] ?? '', $parts['middle_name'] ?? '', $parts['last_name'] ?? '' ), 'is_string' ) ) ) );
				$name  = trim( preg_replace( '/\s+/', ' ', $name ) );
				if ( '' !== $name ) {
					$names[] = substr( $name, 0, 250 );
				}
			}
		}
		return array_slice( $names, 0, 50 );
	}

	private function normalized_booking_details( $booking ) {
		$order_info = get_post_meta( $booking->ID, 'em_order_info', true );
		$order_info = is_array( $order_info ) ? $order_info : array();
		$payment = get_post_meta( $booking->ID, 'em_payment_log', true );
		$payment = is_array( $payment ) ? $payment : array();
		$event_id = absint( get_post_meta( $booking->ID, 'em_event', true ) );
		$event = $event_id ? get_post( $event_id ) : false;
		$tickets = array();
		foreach ( isset( $order_info['tickets'] ) && is_array( $order_info['tickets'] ) ? array_slice( $order_info['tickets'], 0, 30 ) : array() as $ticket ) {
			if ( is_object( $ticket ) ) {
				$ticket = get_object_vars( $ticket );
			}
			if ( ! is_array( $ticket ) ) {
				continue;
			}
			$tickets[] = array(
				'name' => sanitize_text_field( (string) ( $ticket['name'] ?? $ticket['ticket_name'] ?? $ticket['label'] ?? __( 'Ticket', 'impactone-event-connector' ) ) ),
				'quantity' => max( 0, absint( $ticket['qty'] ?? $ticket['quantity'] ?? 0 ) ),
				'price' => is_numeric( $ticket['price'] ?? null ) ? (float) $ticket['price'] : null,
				'subtotal' => is_numeric( $ticket['subtotal'] ?? null ) ? (float) $ticket['subtotal'] : null,
			);
		}
		$detail_page_id = 0;
		if ( class_exists( 'Eventprime_Basic_Functions' ) ) {
			$eventprime = new Eventprime_Basic_Functions();
			if ( method_exists( $eventprime, 'ep_get_global_settings' ) ) {
				$detail_page_id = absint( $eventprime->ep_get_global_settings( 'booking_details_page' ) );
			}
		}
		$detail_url = $detail_page_id ? $this->create_booking_access_url( $booking ) : '';
		return array(
			'id' => (string) $booking->ID,
			'eventTitle' => $event ? sanitize_text_field( get_the_title( $event ) ) : sanitize_text_field( (string) ( $booking->post_title ?? __( 'Event booking', 'impactone-event-connector' ) ) ),
			'eventUrl' => $event ? esc_url_raw( get_permalink( $event ) ) : '',
			'bookingDate' => get_post_time( 'c', true, $booking ),
			'status' => sanitize_text_field( (string) get_post_meta( $booking->ID, 'em_status', true ) ),
			'tickets' => $tickets,
			'total' => is_numeric( $order_info['booking_total'] ?? null ) ? (float) $order_info['booking_total'] : ( is_numeric( $payment['total_amount'] ?? null ) ? (float) $payment['total_amount'] : null ),
			'currency' => sanitize_text_field( (string) ( $payment['currency'] ?? '' ) ),
			'paymentStatus' => sanitize_text_field( (string) ( $payment['payment_status'] ?? '' ) ),
			'paymentMethod' => sanitize_text_field( (string) ( $payment['payment_gateway'] ?? $order_info['payment_gateway'] ?? '' ) ),
			'bookingDetailsUrl' => $detail_url ? esc_url_raw( $detail_url ) : '',
		);
	}

	private function create_booking_access_url( $booking ) {
		$nonce = wp_generate_password( 32, false, false );
		$expires = time() + 300;
		$payload = wp_json_encode( array( 'booking_id' => (int) $booking->ID, 'nonce' => $nonce, 'expires' => $expires ) );
		$encoded = rtrim( strtr( base64_encode( $payload ), '+/', '-_' ), '=' );
		$token = $encoded . '.' . hash_hmac( 'sha256', $encoded, wp_salt( 'auth' ) );
		set_transient( 'impactone_booking_link_' . hash( 'sha256', $nonce ), (int) $booking->ID, 300 );
		return add_query_arg( 'token', rawurlencode( $token ), rest_url( self::REST_NAMESPACE . '/bookings/access' ) );
	}

	/** Redeem the one-time, post-OTP link and create a short-lived page-scoped cookie. */
	public function open_verified_booking_page( WP_REST_Request $request ) {
		$token = (string) $request->get_param( 'token' );
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
			return new WP_Error( 'impactone_booking_link_invalid', __( 'This booking link is invalid or expired.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		$padding = strlen( $parts[0] ) % 4;
		$decoded = base64_decode( strtr( $parts[0] . ( $padding ? str_repeat( '=', 4 - $padding ) : '' ), '-_', '+/' ), true );
		$payload = $decoded ? json_decode( $decoded, true ) : null;
		if ( ! is_array( $payload ) || empty( $payload['booking_id'] ) || empty( $payload['nonce'] ) || empty( $payload['expires'] ) || (int) $payload['expires'] < time() ) {
			return new WP_Error( 'impactone_booking_link_invalid', __( 'This booking link is invalid or expired.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		$nonce_key = 'impactone_booking_link_' . hash( 'sha256', (string) $payload['nonce'] );
		if ( (int) get_transient( $nonce_key ) !== (int) $payload['booking_id'] ) {
			return new WP_Error( 'impactone_booking_link_used', __( 'This booking link was already used or has expired.', 'impactone-event-connector' ), array( 'status' => 403 ) );
		}
		delete_transient( $nonce_key );
		$booking = get_post( absint( $payload['booking_id'] ) );
		if ( ! $booking || 'em_booking' !== $booking->post_type ) {
			return new WP_Error( 'impactone_booking_unavailable', __( 'Booking details are unavailable.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		$cookie_expires = time() + 15 * MINUTE_IN_SECONDS;
		$cookie_payload = rtrim( strtr( base64_encode( wp_json_encode( array( 'booking_id' => (int) $booking->ID, 'expires' => $cookie_expires ) ) ), '+/', '-_' ), '=' );
		$cookie = $cookie_payload . '.' . hash_hmac( 'sha256', $cookie_payload, wp_salt( 'auth' ) );
		setcookie( 'impactone_booking_access', $cookie, array( 'expires' => $cookie_expires, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		$detail_page_id = 0;
		if ( class_exists( 'Eventprime_Basic_Functions' ) ) {
			$eventprime = new Eventprime_Basic_Functions();
			if ( method_exists( $eventprime, 'ep_get_global_settings' ) ) {
				$detail_page_id = absint( $eventprime->ep_get_global_settings( 'booking_details_page' ) );
			}
		}
		$target = $detail_page_id ? get_permalink( $detail_page_id ) : '';
		if ( ! $target ) {
			return new WP_Error( 'impactone_booking_page_unavailable', __( 'The EventPrime booking details page is not configured.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		$query = array( 'order_id' => $booking->ID );
		$order_info = get_post_meta( $booking->ID, 'em_order_info', true );
		if ( is_array( $order_info ) && ! empty( $order_info['guest_booking'] ) ) {
			$order_key = get_post_meta( $booking->ID, 'ep_order_key', true );
			if ( $order_key ) {
				$query['order_key'] = sanitize_text_field( $order_key );
			}
		}
		$target = add_query_arg( $query, $target );
		return new WP_REST_Response( null, 302, array( 'Location' => esc_url_raw( $target ), 'Cache-Control' => 'no-store' ) );
	}

	/** Allow EventPrime's booking details template only for the booking scoped in our signed short-lived cookie. */
	public function allow_verified_booking_page( $allowed, $user = null, $booking = null, $options = null ) {
		$booking_id = is_object( $booking ) ? absint( $booking->em_id ?? $booking->ID ?? 0 ) : 0;
		return $this->verified_booking_cookie_matches( $booking_id ) ? true : $allowed;
	}

	public function allow_verified_booking_inner_conditions( $allowed, $booking = null, $user = null, $roles = null, $users = null ) {
		$booking_id = is_object( $booking ) ? absint( $booking->em_id ?? $booking->ID ?? 0 ) : 0;
		return $this->verified_booking_cookie_matches( $booking_id ) ? false : $allowed;
	}

	private function verified_booking_cookie_matches( $booking_id ) {
		$booking_id = absint( $booking_id );
		$cookie = isset( $_COOKIE['impactone_booking_access'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['impactone_booking_access'] ) ) : '';
		$parts = explode( '.', $cookie, 2 );
		if ( ! $booking_id || 2 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
			return false;
		}
		$padding = strlen( $parts[0] ) % 4;
		$decoded = base64_decode( strtr( $parts[0] . ( $padding ? str_repeat( '=', 4 - $padding ) : '' ), '-_', '+/' ), true );
		$payload = $decoded ? json_decode( $decoded, true ) : null;
		if ( is_array( $payload ) && (int) ( $payload['booking_id'] ?? 0 ) === $booking_id && (int) ( $payload['expires'] ?? 0 ) >= time() ) {
			return true;
		}
		return false;
	}

	private function contact_recipient( $settings ) {
		if ( ! empty( $settings['contact_email'] ) && is_email( $settings['contact_email'] ) ) {
			return $settings['contact_email'];
		}
		$global = get_option( 'em_global_settings' );
		if ( is_object( $global ) && ! empty( $global->ep_admin_email_to ) && is_email( $global->ep_admin_email_to ) ) {
			return $global->ep_admin_email_to;
		}
		$admin_email = get_option( 'admin_email' );
		return is_email( $admin_email ) ? $admin_email : '';
	}

	public function list_events( WP_REST_Request $request ) {
		$access = $this->check_public_feed_access();
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		if ( 'the-events-calendar' === $this->active_provider() ) {
			return $this->tec_list_events( $request );
		}
		if ( 'events-manager' === $this->active_provider() ) {
			return $this->em_list_events( $request );
		}

		if ( ! $this->is_eventprime_available() ) {
			return new WP_Error(
				'impactone_event_provider_unavailable',
				esc_html__( 'EventPrime is not active on this site.', 'impactone-event-connector' ),
				array( 'status' => 424 )
			);
		}

		$page     = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page = absint( $request->get_param( 'per_page' ) );
		$per_page = $per_page > 0 ? min( self::MAX_PER_PAGE, $per_page ) : self::DEFAULT_PER_PAGE;
		$search   = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$after    = $this->parse_date_boundary( $request->get_param( 'after' ), false );
		$before   = $this->parse_date_boundary( $request->get_param( 'before' ), true );

		if ( is_wp_error( $after ) ) {
			return $after;
		}
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		if ( $after && $before && $after > $before ) {
			return new WP_Error(
				'impactone_event_invalid_date_range',
				esc_html__( 'The after date must be on or before the before date.', 'impactone-event-connector' ),
				array( 'status' => 400 )
			);
		}

		$query = array(
			'page'     => $page,
			'per_page' => $per_page,
			'search'   => $search,
			'after'    => $after,
			'before'   => $before,
		);
		$cache_key = $this->get_cache_key( 'list', $query );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $this->cached_response( $cached );
		}

		$wp_query = new WP_Query(
			array(
				'post_type'              => 'em_event',
				'post_status'            => 'publish',
				'posts_per_page'         => $per_page,
				'paged'                  => $page,
				's'                      => $search,
				'orderby'                => 'meta_value_num',
				'meta_key'               => 'em_start_date_time',
				'order'                  => 'ASC',
				'no_found_rows'          => false,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => true,
				'meta_query'             => $this->build_date_meta_query( $after, $before ),
			)
		);

		$items = array();
		foreach ( $wp_query->posts as $post ) {
			$event = $this->normalize_event( $post );
			if ( $event ) {
				$items[] = $event;
			}
		}

		$payload = array(
			'schemaVersion' => '1.0',
			'provider'      => 'eventprime',
			'items'         => $items,
			'pagination'    => array(
				'page'       => $page,
				'perPage'    => $per_page,
				'totalItems' => (int) $wp_query->found_posts,
				'totalPages' => (int) $wp_query->max_num_pages,
			),
			'syncedAt'      => gmdate( 'c' ),
		);

		set_transient( $cache_key, $payload, self::CACHE_TTL );
		return $this->cached_response( $payload );
	}

	public function get_event( WP_REST_Request $request ) {
		$access = $this->check_public_feed_access();
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		if ( 'the-events-calendar' === $this->active_provider() ) {
			return $this->tec_get_event( $request );
		}
		if ( 'events-manager' === $this->active_provider() ) {
			return $this->em_single_event( $request );
		}

		if ( ! $this->is_eventprime_available() ) {
			return new WP_Error(
				'impactone_event_provider_unavailable',
				esc_html__( 'EventPrime is not active on this site.', 'impactone-event-connector' ),
				array( 'status' => 424 )
			);
		}

		$event_id = absint( $request->get_param( 'id' ) );
		$post     = get_post( $event_id );
		if ( ! $post || 'em_event' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new WP_Error(
				'rest_event_not_found',
				esc_html__( 'Event not found.', 'impactone-event-connector' ),
				array( 'status' => 404 )
			);
		}

		$cache_key = $this->get_cache_key( 'event', array( 'id' => $event_id ) );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $this->cached_response( $cached );
		}

		$event = $this->normalize_event( $post );
		if ( ! $event ) {
			return new WP_Error(
				'impactone_event_normalization_failed',
				esc_html__( 'The event could not be read from EventPrime.', 'impactone-event-connector' ),
				array( 'status' => 500 )
			);
		}

		$payload = array(
			'schemaVersion' => '1.0',
			'provider'      => 'eventprime',
			'event'         => $event,
			'syncedAt'      => gmdate( 'c' ),
		);
		set_transient( $cache_key, $payload, self::CACHE_TTL );
		return $this->cached_response( $payload );
	}

	public function register_admin_page() {
		add_options_page(
			esc_html__( 'ImpactOne Event Connector', 'impactone-event-connector' ),
			esc_html__( 'ImpactOne Events', 'impactone-event-connector' ),
			'manage_options',
			'impactone-event-connector',
			array( $this, 'render_admin_page' )
		);
	}

	public function register_settings() {
		register_setting(
			'impactone_event_connector',
			IMPACTONE_EVENT_CONNECTOR_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array( 'public_feed_enabled' => 0 ),
			)
		);
	}

	public function enqueue_admin_assets( $hook_suffix ) {
		if ( 'settings_page_impactone-event-connector' !== $hook_suffix ) {
			return;
		}
		wp_register_script( 'impactone-event-connector-admin', false, array(), IMPACTONE_EVENT_CONNECTOR_VERSION, true );
		wp_enqueue_script( 'impactone-event-connector-admin' );
		wp_register_style( 'impactone-event-connector-admin', false, array(), IMPACTONE_EVENT_CONNECTOR_VERSION );
		wp_enqueue_style( 'impactone-event-connector-admin' );
		wp_add_inline_style( 'impactone-event-connector-admin', '
			.ioec-setup { max-width: 1240px; margin-top: 22px; padding-top: 8px; color: #20233b; }
			.ioec-page-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 18px; }
			.ioec-setup h1 { color: #191b2b; font-size: 28px; letter-spacing: -0.025em; line-height: 1.2; margin: 5px 0 7px; }
			.ioec-intro { max-width: 680px; color: #626b7f; font-size: 14px; line-height: 1.6; margin: 0 0 22px; }
			.ioec-eyebrow { color: #514bc1; font-size: 10px; font-weight: 700; letter-spacing: .12em; text-transform: uppercase; }
			.ioec-state { white-space: nowrap; margin-top: 18px; border-radius: 999px; padding: 6px 11px; background: #f2f0e8; color: #625c46; font-size: 12px; font-weight: 600; }
			.ioec-state.is-ready { background: #eeedff; color: #443db0; }
			.ioec-state.is-local { background: #fff2d5; color: #765719; }
			.ioec-dashboard { display: flex; flex-direction: column; gap: 12px; margin: 18px 0; }
			.ioec-card { background: #fff; border: 1px solid #dfe2ec; border-radius: 10px; padding: 20px 22px; box-shadow: 0 1px 2px rgba(23, 28, 52, .03); }
			.ioec-connection-card { border-top: 3px solid #514bc1; padding-top: 17px; }
			.ioec-card h2 { color: #22243a; font-size: 16px; margin: 0 0 4px; letter-spacing: -.01em; }
			.ioec-card p { color: #596174; line-height: 1.5; margin: 0 0 12px; }
			.ioec-plan-card { display: flex; align-items: center; justify-content: space-between; gap: 22px; border-color: #e2defb; background: #f8f7ff; padding-top: 16px; padding-bottom: 16px; }
			.ioec-plan-card h2 { margin-bottom: 3px; }
			.ioec-plan-card p { margin: 0; }
			.ioec-plan-actions { display: flex; flex: 0 0 auto; align-items: center; gap: 8px; }
			.ioec-plan-actions .button { min-height: 34px; display: inline-flex; align-items: center; }
			.ioec-plan-actions .button-primary { background: #4f46c8; border-color: #4f46c8; }
			.ioec-checklist { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; list-style: none; margin: 14px 0 0; padding: 0; }
			.ioec-checklist.ioec-step-4 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
			.ioec-checklist li { display: grid; grid-template-columns: 28px minmax(0, 1fr); gap: 9px; align-items: start; min-width: 0; margin: 0; padding: 10px; border: 1px solid #e6e8f0; border-radius: 8px; background: #fff; }
			.ioec-checklist li.is-current { grid-column: 1 / -1; grid-template-columns: 28px minmax(0, 1fr); margin: 0; padding: 14px; border-color: #d9d5fa; background: #f8f7ff; box-shadow: none; }
			.ioec-checkmark { display: grid; place-items: center; width: 25px; height: 25px; border-radius: 50%; background: #f0f1f6; color: #697184; font-size: 12px; font-weight: 700; }
			.ioec-checklist li.is-done .ioec-checkmark { background: #eeedff; color: #4c45bd; }
			.ioec-checklist strong { display: block; color: #25253e; font-size: 13px; margin: 2px 0; }
			.ioec-checklist p { margin: 0; color: #697184; font-size: 12px; line-height: 1.45; }
			.ioec-step-detail { margin-top: 5px !important; }
			.ioec-step-action { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 11px; }
			.ioec-local-note { margin-top: 9px !important; padding: 10px 12px; border: 1px solid #f0d89e; border-left: 3px solid #c18718; border-radius: 6px; background: #fff9eb; color: #59471f !important; }
			.ioec-local-note code { overflow-wrap: anywhere; }
			.ioec-panel { background: #fff; border: 1px solid #dfe2ec; border-radius: 10px; padding: 22px 24px; margin: 18px 0; box-shadow: 0 1px 2px rgba(23, 28, 52, .03); }
			.ioec-panel > h2 { margin-top: 0; font-size: 19px; }
			.ioec-credentials { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; max-width: 100%; }
			.ioec-field label { display: block; font-weight: 600; margin-bottom: 6px; }
			.ioec-field input { width: 100%; max-width: none; min-height: 40px; }
			.ioec-field .button { margin-top: 7px; }
			.ioec-credential-note { color: #596174; line-height: 1.55; }
			.ioec-legacy { border-top: 1px solid #e2e5ed; margin-top: 20px; padding-top: 15px; }
			.ioec-legacy summary, .ioec-advanced summary { cursor: pointer; font-weight: 600; }
			.ioec-advanced { background: #fff; border: 1px solid #d9deeb; border-radius: 10px; padding: 16px 20px; margin: 18px 0; }
			.ioec-advanced[open] { padding-bottom: 22px; }
			.ioec-advanced-content { max-width: 850px; padding-top: 12px; }
			.ioec-advanced-content h2 { margin-top: 24px; }
			.ioec-feed-toggle { display: flex; align-items: flex-start; gap: 10px; margin-top: 18px; }
			.ioec-feed-toggle input { margin-top: 5px; }
			.ioec-provider-details { align-self: center; color: #514bc1; font-size: 12px; }
			.ioec-provider-unavailable { align-self: center; color: #687084; font-size: 12px; }
			@media (max-width: 1000px) { .ioec-checklist { grid-template-columns: repeat(2, minmax(0, 1fr)); } .ioec-checklist li.is-current { grid-column: 1 / -1; } }
			@media (max-width: 760px) { .ioec-credentials { grid-template-columns: 1fr; } .ioec-card, .ioec-panel { padding: 18px; } .ioec-plan-card { align-items: flex-start; flex-direction: column; gap: 12px; } .ioec-plan-actions { flex-wrap: wrap; } }
			@media (max-width: 600px) { .ioec-page-heading { display: block; } .ioec-state { display: inline-block; margin: 0 0 12px; } .ioec-checklist { grid-template-columns: 1fr; } .ioec-checklist li.is-current { grid-column: auto; } }
		' );
		wp_add_inline_script(
			'impactone-event-connector-admin',
			"document.addEventListener('click', async function (event) {
				const copyButton = event.target.closest('[data-impactone-copy]');
				if (copyButton) {
					const input = document.getElementById(copyButton.dataset.impactoneCopy);
					if (!input) return;
					try {
						if (navigator.clipboard && window.isSecureContext) {
							await navigator.clipboard.writeText(input.value);
						} else {
						input.focus(); input.select();
						if (!document.execCommand('copy')) throw new Error('Copy failed');
					}
					const original = copyButton.textContent;
					copyButton.textContent = 'Copied';
					window.setTimeout(function () { copyButton.textContent = original; }, 1600);
				} catch (error) {
					copyButton.textContent = 'Select and copy';
				}
				}
				const revealButton = event.target.closest('[data-impactone-reveal]');
				if (revealButton) {
					const input = document.getElementById(revealButton.dataset.impactoneReveal);
					if (!input) return;
					const reveal = input.type === 'password';
					input.type = reveal ? 'text' : 'password';
					revealButton.textContent = reveal ? 'Hide' : 'Show';
					revealButton.setAttribute('aria-pressed', reveal ? 'true' : 'false');
				}
			});"
		);
	}

	public function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$existing = $this->get_settings();
		$api_key = isset( $input['api_key'] ) && '' !== trim( (string) $input['api_key'] ) ? sanitize_text_field( $input['api_key'] ) : (string) ( $existing['api_key'] ?? '' );
		$secret_key = isset( $input['secret_key'] ) && '' !== trim( (string) $input['secret_key'] ) ? sanitize_text_field( $input['secret_key'] ) : (string) ( $existing['secret_key'] ?? '' );
		$workspace_api_key = isset( $input['workspace_api_key'] ) && '' !== trim( (string) $input['workspace_api_key'] ) ? sanitize_text_field( $input['workspace_api_key'] ) : (string) ( $existing['workspace_api_key'] ?? '' );
		$workspace_secret_key = isset( $input['workspace_secret_key'] ) && '' !== trim( (string) $input['workspace_secret_key'] ) ? sanitize_text_field( $input['workspace_secret_key'] ) : (string) ( $existing['workspace_secret_key'] ?? '' );
		$contact_email = isset( $input['contact_email'] ) && is_string( $input['contact_email'] ) ? trim( $input['contact_email'] ) : '';
		if ( '' !== $contact_email && ! is_email( $contact_email ) ) {
			add_settings_error( IMPACTONE_EVENT_CONNECTOR_OPTION, 'invalid_contact_email', __( 'Enter a valid contact recipient email.', 'impactone-event-connector' ) );
			$contact_email = (string) $existing['contact_email'];
		}
		return array(
			'public_feed_enabled' => ! empty( $input['public_feed_enabled'] ) && ( ( '' !== $api_key && '' !== $secret_key ) || ( '' !== $workspace_api_key && '' !== $workspace_secret_key ) ) ? 1 : 0,
			'booking_lookup_enabled' => ! empty( $input['booking_lookup_enabled'] ) && ( ( '' !== $api_key && '' !== $secret_key ) || ( '' !== $workspace_api_key && '' !== $workspace_secret_key ) ) ? 1 : 0,
			'api_key' => $api_key,
			'secret_key' => $secret_key,
			'workspace_api_key' => $workspace_api_key,
			'workspace_secret_key' => $workspace_secret_key,
			'contact_enabled' => ! empty( $input['contact_enabled'] ) ? 1 : 0,
			'contact_email' => sanitize_email( $contact_email ),
			'custom_meta_keys' => $this->sanitize_custom_meta_keys( $input['custom_meta_keys'] ?? '' ),
			'include_all_meta' => ! empty( $input['include_all_meta'] ) ? 1 : 0,
			'booking_create_enabled' => ! empty( $input['booking_create_enabled'] ) ? 1 : 0,
			'booking_create_account_mode' => isset( $input['booking_create_account_mode'] ) && 'create' === $input['booking_create_account_mode'] ? 'create' : 'existing',
			// Used only when more than one events plugin is active.
			'provider' => in_array( $input['provider'] ?? $existing['provider'], array( 'eventprime', 'the-events-calendar', 'events-manager' ), true ) ? ( $input['provider'] ?? $existing['provider'] ) : 'eventprime',
		);
	}

	private function sanitize_custom_meta_keys( $value ) {
		$lines = is_array( $value ) ? $value : preg_split( '/\r\n|\r|\n/', (string) $value );
		$keys = array();
		foreach ( $lines as $line ) {
			$key = trim( sanitize_text_field( (string) $line ) );
			if ( '' === $key || ! preg_match( '/^[A-Za-z0-9_:.\-]{1,100}$/', $key ) || preg_match( '/(?:secret|password|token|api.?key|email|phone|mobile|address|contact)/i', $key ) ) {
				continue;
			}
			$keys[] = $key;
			if ( count( $keys ) >= 20 ) {
				break;
			}
		}
		return array_values( array_unique( $keys ) );
	}

	public function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings      = $this->get_settings();
		$detected      = $this->is_eventprime_available();
		$tec_detected  = $this->is_tec_available();
		$em_detected   = $this->is_em_available();
		$provider      = $this->active_provider();
		$has_workspace = ! empty( $settings['workspace_api_key'] ) && ! empty( $settings['workspace_secret_key'] );
		$has_legacy    = ! empty( $settings['api_key'] ) && ! empty( $settings['secret_key'] );
		$has_credentials = $has_workspace || $has_legacy;
		$feed_enabled  = ! empty( $settings['public_feed_enabled'] );
		$rest_url      = rest_url( self::REST_NAMESPACE );
		$is_local_url  = $this->is_local_site_url( $rest_url );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed_plugins = get_plugins();
		$provider_catalog  = array(
			'eventprime'          => array( 'name' => 'EventPrime', 'slug' => 'eventprime-event-calendar-management', 'file' => 'eventprime-event-calendar-management/event-prime.php', 'url' => 'https://wordpress.org/plugins/eventprime-event-calendar-management/' ),
			'the-events-calendar' => array( 'name' => 'The Events Calendar', 'slug' => 'the-events-calendar', 'file' => 'the-events-calendar/the-events-calendar.php', 'url' => 'https://wordpress.org/plugins/the-events-calendar/' ),
			'events-manager'      => array( 'name' => 'Events Manager', 'slug' => 'events-manager', 'file' => 'events-manager/events-manager.php', 'url' => 'https://wordpress.org/plugins/events-manager/' ),
		);
		foreach ( $provider_catalog as $provider_key => &$provider_plugin ) {
			if ( isset( $installed_plugins[ $provider_plugin['file'] ] ) ) {
				$provider_plugin['installed_file'] = $provider_plugin['file'];
			} else {
				$in_directory = get_plugins( '/' . $provider_plugin['slug'] );
				$provider_plugin['installed_file'] = $in_directory ? (string) key( $in_directory ) : '';
			}
			$provider_plugin['active'] = $provider_key === $provider || ( $provider_plugin['installed_file'] && function_exists( 'is_plugin_active' ) && is_plugin_active( $provider_plugin['installed_file'] ) );
		}
		unset( $provider_plugin );
		if ( ! $provider ) {
			$next_body  = __( 'Activate EventPrime, The Events Calendar, or Events Manager so the connector has events to share.', 'impactone-event-connector' );
			$next_url   = '';
			$next_link  = '';
		} elseif ( ! $has_credentials ) {
			$next_body  = __( 'Paste the API key and secret below, then save your connection.', 'impactone-event-connector' );
			$next_url   = 'https://impactoneai.com/workspace/knowledge?onechat=api-keys';
			$next_link  = __( 'Open Workspace API Keys', 'impactone-event-connector' );
		} elseif ( ! $feed_enabled ) {
			$next_body  = __( 'Turn on the feed below and save your connection. Event data remains read-only.', 'impactone-event-connector' );
			$next_url   = '#ioec-enable-feed';
			$next_link  = __( 'Go to feed setting', 'impactone-event-connector' );
		} else {
			$next_body  = __( 'Open Knowledge Base → Sync Website → WordPress Events in ImpactOne, then choose Verify and connect.', 'impactone-event-connector' );
			$next_url   = 'https://impactoneai.com/workspace/knowledge';
			$next_link  = __( 'Open ImpactOne Knowledge Base', 'impactone-event-connector' );
		}
		$current_step = ! $provider ? 1 : ( ! $has_credentials ? 2 : ( ! $feed_enabled ? 3 : 4 ) );
		$provider_status   = $provider ? sprintf( __( '%s is active', 'impactone-event-connector' ), $provider_catalog[ $provider ]['name'] ?? $provider ) : __( 'Install or activate a supported events plugin', 'impactone-event-connector' );
		$credential_status = $has_credentials ? __( 'Keys saved', 'impactone-event-connector' ) : __( 'Add the API key and secret', 'impactone-event-connector' );
		$feed_status       = $feed_enabled ? __( 'Feed enabled', 'impactone-event-connector' ) : __( 'Turn on the feed and save', 'impactone-event-connector' );
		$verify_status     = $feed_enabled && $has_credentials && $provider ? __( 'Ready for verification', 'impactone-event-connector' ) : __( 'Available after the steps above', 'impactone-event-connector' );
		if ( $is_local_url && 4 === $current_step ) {
			$next_body     = __( 'Use public HTTPS staging, or configure a secure HTTPS tunnel and set its public hostname as the WordPress Site URL.', 'impactone-event-connector' );
			$next_url      = '';
			$next_link     = '';
			$verify_status = __( 'Waiting for a public HTTPS URL', 'impactone-event-connector' );
		}
		?>
		<div class="wrap ioec-setup">
			<div class="ioec-page-heading">
				<div><span class="ioec-eyebrow"><?php echo esc_html__( 'Event data connection', 'impactone-event-connector' ); ?></span><h1><?php echo esc_html__( 'ImpactOne Events', 'impactone-event-connector' ); ?></h1>
				<p class="ioec-intro"><?php echo esc_html__( 'Connect your event calendar, add your Workspace credentials, and verify the feed in ImpactOne.', 'impactone-event-connector' ); ?></p></div>
				<span class="ioec-state <?php echo $is_local_url ? 'is-local' : ( $feed_enabled && $provider && $has_credentials ? 'is-ready' : '' ); ?>"><?php echo $is_local_url ? esc_html__( 'Local URL', 'impactone-event-connector' ) : ( $feed_enabled && $provider && $has_credentials ? esc_html__( 'Ready to verify', 'impactone-event-connector' ) : esc_html__( 'Setup needed', 'impactone-event-connector' ) ); ?></span>
			</div>
			<div class="ioec-dashboard">
				<section class="ioec-card ioec-connection-card">
					<h2><?php echo esc_html__( 'Connection setup', 'impactone-event-connector' ); ?></h2>
					<ol class="ioec-checklist ioec-step-<?php echo esc_attr( (string) $current_step ); ?>" aria-label="<?php echo esc_attr__( 'Connection setup checklist', 'impactone-event-connector' ); ?>">
						<li class="<?php echo $provider ? 'is-done' : ( 1 === $current_step ? 'is-current' : '' ); ?>"><span class="ioec-checkmark" aria-hidden="true"><?php echo $provider ? '✓' : '1'; ?></span><div><strong><?php echo esc_html__( 'Connect an events plugin', 'impactone-event-connector' ); ?></strong><p><?php echo esc_html( $provider_status ); ?></p><?php if ( 1 === $current_step ) : ?><p class="ioec-step-detail"><?php echo esc_html( $next_body ); ?></p><div class="ioec-step-action"><?php foreach ( $provider_catalog as $provider_plugin ) : ?><?php if ( $provider_plugin['active'] ) { continue; } ?><?php
							if ( $provider_plugin['installed_file'] && current_user_can( 'activate_plugin', $provider_plugin['installed_file'] ) ) {
								$provider_action_url   = wp_nonce_url( add_query_arg( array( 'action' => 'activate', 'plugin' => $provider_plugin['installed_file'] ), self_admin_url( 'plugins.php' ) ), 'activate-plugin_' . $provider_plugin['installed_file'] );
								$provider_action_label = sprintf( __( 'Activate %s', 'impactone-event-connector' ), $provider_plugin['name'] );
							} elseif ( $provider_plugin['installed_file'] ) {
								$provider_action_url   = '';
								$provider_action_label = sprintf( __( '%s installed', 'impactone-event-connector' ), $provider_plugin['name'] );
							} elseif ( current_user_can( 'install_plugins' ) ) {
								$provider_action_url   = wp_nonce_url( add_query_arg( array( 'action' => 'install-plugin', 'plugin' => $provider_plugin['slug'], 'from' => 'plugins' ), self_admin_url( 'update.php' ) ), 'install-plugin_' . $provider_plugin['slug'] );
								$provider_action_label = sprintf( __( 'Install %s', 'impactone-event-connector' ), $provider_plugin['name'] );
							} else {
								$provider_action_url   = '';
								$provider_action_label = sprintf( __( 'Ask an admin to install %s', 'impactone-event-connector' ), $provider_plugin['name'] );
							}
						?><?php if ( '' !== $provider_action_url ) : ?><a class="button" href="<?php echo esc_url( $provider_action_url ); ?>"><?php echo esc_html( $provider_action_label ); ?></a><?php else : ?><span class="ioec-provider-unavailable"><?php echo esc_html( $provider_action_label ); ?></span><?php endif; ?><a class="ioec-provider-details" href="<?php echo esc_url( $provider_plugin['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Details', 'impactone-event-connector' ); ?></a><?php endforeach; ?></div><?php endif; ?></div></li>
						<li class="<?php echo $has_credentials ? 'is-done' : ( 2 === $current_step ? 'is-current' : '' ); ?>"><span class="ioec-checkmark" aria-hidden="true"><?php echo $has_credentials ? '✓' : '2'; ?></span><div><strong><?php echo esc_html__( 'Add Workspace keys', 'impactone-event-connector' ); ?></strong><p><?php echo esc_html( $credential_status ); ?></p><?php if ( 2 === $current_step ) : ?><p class="ioec-step-detail"><?php echo esc_html( $next_body ); ?></p><div class="ioec-step-action"><a class="button" href="<?php echo esc_url( $next_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $next_link ); ?></a></div><?php endif; ?></div></li>
						<li class="<?php echo $feed_enabled && $has_credentials && $provider ? 'is-done' : ( 3 === $current_step ? 'is-current' : '' ); ?>"><span class="ioec-checkmark" aria-hidden="true"><?php echo $feed_enabled && $has_credentials && $provider ? '✓' : '3'; ?></span><div><strong><?php echo esc_html__( 'Enable the event feed', 'impactone-event-connector' ); ?></strong><p><?php echo esc_html( $feed_status ); ?></p><?php if ( 3 === $current_step ) : ?><p class="ioec-step-detail"><?php echo esc_html( $next_body ); ?></p><div class="ioec-step-action"><a class="button" href="#ioec-enable-feed"><?php echo esc_html( $next_link ); ?></a></div><?php endif; ?></div></li>
						<li class="<?php echo 4 === $current_step ? 'is-current' : ''; ?>"><span class="ioec-checkmark" aria-hidden="true">4</span><div><strong><?php echo esc_html__( 'Verify in ImpactOne', 'impactone-event-connector' ); ?></strong><p><?php echo esc_html( $verify_status ); ?></p><?php if ( 4 === $current_step && $is_local_url ) : ?><p class="ioec-local-note"><strong><?php echo esc_html__( 'ImpactOne cannot reach this local URL:', 'impactone-event-connector' ); ?></strong> <code><?php echo esc_html( $rest_url ); ?></code><br /><?php echo esc_html( $next_body ); ?></p><?php elseif ( 4 === $current_step ) : ?><p class="ioec-step-detail"><?php echo esc_html( $next_body ); ?></p><div class="ioec-step-action"><a class="button" href="<?php echo esc_url( $next_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $next_link ); ?></a></div><?php endif; ?></div></li>
					</ol>
				</section>
				<section class="ioec-card ioec-plan-card">
					<h2><?php echo esc_html__( 'Workspace account', 'impactone-event-connector' ); ?></h2>
					<p><?php echo esc_html__( 'See your active plan and remaining credits, or compare options in your ImpactOne Workspace.', 'impactone-event-connector' ); ?></p>
					<div class="ioec-plan-actions">
						<a class="button button-primary" href="https://impactoneai.com/pricing" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Compare plans', 'impactone-event-connector' ); ?></a>
						<a class="button" href="https://impactoneai.com/workspace/knowledge" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Open Workspace', 'impactone-event-connector' ); ?></a>
					</div>
				</section>
			</div>

			<form action="options.php" method="post">
				<?php settings_fields( 'impactone_event_connector' ); ?>
				<?php
				$plugin_choices = array_filter( array(
					'eventprime'          => $detected ? __( 'EventPrime', 'impactone-event-connector' ) : '',
					'the-events-calendar' => $tec_detected ? __( 'The Events Calendar', 'impactone-event-connector' ) : '',
					'events-manager'      => $em_detected ? __( 'Events Manager', 'impactone-event-connector' ) : '',
				) );
				?>
				<div class="ioec-panel">
					<h2><?php echo esc_html__( 'Workspace API credentials', 'impactone-event-connector' ); ?></h2>
					<p class="ioec-credential-note"><?php echo esc_html__( 'Paste the active key and secret for this Workspace. The secret stays on your WordPress server and is never added to visitor pages.', 'impactone-event-connector' ); ?></p>
					<div class="ioec-credentials">
						<div class="ioec-field"><label for="impactone-event-workspace-api-key"><?php echo esc_html__( 'API key', 'impactone-event-connector' ); ?></label>
						<input class="regular-text" id="impactone-event-workspace-api-key" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[workspace_api_key]" type="text" autocomplete="off" value="<?php echo esc_attr( $settings['workspace_api_key'] ?? '' ); ?>" />
						<button class="button" type="button" data-impactone-copy="impactone-event-workspace-api-key"><?php echo esc_html__( 'Copy', 'impactone-event-connector' ); ?></button></div>
						<div class="ioec-field"><label for="impactone-event-workspace-secret-key"><?php echo esc_html__( 'Secret key', 'impactone-event-connector' ); ?></label>
						<input class="regular-text" id="impactone-event-workspace-secret-key" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[workspace_secret_key]" type="password" autocomplete="new-password" value="<?php echo esc_attr( $settings['workspace_secret_key'] ?? '' ); ?>" />
						<button class="button" type="button" data-impactone-reveal="impactone-event-workspace-secret-key" aria-label="<?php echo esc_attr__( 'Show or hide the Workspace secret key', 'impactone-event-connector' ); ?>" aria-pressed="false"><?php echo esc_html__( 'Show', 'impactone-event-connector' ); ?></button>
						<button class="button" type="button" data-impactone-copy="impactone-event-workspace-secret-key"><?php echo esc_html__( 'Copy', 'impactone-event-connector' ); ?></button></div>
					</div>
					<p class="description"><?php echo esc_html__( 'Leave a saved value unchanged to keep it. If you regenerate the Workspace pair, replace both values here.', 'impactone-event-connector' ); ?></p>
					<details class="ioec-legacy"><summary><?php echo esc_html__( 'Using older connector-specific keys?', 'impactone-event-connector' ); ?></summary>
						<p><?php echo esc_html__( 'These optional keys still work. Workspace keys are recommended for new connections.', 'impactone-event-connector' ); ?></p>
						<div class="ioec-credentials">
							<div class="ioec-field"><label for="impactone-event-api-key"><?php echo esc_html__( 'Connector API key', 'impactone-event-connector' ); ?></label><input class="regular-text" id="impactone-event-api-key" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[api_key]" type="text" autocomplete="off" value="<?php echo esc_attr( $settings['api_key'] ); ?>" /><button class="button" type="button" data-impactone-copy="impactone-event-api-key"><?php echo esc_html__( 'Copy', 'impactone-event-connector' ); ?></button></div>
							<div class="ioec-field"><label for="impactone-event-secret-key"><?php echo esc_html__( 'Connector secret key', 'impactone-event-connector' ); ?></label><input class="regular-text" id="impactone-event-secret-key" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[secret_key]" type="password" autocomplete="new-password" value="<?php echo esc_attr( $settings['secret_key'] ); ?>" /><button class="button" type="button" data-impactone-reveal="impactone-event-secret-key" aria-label="<?php echo esc_attr__( 'Show or hide the secret key', 'impactone-event-connector' ); ?>" aria-pressed="false"><?php echo esc_html__( 'Show', 'impactone-event-connector' ); ?></button><button class="button" type="button" data-impactone-copy="impactone-event-secret-key"><?php echo esc_html__( 'Copy', 'impactone-event-connector' ); ?></button></div>
						</div>
					</details>
		<label class="ioec-feed-toggle" id="ioec-enable-feed"><input type="checkbox" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[public_feed_enabled]" value="1" <?php checked( $feed_enabled ); ?> /><span><strong><?php echo esc_html__( 'Enable the event feed', 'impactone-event-connector' ); ?></strong><br /><span class="description"><?php echo esc_html__( 'ImpactOne can read published event details. This does not publish or change events.', 'impactone-event-connector' ); ?></span></span></label>
					<?php submit_button( __( 'Save connection', 'impactone-event-connector' ) ); ?>
				</div>

				<details class="ioec-advanced"><summary><?php echo esc_html__( 'Advanced event and booking settings', 'impactone-event-connector' ); ?></summary>
				<div class="ioec-advanced-content">
					<?php if ( count( $plugin_choices ) > 1 ) : ?>
						<h2><?php echo esc_html__( 'Event source', 'impactone-event-connector' ); ?></h2>
						<p><?php echo esc_html__( 'Choose which active events plugin ImpactOne reads from.', 'impactone-event-connector' ); ?></p>
						<?php foreach ( $plugin_choices as $plugin_value => $plugin_label ) : ?>
							<label><input type="radio" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[provider]" value="<?php echo esc_attr( $plugin_value ); ?>" <?php checked( $plugin_value, $provider ); ?> /> <?php echo esc_html( $plugin_label ); ?></label><br />
						<?php endforeach; ?>
					<?php endif; ?>
					<p><label><input type="checkbox" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[booking_lookup_enabled]" value="1" <?php checked( ! empty( $settings['booking_lookup_enabled'] ) ); ?> /> <?php echo esc_html__( 'Allow customers to look up bookings after email verification', 'impactone-event-connector' ); ?></label></p>
					<p class="description"><?php echo esc_html__( 'Verification codes are sent to the email stored with the booking. Booking details are shown only after the visitor confirms the code.', 'impactone-event-connector' ); ?></p>
					<p><label for="impactone-event-custom-meta-keys"><strong><?php echo esc_html__( 'Public custom event fields', 'impactone-event-connector' ); ?></strong></label><br /><textarea class="large-text code" id="impactone-event-custom-meta-keys" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[custom_meta_keys]" rows="4" placeholder="event_accessibility\nevent_age_limit"><?php echo esc_textarea( implode( "\n", $settings['custom_meta_keys'] ?? array() ) ); ?></textarea></p>
					<p><label><input type="checkbox" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[include_all_meta]" value="1" <?php checked( ! empty( $settings['include_all_meta'] ) ); ?> /> <?php echo esc_html__( 'Include all public event fields', 'impactone-event-connector' ); ?></label></p>
					<h2><?php echo esc_html__( 'Bookings from chat', 'impactone-event-connector' ); ?></h2>
					<p><label><input type="checkbox" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[booking_create_enabled]" value="1" <?php checked( ! empty( $settings['booking_create_enabled'] ) ); ?> /> <?php echo esc_html__( 'Allow bookings from chat', 'impactone-event-connector' ); ?></label></p>
					<p class="description"><?php echo esc_html__( 'Ticket availability, approval and payment rules depend on the connected event plugin. Paid tickets may need to use the event page checkout.', 'impactone-event-connector' ); ?></p>
					<p><label for="impactone-booking-account-mode"><strong><?php echo esc_html__( 'When the email has no WordPress account', 'impactone-event-connector' ); ?></strong></label><br /><select id="impactone-booking-account-mode" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[booking_create_account_mode]"><option value="existing" <?php selected( 'create' !== ( $settings['booking_create_account_mode'] ?? 'existing' ) ); ?>><?php echo esc_html__( 'Require an existing account', 'impactone-event-connector' ); ?></option><option value="create" <?php selected( 'create' === ( $settings['booking_create_account_mode'] ?? 'existing' ) ); ?>><?php echo esc_html__( 'Create a subscriber account and book', 'impactone-event-connector' ); ?></option></select></p>
					<h2><?php echo esc_html__( 'Contact enquiries', 'impactone-event-connector' ); ?></h2>
					<p><label><input type="checkbox" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[contact_enabled]" value="1" <?php checked( ! empty( $settings['contact_enabled'] ) ); ?> /> <?php echo esc_html__( 'Allow event enquiries through this site', 'impactone-event-connector' ); ?></label></p>
					<p><label for="impactone-contact-email"><strong><?php echo esc_html__( 'Notification recipient', 'impactone-event-connector' ); ?></strong></label><br /><input class="regular-text" id="impactone-contact-email" name="<?php echo esc_attr( IMPACTONE_EVENT_CONNECTOR_OPTION ); ?>[contact_email]" type="email" value="<?php echo esc_attr( $settings['contact_email'] ); ?>" /></p>
				</div></details>
			</form>
		</div>
		<?php
	}

	public function invalidate_event_cache() {
		$this->bump_cache_version();
	}

	public function invalidate_deleted_event_cache( $post_id ) {
		$post = get_post( $post_id );
		if ( $post && in_array( $post->post_type, array( 'em_event', 'tribe_events', 'event' ), true ) ) {
			$this->bump_cache_version();
		}
	}

	public function invalidate_event_meta_cache( $meta_id, $post_id ) {
		$post = get_post( $post_id );
		if ( $post && in_array( $post->post_type, array( 'em_event', 'tribe_events', 'event' ), true ) ) {
			$this->bump_cache_version();
		}
	}

	public function invalidate_settings_cache( $old_value, $new_value ) {
		if ( $old_value !== $new_value ) {
			$this->bump_cache_version();
		}
	}

	private function check_public_feed_access() {
		$settings = $this->get_settings();
		if ( empty( $settings['public_feed_enabled'] ) ) {
			return new WP_Error(
				'impactone_event_feed_disabled',
				esc_html__( 'The public event feed has not been enabled by the site administrator.', 'impactone-event-connector' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	private function is_eventprime_available() {
		return post_type_exists( 'em_event' ) && class_exists( 'Eventprime_Basic_Functions' );
	}

	/** Whether the REST endpoint uses a host that is only local or privately routed. */
	private function is_local_site_url( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}
		$host = strtolower( rtrim( trim( $host, '[]' ), '.' ) );
		if ( 'localhost' === $host || preg_match( '/\.(?:localhost|local|test|invalid|example|internal|lan|home\.arpa)$/i', $host ) ) {
			return true;
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return false;
	}

	private function get_settings() {
		$settings = get_option( IMPACTONE_EVENT_CONNECTOR_OPTION, array() );
		return wp_parse_args(
			is_array( $settings ) ? $settings : array(),
				array( 'public_feed_enabled' => 0, 'booking_lookup_enabled' => 0, 'api_key' => '', 'secret_key' => '', 'workspace_api_key' => '', 'workspace_secret_key' => '', 'contact_enabled' => 0, 'contact_email' => '', 'custom_meta_keys' => array(), 'include_all_meta' => 0, 'booking_create_enabled' => 0, 'booking_create_account_mode' => 'existing', 'provider' => 'eventprime' )
		);
	}

	private function is_sensitive_meta_key( $key, $allow_address = false ) {
		$pattern = $allow_address ? '/(?:secret|password|token|api.?key|email|phone|mobile|contact)/i' : '/(?:secret|password|token|api.?key|email|phone|mobile|address|contact)/i';
		return '' === $key || preg_match( $pattern, $key );
	}

	private function truncate_text( $text, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
	}

	/** Public meta from a get_*_meta() map (key => list of values): skips private underscore keys and sensitive names. */
	private function collect_public_meta( $all_meta, $limit, $allow_address = false ) {
		$output = array();
		if ( ! is_array( $all_meta ) ) {
			return $output;
		}
		foreach ( $all_meta as $key => $values ) {
			$key = (string) $key;
			if ( count( $output ) >= $limit ) {
				break;
			}
			if ( 0 === strpos( $key, '_' ) || ! preg_match( '/^[A-Za-z0-9_:.\-]{1,100}$/', $key ) || $this->is_sensitive_meta_key( $key, $allow_address ) ) {
				continue;
			}
			$value = is_array( $values ) ? reset( $values ) : $values;
			$text  = $this->custom_value_to_text( maybe_unserialize( $value ) );
			if ( '' !== $text ) {
				$output[ $key ] = $this->truncate_text( $text, 400 );
			}
		}
		return $output;
	}

	/** Administrator-selected public event meta, plus every other public field when "send all" is on. */
	private function normalize_custom_fields( $event_id ) {
		$settings = $this->get_settings();
		$keys = isset( $settings['custom_meta_keys'] ) && is_array( $settings['custom_meta_keys'] ) ? $settings['custom_meta_keys'] : array();
		$output = array();
		foreach ( array_slice( $keys, 0, 20 ) as $key ) {
			$key = (string) $key;
			if ( $this->is_sensitive_meta_key( $key ) ) {
				continue;
			}
			$text = $this->custom_value_to_text( get_post_meta( $event_id, $key, true ) );
			if ( '' !== $text ) {
				$output[ $key ] = $this->truncate_text( $text, 400 );
			}
		}
		if ( ! empty( $settings['include_all_meta'] ) ) {
			// EventPrime's own internal fields (em_*, ep_*) are never sent automatically. To show one on purpose,
			// list its exact key in "Public custom event fields" above.
			$structural = '/^(em|ep)_/i';
			foreach ( $this->collect_public_meta( get_post_meta( $event_id ), 60 ) as $key => $text ) {
				if ( count( $output ) >= 40 ) {
					break;
				}
				if ( ! isset( $output[ $key ] ) && ! preg_match( $structural, $key ) ) {
					$output[ $key ] = $text;
				}
			}
		}
		return $output;
	}

	private function custom_value_to_text( $value, $depth = 0 ) {
		if ( $depth > 3 || null === $value || false === $value || '' === $value ) {
			return '';
		}
		if ( is_scalar( $value ) ) {
			return sanitize_textarea_field( (string) $value );
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return '';
		}
		$parts = array();
		foreach ( array_slice( $value, 0, 30, true ) as $key => $item ) {
			$text = $this->custom_value_to_text( $item, $depth + 1 );
			if ( '' !== $text ) {
				$parts[] = is_string( $key ) ? sanitize_text_field( $key ) . ': ' . $text : $text;
			}
		}
		return implode( '; ', $parts );
	}

	private function parse_date_boundary( $value, $end_of_day ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}

		$date = date_create_immutable( $value, wp_timezone() );
		if ( ! $date ) {
			return new WP_Error(
				'impactone_event_invalid_date',
				esc_html__( 'Dates must be valid ISO dates, such as 2026-11-30.', 'impactone-event-connector' ),
				array( 'status' => 400 )
			);
		}

		$date = $date->setTimezone( wp_timezone() );
		$date = $end_of_day ? $date->setTime( 23, 59, 59 ) : $date->setTime( 0, 0, 0 );
		return $date->getTimestamp();
	}

	private function build_date_meta_query( $after, $before ) {
		$meta_query = array();
		if ( $after ) {
			$meta_query[] = array(
				'key'     => 'em_end_date_time',
				'value'   => $after,
				'compare' => '>=',
				'type'    => 'NUMERIC',
			);
		}
		if ( $before ) {
			$meta_query[] = array(
				'key'     => 'em_start_date_time',
				'value'   => $before,
				'compare' => '<=',
				'type'    => 'NUMERIC',
			);
		}
		if ( count( $meta_query ) > 1 ) {
			$meta_query['relation'] = 'AND';
		}
		return $meta_query;
	}

	/** The id shared by the dates of a repeating EventPrime event (the first event of the series), or null. */
	private function series_id( $post ) {
		$parent = (int) $post->post_parent;
		if ( $parent && 'em_event' === get_post_type( $parent ) ) {
			return (string) $parent;
		}
		$children = get_posts( array( 'post_type' => 'em_event', 'post_status' => 'publish', 'post_parent' => $post->ID, 'fields' => 'ids', 'posts_per_page' => 1 ) );
		return $children ? (string) $post->ID : null;
	}

	private function normalize_event( $post ) {
		if ( ! $post instanceof WP_Post || 'em_event' !== $post->post_type || 'publish' !== $post->post_status || post_password_required( $post ) ) {
			return null;
		}

		$detail = null;
		if ( class_exists( 'Eventprime_Basic_Functions' ) ) {
			$eventprime = new Eventprime_Basic_Functions();
			if ( method_exists( $eventprime, 'get_single_event_detail' ) ) {
				try {
					$detail = $eventprime->get_single_event_detail( $post->ID, $post );
				} catch ( Throwable $error ) {
					$detail = null;
				}
			}
		}
		$detail = $this->to_array( $detail );

		// EventPrime's detail helper does not expose the same date fields on every
		// version. The event list and date filters use these post-meta keys, so
		// fall back to the stored values to keep normalized feed dates populated.
		$start = $this->first_value(
			$detail,
			array( 'em_start_date_time', 'em_start_date', 'start_date', 'start' ),
			get_post_meta( $post->ID, 'em_start_date_time', true )
		);
		$end   = $this->first_value(
			$detail,
			array( 'em_end_date_time', 'em_end_date', 'end_date', 'end' ),
			get_post_meta( $post->ID, 'em_end_date_time', true )
		);

		$event = array(
			'id'           => (string) $post->ID,
			'sourceId'     => (string) $post->ID,
			'provider'     => 'eventprime',
			'title'        => sanitize_text_field( $this->first_value( $detail, array( 'em_name', 'name', 'title' ), $post->post_title ) ),
			'slug'         => sanitize_title( $post->post_name ),
			'description'  => wp_strip_all_tags( $this->first_value( $detail, array( 'description', 'content' ), $post->post_content ) ),
			'startAt'      => $this->normalize_datetime( $start ),
			'endAt'        => $this->normalize_datetime( $end ),
			'timezone'     => wp_timezone_string(),
			'imageUrl'     => esc_url_raw( get_the_post_thumbnail_url( $post->ID, 'large' ) ? get_the_post_thumbnail_url( $post->ID, 'large' ) : (string) $this->first_value( $detail, array( 'image_url', 'thumbnail' ), '' ) ),
			'eventUrl'     => esc_url_raw( get_permalink( $post ) ),
			'bookingUrl'   => esc_url_raw( get_permalink( $post ) ),
			'bookingMode'  => 'event_page',
			'eventTypes'   => $this->normalize_event_types( $post->ID ),
			'venue'        => $this->resolve_relations( $post->ID, $this->first_value( $detail, array( 'venue_details', 'venue' ) ), 'em_venue', 'em_venue', true ),
			'organizers'   => $this->resolve_relations( $post->ID, $this->first_value( $detail, array( 'organizer_details', 'organizers', 'organizer' ) ), 'em_organizer', 'em_event_organizer', false ),
			'performers'   => $this->resolve_relations( $post->ID, $this->first_value( $detail, array( 'performers', 'em_performer' ) ), 'em_performer', 'em_performer', false ),
			'customFields' => $this->normalize_custom_fields( $post->ID ),
			'tickets'      => $this->normalize_visible_tickets( $post->ID, $detail ),
			'currency'     => $this->site_currency(),
			'bookingStatus' => $this->booking_status( $post->ID ),
			'seriesId'     => $this->series_id( $post ),
			'publishedAt'  => get_post_time( 'c', true, $post ),
			'updatedAt'    => get_post_modified_time( 'c', true, $post ),
		);

		return $event;
	}

	/** The currency code EventPrime sells in, or null when it is not set. */
	private function site_currency() {
		if ( ! class_exists( 'Eventprime_Basic_Functions' ) ) {
			return null;
		}
		$eventprime = new Eventprime_Basic_Functions();
		$currency   = method_exists( $eventprime, 'ep_get_global_settings' ) ? strtoupper( sanitize_text_field( (string) $eventprime->ep_get_global_settings( 'currency' ) ) ) : '';
		return preg_match( '/^[A-Z]{3}$/D', $currency ) ? $currency : null;
	}

	/** The booking setting of one event: on, off or external. */
	private function booking_status( $event_id ) {
		$setting = (string) get_post_meta( $event_id, 'em_enable_booking', true );
		if ( 'bookings_on' === $setting ) {
			return 'on';
		}
		return 'external_bookings' === $setting ? 'external' : 'off';
	}

	private function normalize_visible_tickets( $event_id, $detail ) {
		if ( ! class_exists( 'Eventprime_Basic_Functions' ) ) {
			return array();
		}
		$eventprime = new Eventprime_Basic_Functions();
		if ( ! method_exists( $eventprime, 'check_for_ticket_visibility' ) || ! method_exists( $eventprime, 'get_single_event_detail' ) ) {
			return array();
		}

		$event_data = $eventprime->get_single_event_detail( $event_id );
		$event_data = $this->to_array( $event_data );
		$raw_tickets = $this->first_value( $event_data, array( 'all_tickets_data', 'tickets' ), array() );
		$raw_tickets = $this->to_list( $raw_tickets );
		$output      = array();
		$seats       = $this->ticket_seats( $event_id );

		foreach ( $raw_tickets as $ticket ) {
			$ticket = $this->to_array( $ticket );
			if ( empty( $ticket ) ) {
				continue;
			}
			try {
				$visibility = $eventprime->check_for_ticket_visibility( (object) $ticket, (object) $event_data );
			} catch ( Throwable $error ) {
				continue;
			}
			if ( empty( $visibility['status'] ) ) {
				continue;
			}

			$id = $this->first_value( $ticket, array( 'id', 'ID', 'ticket_id' ) );
			$seat = $id && isset( $seats[ absint( $id ) ] ) ? $seats[ absint( $id ) ] : null;
			// The same rule EventPrime applies when booking: with capacity checks on, a ticket without places is sold out.
			// When EventPrime does not check capacity, a ticket without a set capacity is reported as unknown.
			$left = null;
			if ( $seat && ! empty( $seat['capacity'] ) ) {
				$left = max( 0, (int) $seat['effective_remaining'] );
			} elseif ( $seat && ! empty( $seat['enforced'] ) ) {
				$left = 0;
			}
			$output[] = array(
				'id'          => $id ? (string) absint( $id ) : null,
				'name'        => sanitize_text_field( $this->first_value( $ticket, array( 'name', 'title', 'post_title' ), '' ) ),
				'description' => sanitize_text_field( $this->first_value( $ticket, array( 'description' ), '' ) ),
				'price'       => $this->normalize_number( $this->first_value( $ticket, array( 'price', 'em_price' ) ) ),
				'availability'=> null === $left ? 'unknown' : ( $left > 0 ? 'available' : 'sold_out' ),
				'remaining'   => $left,
			);
		}

		return $output;
	}

	/** Seats left per ticket, from EventPrime's own capacity count. Empty when this EventPrime version has none. */
	private function ticket_seats( $event_id ) {
		if ( ! class_exists( 'EventPrime_Capacity' ) ) {
			return array();
		}
		try {
			$capacity = new EventPrime_Capacity();
			// A fresh count, so a booking made a moment ago is already included.
			$state    = $capacity->get_state( (int) $event_id, array( 'context' => 'display', 'fresh' => true ) );
			$tickets  = isset( $state['tickets'] ) && is_array( $state['tickets'] ) ? $state['tickets'] : array();
			$enforced = method_exists( $capacity, 'is_enforced' ) && $capacity->is_enforced( (int) $event_id, 'rest' );
			foreach ( $tickets as $ticket_id => $ticket ) {
				$tickets[ $ticket_id ]['enforced'] = $enforced;
			}
			return $tickets;
		} catch ( Throwable $error ) {
			return array();
		}
	}

	private function normalize_event_types( $event_id ) {
		$terms = get_the_terms( $event_id, 'em_event_type' );
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return array();
		}
		$output = array();
		foreach ( $terms as $term ) {
			$output[] = array(
				'id'   => (string) $term->term_id,
				'name' => sanitize_text_field( $term->name ),
			);
		}
		return $output;
	}

	private function normalize_relation_list( $value ) {
		$items  = $this->to_list( $value );
		$output = array();
		foreach ( $items as $item ) {
			$normalized = $this->normalize_relation( $item );
			if ( $normalized ) {
				$output[] = $normalized;
			}
		}
		return $output;
	}

	private function normalize_id_list( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		$list = is_array( $value ) ? $value : array( $value );
		$ids  = array();
		foreach ( $list as $item ) {
			if ( is_array( $item ) || is_object( $item ) ) {
				$item = $this->first_value( $this->to_array( $item ), array( 'id', 'ID', 'term_id' ) );
			}
			if ( is_numeric( $item ) && (int) $item > 0 ) {
				$ids[] = (int) $item;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Full records for a venue, organizers or performers: EventPrime's own detail data first,
	 * then the stored term/post (name, description, image and all public meta) looked up by ID.
	 */
	private function resolve_relations( $event_id, $detail_value, $meta_key, $source, $single ) {
		$items = array();
		foreach ( $this->to_list( $detail_value ) as $raw ) {
			$relation = $this->normalize_relation( $raw );
			if ( $relation ) {
				$items[ $relation['id'] ? $relation['id'] : 'n:' . $relation['name'] ] = $relation;
			}
		}
		$ids = $this->normalize_id_list( get_post_meta( $event_id, $meta_key, true ) );
		foreach ( array_keys( $items ) as $key ) {
			if ( 0 !== strpos( (string) $key, 'n:' ) ) {
				$ids[] = (int) $key;
			}
		}
		foreach ( array_slice( array_values( array_unique( $ids ) ), 0, 30 ) as $id ) {
			$full = $this->relation_from_stored_record( $id, $source );
			if ( $full ) {
				$key = (string) $id;
				$items[ $key ] = isset( $items[ $key ] ) ? array_merge( $items[ $key ], array_filter( $full, static function ( $value ) {
					return null !== $value && '' !== $value && array() !== $value;
				} ) ) : $full;
			}
		}
		$items = array_values( $items );
		if ( $single ) {
			return $items ? $items[0] : null;
		}
		return $items;
	}

	private function relation_from_stored_record( $id, $source ) {
		$name = '';
		$description = '';
		$all_meta = array();
		$image = '';
		$url = '';
		if ( taxonomy_exists( $source ) ) {
			$term = get_term( $id, $source );
			if ( ! $term || is_wp_error( $term ) ) {
				return null;
			}
			$name = $term->name;
			$description = $term->description;
			$all_meta = get_term_meta( $term->term_id );
			$image_id = get_term_meta( $term->term_id, 'em_image_id', true );
			$image = $image_id ? (string) wp_get_attachment_url( (int) $image_id ) : '';
			$link = get_term_link( $term );
			$url = is_wp_error( $link ) ? '' : (string) $link;
		} elseif ( post_type_exists( $source ) ) {
			$post = get_post( $id );
			if ( ! $post || $post->post_type !== $source || 'publish' !== $post->post_status || post_password_required( $post ) ) {
				return null;
			}
			$name = $post->post_title;
			$description = '' !== trim( (string) $post->post_content ) ? $post->post_content : $post->post_excerpt;
			$all_meta = get_post_meta( $post->ID );
			$thumb = get_the_post_thumbnail_url( $post->ID, 'large' );
			$image = $thumb ? (string) $thumb : '';
			$url = (string) get_permalink( $post );
		} else {
			return null;
		}
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return null;
		}
		$details = $this->collect_public_meta( $all_meta, 25, true );
		$address = '';
		foreach ( array( 'em_address', 'address', 'em_venue_address' ) as $address_key ) {
			if ( ! empty( $details[ $address_key ] ) ) {
				$address = $details[ $address_key ];
				break;
			}
		}
		return array(
			'id'          => (string) $id,
			'name'        => $name,
			'url'         => esc_url_raw( $url ),
			'address'     => sanitize_text_field( $address ),
			'description' => $this->truncate_text( wp_strip_all_tags( (string) $description ), 800 ),
			'imageUrl'    => esc_url_raw( $image ),
			'details'     => $details,
		);
	}

	private function normalize_relation( $value ) {
		$value = $this->to_array( $value );
		if ( empty( $value ) ) {
			return null;
		}
		if ( array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
			$value = $this->to_array( reset( $value ) );
		}
		if ( empty( $value ) ) {
			return null;
		}
		$name = $this->first_value( $value, array( 'name', 'title', 'post_title' ) );
		if ( ! $name ) {
			return null;
		}
		return array(
			'id'      => $this->first_value( $value, array( 'id', 'ID', 'term_id' ) ) ? (string) absint( $this->first_value( $value, array( 'id', 'ID', 'term_id' ) ) ) : null,
			'name'    => sanitize_text_field( $name ),
			'url'     => esc_url_raw( $this->first_value( $value, array( 'url', 'website', 'organizer_url' ), '' ) ),
			'address' => sanitize_text_field( $this->first_value( $value, array( 'address', 'em_address', 'location' ), '' ) ),
		);
	}

	private function normalize_datetime( $value ) {
		if ( null === $value || '' === $value || false === $value ) {
			return null;
		}
		try {
			if ( is_numeric( $value ) ) {
				$date = new DateTimeImmutable( '@' . (int) $value );
				return $date->setTimezone( wp_timezone() )->format( DATE_ATOM );
			}
			$date = date_create_immutable( (string) $value, wp_timezone() );
			return $date ? $date->setTimezone( wp_timezone() )->format( DATE_ATOM ) : null;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	private function normalize_number( $value ) {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		return (float) $value;
	}

	private function first_value( $data, $keys, $fallback = null ) {
		$data = $this->to_array( $data );
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $data ) && null !== $data[ $key ] && '' !== $data[ $key ] ) {
				return $data[ $key ];
			}
		}
		return $fallback;
	}

	private function to_array( $value ) {
		if ( is_object( $value ) ) {
			return get_object_vars( $value );
		}
		return is_array( $value ) ? $value : array();
	}

	private function to_list( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) || empty( $value ) ) {
			return array();
		}
		if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			return array( $value );
		}
		return $value;
	}

	/*
	 * The Events Calendar (free core). It has no tickets or bookings, so only the event feed and
	 * contact enquiries are offered. The feed uses the same normalized shape as EventPrime.
	 */

	private function is_tec_available() {
		return post_type_exists( 'tribe_events' ) && function_exists( 'tribe_events' );
	}

	/**
	 * The events plugin this site reads from. When several are active, the administrator chooses;
	 * without a valid choice the first active one wins: EventPrime, then The Events Calendar, then Events Manager.
	 */
	private function active_provider() {
		$active = array_filter( array(
			'eventprime'          => $this->is_eventprime_available(),
			'the-events-calendar' => $this->is_tec_available(),
			'events-manager'      => $this->is_em_available(),
		) );
		if ( ! $active ) {
			return null;
		}
		$settings = $this->get_settings();
		return isset( $active[ $settings['provider'] ] ) ? $settings['provider'] : (string) key( $active );
	}

	private function tec_status( $settings ) {
		$feed      = ! empty( $settings['public_feed_enabled'] );
		$ticketing = $this->is_tec_ticketing_available();
		return array(
			'connector'        => 'impactone-event-connector',
			'connectorVersion' => IMPACTONE_EVENT_CONNECTOR_VERSION,
			'enabled'          => $feed,
			'provider'         => 'the-events-calendar',
			'providerDetected' => true,
			'bookingSupported' => $ticketing,
			'capabilities'     => array(
				'events.read'       => $feed,
				'events.search'     => $feed,
				'events.dateFilter' => $feed,
				'events.compare'    => $feed,
				'contact.send'      => $feed && ! empty( $settings['contact_enabled'] ),
				'booking.create'    => $feed && $ticketing && ! empty( $settings['booking_create_enabled'] ),
				'booking.lookup'    => $feed && $ticketing && ! empty( $settings['booking_lookup_enabled'] ),
				'booking.redirect'  => true,
			),
			'bookingMode'      => 'Use the event website link or the event page.',
		);
	}

	private function tec_list_events( WP_REST_Request $request ) {
		$page     = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page = absint( $request->get_param( 'per_page' ) );
		$per_page = $per_page > 0 ? min( self::MAX_PER_PAGE, $per_page ) : self::DEFAULT_PER_PAGE;
		$search   = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$after    = $this->parse_date_boundary( $request->get_param( 'after' ), false );
		$before   = $this->parse_date_boundary( $request->get_param( 'before' ), true );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		if ( $after && $before && $after > $before ) {
			return new WP_Error( 'impactone_event_invalid_date_range', esc_html__( 'The after date must be on or before the before date.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}

		$query     = array( 'provider' => 'the-events-calendar', 'page' => $page, 'per_page' => $per_page, 'search' => $search, 'after' => $after, 'before' => $before );
		$cache_key = $this->get_cache_key( 'list', $query );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $this->cached_response( $cached );
		}

		try {
			$repository = tribe_events()->by( 'post_status', 'publish' )->per_page( $per_page )->page( $page )->order_by( 'event_date', 'ASC' );
			if ( '' !== $search ) {
				$repository->search( $search );
			}
			if ( $after ) {
				$repository->where( 'ends_after', wp_date( 'Y-m-d H:i:s', $after ) );
			}
			if ( $before ) {
				$repository->where( 'starts_before', wp_date( 'Y-m-d H:i:s', $before ) );
			}
			$posts = $repository->all();
			$total = (int) $repository->found();
		} catch ( Throwable $error ) {
			return new WP_Error( 'impactone_event_query_failed', esc_html__( 'The events could not be read from The Events Calendar.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}

		$items = array();
		foreach ( (array) $posts as $post ) {
			$event = $this->normalize_tec_event( get_post( $post ) );
			if ( $event ) {
				$items[] = $event;
			}
		}

		$payload = array(
			'schemaVersion' => '1.0',
			'provider'      => 'the-events-calendar',
			'items'         => $items,
			'pagination'    => array(
				'page'       => $page,
				'perPage'    => $per_page,
				'totalItems' => $total,
				'totalPages' => (int) ceil( $total / $per_page ),
			),
			'syncedAt'      => gmdate( 'c' ),
		);
		set_transient( $cache_key, $payload, self::CACHE_TTL );
		return $this->cached_response( $payload );
	}

	private function tec_get_event( WP_REST_Request $request ) {
		$event_id = absint( $request->get_param( 'id' ) );
		$post     = get_post( $event_id );
		if ( ! $post || 'tribe_events' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new WP_Error( 'rest_event_not_found', esc_html__( 'Event not found.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}

		$cache_key = $this->get_cache_key( 'event', array( 'provider' => 'the-events-calendar', 'id' => $event_id ) );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $this->cached_response( $cached );
		}

		$event = $this->normalize_tec_event( $post );
		if ( ! $event ) {
			return new WP_Error( 'impactone_event_normalization_failed', esc_html__( 'The event could not be read from The Events Calendar.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}

		$payload = array(
			'schemaVersion' => '1.0',
			'provider'      => 'the-events-calendar',
			'event'         => $event,
			'syncedAt'      => gmdate( 'c' ),
		);
		set_transient( $cache_key, $payload, self::CACHE_TTL );
		return $this->cached_response( $payload );
	}

	private function normalize_tec_event( $post ) {
		if ( ! $post instanceof WP_Post || 'tribe_events' !== $post->post_type || 'publish' !== $post->post_status || post_password_required( $post ) ) {
			return null;
		}
		$id       = $post->ID;
		$timezone = $this->tec_timezone( $id );
		$website  = esc_url_raw( trim( (string) get_post_meta( $id, '_EventURL', true ) ) );
		$currency = strtoupper( sanitize_text_field( (string) get_post_meta( $id, '_EventCurrencyCode', true ) ) );
		$image    = get_the_post_thumbnail_url( $id, 'large' );
		$types    = get_the_terms( $id, 'tribe_events_cat' );
		$event_types = array();
		if ( ! is_wp_error( $types ) && ! empty( $types ) ) {
			foreach ( array_slice( $types, 0, 20 ) as $term ) {
				// WordPress stores "&" in a category name as "&amp;".
				$event_types[] = array( 'id' => (string) $term->term_id, 'name' => sanitize_text_field( html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) ) );
			}
		}

		$tickets  = $this->tec_event_tickets( $id );
		$bookable = (bool) array_filter( wp_list_pluck( $tickets, 'id' ) );
		// An event without its own currency code uses the site's: Event Tickets' first, then The Events Calendar's.
		if ( '' === $currency && $tickets && class_exists( 'TEC\\Tickets\\Commerce\\Utils\\Currency' ) ) {
			$currency = strtoupper( (string) TEC\Tickets\Commerce\Utils\Currency::get_currency_code() );
		}
		if ( '' === $currency && function_exists( 'tribe_get_option' ) ) {
			$currency = strtoupper( (string) tribe_get_option( 'defaultCurrencyCode', '' ) );
		}
		// Events with only a cost text often have no currency code at all, just the symbol the site shows.
		if ( '' === $currency ) {
			$symbol = trim( (string) get_post_meta( $id, '_EventCurrencySymbol', true ) );
			if ( '' === $symbol && function_exists( 'tribe_get_option' ) ) {
				$symbol = trim( (string) tribe_get_option( 'defaultCurrencySymbol', '$' ) );
			}
			$symbol   = html_entity_decode( $symbol, ENT_QUOTES, 'UTF-8' );
			$codes    = array( '$' => 'USD', '€' => 'EUR', '£' => 'GBP', '₹' => 'INR', '¥' => 'JPY', 'A$' => 'AUD', 'C$' => 'CAD', 'NZ$' => 'NZD', 'S$' => 'SGD', 'HK$' => 'HKD', 'R$' => 'BRL', 'MX$' => 'MXN', 'R' => 'ZAR', 'zł' => 'PLN', '฿' => 'THB', '₱' => 'PHP', '₩' => 'KRW', '₺' => 'TRY', '₪' => 'ILS', '₦' => 'NGN', '₨' => 'PKR', '৳' => 'BDT', '₫' => 'VND', '₽' => 'RUB' );
			$currency = isset( $codes[ $symbol ] ) ? $codes[ $symbol ] : strtoupper( $symbol );
		}
		// Event Tickets are bought on the event page, so an outside website link does not replace it.
		if ( $tickets ) {
			$website = '';
		}

		return array(
			'id'            => (string) $id,
			'sourceId'      => (string) $id,
			'provider'      => 'the-events-calendar',
			'title'         => sanitize_text_field( $post->post_title ),
			'slug'          => sanitize_title( $post->post_name ),
			'description'   => $this->truncate_text( trim( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) ), 8000 ),
			'startAt'       => $this->tec_datetime( get_post_meta( $id, '_EventStartDate', true ), $timezone ),
			'endAt'         => $this->tec_datetime( get_post_meta( $id, '_EventEndDate', true ), $timezone ),
			'timezone'      => $timezone->getName(),
			'imageUrl'      => $image ? esc_url_raw( $image ) : '',
			'eventUrl'      => esc_url_raw( get_permalink( $post ) ),
			'bookingUrl'    => '' !== $website ? $website : esc_url_raw( get_permalink( $post ) ),
			'bookingMode'   => '' !== $website ? 'external' : 'event_page',
			'eventTypes'    => $event_types,
			'venue'         => $this->tec_venue( $id ),
			'organizers'    => $this->tec_organizers( $id ),
			'performers'    => array(),
			'customFields'  => $this->normalize_custom_fields( $id ),
			'tickets'       => $tickets ? $tickets : $this->tec_tickets( $id ),
			'currency'      => preg_match( '/^[A-Z]{3}$/D', $currency ) ? $currency : null,
			'bookingStatus' => $bookable ? 'on' : ( '' !== $website ? 'external' : null ),
			'seriesId'      => null,
			'publishedAt'   => get_post_time( 'c', true, $post ),
			'updatedAt'     => get_post_modified_time( 'c', true, $post ),
		);
	}

	/** The event's own time zone, which may be an offset such as UTC+2. Falls back to the site time zone. */
	private function tec_timezone( $event_id ) {
		$name = trim( (string) get_post_meta( $event_id, '_EventTimezone', true ) );
		if ( '' !== $name ) {
			try {
				if ( class_exists( 'Tribe__Timezones' ) && method_exists( 'Tribe__Timezones', 'build_timezone_object' ) ) {
					return Tribe__Timezones::build_timezone_object( $name );
				}
				return new DateTimeZone( $name );
			} catch ( Throwable $error ) {
				return wp_timezone();
			}
		}
		return wp_timezone();
	}

	private function tec_datetime( $value, $timezone ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		try {
			$date = new DateTimeImmutable( $value, $timezone );
			return $date->format( DATE_ATOM );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/** The free plugin keeps only a cost text, so it is sent as one ticket without an id: it can never be booked in chat. */
	private function tec_tickets( $event_id ) {
		$raw  = trim( (string) get_post_meta( $event_id, '_EventCost', true ) );
		$text = function_exists( 'tribe_get_cost' ) ? trim( wp_strip_all_tags( html_entity_decode( (string) tribe_get_cost( $event_id, true ), ENT_QUOTES, 'UTF-8' ) ) ) : $raw;
		if ( '' === $raw && '' === $text ) {
			return array();
		}
		// A range such as "45 - 120" is listed from its lowest price; the description keeps the full range.
		$price = $this->normalize_number( $raw );
		if ( null === $price && preg_match( '/^\D{0,4}(\d+(?:\.\d{1,2})?)\s*(?:-|–)\s*\D{0,4}\d+(?:\.\d{1,2})?\D{0,4}$/u', $raw, $range ) ) {
			$price = (float) $range[1];
		}
		return array(
			array(
				'id'           => null,
				'name'         => __( 'Admission', 'impactone-event-connector' ),
				'description'  => sanitize_text_field( '' !== $text ? $text : $raw ),
				'price'        => $price,
				'availability' => 'unknown',
				'remaining'    => null,
			),
		);
	}

	private function tec_venue( $event_id ) {
		$venue = get_post( absint( get_post_meta( $event_id, '_EventVenueID', true ) ) );
		if ( ! $venue || 'tribe_venue' !== $venue->post_type || 'publish' !== $venue->post_status || post_password_required( $venue ) ) {
			return null;
		}
		$meta = function ( $keys ) use ( $venue ) {
			foreach ( $keys as $key ) {
				$value = trim( sanitize_text_field( (string) get_post_meta( $venue->ID, $key, true ) ) );
				if ( '' !== $value ) {
					return $value;
				}
			}
			return '';
		};
		$details = array_filter( array(
			'City'              => $meta( array( '_VenueCity' ) ),
			'State or province' => $meta( array( '_VenueStateProvince', '_VenueState', '_VenueProvince' ) ),
			'Postal code'       => $meta( array( '_VenueZip' ) ),
			'Country'           => $meta( array( '_VenueCountry' ) ),
			'Website'           => esc_url_raw( $meta( array( '_VenueURL' ) ) ),
		) );
		$address = implode( ', ', array_filter( array( $meta( array( '_VenueAddress' ) ), $details['City'] ?? '', $details['State or province'] ?? '', $details['Postal code'] ?? '', $details['Country'] ?? '' ) ) );
		if ( '' !== $address && function_exists( 'tribe_get_map_link' ) ) {
			$map = esc_url_raw( (string) tribe_get_map_link( $event_id ) );
			if ( '' !== $map ) {
				$details['Map'] = $map;
			}
		}
		$image = get_the_post_thumbnail_url( $venue->ID, 'large' );
		return array(
			'id'          => (string) $venue->ID,
			'name'        => sanitize_text_field( $venue->post_title ),
			'url'         => esc_url_raw( get_permalink( $venue ) ),
			'address'     => $address,
			'description' => $this->truncate_text( trim( wp_strip_all_tags( strip_shortcodes( (string) $venue->post_content ) ) ), 800 ),
			'imageUrl'    => $image ? esc_url_raw( $image ) : '',
			'details'     => $details,
		);
	}

	/** Organizer names, pages and websites. Their email and phone are never sent; email is used only for contact enquiries. */
	private function tec_organizers( $event_id ) {
		$output = array();
		foreach ( array_slice( $this->normalize_id_list( get_post_meta( $event_id, '_EventOrganizerID', false ) ), 0, 20 ) as $organizer_id ) {
			$organizer = get_post( $organizer_id );
			if ( ! $organizer || 'tribe_organizer' !== $organizer->post_type || 'publish' !== $organizer->post_status || post_password_required( $organizer ) ) {
				continue;
			}
			$name = sanitize_text_field( $organizer->post_title );
			if ( '' === $name ) {
				continue;
			}
			$website = esc_url_raw( trim( (string) get_post_meta( $organizer->ID, '_OrganizerWebsite', true ) ) );
			$image   = get_the_post_thumbnail_url( $organizer->ID, 'large' );
			$output[] = array(
				'id'          => (string) $organizer->ID,
				'name'        => $name,
				'url'         => esc_url_raw( get_permalink( $organizer ) ),
				'address'     => '',
				'description' => $this->truncate_text( trim( wp_strip_all_tags( strip_shortcodes( (string) $organizer->post_content ) ) ), 800 ),
				'imageUrl'    => $image ? esc_url_raw( $image ) : '',
				'details'     => '' !== $website ? array( 'Website' => $website ) : array(),
			);
		}
		return $output;
	}

	/** The first valid email saved on the event's organizers, for the organizer copy of a contact enquiry. */
	private function tec_organizer_email( $event_id ) {
		foreach ( $this->normalize_id_list( get_post_meta( $event_id, '_EventOrganizerID', false ) ) as $organizer_id ) {
			$email = trim( (string) get_post_meta( $organizer_id, '_OrganizerEmail', true ) );
			if ( is_email( $email ) ) {
				return sanitize_email( $email );
			}
		}
		return '';
	}

	/*
	 * Event Tickets (free). Chat books free tickets and free RSVPs made with Tickets Commerce, the same
	 * way its own checkout does. Paid tickets are listed with their price and stay on the event page.
	 */

	private function is_tec_ticketing_available() {
		return $this->is_tec_available() && class_exists( 'Tribe__Tickets__Tickets' ) && class_exists( 'TEC\\Tickets\\Commerce\\Module' ) && function_exists( 'tec_tc_get_order' ) && function_exists( 'tec_tickets_commerce_is_enabled' ) && tec_tickets_commerce_is_enabled();
	}

	private function booking_post_type() {
		return 'the-events-calendar' === $this->active_provider() ? 'tec_tc_order' : 'em_booking';
	}

	/** The Event Tickets tickets and RSVPs of an event, by ticket id. */
	private function tec_ticket_objects( $event_id ) {
		if ( ! class_exists( 'Tribe__Tickets__Tickets' ) ) {
			return array();
		}
		try {
			$output = array();
			foreach ( (array) Tribe__Tickets__Tickets::get_all_event_tickets( $event_id, 'front_end_tickets_form' ) as $ticket ) {
				if ( is_object( $ticket ) && ! empty( $ticket->ID ) ) {
					$output[ (int) $ticket->ID ] = $ticket;
				}
			}
			return $output;
		} catch ( Throwable $error ) {
			return array();
		}
	}

	private function tec_is_rsvp( $ticket_id ) {
		return 'tc-rsvp' === get_post_meta( $ticket_id, '_type', true );
	}

	/** Chat may book only a free Tickets Commerce ticket that is on sale and does not require a login. */
	private function tec_can_book_ticket( $ticket ) {
		if ( ! $this->is_tec_ticketing_available() || 'TEC\\Tickets\\Commerce\\Module' !== ltrim( (string) $ticket->provider_class, '\\' ) || (float) $ticket->price > 0 || ! $ticket->date_in_range() ) {
			return false;
		}
		return ! tribe( 'TEC\\Tickets\\Commerce\\Order' )->must_login( $this->tec_is_rsvp( $ticket->ID ) ? 'tc-rsvp' : 'ticket' );
	}

	/** Only bookable tickets get an id. */
	private function tec_event_tickets( $event_id ) {
		$output = array();
		foreach ( array_slice( $this->tec_ticket_objects( $event_id ), 0, 30 ) as $ticket ) {
			try {
				$left     = (int) $ticket->available();
				$output[] = array(
					'id'           => $this->tec_can_book_ticket( $ticket ) ? (string) $ticket->ID : null,
					'name'         => sanitize_text_field( $ticket->name ),
					'description'  => $this->truncate_text( sanitize_text_field( (string) $ticket->description ), 2000 ),
					'price'        => $this->normalize_number( $ticket->price ),
					'availability' => 0 === $left ? 'sold_out' : 'available',
					'remaining'    => $left < 0 ? null : $left,
				);
			} catch ( Throwable $error ) {
				continue;
			}
		}
		return $output;
	}

	/** The requested ticket of a published event, when chat may book this quantity of it. */
	private function tec_bookable_ticket( $event_id, $ticket_id, $quantity ) {
		if ( ! $this->is_tec_ticketing_available() ) {
			return new WP_Error( 'impactone_event_provider_unavailable', __( 'Booking is not available on this website.', 'impactone-event-connector' ), array( 'status' => 424 ) );
		}
		$tickets = $this->tec_ticket_objects( $event_id );
		if ( ! isset( $tickets[ $ticket_id ] ) || ! $this->tec_can_book_ticket( $tickets[ $ticket_id ] ) ) {
			return new WP_Error( 'impactone_booking_ticket_unavailable', __( 'This ticket cannot be booked from chat.', 'impactone-event-connector' ), array( 'status' => 409 ) );
		}
		$left     = (int) $tickets[ $ticket_id ]->available();
		$capacity = tribe( 'tickets.handler' )->ticket_has_capacity( $ticket_id, $quantity, $tickets[ $ticket_id ] );
		if ( is_wp_error( $capacity ) || ( $left >= 0 && $left < $quantity ) ) {
			return new WP_Error( 'impactone_booking_sold_out', __( 'That number of places is not available.', 'impactone-event-connector' ), array( 'status' => 409 ) );
		}
		return $tickets[ $ticket_id ];
	}

	private function tec_quote_booking( WP_REST_Request $request ) {
		$event_id  = $request->get_param( 'eventId' );
		$ticket_id = $request->get_param( 'ticketId' );
		$quantity  = $request->get_param( 'quantity' );
		if ( ! is_scalar( $event_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $event_id ) || ! is_scalar( $ticket_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $ticket_id ) || ! is_scalar( $quantity ) || ! preg_match( '/^[1-9][0-9]?$/D', (string) $quantity ) ) {
			return new WP_Error( 'impactone_booking_invalid', __( 'Invalid booking details.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		$post = get_post( absint( $event_id ) );
		if ( ! $post || 'tribe_events' !== $post->post_type || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			return new WP_Error( 'rest_event_not_found', __( 'Event not found.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		$ticket = $this->tec_bookable_ticket( $post->ID, absint( $ticket_id ), absint( $quantity ) );
		if ( is_wp_error( $ticket ) ) {
			return $ticket;
		}
		return rest_ensure_response( array( 'status' => 'quoted', 'total' => 0, 'ticketsPrice' => 0, 'fees' => 0, 'offers' => 0 ) );
	}

	/** A free booking or RSVP, following Event Tickets' own free checkout: cart, order, pending, completed. */
	private function create_free_tec_booking( $event_id, $ticket_id, $quantity, $name, $email, $attendees ) {
		try {
			$ticket = $this->tec_bookable_ticket( $event_id, $ticket_id, $quantity );
			if ( is_wp_error( $ticket ) ) {
				return $ticket;
			}
			$is_rsvp = $this->tec_is_rsvp( $ticket_id );
			$type    = $is_rsvp ? 'tc-rsvp' : 'ticket';
			$orders  = tribe( 'TEC\\Tickets\\Commerce\\Order' );
			$cart    = tribe( 'TEC\\Tickets\\Commerce\\Cart' );
			$buyer   = $orders->get_purchaser_data( array( 'purchaser' => array( 'name' => $name, 'email' => $email ) ) );
			if ( is_wp_error( $buyer ) ) {
				return $buyer;
			}
			if ( $is_rsvp ) {
				$items = tribe( 'TEC\\Tickets\\RSVP\\V2\\Cart\\RSVP_Cart' );
				$items->clear();
				$items->upsert_item( $ticket_id, $quantity, array( 'type' => 'tc-rsvp', 'order_status' => 'yes', 'optout' => true ) );
			} else {
				$cart->clear_cart();
				$items = $cart->get_repository();
				$items->upsert_item( $ticket_id, $quantity, array() );
			}
			$items->save();
			if ( $items->get_cart_total() > 0 ) {
				return new WP_Error( 'impactone_booking_ticket_unavailable', __( 'This ticket cannot be booked from chat.', 'impactone-event-connector' ), array( 'status' => 409 ) );
			}
			$order     = $orders->create_from_cart( tribe( 'TEC\\Tickets\\Commerce\\Gateways\\Free\\Gateway' ), $buyer, $type );
			$completed = $order instanceof WP_Post && $orders->modify_status( $order->ID, 'pending' ) && $orders->modify_status( $order->ID, 'completed' );
			if ( $is_rsvp ) {
				$items->clear();
			} else {
				$cart->clear_cart();
			}
			if ( ! $completed ) {
				return new WP_Error( 'impactone_booking_failed', __( 'The booking could not be created.', 'impactone-event-connector' ), array( 'status' => 500 ) );
			}
			update_post_meta( $order->ID, 'impactone_booking_source', 'chat' );
			$names = array( $name );
			foreach ( is_string( $attendees ) ? preg_split( '/\r\n|\r|\n/', $attendees ) : array() as $line ) {
				$line = trim( sanitize_text_field( $line ) );
				if ( '' !== $line ) {
					$names[] = substr( $line, 0, 200 );
				}
			}
			foreach ( $this->tec_attendee_ids( $order->ID ) as $index => $attendee_id ) {
				if ( $is_rsvp ) {
					update_post_meta( $attendee_id, '_tec_tickets_commerce_rsvp_status', 'yes' );
				}
				if ( isset( $names[ $index ] ) ) {
					update_post_meta( $attendee_id, '_tec_tickets_commerce_full_name', $names[ $index ] );
				}
			}
			$this->bump_cache_version();
			return array(
				'status'    => 'confirmed',
				'bookingId' => (string) $order->ID,
				'eventId'   => (string) $event_id,
				'tickets'   => array( array( 'name' => sanitize_text_field( $ticket->name ), 'qty' => (int) $quantity ) ),
				'total'     => 0,
			);
		} catch ( Throwable $error ) {
			return new WP_Error( 'impactone_booking_failed', __( 'The booking could not be created.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}
	}

	private function tec_attendee_ids( $order_id ) {
		return get_posts( array( 'post_type' => 'tec_tc_attendee', 'post_parent' => $order_id, 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => 50, 'orderby' => 'ID', 'order' => 'ASC' ) );
	}

	/** The order's ticket lines, with the event they belong to. */
	private function tec_order_lines( $order_id ) {
		$order = function_exists( 'tec_tc_get_order' ) ? tec_tc_get_order( $order_id ) : null;
		$lines = array();
		$event = 0;
		foreach ( $order && ! empty( $order->items ) ? array_slice( (array) $order->items, 0, 30 ) : array() as $item ) {
			$quantity = absint( $item['quantity'] ?? 0 );
			$event    = $event ? $event : absint( $item['event_id'] ?? 0 );
			$lines[]  = array(
				'name'     => sanitize_text_field( get_the_title( absint( $item['ticket_id'] ?? 0 ) ) ),
				'quantity' => $quantity,
				'price'    => $this->normalize_number( $item['price'] ?? null ),
				'subtotal' => $this->normalize_number( $item['sub_total'] ?? null ),
			);
		}
		return array( 'order' => $order, 'lines' => $lines, 'eventId' => $event, 'total' => (float) array_sum( wp_list_pluck( $lines, 'subtotal' ) ) );
	}

	private function tec_order_status( $post_status ) {
		$status = str_replace( 'tec-tc-', '', (string) $post_status );
		if ( in_array( $status, array( 'refunded', 'voided', 'trash' ), true ) ) {
			return 'cancelled';
		}
		return in_array( $status, array( 'created', 'approved', 'action-required' ), true ) ? 'pending' : sanitize_text_field( $status );
	}

	/** Chat cancels only completed free orders before the event ends. Money is never refunded from chat. */
	private function can_cancel_tec_booking( $booking ) {
		if ( ! $this->is_tec_ticketing_available() || 'completed' !== $this->tec_order_status( $booking->post_status ) ) {
			return false;
		}
		$details = $this->tec_order_lines( $booking->ID );
		if ( ! $details['lines'] || $details['total'] > 0 || ! $details['eventId'] ) {
			return false;
		}
		$end = $this->tec_datetime( get_post_meta( $details['eventId'], '_EventEndDate', true ), $this->tec_timezone( $details['eventId'] ) );
		return $end && strtotime( $end ) > time();
	}

	/** Event Tickets cancels an order by refunding it, which returns the places and archives the attendees. */
	private function cancel_tec_booking( $order_id ) {
		try {
			$cancelled = tribe( 'TEC\\Tickets\\Commerce\\Order' )->modify_status( $order_id, 'refunded' );
		} catch ( Throwable $error ) {
			$cancelled = false;
		}
		if ( ! $cancelled ) {
			return new WP_Error( 'impactone_booking_cancel_failed', __( 'The booking could not be cancelled.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}
		$this->bump_cache_version();
		return rest_ensure_response( array( 'status' => 'cancelled', 'bookingId' => (string) $order_id ) );
	}

	/** The verified view of an Event Tickets order, in the same shape as an EventPrime booking. */
	private function tec_verified_booking_response( $booking, WP_REST_Request $request, $visitor_id, $conversation_id ) {
		$details  = $this->tec_order_lines( $booking->ID );
		$event_id = $details['eventId'];
		$event    = $event_id ? get_post( $event_id ) : null;
		$currency = $details['order'] && ! empty( $details['order']->currency ) ? sanitize_text_field( (string) $details['order']->currency ) : '';
		$venue    = $event ? $this->tec_venue( $event_id ) : null;
		$view     = array(
			'id'                => (string) $booking->ID,
			'eventTitle'        => $event ? sanitize_text_field( $event->post_title ) : __( 'Event booking', 'impactone-event-connector' ),
			'eventUrl'          => $event ? esc_url_raw( get_permalink( $event ) ) : '',
			'bookingDate'       => (string) $this->normalize_datetime( get_post_time( 'U', true, $booking ) ),
			// The same word the booking card shows.
			'status'            => str_replace( 'completed', 'confirmed', $this->tec_order_status( $booking->post_status ) ),
			'tickets'           => $details['lines'],
			'total'             => $details['total'],
			'currency'          => $currency,
			'paymentStatus'     => '',
			'paymentMethod'     => '',
			'bookingDetailsUrl' => '',
		);
		if ( 'full' === $request->get_param( 'include' ) ) {
			$timezone = $event ? $this->tec_timezone( $event_id ) : wp_timezone();
			$view     = array_merge( $view, array(
				'eventStart'     => $event ? (string) $this->tec_datetime( get_post_meta( $event_id, '_EventStartDate', true ), $timezone ) : '',
				'eventEnd'       => $event ? (string) $this->tec_datetime( get_post_meta( $event_id, '_EventEndDate', true ), $timezone ) : '',
				'venue'          => $venue ? $venue['name'] : '',
				'bookingName'    => sanitize_text_field( (string) get_post_meta( $booking->ID, '_tec_tc_order_purchaser_full_name', true ) ),
				'username'       => '',
				'email'          => $this->booking_email( $booking ),
				'ticketsPrice'   => $details['total'],
				'additionalFees' => 0,
				'offers'         => 0,
			) );
		}
		if ( '1' === $request->get_param( 'venueAddress' ) ) {
			$view['venueAddress'] = $venue ? $venue['address'] : '';
		}
		if ( '1' === $request->get_param( 'attendees' ) ) {
			$names = array();
			foreach ( $this->tec_attendee_ids( $booking->ID ) as $attendee_id ) {
				$name = sanitize_text_field( (string) get_post_meta( $attendee_id, '_tec_tickets_commerce_full_name', true ) );
				if ( '' !== $name ) {
					$names[] = substr( $name, 0, 250 );
				}
			}
			$view['attendees'] = $names;
		}
		if ( '1' === $request->get_param( 'cancellable' ) ) {
			$view['cancellable'] = $this->can_cancel_tec_booking( $booking );
			set_transient( $this->booking_cancel_key( $visitor_id, $conversation_id ), (int) $booking->ID, 10 * MINUTE_IN_SECONDS );
		}
		return rest_ensure_response( array( 'status' => 'verified', 'booking' => $view ) );
	}

	/*
	 * Events Manager (free core). Everything is read and booked through its own classes, the way its own
	 * booking form does it. Ids are Events Manager event ids (not post ids), because the dates of a
	 * recurring event may have no WordPress post of their own. Chat books free tickets only: the free
	 * plugin has no payment gateways, so paid tickets stay on the event page.
	 */

	private function is_em_available() {
		return defined( 'EM_VERSION' ) && class_exists( 'EM_Event' ) && class_exists( 'EM_Events' ) && function_exists( 'em_get_event' ) && function_exists( 'em_get_option' );
	}

	/** Bookings are switched on in Events Manager's own settings. */
	private function is_em_booking_available() {
		return $this->is_em_available() && class_exists( 'EM_Booking' ) && (bool) em_get_option( 'dbem_rsvp_enabled' );
	}

	private function em_status( $settings ) {
		$feed     = ! empty( $settings['public_feed_enabled'] );
		$bookings = $this->is_em_booking_available();
		return array(
			'connector'        => 'impactone-event-connector',
			'connectorVersion' => IMPACTONE_EVENT_CONNECTOR_VERSION,
			'enabled'          => $feed,
			'provider'         => 'events-manager',
			'providerDetected' => true,
			'bookingSupported' => $bookings,
			'capabilities'     => array(
				'events.read'       => $feed,
				'events.search'     => $feed,
				'events.dateFilter' => $feed,
				'events.compare'    => $feed,
				'contact.send'      => $feed && ! empty( $settings['contact_enabled'] ),
				'booking.create'    => $feed && $bookings && ! empty( $settings['booking_create_enabled'] ),
				'booking.lookup'    => $feed && $bookings && ! empty( $settings['booking_lookup_enabled'] ),
				'booking.redirect'  => true,
			),
			'bookingMode'      => 'Free tickets can be booked in chat. Paid tickets are booked on the event page.',
		);
	}

	/** A published, public, dated event (not the template of a recurring event), or null. */
	private function em_public_event( $event_id ) {
		if ( ! $this->is_em_available() || ! $event_id ) {
			return null;
		}
		try {
			$event = em_get_event( absint( $event_id ) );
			if ( ! $event instanceof EM_Event || ! $event->event_id || (int) $event->event_id !== (int) $event_id || 1 !== (int) $event->event_status || ! empty( $event->event_private ) || $event->is_recurring( true ) || $event->password_required() ) {
				return null;
			}
			return $event;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/** The event that owns the post, image and terms: the recurring event itself for a date that has no post. */
	private function em_post_event( $event ) {
		if ( $event->post_id || empty( $event->recurrence_set_id ) ) {
			return $event;
		}
		try {
			$parent = $event->get_recurring_event();
			return $parent instanceof EM_Event && $parent->post_id ? $parent : $event;
		} catch ( Throwable $error ) {
			return $event;
		}
	}

	private function em_list_events( WP_REST_Request $request ) {
		$page     = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page = absint( $request->get_param( 'per_page' ) );
		$per_page = $per_page > 0 ? min( self::MAX_PER_PAGE, $per_page ) : self::DEFAULT_PER_PAGE;
		$search   = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$after    = $this->parse_date_boundary( $request->get_param( 'after' ), false );
		$before   = $this->parse_date_boundary( $request->get_param( 'before' ), true );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		if ( $after && $before && $after > $before ) {
			return new WP_Error( 'impactone_event_invalid_date_range', esc_html__( 'The after date must be on or before the before date.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}

		$query     = array( 'provider' => 'events-manager', 'page' => $page, 'per_page' => $per_page, 'search' => $search, 'after' => $after, 'before' => $before );
		$cache_key = $this->get_cache_key( 'list', $query );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $this->cached_response( $cached );
		}

		// A date range in Events Manager's scope format matches events that overlap it, like the other plugins.
		$scope = 'all';
		if ( $after || $before ) {
			$scope = ( $after ? wp_date( 'Y-m-d', $after ) : '1970-01-01' ) . ',' . ( $before ? wp_date( 'Y-m-d', $before ) : '2999-12-31' );
		}
		$args = array(
			'scope'   => $scope,
			'status'  => 1,
			'private' => false,
			'limit'   => $per_page,
			'page'    => $page,
			'orderby' => 'event_start_date,event_start_time',
			'order'   => 'ASC',
		);
		if ( '' !== $search ) {
			$args['search'] = $search;
		}
		try {
			$events = EM_Events::get( $args );
			$total  = (int) EM_Events::$num_rows_found;
		} catch ( Throwable $error ) {
			return new WP_Error( 'impactone_event_query_failed', esc_html__( 'The events could not be read from Events Manager.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}

		$items = array();
		foreach ( (array) $events as $event ) {
			$normalized = $this->normalize_em_event( $event );
			if ( $normalized ) {
				$items[] = $normalized;
			}
		}

		$payload = array(
			'schemaVersion' => '1.0',
			'provider'      => 'events-manager',
			'items'         => $items,
			'pagination'    => array(
				'page'       => $page,
				'perPage'    => $per_page,
				'totalItems' => $total,
				'totalPages' => (int) ceil( $total / $per_page ),
			),
			'syncedAt'      => gmdate( 'c' ),
		);
		set_transient( $cache_key, $payload, self::CACHE_TTL );
		return $this->cached_response( $payload );
	}

	private function em_single_event( WP_REST_Request $request ) {
		$event_id = absint( $request->get_param( 'id' ) );
		$event    = $this->em_public_event( $event_id );
		if ( ! $event ) {
			return new WP_Error( 'rest_event_not_found', esc_html__( 'Event not found.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}

		$cache_key = $this->get_cache_key( 'event', array( 'provider' => 'events-manager', 'id' => $event_id ) );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $this->cached_response( $cached );
		}

		$normalized = $this->normalize_em_event( $event );
		if ( ! $normalized ) {
			return new WP_Error( 'impactone_event_normalization_failed', esc_html__( 'The event could not be read from Events Manager.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}

		$payload = array(
			'schemaVersion' => '1.0',
			'provider'      => 'events-manager',
			'event'         => $normalized,
			'syncedAt'      => gmdate( 'c' ),
		);
		set_transient( $cache_key, $payload, self::CACHE_TTL );
		return $this->cached_response( $payload );
	}

	private function normalize_em_event( $event ) {
		if ( ! $event instanceof EM_Event || ! $event->event_id || 1 !== (int) $event->event_status || ! empty( $event->event_private ) ) {
			return null;
		}
		try {
			if ( $event->is_recurring( true ) || $event->password_required() ) {
				return null;
			}
			$source  = $this->em_post_event( $event );
			$content = '' !== trim( (string) $event->post_content ) ? (string) $event->post_content : (string) $source->post_content;
			$image   = (string) $event->get_image_url( 'large' );
			if ( '' === $image && $source !== $event ) {
				$image = (string) $source->get_image_url( 'large' );
			}
			$event_types = array();
			$terms       = $source->post_id && defined( 'EM_TAXONOMY_CATEGORY' ) ? get_the_terms( $source->post_id, EM_TAXONOMY_CATEGORY ) : false;
			if ( is_array( $terms ) ) {
				foreach ( array_slice( $terms, 0, 20 ) as $term ) {
					$event_types[] = array( 'id' => (string) $term->term_id, 'name' => sanitize_text_field( $term->name ) );
				}
			}
			// The site owner's chosen post meta (when the event has a post), then Events Manager's own event attributes.
			$custom = $source->post_id ? $this->normalize_custom_fields( $source->post_id ) : array();
			foreach ( is_array( $event->event_attributes ) ? $event->event_attributes : array() as $key => $value ) {
				$key  = sanitize_text_field( (string) $key );
				$text = $this->custom_value_to_text( $value );
				if ( count( $custom ) < 20 && '' !== $key && '' !== $text && ! isset( $custom[ $key ] ) && ! $this->is_sensitive_meta_key( $key ) ) {
					$custom[ $key ] = $this->truncate_text( $text, 400 );
				}
			}
			$custom   = array_slice( $custom, 0, 20, true );
			$tickets  = $this->em_event_tickets( $event );
			$currency = strtoupper( sanitize_text_field( (string) em_get_option( 'dbem_bookings_currency' ) ) );
			// Closed means past the booking cut-off. A full event stays open, and its tickets say sold out.
			$open     = ! empty( $event->event_rsvp ) && $this->is_em_booking_available() && $event->get_bookings()->has_open_time();
			$url      = esc_url_raw( (string) $event->get_permalink() );

			return array(
				'id'            => (string) $event->event_id,
				'sourceId'      => (string) $event->event_id,
				'provider'      => 'events-manager',
				'title'         => sanitize_text_field( (string) $event->event_name ),
				'slug'          => sanitize_title( (string) $event->event_slug ),
				'description'   => $this->truncate_text( trim( wp_strip_all_tags( strip_shortcodes( $content ) ) ), 8000 ),
				'startAt'       => $this->em_datetime( $event->start() ),
				'endAt'         => $this->em_datetime( $event->end() ),
				'timezone'      => (string) $event->start()->getTimezone()->getName(),
				'imageUrl'      => '' !== $image ? esc_url_raw( $image ) : '',
				'eventUrl'      => $url,
				'bookingUrl'    => $url,
				'bookingMode'   => 'event_page',
				'eventTypes'    => $event_types,
				'venue'         => $this->em_venue( $event ),
				'organizers'    => $this->em_organizers( $event ),
				'performers'    => array(),
				'customFields'  => $custom,
				'tickets'       => $tickets,
				'currency'      => preg_match( '/^[A-Z]{3}$/D', $currency ) ? $currency : null,
				'bookingStatus' => empty( $event->event_rsvp ) ? null : ( $open ? 'on' : 'off' ),
				'seriesId'      => $source !== $event || ! empty( $event->recurrence_set_id ) ? $this->em_series_id( $event ) : null,
				'publishedAt'   => $source->post_id ? get_post_time( 'c', true, $source->post_id ) : null,
				'updatedAt'     => $source->post_id ? get_post_modified_time( 'c', true, $source->post_id ) : null,
			);
		} catch ( Throwable $error ) {
			return null;
		}
	}

	private function em_datetime( $datetime ) {
		try {
			if ( ! $datetime instanceof DateTimeInterface || ( isset( $datetime->valid ) && ! $datetime->valid ) ) {
				return null;
			}
			return ( new DateTimeImmutable( '@' . $datetime->getTimestamp() ) )->setTimezone( $datetime->getTimezone() )->format( DATE_ATOM );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/** The dates of one recurring event share the recurring event's id. */
	private function em_series_id( $event ) {
		try {
			$parent = $event->get_recurring_event();
			if ( $parent instanceof EM_Event && $parent->event_id && (int) $parent->event_id !== (int) $event->event_id ) {
				return (string) $parent->event_id;
			}
		} catch ( Throwable $error ) {
			return null;
		}
		return null;
	}

	/** Chat may book a free ticket that a guest could book on the event page now, on an event without timeslots. */
	private function em_can_book_ticket( $event, $ticket ) {
		if ( ! $this->is_em_booking_available() || empty( $event->event_rsvp ) || ( method_exists( $event, 'has_timeslots' ) && $event->has_timeslots() ) ) {
			return false;
		}
		return (float) $ticket->get_price() <= 0 && empty( $ticket->ticket_members ) && $ticket->is_available() && $event->get_bookings()->is_open();
	}

	/** The tickets a visitor sees on the event page. Only tickets chat may book get an id. */
	private function em_event_tickets( $event ) {
		$output = array();
		if ( empty( $event->event_rsvp ) || ! $this->is_em_booking_available() ) {
			return $output;
		}
		foreach ( $event->get_tickets() as $ticket ) {
			if ( count( $output ) >= 30 ) {
				break;
			}
			try {
				// A ticket hidden only because it has no places left is still listed, as sold out.
				if ( ! $ticket->is_displayable() && ! $ticket->is_available( false, false, true ) ) {
					continue;
				}
				$left     = max( 0, (int) $ticket->get_available_spaces() );
				$output[] = array(
					'id'           => $this->em_can_book_ticket( $event, $ticket ) ? (string) $ticket->ticket_id : null,
					'name'         => sanitize_text_field( (string) $ticket->ticket_name ),
					'description'  => $this->truncate_text( sanitize_text_field( (string) $ticket->ticket_description ), 2000 ),
					'price'        => (float) $ticket->get_price(),
					'availability' => $left > 0 ? 'available' : 'sold_out',
					'remaining'    => $left,
				);
			} catch ( Throwable $error ) {
				continue;
			}
		}
		return $output;
	}

	private function em_venue( $event ) {
		if ( ! $event->has_location() ) {
			return null;
		}
		$location = $event->get_location();
		if ( ! $location || ! $location->location_id || ! $location->is_viewable() || $location->password_required() ) {
			return null;
		}
		$text    = function ( $value ) {
			return trim( sanitize_text_field( (string) $value ) );
		};
		$country = $text( method_exists( $location, 'get_country' ) ? $location->get_country() : $location->location_country );
		$details = array_filter( array(
			'City'              => $text( $location->location_town ),
			'State or province' => $text( $location->location_state ),
			'Postal code'       => $text( $location->location_postcode ),
			'Region'            => $text( $location->location_region ),
			'Country'           => $country,
		) );
		$address = implode( ', ', array_filter( array( $text( $location->location_address ), $details['City'] ?? '', $details['State or province'] ?? '', $details['Postal code'] ?? '', $country ) ) );
		if ( (float) $location->location_latitude || (float) $location->location_longitude ) {
			$details['Map'] = esc_url_raw( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( (float) $location->location_latitude . ',' . (float) $location->location_longitude ) );
		}
		$image = (string) $location->get_image_url( 'large' );
		return array(
			'id'          => (string) $location->location_id,
			'name'        => $text( $location->location_name ),
			'url'         => esc_url_raw( (string) $location->get_permalink() ),
			'address'     => $address,
			'description' => $this->truncate_text( trim( wp_strip_all_tags( strip_shortcodes( (string) $location->post_content ) ) ), 800 ),
			'imageUrl'    => '' !== $image ? esc_url_raw( $image ) : '',
			'details'     => $details,
		);
	}

	/** Events Manager's optional Organizers list; without it, the event's contact person. */
	private function em_organizer_terms( $event ) {
		$source = $this->em_post_event( $event );
		if ( ! get_option( 'dbem_organizers_enabled' ) || ! taxonomy_exists( 'event-organizers' ) || ! $source->post_id ) {
			return array();
		}
		$terms = get_the_terms( $source->post_id, 'event-organizers' );
		return is_array( $terms ) ? array_slice( $terms, 0, 20 ) : array();
	}

	/** Organizer names, pages and websites. Their email and phone are never sent; email is used only for contact enquiries. */
	private function em_organizers( $event ) {
		$output = array();
		foreach ( $this->em_organizer_terms( $event ) as $term ) {
			$website  = esc_url_raw( trim( (string) get_term_meta( $term->term_id, 'organizer_website', true ) ) );
			$link     = get_term_link( $term );
			$output[] = array(
				'id'          => (string) $term->term_id,
				'name'        => sanitize_text_field( $term->name ),
				'url'         => is_wp_error( $link ) ? '' : esc_url_raw( $link ),
				'address'     => '',
				'description' => $this->truncate_text( wp_strip_all_tags( (string) $term->description ), 800 ),
				'imageUrl'    => '',
				'details'     => '' !== $website ? array( 'Website' => $website ) : array(),
			);
		}
		if ( ! $output ) {
			$name = trim( sanitize_text_field( (string) $event->get_contact()->get_name() ) );
			if ( '' !== $name ) {
				$output[] = array( 'id' => null, 'name' => $name, 'url' => '', 'address' => '', 'description' => '', 'imageUrl' => '', 'details' => array() );
			}
		}
		return $output;
	}

	/** The first organizer email, else the event contact's email, for the organizer copy of a contact enquiry. */
	private function em_organizer_email( $event_id ) {
		$event = $this->em_public_event( $event_id );
		if ( ! $event ) {
			return '';
		}
		foreach ( $this->em_organizer_terms( $event ) as $term ) {
			$email = trim( (string) get_term_meta( $term->term_id, 'organizer_email', true ) );
			if ( is_email( $email ) ) {
				return sanitize_email( $email );
			}
		}
		$email = trim( (string) $event->get_contact()->user_email );
		return is_email( $email ) ? sanitize_email( $email ) : '';
	}

	/** The event and ticket for a chat booking, when chat may book this quantity of it. */
	private function em_bookable_ticket( $event_id, $ticket_id, $quantity ) {
		if ( ! $this->is_em_booking_available() ) {
			return new WP_Error( 'impactone_event_provider_unavailable', __( 'Booking is not available on this website.', 'impactone-event-connector' ), array( 'status' => 424 ) );
		}
		$event = $this->em_public_event( $event_id );
		if ( ! $event ) {
			return new WP_Error( 'rest_event_not_found', __( 'Event not found.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		foreach ( $event->get_tickets() as $ticket ) {
			if ( (int) $ticket->ticket_id !== (int) $ticket_id ) {
				continue;
			}
			if ( ! $this->em_can_book_ticket( $event, $ticket ) ) {
				break;
			}
			if ( (int) $ticket->get_available_spaces() < $quantity ) {
				return new WP_Error( 'impactone_booking_sold_out', __( 'That number of places is not available.', 'impactone-event-connector' ), array( 'status' => 409 ) );
			}
			return array( 'event' => $event, 'ticket' => $ticket );
		}
		return new WP_Error( 'impactone_booking_ticket_unavailable', __( 'This ticket cannot be booked from chat.', 'impactone-event-connector' ), array( 'status' => 409 ) );
	}

	private function em_quote_booking( WP_REST_Request $request ) {
		$event_id  = $request->get_param( 'eventId' );
		$ticket_id = $request->get_param( 'ticketId' );
		$quantity  = $request->get_param( 'quantity' );
		if ( ! is_scalar( $event_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $event_id ) || ! is_scalar( $ticket_id ) || ! preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $ticket_id ) || ! is_scalar( $quantity ) || ! preg_match( '/^[1-9][0-9]?$/D', (string) $quantity ) ) {
			return new WP_Error( 'impactone_booking_invalid', __( 'Invalid booking details.', 'impactone-event-connector' ), array( 'status' => 400 ) );
		}
		try {
			$found = $this->em_bookable_ticket( absint( $event_id ), absint( $ticket_id ), absint( $quantity ) );
		} catch ( Throwable $error ) {
			return new WP_Error( 'impactone_booking_quote_failed', __( 'The price could not be calculated.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		return rest_ensure_response( array( 'status' => 'quoted', 'total' => 0, 'ticketsPrice' => 0, 'fees' => 0, 'offers' => 0 ) );
	}

	/**
	 * A free booking, made the way Events Manager's own booking form makes one: its ticket, space, cut-off and
	 * approval rules apply, and it sends its own emails. A guest without an account is booked as a guest when
	 * Events Manager allows bookings without accounts; otherwise the site owner's account setting applies.
	 */
	private function create_free_em_booking( $settings, $event_id, $ticket_id, $quantity, $name, $email ) {
		$old_request = $_REQUEST;
		$old_post    = $_POST;
		try {
			$found = $this->em_bookable_ticket( $event_id, $ticket_id, $quantity );
			if ( is_wp_error( $found ) ) {
				return $found;
			}
			$event   = $found['event'];
			$user      = get_user_by( 'email', $email );
			$anonymous = (bool) em_get_option( 'dbem_bookings_anonymous' );
			$create    = 'create' === ( isset( $settings['booking_create_account_mode'] ) ? $settings['booking_create_account_mode'] : 'existing' );
			// Where Events Manager takes guest bookings, an email without an account books as a guest, as it does
			// without accounts. An account is created only when the site owner chose that in the connector settings.
			$no_user   = ! $user && ( (bool) em_get_option( 'dbem_bookings_registration_disable' ) || ( $anonymous && ! $create ) );
			if ( $user ) {
				$person_id = (int) $user->ID;
			} elseif ( $no_user ) {
				$person_id = 0;
			} else {
				if ( ! $anonymous ) {
					return new WP_Error( 'impactone_booking_account_required', __( 'This email does not have an account on this site.', 'impactone-event-connector' ), array( 'status' => 403 ) );
				}
				$base     = sanitize_user( current( explode( '@', $email ) ), true );
				$username = '' !== $base ? $base : 'guest';
				$suffix   = 1;
				while ( username_exists( $username ) && $suffix < 50 ) {
					$username = $base . $suffix;
					$suffix++;
				}
				$person_id = wp_create_user( $username, wp_generate_password( 24, true, true ), $email );
				if ( is_wp_error( $person_id ) ) {
					return new WP_Error( 'impactone_booking_account_failed', __( 'An account could not be created for this email.', 'impactone-event-connector' ), array( 'status' => 400 ) );
				}
				wp_update_user( array( 'ID' => $person_id, 'display_name' => $name ) );
			}
			if ( $person_id && ! em_get_option( 'dbem_bookings_double' ) && $event->get_bookings()->has_booking( $person_id ) ) {
				return new WP_Error( 'impactone_booking_limit_reached', wp_strip_all_tags( (string) em_get_option( 'dbem_booking_feedback_already_booked' ) ), array( 'status' => 409 ) );
			}

			// Events Manager's booking form reads the request, so the booking is built from the same fields it posts.
			$fields   = array(
				'event_id'             => (int) $event->event_id,
				'em_tickets'           => array( (int) $ticket_id => array( 'spaces' => (int) $quantity ) ),
				'user_name'            => $name,
				'user_email'           => $email,
				'data_privacy_consent' => 1,
			);
			$_REQUEST = array_merge( $_REQUEST, $fields );
			$_POST    = array_merge( $_POST, $fields );

			$booking            = new EM_Booking();
			$booking->person_id = $person_id;
			$valid              = $booking->get_post() && $booking->validate();
			if ( $valid && $no_user ) {
				$valid              = $booking->get_person_post();
				$booking->person_id = 0;
			}
			if ( ! $valid ) {
				$errors = array_filter( array_map( 'wp_strip_all_tags', (array) $booking->get_errors() ) );
				return new WP_Error( 'impactone_booking_rejected', $errors ? implode( ' ', array_slice( $errors, 0, 3 ) ) : __( 'The booking could not be created.', 'impactone-event-connector' ), array( 'status' => 409 ) );
			}
			if ( (float) $booking->get_price() > 0 ) {
				return new WP_Error( 'impactone_booking_ticket_unavailable', __( 'This ticket cannot be booked from chat.', 'impactone-event-connector' ), array( 'status' => 409 ) );
			}
			$booking->booking_meta['impactone_booking_source'] = 'chat';
			if ( ! $event->get_bookings()->add( $booking ) || ! $booking->booking_id ) {
				$errors = array_filter( array_map( 'wp_strip_all_tags', (array) $booking->get_errors() ) );
				return new WP_Error( 'impactone_booking_failed', $errors ? implode( ' ', array_slice( $errors, 0, 3 ) ) : __( 'The booking could not be created.', 'impactone-event-connector' ), array( 'status' => 409 ) );
			}
			$this->bump_cache_version();
			return array(
				// With Events Manager's approval setting on, a booking waits for the organizer to approve it.
				'status'    => $booking->is_approved() ? 'confirmed' : 'pending_approval',
				'bookingId' => (string) $booking->booking_id,
				'eventId'   => (string) $event->event_id,
				'tickets'   => array( array( 'name' => sanitize_text_field( (string) $found['ticket']->ticket_name ), 'qty' => (int) $quantity ) ),
				'total'     => 0,
			);
		} catch ( Throwable $error ) {
			return new WP_Error( 'impactone_booking_failed', __( 'The booking could not be created.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		} finally {
			$_REQUEST = $old_request;
			$_POST    = $old_post;
		}
	}

	private function em_booking( $booking_id ) {
		if ( ! $this->is_em_available() || ! class_exists( 'EM_Booking' ) || ! $booking_id ) {
			return null;
		}
		try {
			$booking = new EM_Booking( absint( $booking_id ) );
			if ( ! $booking->booking_id || (int) $booking->booking_id !== (int) $booking_id || ( method_exists( $booking, 'is_intent' ) && $booking->is_intent() ) ) {
				return null;
			}
			return $booking;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	/** The booker's email: the account email, or the email a guest booked with. */
	private function em_booking_email( $booking ) {
		$email = trim( (string) $booking->get_person()->user_email );
		return is_email( $email ) ? sanitize_email( $email ) : '';
	}

	private function em_booking_status( $booking ) {
		$status = (int) $booking->booking_status;
		if ( in_array( $status, array( 3, 8 ), true ) ) {
			return 'Cancelled';
		}
		if ( 2 === $status ) {
			return 'Rejected';
		}
		return $booking->is_approved() ? 'Confirmed' : 'Waiting for approval';
	}

	/** Chat cancels only free bookings, and only when Events Manager lets the booker cancel it themselves. */
	private function can_cancel_em_booking( $booking ) {
		try {
			return $this->is_em_booking_available() && (float) $booking->get_price() <= 0 && $booking->can_cancel();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/** Cancelled the way the booker cancels on the site, so Events Manager frees the spaces and sends its emails. */
	private function cancel_em_booking( $booking ) {
		try {
			$booking->manage_override = true;
			$cancelled = $booking->set_status( 3, true );
		} catch ( Throwable $error ) {
			$cancelled = false;
		}
		if ( ! $cancelled ) {
			return new WP_Error( 'impactone_booking_cancel_failed', __( 'The booking could not be cancelled.', 'impactone-event-connector' ), array( 'status' => 500 ) );
		}
		$this->bump_cache_version();
		return rest_ensure_response( array( 'status' => 'cancelled', 'bookingId' => (string) $booking->booking_id ) );
	}

	/** The verified view of an Events Manager booking, in the same shape as an EventPrime booking. */
	private function em_verified_booking_response( $booking_id, $email_hash, WP_REST_Request $request, $visitor_id, $conversation_id ) {
		$booking      = $this->em_booking( $booking_id );
		$stored_email = $booking ? $this->em_booking_email( $booking ) : '';
		if ( ! $booking || ! is_email( $stored_email ) || ! hash_equals( $email_hash, hash_hmac( 'sha256', strtolower( $stored_email ), wp_salt( 'auth' ) ) ) ) {
			return new WP_Error( 'impactone_booking_unavailable', __( 'Booking details are unavailable.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		try {
			$event = $booking->get_event();
			$lines = array();
			foreach ( $booking->get_tickets_bookings() as $ticket_bookings ) {
				$ticket  = $ticket_bookings->get_ticket();
				$lines[] = array(
					'name'     => sanitize_text_field( (string) $ticket->ticket_name ),
					'quantity' => (int) $ticket_bookings->get_spaces(),
					'price'    => (float) $ticket->get_price(),
					'subtotal' => (float) $ticket_bookings->get_price(),
				);
			}
			$total    = (float) $booking->get_price();
			$currency = strtoupper( sanitize_text_field( (string) em_get_option( 'dbem_bookings_currency' ) ) );
			$person   = $booking->get_person();
			$view     = array(
				'id'                => (string) $booking->booking_id,
				'eventTitle'        => $event && $event->event_id ? sanitize_text_field( (string) $event->event_name ) : __( 'Event booking', 'impactone-event-connector' ),
				'eventUrl'          => $event && $event->event_id ? esc_url_raw( (string) $event->get_permalink() ) : '',
				'bookingDate'       => (string) $this->normalize_datetime( strtotime( $booking->booking_date . ' UTC' ) ),
				'status'            => $this->em_booking_status( $booking ),
				'tickets'           => array_slice( $lines, 0, 30 ),
				'total'             => $total,
				'currency'          => $currency,
				'paymentStatus'     => $total > 0 ? '' : 'Free, no payment needed',
				'paymentMethod'     => '',
				'bookingDetailsUrl' => '',
			);
			$venue = $event && $event->event_id ? $this->em_venue( $event ) : null;
			if ( 'full' === $request->get_param( 'include' ) ) {
				$user = $person->ID ? get_userdata( $person->ID ) : false;
				$view = array_merge( $view, array(
					'eventStart'     => $event ? (string) $this->em_datetime( $event->start() ) : '',
					'eventEnd'       => $event ? (string) $this->em_datetime( $event->end() ) : '',
					'venue'          => $venue ? $venue['name'] : '',
					'bookingName'    => sanitize_text_field( (string) $person->get_name() ),
					'username'       => $user ? sanitize_text_field( $user->user_login ) : '',
					'email'          => $stored_email,
					'ticketsPrice'   => $total,
					'additionalFees' => 0,
					'offers'         => 0,
				) );
			}
			if ( '1' === $request->get_param( 'venueAddress' ) ) {
				$view['venueAddress'] = $venue ? $venue['address'] : '';
			}
			if ( '1' === $request->get_param( 'attendees' ) ) {
				// The free plugin keeps only the booker's name, not one name per ticket.
				$name              = sanitize_text_field( (string) $person->get_name() );
				$view['attendees'] = '' !== $name ? array( substr( $name, 0, 250 ) ) : array();
			}
			if ( '1' === $request->get_param( 'cancellable' ) ) {
				$view['cancellable'] = $this->can_cancel_em_booking( $booking );
				set_transient( $this->booking_cancel_key( $visitor_id, $conversation_id ), (int) $booking->booking_id, 10 * MINUTE_IN_SECONDS );
			}
		} catch ( Throwable $error ) {
			return new WP_Error( 'impactone_booking_unavailable', __( 'Booking details are unavailable.', 'impactone-event-connector' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( array( 'status' => 'verified', 'booking' => $view ) );
	}

	private function cached_response( $payload ) {
		$response = rest_ensure_response( $payload );
		if ( $response instanceof WP_REST_Response ) {
			$response->header( 'Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0' );
			$response->header( 'X-ImpactOne-Event-Schema', '1.0' );
		}
		return $response;
	}

	private function get_cache_key( $route, $query ) {
		$version = absint( get_option( self::CACHE_VERSION_OPTION, 1 ) );
		return 'ioec_' . md5( $route . '|' . $version . '|' . wp_json_encode( $query ) );
	}

	private function bump_cache_version() {
		$version = absint( get_option( self::CACHE_VERSION_OPTION, 1 ) );
		update_option( self::CACHE_VERSION_OPTION, $version + 1, false );
	}
}

ImpactOne_Event_Connector::instance();
