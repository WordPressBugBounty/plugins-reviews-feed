<?php

/**
 * Review invitation email (SBR-157), the design prototype's "Soft card" look
 * (amanfromsolan/review-feed-invitations: p-email, _src/buyer-looks.ts email() look "b").
 *
 * Built for inboxes: tables, inline styles, web-safe fonts, images with width and height, a
 * hidden preheader and a light-only colour scheme so clients don't invert it. The palette is the
 * prototype's literal neutrals (the token set has none; CSS variables don't survive email clients).
 * Each star is its own link, so one tap opens the form with that rating picked (#rating=N).
 *
 * Variables in scope, escaped here at the sink: $greeting, $intro, $cta_label, $target_url,
 * $item_name, $item_more, $rate_suffix, $item_image, $ordered, $logo_url, $preheader, $site_name, $optout_url, $products.
 *
 * $products lists an order's products when each has its own review page (several WooCommerce products or EDD
 * downloads): every product gets its own link, and the single item card, stars and button give way to the list.
 *
 * @var string $greeting
 * @var string $intro
 * @var string $cta_label
 * @var string $target_url
 * @var string $item_name
 * @var int    $item_more
 * @var string $rate_suffix
 * @var string $item_image
 * @var string $ordered
 * @var string $logo_url
 * @var string $preheader
 * @var string $site_name
 * @var string $optout_url
 * @var string $subject
 * @var array<int, array{id: int, name: string, url: string, image: string}> $products
 */

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\BuyerPage;

if (! defined('ABSPATH')) {
	exit;
}

$sbr_mail_ink    = '#18181b';
$sbr_mail_muted  = '#71717a';
$sbr_mail_body   = '#52525b';
$sbr_mail_canvas = '#f4f4f5';
$sbr_mail_font   = 'Helvetica, Arial, sans-serif';
// The site's own scheme: from WP-CLI or a system cron plugin_dir_url() can answer http:// on an https site.
$sbr_mail_star   = set_url_scheme(trailingslashit(SBR_PLUGIN_URL) . 'assets/images/invitations/star.png', (string) wp_parse_url(home_url(), PHP_URL_SCHEME));
$sbr_mail_words  = BuyerPage::rating_words();
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr(get_bloginfo('language')); ?>" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
	<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="x-apple-disable-message-reformatting">
	<meta name="color-scheme" content="light">
	<meta name="supported-color-schemes" content="light">
	<title><?php echo esc_html($subject); ?></title>
	<!--[if mso]><noscript><xml><o:OfficeDocumentSettings><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml></noscript><![endif]-->
	<style>
		body { margin:0 !important; padding:0 !important; width:100% !important; }
		a[x-apple-data-detectors] { color:inherit !important; text-decoration:none !important; }
		@media (max-width:600px) {
			.px { padding-left:24px !important; padding-right:24px !important; }
			.h1 { font-size:26px !important; line-height:32px !important; }
			.wrap { padding:16px 8px !important; }
		}
	</style>
