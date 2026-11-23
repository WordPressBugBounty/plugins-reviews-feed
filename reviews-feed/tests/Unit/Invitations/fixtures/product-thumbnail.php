<?php

/**
 * Every product has a featured image. Loaded only in a separate test process.
 */

if (! function_exists('get_the_post_thumbnail_url')) {
	/**
	 * @param int    $post
	 * @param string $size
	 *
	 * @return string
	 */
	function get_the_post_thumbnail_url($post = 0, $size = 'post-thumbnail')
	{
		return 'https://shop.example/img/' . (int) $post . '.jpg';
	}
}
