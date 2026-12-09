<?php
/**
 * Ashbi UI kit: the shared list of looks and corner options (1.1.0).
 *
 * Built for one plugin by kit/build.js: "ashbsb" is the plugin's prefix and
 * "ashbi-subscriptions" its text domain, so the labels translate with the plugin and
 * two Ashbi plugins on one site never share these functions.
 *
 * Every setting, block, widget, shortcode and Studio reads this list. To add
 * a look, add it here and in front.css, then rebuild every plugin's kit.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'ashbsb_kit_looks' ) ) {
	/**
	 * Every look, in display order.
	 *
	 * @return array<string, array{label: string, hint: string}>
	 */
	function ashbsb_kit_looks() {
		return array(
			'minimal'   => array( 'label' => __( 'Minimal', 'ashbi-subscriptions' ), 'hint' => __( 'Hairlines, no shadow', 'ashbi-subscriptions' ) ),
			'editorial' => array( 'label' => __( 'Editorial', 'ashbi-subscriptions' ), 'hint' => __( 'Big type, rules', 'ashbi-subscriptions' ) ),
			'bold'      => array( 'label' => __( 'Bold', 'ashbi-subscriptions' ), 'hint' => __( 'Accent cards', 'ashbi-subscriptions' ) ),
			'glass'     => array( 'label' => __( 'Glass', 'ashbi-subscriptions' ), 'hint' => __( 'Soft, layered', 'ashbi-subscriptions' ) ),
			'glow'      => array( 'label' => __( 'Glow', 'ashbi-subscriptions' ), 'hint' => __( 'Deep surfaces, soft light', 'ashbi-subscriptions' ) ),
			'brutal'    => array( 'label' => __( 'Brutal', 'ashbi-subscriptions' ), 'hint' => __( 'Thick lines, hard shadow', 'ashbi-subscriptions' ) ),
			'aura'      => array( 'label' => __( 'Aura', 'ashbi-subscriptions' ), 'hint' => __( 'Soft colour, round corners', 'ashbi-subscriptions' ) ),
		);
	}
}

if ( ! function_exists( 'ashbsb_kit_corners' ) ) {
	/**
	 * Corner options. The empty value keeps the look's own corners.
	 *
	 * @return array<string, string>
	 */
	function ashbsb_kit_corners() {
		return array(
			''      => __( 'Look default', 'ashbi-subscriptions' ),
			'sharp' => __( 'Sharp', 'ashbi-subscriptions' ),
			'soft'  => __( 'Soft', 'ashbi-subscriptions' ),
			'round' => __( 'Round', 'ashbi-subscriptions' ),
		);
	}
}

if ( ! function_exists( 'ashbsb_kit_sanitize_look' ) ) {
	/**
	 * A known look, or the fallback.
	 *
	 * @param mixed  $value    Raw value.
	 * @param string $fallback Returned for anything unknown (may be '').
	 * @return string
	 */
	function ashbsb_kit_sanitize_look( $value, $fallback = 'minimal' ) {
		return is_string( $value ) && '' !== $value && array_key_exists( $value, ashbsb_kit_looks() ) ? $value : $fallback;
	}
}

if ( ! function_exists( 'ashbsb_kit_sanitize_corners' ) ) {
	/**
	 * A known corner option, or '' (look default).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	function ashbsb_kit_sanitize_corners( $value ) {
		return is_string( $value ) && array_key_exists( $value, ashbsb_kit_corners() ) ? $value : '';
	}
}

if ( ! function_exists( 'ashbsb_kit_options' ) ) {
	/**
	 * The list as [ value, label, hint ] rows, for Studio, blocks and widgets.
	 *
	 * @param string $kind 'looks' or 'corners'.
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	function ashbsb_kit_options( $kind ) {
		$rows = array();
		if ( 'corners' === $kind ) {
			foreach ( ashbsb_kit_corners() as $value => $label ) {
				$rows[] = array( (string) $value, $label, '' );
			}
			return $rows;
		}
		foreach ( ashbsb_kit_looks() as $value => $look ) {
			$rows[] = array( $value, $look['label'], $look['hint'] );
		}
		return $rows;
	}
}
