<?php

namespace SmashBalloon\Reviews\Common\Builder;

/*
 * SBR_Feed_Saver_Manager calls class_exists() unqualified, so PHP resolves this namespaced double first. A class named
 * in $GLOBALS['sbr_test_absent_classes'] reads as missing, as the Pro classes do in the Free build; the rest pass through.
 */
if (!function_exists(__NAMESPACE__ . '\\class_exists')) {
	/**
	 * @param string $class_name
	 * @param bool   $autoload
	 * @return bool
	 */
	function class_exists($class_name, $autoload = true)
	{
		$absent = $GLOBALS['sbr_test_absent_classes'] ?? [];
		if (is_array($absent) && in_array(ltrim((string) $class_name, '\\'), $absent, true)) {
			return false;
		}

		return \class_exists($class_name, $autoload);
	}
}
