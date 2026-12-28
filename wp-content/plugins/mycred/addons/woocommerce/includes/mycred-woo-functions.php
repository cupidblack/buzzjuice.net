<?php

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'mycred_get_woocommerce_settings' ) ) :
	function mycred_get_woocommerce_settings( $module_name = '' ) {

		$settings = array();
		$defaults = mycred_get_addon_defaults( 'woocommerce' );
		$pref_woo = wp_parse_args( mycred_get_option( 'mycred_pref_woo' ), $defaults );

		if ( ! empty( $module_name ) ) {

			if ( ! empty( $pref_woo[ $module_name ] ) ) {
				
				$settings = $pref_woo[ $module_name ];

			}
		
		}
		else {

			$settings = $pref_woo;

		}

		return apply_filters( 'mycred_get_woocommerce_settings', $settings, $module_name, $pref_woo );

	}
endif;

if ( ! function_exists( 'mycred_woo_plus_gateway_active' ) ) :
	function mycred_woo_plus_gateway_active() {
		return class_exists( 'MyCRED_Woocommerce_Plus_Multi_Point_Type', false );
	}
endif;

if ( ! function_exists( 'mycred_woo_empty_block_extension_data' ) ) :
	function mycred_woo_empty_block_extension_data() {
		return array(
			'mycred_woo_total'         => '',
			'mycred_woo_total_label'   => '',
			'mycred_woo_balance'       => '',
			'mycred_woo_balance_label' => '',
			'payment_gateway'          => '',
		);
	}
endif;

if ( ! function_exists( 'mycred_woo_parse_gateway_text' ) ) :
	/**
	 * Replace myCred template tags in gateway labels shown on cart/checkout.
	 *
	 * @param string $text       Label or description.
	 * @param string $point_type Point type key.
	 * @return string
	 */
	function mycred_woo_parse_gateway_text( $text, $point_type = MYCRED_DEFAULT_TYPE_KEY ) {
		if ( ! is_string( $text ) || $text === '' ) {
			return $text;
		}

		if ( ! function_exists( 'mycred' ) ) {
			return $text;
		}

		$mycred = mycred( $point_type );
		if ( ! is_object( $mycred ) || ! method_exists( $mycred, 'template_tags_general' ) ) {
			return $text;
		}

		return $mycred->template_tags_general( $text );
	}
endif;

if ( ! function_exists( 'numberBetween' ) ) :
	function numberBetween( $min, $value, $max ) {
		
		if( $min <= $value && $value <= $max ) return false;

		return true;
		
	}
endif;