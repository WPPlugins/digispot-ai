<?php
/**
 * Role-editor plugins: show Digispot's two capabilities as a "Digispot AI"
 * group in Members and User Role Editor, instead of an unlabelled custom cap.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Plugin_Compat {

	const GROUP_ID = 'digispot-ai';

	/** User Role Editor group ids use underscores. */
	const URE_GROUP_ID = 'digispot_ai';

	public static function init(): void {
		add_action( 'members_register_cap_groups', array( __CLASS__, 'members_group' ) );
		add_action( 'members_register_caps', array( __CLASS__, 'members_caps' ) );
		add_filter( 'ure_capabilities_groups_tree', array( __CLASS__, 'ure_groups' ) );
		add_filter( 'ure_custom_capability_groups', array( __CLASS__, 'ure_cap_groups' ), 10, 2 );
	}

	/** Capability => label. */
	public static function caps(): array {
		return array(
			Digispot_Role_Manager::CAP_SEO      => __( 'Use SEO tools', 'digispot-ai' ),
			Digispot_Role_Manager::CAP_SETTINGS => __( 'Change Digispot settings', 'digispot-ai' ),
		);
	}

	public static function members_group(): void {
		if ( ! function_exists( 'members_register_cap_group' ) ) {
			return;
		}
		members_register_cap_group(
			self::GROUP_ID,
			array(
				'label'    => __( 'Digispot AI', 'digispot-ai' ),
				'caps'     => array(),
				'icon'     => 'dashicons-search',
				'priority' => 30,
			)
		);
	}

	public static function members_caps(): void {
		if ( ! function_exists( 'members_register_cap' ) ) {
			return;
		}
		foreach ( self::caps() as $cap => $label ) {
			members_register_cap(
				$cap,
				array(
					'label' => $label,
					'group' => self::GROUP_ID,
				)
			);
		}
	}

	/**
	 * @param mixed $groups URE group tree.
	 * @return mixed
	 */
	public static function ure_groups( $groups ) {
		if ( is_array( $groups ) ) {
			$groups[ self::URE_GROUP_ID ] = array(
				'caption' => esc_html__( 'Digispot AI', 'digispot-ai' ),
				'parent'  => 'custom',
				'level'   => 2,
			);
		}
		return $groups;
	}

	/**
	 * @param mixed  $groups Groups the capability belongs to.
	 * @param string $cap_id Capability.
	 * @return mixed
	 */
	public static function ure_cap_groups( $groups, $cap_id ) {
		if ( is_array( $groups ) && array_key_exists( (string) $cap_id, self::caps() ) ) {
			$groups[] = self::URE_GROUP_ID;
		}
		return $groups;
	}
}