</head>
<body style="margin:0;padding:0;background:<?php echo esc_attr($sbr_mail_canvas); ?>;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
<div style="display:none;max-height:0;max-width:0;overflow:hidden;opacity:0;mso-hide:all;font-size:1px;line-height:1px;color:<?php echo esc_attr($sbr_mail_canvas); ?>;"><?php echo esc_html($preheader); ?>&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;&#847;&zwnj;&nbsp;</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="<?php echo esc_attr($sbr_mail_canvas); ?>" style="background:<?php echo esc_attr($sbr_mail_canvas); ?>;">
	<tr>
		<td align="center" class="wrap" style="padding:40px 12px;">
			<?php // Outlook desktop ignores max-width: a fixed 600px table holds the card there (prototype emailShell). ?>
			<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#ffffff;border-radius:24px;">
				<?php if ($logo_url !== '') : ?>
				<tr><td class="px" align="center" style="padding:40px 40px 0;"><img src="<?php echo esc_url($logo_url); ?>" width="44" height="44" alt="" style="display:block;width:44px;height:44px;border:0;outline:none;border-radius:11px;"></td></tr>
				<?php endif; ?>
				<tr><td class="px" align="center" style="padding:<?php echo $logo_url !== '' ? '10px' : '40px'; ?> 40px 0;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:14px;font-weight:bold;color:<?php echo esc_attr($sbr_mail_ink); ?>;"><?php echo esc_html($site_name); ?></td></tr>
				<tr><td class="px h1" align="center" style="padding:28px 40px 0;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:28px;line-height:34px;font-weight:bold;letter-spacing:-0.3px;color:<?php echo esc_attr($sbr_mail_ink); ?>;"><?php echo esc_html($greeting); ?></td></tr>
				<tr><td class="px" align="center" style="padding:12px 48px 0;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:16px;line-height:25px;color:<?php echo esc_attr($sbr_mail_body); ?>;"><?php echo nl2br(esc_html($intro)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html() first; nl2br() only adds <br />, for the Message textarea's line breaks. ?></td></tr>
				<?php if ($products !== array()) : ?>
				<tr>
					<td class="px" style="padding:28px 40px 40px;">
						<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="<?php echo esc_attr($sbr_mail_canvas); ?>" style="background:<?php echo esc_attr($sbr_mail_canvas); ?>;border-radius:16px;">
							<?php if ($ordered !== '') : ?>
							<tr><td style="padding:14px 12px 2px;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:14px;line-height:20px;color:<?php echo esc_attr($sbr_mail_muted); ?>;"><?php echo esc_html($ordered); ?></td></tr>
							<?php endif; ?>
							<?php foreach ($products as $sbr_mail_i => $sbr_mail_product) : ?>
							<tr>
								<td style="padding:<?php echo $sbr_mail_i === 0 && $ordered !== '' ? '8px' : '12px'; ?> 12px 12px;<?php echo $sbr_mail_i > 0 ? 'border-top:1px solid #e4e4e7;' : ''; ?>">
									<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
										<tr>
											<?php if ($sbr_mail_product['image'] !== '') : ?>
											<td width="60" valign="top" style="padding:0 12px 0 0;"><img src="<?php echo esc_url($sbr_mail_product['image']); ?>" width="48" height="48" alt="<?php echo esc_attr($sbr_mail_product['name']); ?>" style="display:block;width:48px;height:48px;border:0;outline:none;border-radius:10px;"></td>
											<?php endif; ?>
											<td valign="middle" style="font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:15px;line-height:21px;color:<?php echo esc_attr($sbr_mail_ink); ?>;">
												<strong><?php echo esc_html($sbr_mail_product['name']); ?></strong><br>
												<a href="<?php echo esc_url($sbr_mail_product['url']); ?>" style="display:inline-block;margin-top:8px;padding:8px 16px;border-radius:999px;background:<?php echo esc_attr($sbr_mail_ink); ?>;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:13px;line-height:16px;font-weight:bold;color:#ffffff;text-decoration:none;"><?php echo esc_html($cta_label); ?></a>
											</td>
										</tr>
									</table>
								</td>
							</tr>
							<?php endforeach; ?>
						</table>
					</td>
				</tr>
				<?php else : ?>
					<?php if ($item_name !== '') : ?>
				<tr>
					<td class="px" style="padding:28px 40px 0;">
						<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="<?php echo esc_attr($sbr_mail_canvas); ?>" style="background:<?php echo esc_attr($sbr_mail_canvas); ?>;border-radius:16px;">
							<tr>
								<?php if ($item_more > 0) : ?>
									<?php // The first item's image with a +N badge in its corner: the image is the cell's background, so the badge reads with images off too. ?>
								<td width="64" style="padding:12px 0 12px 12px;"><table role="presentation" width="56" cellpadding="0" cellspacing="0" border="0"><tr><td width="56" height="56" valign="bottom" align="right" <?php echo $item_image !== '' ? 'background="' . esc_url($item_image) . '" ' : ''; ?>bgcolor="#ece7df" style="width:56px;height:56px;background:#ece7df<?php echo $item_image !== '' ? " url('" . esc_attr(esc_url($item_image)) . "') center / cover no-repeat" : ''; ?>;border-radius:10px;"><?php if ($item_image !== '') :
// Outlook ignores CSS backgrounds: VML draws the image (prototype p-email-items). ?><!--[if gte mso 9]><v:rect xmlns:v="urn:schemas-microsoft-com:vml" fill="true" stroke="false" style="width:42pt;height:42pt;"><v:fill type="frame" src="<?php echo esc_url($item_image); ?>" color="#ece7df"/><v:textbox inset="0,0,0,0"><![endif]--><?php
																																																							   endif; ?><table role="presentation" cellpadding="0" cellspacing="0" border="0" align="right"><tr><td style="padding:0 3px 3px 0;"><span style="display:inline-block;padding:0 6px;border:2px solid #ffffff;border-radius:999px;background:<?php echo esc_attr($sbr_mail_ink); ?>;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:12px;line-height:18px;font-weight:bold;color:#ffffff;">+<?php echo (int) $item_more; ?></span></td></tr></table><?php if ($item_image !== '') :
	?><!--[if gte mso 9]></v:textbox></v:rect><![endif]--><?php
																																																							   endif; ?></td></tr></table></td>
								<?php elseif ($item_image !== '') : ?>
								<td width="64" style="padding:12px 0 12px 12px;"><img src="<?php echo esc_url($item_image); ?>" width="56" height="56" alt="<?php echo esc_attr($item_name); ?>" style="display:block;width:56px;height:56px;border:0;outline:none;border-radius:10px;"></td>
								<?php endif; ?>
								<td style="padding:12px 16px;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:15px;line-height:21px;color:<?php echo esc_attr($sbr_mail_ink); ?>;"><strong><?php echo esc_html($item_name); ?></strong><?php if ($ordered !== '') :
									?><br><span style="font-size:14px;color:<?php echo esc_attr($sbr_mail_muted); ?>;"><?php echo esc_html($ordered); ?></span><?php
																		 endif; ?></td>
							</tr>
						</table>
					</td>
				</tr>
					<?php endif; ?>
				<tr>
					<td class="px" align="center" style="padding:26px 40px 0;">
						<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center">
							<tr>
								<?php foreach ($sbr_mail_words as $sbr_mail_n => $sbr_mail_word) : ?>
									<?php /* translators: 1: rating, 1-5; 2: its word, e.g. Excellent. */ ?>
								<td style="padding:0 3px;"><a href="<?php echo esc_url($target_url . ( $rate_suffix !== '' ? $rate_suffix . $sbr_mail_n : '' )); ?>" title="<?php echo esc_attr(sprintf(__('%1$d out of 5: %2$s', 'reviews-feed'), $sbr_mail_n, $sbr_mail_word)); ?>" style="display:block;padding:2px;text-decoration:none;"><img src="<?php echo esc_url($sbr_mail_star); ?>" width="40" height="40" alt="<?php /* translators: %d: number of stars. */ echo esc_attr(sprintf(_n('%d star', '%d stars', $sbr_mail_n, 'reviews-feed'), $sbr_mail_n)); ?>" style="display:block;width:40px;height:40px;border:0;outline:none;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:14px;line-height:40px;color:#e9a400;"></a></td>
								<?php endforeach; ?>
							</tr>
						</table>
					</td>
				</tr>
				<tr><td class="px" align="center" style="padding:4px 40px 0;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:14px;line-height:20px;color:<?php echo esc_attr($sbr_mail_muted); ?>;"><?php esc_html_e('Tap a star to rate', 'reviews-feed'); ?></td></tr>
				<tr>
					<td class="px" style="padding:28px 40px 40px;">
						<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;">
							<tr>
								<td align="center" bgcolor="<?php echo esc_attr($sbr_mail_ink); ?>" style="border-radius:25px;background:<?php echo esc_attr($sbr_mail_ink); ?>;">
									<?php // Outlook draws a VML button; every other client the padded link (prototype buyer-looks.ts button()). ?>
									<!--[if mso]><v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="<?php echo esc_url($target_url); ?>" style="height:50px;v-text-anchor:middle;width:520px;" arcsize="50%" stroke="f" fillcolor="<?php echo esc_attr($sbr_mail_ink); ?>"><w:anchorlock/><center style="color:#ffffff;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:15px;font-weight:bold;"><?php echo esc_html($cta_label); ?></center></v:roundrect><![endif]-->
									<!--[if !mso]><!--><a href="<?php echo esc_url($target_url); ?>" style="display:block;padding:16px 32px;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:15px;line-height:18px;font-weight:bold;color:#ffffff;text-decoration:none;border-radius:25px;"><?php echo esc_html($cta_label); ?></a><!--<![endif]-->
								</td>
							</tr>
						</table>
					</td>
				</tr>
				<?php endif; ?>
			</table>
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;">
				<tr>
					<?php /* translators: %s: site name. */ ?>
					<td class="px" align="center" style="padding:20px 40px 12px;font-family:<?php echo esc_attr($sbr_mail_font); ?>;font-size:14px;line-height:20px;color:<?php echo esc_attr($sbr_mail_muted); ?>;"><?php echo esc_html(sprintf(__('You’re getting this because you ordered from %s.', 'reviews-feed'), $site_name)); ?><br><a href="<?php echo esc_url($optout_url); ?>" style="display:inline-block;padding:12px 0;color:<?php echo esc_attr($sbr_mail_muted); ?>;text-decoration:underline;"><?php esc_html_e('Unsubscribe from review invitations', 'reviews-feed'); ?></a></td>
				</tr>
			</table>
			<!--[if mso]></td></tr></table><![endif]-->
		</td>
	</tr>
</table>
</body>
</html>
