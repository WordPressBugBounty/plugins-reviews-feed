<?php

/**
 * Reviews Feed — first-party review page (SBR-157), the design prototype's "Soft card" look
 * (amanfromsolan/review-feed-invitations: p-review-form*, _src/buyer-looks.ts form() and msg()).
 *
 * A standalone document, so a theme cannot break it and it renders the same everywhere.
 * Styles: assets/css/sbr-review-form.css.
 *
 * @version 2.0 Reviews Feed by Smash Balloon
 *
 * @var array<string, mixed> $sbr_rf See ReviewFormEndpoint::output().
 */

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\BuyerPage;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\ReviewFormEndpoint;

if (! defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

$sbr_rf_state  = (string) $sbr_rf['state'];
$sbr_rf_values = is_array($sbr_rf['values']) ? $sbr_rf['values'] : array();
$sbr_rf_errors = is_array($sbr_rf['errors']) ? $sbr_rf['errors'] : array();
$sbr_rf_rating = isset($sbr_rf_values['rating']) ? (int) $sbr_rf_values['rating'] : 0;
$sbr_rf_name   = isset($sbr_rf_values['name']) ? (string) $sbr_rf_values['name'] : (string) $sbr_rf['name'];
$sbr_rf_words  = BuyerPage::rating_words();
$sbr_rf_first  = BuyerPage::first_name((string) $sbr_rf['name']);

// Each message page: its badge, whether the badge is the quiet grey one, and whether it offers the way back to the store.
$sbr_rf_messages = array(
	/* translators: %s: buyer's first name. */
	'thanks'  => array( $sbr_rf_first !== '' ? sprintf(__('Thank you, %s', 'reviews-feed'), $sbr_rf_first) : __('Thank you!', 'reviews-feed'), __('Your review was sent. It will appear once the store has had a look at it.', 'reviews-feed'), 'check', false, true ),
	'used'    => array( __('Already reviewed', 'reviews-feed'), __('This link has already been used to leave a review. Thank you!', 'reviews-feed'), 'check', true, true ),
	'expired' => array( __('This link has expired', 'reviews-feed'), __('Review links stay open for a limited time. Contact the store if you would still like to leave a review.', 'reviews-feed'), 'clock', true, true ),
	'invalid' => array( __('Link not found', 'reviews-feed'), __('This review link is not valid. Check that the whole link from your email was opened.', 'reviews-feed'), 'link', true, false ),
	'paused'  => array( __('Reviews are paused', 'reviews-feed'), __('This store is not collecting reviews right now. Your link still works, so please try again later.', 'reviews-feed'), 'pause', true, true ),
	// An older review holds this link's id (ReviewFormEndpoint::blocked_if_id_taken()): it never saves, so no "try again later".
	'blocked' => array( __('This link can’t take a review', 'reviews-feed'), __('This review link can no longer be used. Contact the store if you would still like to leave a review.', 'reviews-feed'), 'link', true, true ),
);

$sbr_rf_heading = $sbr_rf['item_name'] !== '' ? __('How was your order?', 'reviews-feed') : __('How was your purchase?', 'reviews-feed');
$sbr_rf_theme   = in_array($sbr_rf['theme'], array( 'dark', 'system' ), true) ? $sbr_rf['theme'] : 'light';
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo('charset'); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html($sbr_rf_state === 'ok' ? $sbr_rf_heading : $sbr_rf_messages[ $sbr_rf_state ][0]); ?> · <?php echo esc_html($sbr_rf['site_name']); ?></title>
	<?php foreach ($sbr_rf['styles'] as $sbr_rf_style) : ?>
		<link rel="stylesheet" href="<?php echo esc_url($sbr_rf_style); ?>"><?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Standalone document: no wp_head() by design. ?>
	<?php endforeach; ?>
</head>
<body class="sbr-rf" data-theme="<?php echo esc_attr($sbr_rf_theme); ?>">
<main class="sbr-rf-page" aria-labelledby="sbr-rf-heading">
	<?php BuyerPage::brand((string) $sbr_rf['site_name'], (string) $sbr_rf['site_icon']); ?>

	<?php if ($sbr_rf_state !== 'ok') : ?>
		<?php $sbr_rf_msg = $sbr_rf_messages[ $sbr_rf_state ]; ?>
		<section class="sbr-rf-card sbr-rf-msg">
			<div class="sbr-rf-body">
				<span class="sbr-rf-badge<?php echo $sbr_rf_msg[3] ? ' is-quiet' : ''; ?>"><?php echo BuyerPage::icon($sbr_rf_msg[2]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG literal. ?></span>
				<?php if ($sbr_rf_state === 'thanks' && $sbr_rf_rating > 0) : ?>
					<?php /* translators: %d: rating, 1-5. */ ?>
					<div class="sbr-rf-given" role="img" aria-label="<?php echo esc_attr(sprintf(__('You rated it %d out of 5', 'reviews-feed'), $sbr_rf_rating)); ?>">
						<?php echo str_repeat(BuyerPage::STAR, $sbr_rf_rating); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG literal. ?>
					</div>
				<?php endif; ?>
				<h1 id="sbr-rf-heading" class="sbr-rf-title"><?php echo esc_html($sbr_rf_msg[0]); ?></h1>
				<p class="sbr-rf-lead"><?php echo esc_html($sbr_rf_msg[1]); ?></p>
				<?php if ($sbr_rf_msg[4]) : ?>
					<div class="sbr-rf-msg-actions"><a class="sbr-rf-submit" href="<?php echo esc_url($sbr_rf['home_url']); ?>"><?php esc_html_e('Back to the store', 'reviews-feed'); ?></a></div>
				<?php endif; ?>
			</div>
		</section>
	<?php else : ?>
		<section class="sbr-rf-card">
			<?php
			$sbr_rf_items = isset($sbr_rf['items']) && is_array($sbr_rf['items']) ? $sbr_rf['items'] : array();
			$sbr_rf_count = count($sbr_rf_items);
			/* translators: 1: item's position, 2: how many items the order has. */
			$sbr_rf_of = static function ($n) use ($sbr_rf_count) {
				return sprintf(__('%1$d of %2$d items', 'reviews-feed'), $n, $sbr_rf_count);
			};
	?>
			<?php if ($sbr_rf_count > 1) : ?>
				<?php
				$sbr_rf_pick = 0;
				foreach ($sbr_rf_items as $sbr_rf_n => $sbr_rf_item) {
					if ((int) $sbr_rf_item['id'] === (int) $sbr_rf['item_id']) {
						$sbr_rf_pick = $sbr_rf_n;
					}
				}
				$sbr_rf_current = $sbr_rf_items[ $sbr_rf_pick ];
				?>
				<?php // Several items (p-review-form-items): the product row opens the order's items; the pick is posted as product_id. ?>
				<div class="sbr-rf-product sbr-rf-items">
					<button type="button" class="sbr-rf-items-btn" aria-expanded="false" aria-controls="sbr-rf-items-list">
						<?php $sbr_rf_cur_img = $sbr_rf_current['image'] !== '' ? $sbr_rf_current['image'] : (string) $sbr_rf['site_icon']; ?>
						<?php // Always there, hidden without a picture: switching to an item that has one shows it. ?>
						<img<?php echo $sbr_rf_cur_img !== '' ? ' src="' . esc_url($sbr_rf_cur_img) . '"' : ' hidden'; ?> alt="" width="64" height="64">
						<span class="sbr-rf-items-text">
							<span class="sbr-rf-eyebrow"><?php echo esc_html($sbr_rf_of($sbr_rf_pick + 1)); ?></span>
							<strong><span class="sbr-rf-sr"><?php esc_html_e('Reviewing:', 'reviews-feed'); ?> </span><span class="sbr-rf-items-name"><?php echo esc_html($sbr_rf_current['name']); ?></span></strong>
							<span class="sbr-rf-sr">. <?php esc_html_e('Change item', 'reviews-feed'); ?></span>
						</span>
						<span class="sbr-rf-items-chev"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="m6 9 6 6 6-6"/></svg></span>
					</button>
					<fieldset class="sbr-rf-items-list" id="sbr-rf-items-list" hidden>
						<legend class="sbr-rf-sr"><?php esc_html_e('Which item are you reviewing?', 'reviews-feed'); ?></legend>
						<?php foreach ($sbr_rf_items as $sbr_rf_n => $sbr_rf_item) : ?>
							<?php $sbr_rf_img = $sbr_rf_item['image'] !== '' ? $sbr_rf_item['image'] : (string) $sbr_rf['site_icon']; ?>
							<label class="sbr-rf-item">
								<input type="radio" name="product_id" value="<?php echo (int) $sbr_rf_item['id']; ?>" form="sbr-rf-form" <?php checked($sbr_rf_n, $sbr_rf_pick); ?> data-name="<?php echo esc_attr($sbr_rf_item['name']); ?>" data-img="<?php echo esc_url($sbr_rf_img); ?>" data-of="<?php echo esc_attr($sbr_rf_of($sbr_rf_n + 1)); ?>">
								<?php if ($sbr_rf_img !== '') : ?>
									<img src="<?php echo esc_url($sbr_rf_img); ?>" alt="" width="40" height="40">
								<?php endif; ?>
								<span class="sbr-rf-item-name"><?php echo esc_html($sbr_rf_item['name']); ?></span>
								<span class="sbr-rf-item-check"><?php echo BuyerPage::icon('check'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG literal. ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				</div>
			<?php elseif ($sbr_rf['item_name'] !== '') : ?>
				<div class="sbr-rf-product">
					<?php // No product picture (the preview's sample item, say): the site icon stands in, as in the switcher. ?>
					<?php $sbr_rf_one_img = $sbr_rf['item_image'] !== '' ? $sbr_rf['item_image'] : (string) ( $sbr_rf['site_icon'] ?? '' ); ?>
					<?php if ($sbr_rf_one_img !== '') : ?>
						<img src="<?php echo esc_url($sbr_rf_one_img); ?>" alt="" width="64" height="64">
					<?php endif; ?>
					<div>
						<?php if (! empty($sbr_rf['preview']) && empty($sbr_rf['inline'])) : ?>
							<span class="sbr-rf-eyebrow"><?php esc_html_e('Product name and image', 'reviews-feed'); ?></span>
						<?php elseif ($sbr_rf['ordered'] !== '') : ?>
							<span class="sbr-rf-eyebrow"><?php echo esc_html($sbr_rf['ordered']); ?></span>
						<?php endif; ?>
						<strong><?php echo esc_html($sbr_rf['item_name']); ?></strong>
					</div>
				</div>
			<?php endif; ?>
			<div class="sbr-rf-body">
				<h1 id="sbr-rf-heading" class="sbr-rf-title"><?php echo esc_html($sbr_rf_heading); ?></h1>
				<p class="sbr-rf-lead"><?php esc_html_e('Your review helps other people decide. It takes about a minute.', 'reviews-feed'); ?></p>

				<?php if (isset($sbr_rf_errors['form'])) : ?>
					<?php // The preview's note is information, not an error: a polite status, as in the prototype. ?>
					<p class="sbr-rf-alert<?php echo ! empty($sbr_rf['preview']) ? ' is-info' : ''; ?>" role="<?php echo ! empty($sbr_rf['preview']) ? 'status' : 'alert'; ?>"><?php echo esc_html($sbr_rf_errors['form']); ?></p>
				<?php endif; ?>

				<?php // Setup's inline preview looks live (a working Submit, as the prototype) but never posts. ?>
				<form class="sbr-rf-form" id="sbr-rf-form" method="post" action="<?php echo esc_url($sbr_rf['action_url']); ?>" novalidate<?php echo ! empty($sbr_rf['inline']) ? ' onsubmit="return false"' : ''; ?>>
					<input type="hidden" name="action" value="<?php echo esc_attr($sbr_rf['action']); ?>">
					<input type="hidden" name="token" value="<?php echo esc_attr($sbr_rf['token']); ?>">
					<input type="hidden" name="_sbr_nonce" value="<?php echo esc_attr($sbr_rf['nonce']); ?>">

					<fieldset class="sbr-rf-field sbr-rf-rating<?php echo isset($sbr_rf_errors['rating']) ? ' has-error' : ''; ?>"<?php echo isset($sbr_rf_errors['rating']) ? ' aria-describedby="sbr-rf-rating-error"' : ''; ?>>
						<legend class="sbr-rf-label"><?php esc_html_e('Your rating', 'reviews-feed'); ?></legend>
						<div class="sbr-rf-rating-row">
							<div class="sbr-rf-stars">
								<?php for ($sbr_rf_i = 5; $sbr_rf_i >= 1; $sbr_rf_i--) : ?>
									<input class="sbr-rf-star-input" type="radio" id="sbr-rf-star-<?php echo (int) $sbr_rf_i; ?>" name="rating" value="<?php echo (int) $sbr_rf_i; ?>" <?php checked($sbr_rf_rating, $sbr_rf_i); ?> required>
									<label class="sbr-rf-star" for="sbr-rf-star-<?php echo (int) $sbr_rf_i; ?>">
										<span class="sbr-rf-sr">
											<?php
											/* translators: 1: number of stars, 1-5; 2: its word, e.g. Excellent. */
											echo esc_html(sprintf(_n('%1$d star, %2$s', '%1$d stars, %2$s', $sbr_rf_i, 'reviews-feed'), $sbr_rf_i, $sbr_rf_words[ $sbr_rf_i ]));
											?>
										</span>
										<span class="sbr-rf-num" aria-hidden="true"><?php echo (int) $sbr_rf_i; ?></span>
										<span class="sbr-rf-word" aria-hidden="true"><?php echo esc_html($sbr_rf_words[ $sbr_rf_i ]); ?></span>
										<?php echo BuyerPage::STAR; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG literal. ?>
									</label>
								<?php endfor; ?>
							</div>
							<?php // The words come from here, translated, rather than from the stylesheet (sbr-review-form.css .sbr-rf-hint). ?>
							<span class="sbr-rf-hint" aria-hidden="true" data-none="<?php esc_attr_e('Tap a star', 'reviews-feed'); ?>"<?php foreach ($sbr_rf_words as $sbr_rf_n => $sbr_rf_word) :
								?> data-r<?php echo (int) $sbr_rf_n; ?>="<?php echo esc_attr($sbr_rf_word); ?>"<?php
																					endforeach; ?>></span>
						</div>
						<?php if (isset($sbr_rf_errors['rating'])) : ?>
							<p id="sbr-rf-rating-error" class="sbr-rf-error"><?php echo esc_html($sbr_rf_errors['rating']); ?></p>
						<?php endif; ?>
					</fieldset>

					<?php
					$sbr_rf_fields = array(
						// Limits from the endpoint's own validation, so the browser and the server can't disagree.
						'title' => array( __('Title', 'reviews-feed'), 'input', ReviewFormEndpoint::TITLE_MAX, __('Sum it up in a few words', 'reviews-feed') ),
						'text'  => array( __('Your review', 'reviews-feed'), 'textarea', ReviewFormEndpoint::TEXT_MAX, __('What did you like or not like?', 'reviews-feed') ),
						'name'  => array( __('Name shown with your review', 'reviews-feed'), 'input', ReviewFormEndpoint::NAME_MAX, '' ),
					);
					foreach ($sbr_rf_fields as $sbr_rf_key => $sbr_rf_field) :
						$sbr_rf_value = $sbr_rf_key === 'name' ? $sbr_rf_name : ( isset($sbr_rf_values[ $sbr_rf_key ]) ? (string) $sbr_rf_values[ $sbr_rf_key ] : '' );
						$sbr_rf_err   = isset($sbr_rf_errors[ $sbr_rf_key ]) ? $sbr_rf_errors[ $sbr_rf_key ] : '';
						$sbr_rf_attrs = sprintf(
							'id="sbr-rf-%1$s" name="sbr_%1$s" maxlength="%2$d"%3$s%4$s%5$s',
							esc_attr($sbr_rf_key),
							(int) $sbr_rf_field[2],
							$sbr_rf_field[3] !== '' ? ' placeholder="' . esc_attr($sbr_rf_field[3]) . '"' : '',
							$sbr_rf_key === 'title' ? '' : ' required',
							$sbr_rf_err !== '' ? ' aria-invalid="true" aria-describedby="sbr-rf-' . esc_attr($sbr_rf_key) . '-error"' : ''
						);
						?>
						<div class="sbr-rf-field<?php echo $sbr_rf_err !== '' ? ' has-error' : ''; ?>">
							<label class="sbr-rf-label" for="sbr-rf-<?php echo esc_attr($sbr_rf_key); ?>"><?php echo esc_html($sbr_rf_field[0]); ?><?php if ($sbr_rf_key === 'title') :
								?> <small><?php esc_html_e('(optional)', 'reviews-feed'); ?></small><?php
																	endif; ?></label>
							<?php if ($sbr_rf_field[1] === 'textarea') : ?>
								<textarea class="sbr-rf-control" rows="5" <?php echo $sbr_rf_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built above from escaped parts. ?>><?php echo esc_textarea($sbr_rf_value); ?></textarea>
							<?php else : ?>
								<input class="sbr-rf-control" type="text" value="<?php echo esc_attr($sbr_rf_value); ?>" <?php echo $sbr_rf_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built above from escaped parts. ?>>
							<?php endif; ?>
							<?php if ($sbr_rf_err !== '') : ?>
								<p id="sbr-rf-<?php echo esc_attr($sbr_rf_key); ?>-error" class="sbr-rf-error"><?php echo esc_html($sbr_rf_err); ?></p>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>

					<div class="sbr-rf-trap" aria-hidden="true">
						<?php // A non-semantic name: autofill fills fields called "website", which would discard a real review. ?>
						<label for="sbr-rf-hp"><?php esc_html_e('Leave this empty', 'reviews-feed'); ?></label>
						<input type="text" id="sbr-rf-hp" name="sbr_rf_hp" tabindex="-1" autocomplete="off">
					</div>

					<button class="sbr-rf-submit" type="submit"<?php disabled(! empty($sbr_rf['preview']) && empty($sbr_rf['inline'])); ?>><?php esc_html_e('Submit review', 'reviews-feed'); ?></button>
					<p class="sbr-rf-note"><?php esc_html_e('Your email address is never shown with your review.', 'reviews-feed'); ?></p>
				</form>
			</div>
		</section>
	<?php endif; ?>
</main>
<?php if ($sbr_rf_state === 'ok') : ?>
<script>
// The item switcher: tapping an item (or Enter on it) picks it and closes the list; arrows move the pick; Esc closes.
(function () {
	var w = document.querySelector('.sbr-rf-items');
	if (!w) { return; }
	var b = w.querySelector('.sbr-rf-items-btn'), l = w.querySelector('.sbr-rf-items-list'), im = b.querySelector('img'), nm = b.querySelector('.sbr-rf-items-name'), of = b.querySelector('.sbr-rf-eyebrow'), nav = false;
	function set(open, focus) { b.setAttribute('aria-expanded', String(open)); l.hidden = !open; if (open) { (l.querySelector(':checked') || l.querySelector('input')).focus(); } else if (focus) { b.focus(); } }
	b.addEventListener('click', function () { set(b.getAttribute('aria-expanded') !== 'true'); });
	l.addEventListener('change', function (e) { var r = e.target, src = r.getAttribute('data-img'); im.hidden = !src; if (src) { im.src = src; } else { im.removeAttribute('src'); } nm.textContent = r.getAttribute('data-name'); of.textContent = r.getAttribute('data-of'); });
	l.addEventListener('keydown', function (e) {
		if (/^Arrow/.test(e.key)) { nav = true; setTimeout(function () { nav = false; }, 0); }
		else if (e.key === 'Enter') { e.preventDefault(); e.target.checked = true; e.target.dispatchEvent(new Event('change', { bubbles: true })); set(false, true); }
		else if (e.key === 'Escape') { e.preventDefault(); set(false, true); }
	});
	l.addEventListener('click', function (e) { if (e.target.tagName !== 'INPUT' || nav) { return; } set(false, true); });
})();
// A star tapped in the email arrives as #rating=N and is picked here.
(function () {
	var m = /rating=([1-5])/.exec(location.hash);
	var r = m && document.getElementById('sbr-rf-star-' + m[1]);
	if (r && !document.querySelector('.sbr-rf-star-input:checked')) { r.checked = true; }
})();
// After a submit the server refused, the keyboard and screen reader start at the first field to fix.
(function () {
	var bad = document.querySelector('.sbr-rf-field.has-error input:not([type=hidden]), .sbr-rf-field.has-error textarea, .sbr-rf-field.has-error select');
	if (bad) { bad.focus(); }
})();
// A fixed field drops its server error as soon as it is edited; the server still validates.
document.querySelectorAll('.sbr-rf-field.has-error').forEach(function (field) {
	field.addEventListener('input', function () {
		field.classList.remove('has-error');
		field.querySelectorAll('.sbr-rf-error').forEach(function (n) { n.remove(); });
		field.querySelectorAll('[aria-invalid]').forEach(function (n) { n.removeAttribute('aria-invalid'); });
		// The error element is gone, so nothing may still point at it (the rating fieldset holds it itself).
		[ field ].concat( Array.prototype.slice.call( field.querySelectorAll('[aria-describedby]') ) ).forEach(function (n) { n.removeAttribute('aria-describedby'); });
	}, { once: true });
});
</script>
<?php endif; ?>
</body>
</html>
