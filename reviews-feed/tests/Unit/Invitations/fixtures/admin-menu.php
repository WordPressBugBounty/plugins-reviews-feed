<?php

/**
 * add_submenu_page(), recording each item in $GLOBALS['sbr_test_submenus'] so a test can read
 * what the menu would show.
 */

if (! function_exists('add_submenu_page')) {
	/**
	 * @return string
	 */
	function add_submenu_page($parent, $page_title, $menu_title, $capability, $slug, $callback = '', $position = null)
	{
		$GLOBALS['sbr_test_submenus'][ $slug ] = array(
			'parent' => $parent,
			'title'  => $menu_title,
		);

		return 'reviews-feed_page_' . $slug;
	}
}
