<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSettings;

/**
 * Settings v2: every field allow-listed and clamped, per-platform targets, and the
 * prototype's single source_id migrated onto both platforms.
 */
class InvitationSettingsTest extends TestCase
{
	/** @var mixed */
	private $options_before;

	/** @var mixed */
	private $filters_before;

	protected function setUp(): void
	{
		global $wp_options_mock, $wp_filter_mock;

		$this->options_before = $wp_options_mock;
		$this->filters_before = $wp_filter_mock;
		$wp_options_mock      = array();
	}

	protected function tearDown(): void
	{
		global $wp_options_mock, $wp_filter_mock;

		$wp_options_mock = $this->options_before;
		$wp_filter_mock  = $this->filters_before;
	}

	public function test_defaults_when_nothing_is_stored()
	{
		$settings = InvitationSettings::all();

		$this->assertFalse($settings['enabled']);
		$this->assertSame(7, $settings['delay_days']);
		$this->assertSame('product', $settings['woo_target']);
		$this->assertSame('form', $settings['edd_target']);
		$this->assertFalse($settings['consent_required']);
		$this->assertSame('light', $settings['form_theme']);
	}

	public function test_not_configured_until_setup_saves_its_last_step()
	{
		$this->assertFalse(InvitationSettings::is_configured());

		InvitationSettings::update(array( 'delay_days' => 3, 'setup_step' => 3 ));

		$this->assertFalse(InvitationSettings::is_configured(), 'a save part-way through setup');

		InvitationSettings::update(array( 'setup_step' => InvitationSettings::SETUP_STEPS ));

		$this->assertTrue(InvitationSettings::is_configured());
	}

	public function test_a_saved_row_counts_as_configured_even_when_it_holds_only_defaults()
	{
		global $wp_options_mock;

		$wp_options_mock[ InvitationSettings::OPTION ] = array();

		$this->assertTrue(InvitationSettings::is_configured());
		$this->assertFalse(InvitationSettings::all()['enabled'], 'all() keeps reading the same row');
	}

	public function test_delay_is_clamped_to_zero_and_ninety()
	{
		$this->assertSame(0, InvitationSettings::sanitize(array( 'delay_days' => -5 ))['delay_days']);
		$this->assertSame(90, InvitationSettings::sanitize(array( 'delay_days' => 999 ))['delay_days']);
		$this->assertSame(14, InvitationSettings::sanitize(array( 'delay_days' => '14' ))['delay_days']);
	}

	public function test_each_platform_only_accepts_its_own_keyword_targets()
	{
		$clean = InvitationSettings::sanitize(array( 'woo_target' => 'platform', 'edd_target' => 'product' ));

		$this->assertSame('product', $clean['woo_target'], 'platform is EDD-only');
		$this->assertSame('form', $clean['edd_target'], 'product is Woo-only');

		$clean = InvitationSettings::sanitize(array( 'woo_target' => 'form', 'edd_target' => 'platform' ));

		$this->assertSame('form', $clean['woo_target']);
		$this->assertSame('platform', $clean['edd_target']);
	}

	public function test_source_targets_keep_a_positive_id_and_fall_back_otherwise()
	{
		$this->assertSame('source:12', InvitationSettings::sanitize(array( 'woo_target' => 'source:12' ))['woo_target']);
		$this->assertSame('product', InvitationSettings::sanitize(array( 'woo_target' => 'source:0' ))['woo_target']);
		$this->assertSame('form', InvitationSettings::sanitize(array( 'edd_target' => 'source:abc' ))['edd_target']);
		$this->assertSame('form', InvitationSettings::sanitize(array( 'edd_target' => 'javascript:alert(1)' ))['edd_target']);
	}

	public function test_unknown_keys_are_dropped_and_bad_values_reset()
	{
		$clean = InvitationSettings::sanitize(
			array(
				'evil'       => 'x',
				'from_email' => 'not-an-email',
				'reply_to'   => 'help@example.com',
				'form_theme' => 'neon',
				'subject'    => str_repeat('a', 500),
			)
		);

		$this->assertArrayNotHasKey('evil', $clean);
		$this->assertSame('', $clean['from_email']);
		$this->assertSame('help@example.com', $clean['reply_to']);
		$this->assertSame('light', $clean['form_theme']);
		$this->assertSame(200, mb_strlen($clean['subject']));
	}

