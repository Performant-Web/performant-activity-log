<?php
/**
 * Copy diagnostics in Tools → Site Health → Info (CORE C8).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog;

/**
 * Adds one section to Site Health → Info, built from `Diagnostics::facts()` so it and the
 * plain-text block never drift. Hooked in the admin only; core applies `debug_information`
 * only on the Info tab, so the facts (and their queries) are built only there. Nothing is
 * private: the facts hold nothing personal. Core's capability (`view_site_health_checks`)
 * guards the screen; we add none.
 */
final class SiteHealth {

	/**
	 * The section's key in the Info tab.
	 */
	public const SECTION = 'performant-activity-log';

	/**
	 * Hook the section.
	 */
	public function hook(): void {
		add_filter( 'debug_information', array( $this, 'add_section' ) );
	}

	/**
	 * Add our section.
	 *
	 * @param mixed $info Core's sections.
	 * @return mixed
	 */
	public function add_section( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$info[ self::SECTION ] = array(
			'label'  => 'Performant Activity Log',
			'fields' => self::fields( Diagnostics::facts() ),
		);
		return $info;
	}

	/**
	 * Site Health fields from the facts. "Copy site info to clipboard" prints each field's key,
	 * not its label, so the key is the label in snake case, numbered where a label repeats
	 * (`plugin`, `plugin_2`).
	 *
	 * @param array<string, array<int, array{0: string, 1: string}>> $facts Diagnostics::facts().
	 * @return array<string, array{label: string, value: string}>
	 */
	private static function fields( array $facts ): array {
		$fields = array();
		foreach ( $facts as $section ) {
			foreach ( $section as $fact ) {
				$base = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( $fact[0] ) ), '_' );
				$key  = $base;
				for ( $n = 2; isset( $fields[ $key ] ); $n++ ) {
					$key = $base . '_' . $n;
				}
				$fields[ $key ] = array(
					'label' => $fact[0],
					'value' => $fact[1],
				);
			}
		}
		return $fields;
	}
}
