<?php
/**
 * Plugin Name: ContentRuns Form Recipient
 * Description: Sends the website forms (Contact Form 7, form 5) to hello@contentruns.com, copies the quiz answers to a Google Sheet and sends them to the n8n lead agent.
 * Version:     1.2.1
 * Requires PHP: 7.4
 * License:     GPL-2.0-or-later
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const CONTENTRUNS_FORM_ID = 5;
const CONTENTRUNS_FORM_TO = 'hello@contentruns.com';

// Overrides the "To" of the main mail (not the optional autoresponder, mail_2) for the site's form.
add_filter( 'wpcf7_mail_components', function ( $components, $form, $mail ) {
	if ( $form && (int) $form->id() === CONTENTRUNS_FORM_ID && $mail && $mail->name() === 'mail' ) {
		$components['recipient'] = CONTENTRUNS_FORM_TO;
	}
	return $components;
}, 10, 3 );

// Quiz answers (JSON in the "cr_data" field), cleaned: at most 20 keys, text values up to 300 characters.
// Lists (checkbox answers) stay lists unless $flat is true, in which case they become "a, b".
function contentruns_quiz_data( $flat ) {
	if ( empty( $_POST['cr_data'] ) ) {
		return null;
	}
	$data = json_decode( wp_unslash( (string) $_POST['cr_data'] ), true );
	if ( ! is_array( $data ) ) {
		return null;
	}
	$out = array();
	foreach ( array_slice( $data, 0, 20, true ) as $key => $value ) {
		if ( is_array( $value ) ) {
			$value = array_map( function ( $v ) { return mb_substr( sanitize_text_field( (string) $v ), 0, 300 ); }, array_slice( $value, 0, 20 ) );
			$value = $flat ? implode( ', ', $value ) : $value;
		} else {
			$value = mb_substr( sanitize_text_field( (string) $value ), 0, 300 );
		}
		$out[ sanitize_key( $key ) ] = $value;
	}
	return $out;
}

// After the email is sent: copy the quiz to Google Sheets (Apps Script web app) and send it to n8n.
// Both URLs, and the n8n token, are set in Settings > General. Each one is skipped when it is empty.
add_action( 'wpcf7_mail_sent', function ( $form ) {
	if ( ! $form || (int) $form->id() !== CONTENTRUNS_FORM_ID ) {
		return;
	}

	$sheets = (string) get_option( 'contentruns_sheets_url', '' );
	$row    = contentruns_quiz_data( true );
	if ( $row && strpos( $sheets, 'https://script.google.com/' ) === 0 ) {
		wp_remote_post( $sheets, array(
			'timeout' => 8,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'date' => gmdate( 'Y-m-d H:i' ) . ' UTC' ) + $row ),
		) );
	}

	$n8n   = (string) get_option( 'contentruns_n8n_url', '' );
	$token = (string) get_option( 'contentruns_n8n_token', '' );
	$lead  = contentruns_quiz_data( false );
	if ( $lead && $token !== '' && strpos( $n8n, 'https://' ) === 0 ) {
		$response = wp_remote_post( $n8n, array(
			'timeout' => 8,
			'headers' => array(
				'Content-Type' => 'application/json',
				'X-CR-Token'   => $token,
			),
			'body'    => wp_json_encode( $lead ),
		) );
		$result = is_wp_error( $response )
			? 'error: ' . $response->get_error_message()
			: 'HTTP ' . wp_remote_retrieve_response_code( $response ) . ' ' . mb_substr( wp_strip_all_tags( wp_remote_retrieve_body( $response ) ), 0, 120 );
	} else {
		$result = 'not sent: ' . ( ! $lead ? 'no quiz data in the form' : ( $token === '' ? 'token is empty' : 'URL must start with https://' ) );
	}
	update_option( 'contentruns_n8n_last', gmdate( 'Y-m-d H:i' ) . ' UTC: ' . $result, false );
} );

add_action( 'admin_init', function () {
	register_setting( 'general', 'contentruns_sheets_url', array(
		'type'              => 'string',
		'sanitize_callback' => 'esc_url_raw',
		'default'           => '',
	) );
	add_settings_field( 'contentruns_sheets_url', 'ContentRuns: Google Sheets', function () {
		printf(
			'<input type="url" class="regular-text code" name="contentruns_sheets_url" value="%s" placeholder="https://script.google.com/macros/s/.../exec"><p class="description">%s</p>',
			esc_attr( get_option( 'contentruns_sheets_url', '' ) ),
			esc_html( 'Apps Script web app URL. Each quiz answer is added as a row to that sheet.' )
		);
	}, 'general' );

	register_setting( 'general', 'contentruns_n8n_url', array(
		'type'              => 'string',
		'sanitize_callback' => 'esc_url_raw',
		'default'           => '',
	) );
	add_settings_field( 'contentruns_n8n_url', 'ContentRuns: n8n webhook', function () {
		printf(
			'<input type="url" class="regular-text code" name="contentruns_n8n_url" value="%s" placeholder="https://contentruns.app.n8n.cloud/webhook/..."><p class="description">%s</p>',
			esc_attr( get_option( 'contentruns_n8n_url', '' ) ),
			esc_html( 'Production URL of the n8n Webhook node. Each quiz answer is sent there as JSON.' )
		);
	}, 'general' );

	register_setting( 'general', 'contentruns_n8n_token', array(
		'type'              => 'string',
		'sanitize_callback' => 'sanitize_text_field',
		'default'           => '',
	) );
	add_settings_field( 'contentruns_n8n_token', 'ContentRuns: n8n token', function () {
		printf(
			'<input type="password" class="regular-text code" name="contentruns_n8n_token" value="%s" autocomplete="new-password"><p class="description">%s</p>',
			esc_attr( get_option( 'contentruns_n8n_token', '' ) ),
			esc_html( 'Sent in the X-CR-Token header. Must match the Header Auth credential of the n8n Webhook node.' )
		);
		printf(
			'<p class="description"><strong>%s</strong> %s</p>',
			esc_html( 'Last send to n8n:' ),
			esc_html( get_option( 'contentruns_n8n_last', 'nothing sent yet' ) )
		);
	}, 'general' );
} );