	public function test_prototype_source_id_migrates_onto_both_platforms()
	{
		update_option(InvitationSettings::OPTION, array( 'enabled' => true, 'source_id' => 371 ));

		$settings = InvitationSettings::all();

		$this->assertSame('source:371', $settings['woo_target']);
		$this->assertSame('source:371', $settings['edd_target']);
		$this->assertArrayNotHasKey('source_id', $settings);
		$this->assertSame(371, InvitationSettings::target_source_id('woo'));
	}

	public function test_explicit_targets_win_over_the_legacy_source_id()
	{
		update_option(InvitationSettings::OPTION, array( 'source_id' => 371, 'woo_target' => 'product', 'edd_target' => 'form' ));

		$this->assertSame('product', InvitationSettings::all()['woo_target']);
		$this->assertSame(0, InvitationSettings::target_source_id('woo'));
	}

	public function test_switched_on_but_not_licensed_for_elite_is_not_enabled()
	{
		update_option(InvitationSettings::OPTION, array( 'enabled' => true ));

		$this->assertTrue(InvitationSettings::all()['enabled']);
		$this->assertFalse(InvitationSettings::is_enabled());
	}
	public function test_a_row_saved_before_the_setup_wizard_counts_as_set_up()
	{
		update_option(InvitationSettings::OPTION, array( 'enabled' => true, 'delay_days' => 3 ));

		$this->assertSame(InvitationSettings::SETUP_STEPS, InvitationSettings::setup_step());
		$this->assertTrue(InvitationSettings::is_configured());
	}

	public function test_setup_left_halfway_is_not_configured_and_keeps_its_step()
	{
		update_option(InvitationSettings::OPTION, array( 'setup_step' => 2 ));

		$this->assertSame(2, InvitationSettings::setup_step());
		$this->assertFalse(InvitationSettings::is_configured());

		InvitationSettings::update(array( 'setup_step' => 4 ));

		$this->assertTrue(InvitationSettings::is_configured());
	}

	public function test_a_fresh_site_starts_at_step_zero()
	{
		$this->assertSame(0, InvitationSettings::setup_step());
		$this->assertFalse(InvitationSettings::is_configured());

		InvitationSettings::update(array( 'setup_step' => 1 ));

		$this->assertSame(1, InvitationSettings::setup_step(), 'the first save keeps its step instead of being read as an old row');
		$this->assertFalse(InvitationSettings::is_configured());
	}

	public function test_setup_step_is_clamped()
	{
		$this->assertSame(InvitationSettings::SETUP_STEPS, InvitationSettings::sanitize(array( 'setup_step' => 99 ))['setup_step']);
		$this->assertSame(0, InvitationSettings::sanitize(array( 'setup_step' => -3 ))['setup_step']);
	}

	public function test_both_stores_are_on_unless_unticked_and_old_rows_keep_both()
	{
		update_option(InvitationSettings::OPTION, array( 'enabled' => true ));

		$this->assertTrue(InvitationSettings::store_enabled('woo'));
		$this->assertTrue(InvitationSettings::store_enabled('edd'));

		InvitationSettings::update(array( 'woo_enabled' => false ));

		$this->assertFalse(InvitationSettings::store_enabled('woo'));
		$this->assertTrue(InvitationSettings::store_enabled('edd'));
	}

	public function test_the_system_form_theme_is_kept()
	{
		$this->assertSame('system', InvitationSettings::sanitize(array( 'form_theme' => 'system' ))['form_theme']);
	}

	public function test_the_screen_gets_the_text_settings_as_typed_and_storage_keeps_them_sanitised()
	{
		// What sanitize_text_field() stored for "Hi <3" and "Bean <3 & Co".
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'heading' => 'Hi &lt;3', 'from_name' => 'Bean &lt;3 &amp; Co', 'intro' => "A &lt; B\nC", 'from_email' => 'a@example.com' );

		$screen = InvitationSettings::for_screen();

		$this->assertSame('Hi <3', $screen['heading']);
		$this->assertSame('Bean <3 & Co', $screen['from_name']);
		$this->assertSame("A < B\nC", $screen['intro']);
		$this->assertSame('a@example.com', $screen['from_email'], 'non-text settings untouched');
		$this->assertSame('Hi &lt;3', InvitationSettings::all()['heading'], 'what the sinks read is unchanged');
		$this->assertSame(InvitationSettings::TEXT_KEYS, array_values(array_intersect(InvitationSettings::TEXT_KEYS, array_keys($screen))), 'every text key exists');
	}
}
