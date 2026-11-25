<?php

/**
 * Reviews Feed — Trust Badge, medal style (SBR-163)
 *
 * The tall one: value, stars, count and platform marks stacked and centred.
 * Ported from the design rock's badge-builder-v3.html.
 *
 * @version 1.0 Reviews Feed by Smash Balloon
 *
 * @var array $sbr_badge        Prepared view data.
 * @var float $sbr_badge_rating Rating the star row draws.
 */

if (! defined('ABSPATH')) {
	exit; // Exit if accessed directly
}


// Fills every key the shapes and their partials read, so a partial payload
// renders an empty shell instead of PHP 8 warnings printed into the page.
include __DIR__ . '/tb-view-defaults.php';

?>
<div class="<?php echo esc_attr($sbr_badge['classes']); ?>" data-theme="<?php echo esc_attr($sbr_badge['theme']); ?>" data-logos="<?php echo esc_attr($sbr_badge['logos_attr']); ?>"<?php echo ! empty($sbr_badge['is_placeholder']) ? ' data-placeholder="1"' : ''; ?><?php echo $sbr_badge['style'] !== '' ? ' style="' . esc_attr($sbr_badge['style']) . '"' : ''; ?>>
	<div class="sbr-tb-main">
		<?php if ($sbr_badge['show_rating']) { ?>
			<span class="sbr-tb-val"><?php echo esc_html($sbr_badge['rating_label']); ?></span>
		<?php } ?>

		<?php
		if ($sbr_badge['show_stars']) {
			include __DIR__ . '/stars.php';
		}
		?>

		<?php $sbr_badge_count_shown = $sbr_badge['show_count'] && $sbr_badge['is_rated']; ?>
		<?php if ($sbr_badge_count_shown) { ?>
			<span class="sbr-tb-cnt"><?php echo esc_html($sbr_badge['count_on_label']); ?></span>
		<?php } ?>

		<?php
		if ($sbr_badge['show_logos']) {
			// "N reviews on Google" already says the platform; naming the mark too reads it twice.
			$sbr_badge_logos_named_in_text = $sbr_badge_count_shown && ! empty($sbr_badge['count_names_platform']);
			include __DIR__ . '/logos.php';
		}
		?>
	</div>

	<?php include __DIR__ . '/tb-footer.php'; ?>
</div>
