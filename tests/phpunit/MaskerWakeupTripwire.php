<?php
/**
 * Test helper for MaskerTest: a class that must never be unserialized.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

/**
 * Fails the test if PHP ever unserializes it.
 */
class Masker_Wakeup_Tripwire {

	/**
	 * Unserializing an instance is a masking bug.
	 *
	 * @throws \LogicException Always.
	 */
	public function __wakeup() {
		throw new \LogicException( 'Masker unserialized a value.' );
	}
}
