<?php

// sb-customizer's SB_Utils with is_production() answering false: the dev-server branch the shipped copy
// hardcodes away (app/V2/SB_Utils.php:69). Load it in a separate process, before anything autoloads the real one.

namespace Smashballoon\Customizer\V2;

final class SB_Utils
{
	/** @return array<string, string> */
	public static function get_icons()
	{
		return array();
	}

	/** @return bool */
	public static function is_production()
	{
		return false;
	}
}
