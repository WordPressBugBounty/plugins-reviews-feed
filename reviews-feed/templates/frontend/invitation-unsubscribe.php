<?php

/**
 * Reviews Feed — review invitation unsubscribe page (SBR-157), the design prototype's "Soft card"
 * look (p-unsubscribe, p-unsubscribed, p-unsubscribe-invalid). Shares sbr-review-form.css.
 *
 * @version 2.0 Reviews Feed by Smash Balloon
 *
 * @var array<string, mixed> $sbr_optout See OptOut::render().
 */

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\BuyerPage;

if (! defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

$sbr_optout_confirm = $sbr_optout['state'] === 'confirm';
$sbr_optout_invalid = $sbr_optout['state'] === 'invalid';

if ($sbr_optout_confirm) {
	$sbr_optout_title = __('Stop review invitations?', 'reviews-feed');
	$sbr_optout_lead  = __('You will no longer get emails asking you to review your purchases from this store.', 'reviews-feed');
} elseif ($sbr_optout['state'] === 'error') {
	$sbr_optout_title = __('We couldn’t unsubscribe you', 'reviews-feed');
	$sbr_optout_lead  = __('Something went wrong on our side and nothing was changed. Please open the link again in a few minutes.', 'reviews-feed');
} elseif ($sbr_optout['state'] === 'preview') {
	$sbr_optout_title = __('This is the unsubscribe page', 'reviews-feed');
	$sbr_optout_lead  = __('You opened it from a test email, so nothing was changed. In a real invitation, this link lets the buyer stop review emails from your store.', 'reviews-feed');
} elseif ($sbr_optout_invalid) {
	$sbr_optout_title = __('This link is incomplete', 'reviews-feed');
	$sbr_optout_lead  = __('Nothing was changed. Open the unsubscribe link from your email again, making sure the whole link is used.', 'reviews-feed');
} else {
	$sbr_optout_title = __('You’re unsubscribed', 'reviews-feed');
	$sbr_optout_lead  = __('You won’t get any more review invitations from this store. Order and shipping emails still arrive as usual.', 'reviews-feed');
}

$sbr_optout_icon = $sbr_optout_confirm ? 'mail' : ( $sbr_optout['state'] === 'done' ? 'check' : 'link' );
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo('charset'); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html($sbr_optout_title); ?> · <?php echo esc_html($sbr_optout['site_name']); ?></title>
	<?php foreach ($sbr_optout['styles'] as $sbr_optout_style) : ?>
		<link rel="stylesheet" href="<?php echo esc_url($sbr_optout_style); ?>"><?php // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Standalone document: no wp_head() by design. ?>
	<?php endforeach; ?>
</head>
<body class="sbr-rf" data-theme="<?php echo esc_attr(in_array($sbr_optout['theme'], array( 'dark', 'system' ), true) ? $sbr_optout['theme'] : 'light'); ?>">
<main class="sbr-rf-page" aria-labelledby="sbr-rf-heading">
	<?php BuyerPage::brand((string) $sbr_optout['site_name'], (string) ( $sbr_optout['site_icon'] ?? '' )); ?>
	<section class="sbr-rf-card sbr-rf-msg">
		<div class="sbr-rf-body">
			<span class="sbr-rf-badge<?php echo $sbr_optout_icon === 'check' ? '' : ' is-quiet'; ?>"><?php echo BuyerPage::icon($sbr_optout_icon); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG literal. ?></span>
			<h1 id="sbr-rf-heading" class="sbr-rf-title"><?php echo esc_html($sbr_optout_title); ?></h1>
			<p class="sbr-rf-lead"><?php echo esc_html($sbr_optout_lead); ?></p>
			<?php if ($sbr_optout_confirm) : ?>
				<div class="sbr-rf-msg-actions">
					<form method="post" action="<?php echo esc_url($sbr_optout['action_url']); ?>" class="sbr-rf-msg-form">
						<button class="sbr-rf-submit" type="submit"><?php esc_html_e('Unsubscribe', 'reviews-feed'); ?></button>
						<a class="sbr-rf-link" href="<?php echo esc_url((string) ( $sbr_optout['home_url'] ?? home_url('/') )); ?>"><?php esc_html_e('Keep getting them', 'reviews-feed'); ?></a>
					</form>
				</div>
			<?php endif; ?>
		</div>
	</section>
</main>
</body>
</html>
