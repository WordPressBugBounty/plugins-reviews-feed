<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Email_Notification;

/**
 * The HTML email body is rendered by including templates/email.php into an
 * output buffer. That include used to run against SBR_PLUGIN_URL — a URL, not a
 * path — so with PHP's default allow_url_include=Off it returned false and
 * wp_mail() shipped an empty body on every install.
 *
 * A guard is invisible on healthy data, so the negative control lives in this
 * file too: test_url_form_renders_nothing pins what the broken form produced.
 * Without it, a passing body test proves only that a template exists.
 *
 * @see Email_Notification::send()
 */
class EmailTemplateRenderTest extends TestCase
{
	/** @var array<string, mixed>|null */
	private $mail_log_backup;

	/** @var mixed */
	private $options_backup;

	protected function setUp(): void
	{
		parent::setUp();

		// Process-wide state: back up what we are about to write, both of it.
		$this->mail_log_backup = isset($GLOBALS['sbr_test_mail_log']) ? $GLOBALS['sbr_test_mail_log'] : null;
		$this->options_backup  = isset($GLOBALS['wp_options_mock']) ? $GLOBALS['wp_options_mock'] : null;

		$GLOBALS['sbr_test_mail_log'] = array();
		$GLOBALS['wp_options_mock']['admin_email'] = 'store-owner@example.test';
	}

	protected function tearDown(): void
	{
		if ($this->mail_log_backup === null) {
			unset($GLOBALS['sbr_test_mail_log']);
		} else {
			$GLOBALS['sbr_test_mail_log'] = $this->mail_log_backup;
		}

		if ($this->options_backup === null) {
			unset($GLOBALS['wp_options_mock']);
		} else {
			$GLOBALS['wp_options_mock'] = $this->options_backup;
		}

		parent::tearDown();
	}

	/**
	 * The one that reaches the production line. Email_Notification::send() is
	 * what builds the body, so a test that renders the template directly would
	 * still pass with the include reverted to SBR_PLUGIN_URL — it would prove
	 * only that a template file exists.
	 *
	 * Runs in its own process because `include`/`include_once` state is
	 * process-global: with `executionOrder="depends,defects"` the result
	 * depended on whether a sibling had already included the template, and
	 * three identical runs of the include_once mutation reported two different
	 * failure counts. A guard whose mutation log is unreproducible is not a guard.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_send_puts_a_rendered_body_on_the_wire()
	{
		$sent = Email_Notification::send('Subject line', 'BOLD-MARKER', 'DETAILS-MARKER');

		$this->assertTrue($sent);
		$this->assertCount(1, $GLOBALS['sbr_test_mail_log']);

		$mail = $GLOBALS['sbr_test_mail_log'][0];

		$this->assertNotSame('', $mail['message'], 'wp_mail() was handed an empty body.');
		$this->assertStringContainsString('BOLD-MARKER', $mail['message']);
		$this->assertStringContainsString('DETAILS-MARKER', $mail['message']);
		$this->assertStringContainsString('<!DOCTYPE html>', $mail['message']);
		$this->assertContains('Content-Type: text/html; charset=utf-8', (array) $mail['headers']);
	}

	/**
	 * The variables templates/email.php reads, with the same shapes
	 * Email_Notification::send() puts in scope — $dyk_message is an array there
	 * (SBR_Education::dyk_display()), and passing a string fatals on PHP 8.
	 *
	 * @return array<string, mixed>
	 */
	private function template_vars()
	{
		return array(
			'title'           => 'Subject line',
			'header_image'    => 'https://example.test/balloon-120.png',
			'footer_link'     => 'https://example.test/wp-admin/admin.php?page=sbr-settings',
			'message_content' => '<h6>BOLD-MARKER</h6>DETAILS-MARKER',
			'dyk_message'     => array( 'title' => 'Did you know', 'content' => 'Something useful' ),
		);
	}

	/**
	 * Renders the template the way send() does.
	 *
	 * @param string $base Path or URL prefix to include from.
	 *
	 * @return string Buffered output.
	 */
	private function render($base)
	{
		extract($this->template_vars()); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- mirrors the variable scope send() hands the template.

		ob_start();
		@include $base . 'templates/email.php';
		$body = ob_get_contents();
		ob_get_clean();

		return (string) $body;
	}

	public function test_template_renders_a_non_empty_body_from_the_plugin_directory()
	{
		$body = $this->render(SBR_PLUGIN_DIR);

		$this->assertNotSame('', $body, 'templates/email.php produced no output.');
		$this->assertStringContainsString('BOLD-MARKER', $body);
		$this->assertStringContainsString('DETAILS-MARKER', $body);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * `include_once` would render on the first send in a request and hand
	 * wp_mail() an empty body on every send after it, because the template is
	 * already in the included-files list and the buffer stays empty. A single
	 * send cannot see that — an error report plus an admin notification in one
	 * request is the shape that can, so the second send is what this asserts.
	 */
	public function test_a_second_send_in_the_same_request_still_carries_a_body()
	{
		Email_Notification::send('First', 'FIRST-BOLD', 'FIRST-DETAILS');
		Email_Notification::send('Second', 'SECOND-BOLD', 'SECOND-DETAILS');

		$this->assertCount(2, $GLOBALS['sbr_test_mail_log']);

		$second = $GLOBALS['sbr_test_mail_log'][1];

		$this->assertNotSame('', $second['message'], 'The second send of a request had an empty body.');
		$this->assertStringContainsString('SECOND-BOLD', $second['message']);
		$this->assertStringContainsString('SECOND-DETAILS', $second['message']);
		// Not a length comparison between the two: SBR_Education::dyk_display()
		// picks a random tip, so two full renders legitimately differ in size.
		$this->assertStringContainsString('<!DOCTYPE html>', $second['message']);
	}

	/**
	 * The negative control. SBR_PLUGIN_URL is a URL; including it renders
	 * nothing, which is the defect the path fix closed. If this ever starts
	 * returning markup the test above has stopped proving anything.
	 */
	public function test_url_form_renders_nothing()
	{
		$this->assertStringStartsWith('http', SBR_PLUGIN_URL, 'SBR_PLUGIN_URL is expected to be a URL.');

		$this->assertSame('', $this->render(SBR_PLUGIN_URL));
	}

	/**
	 * `include_once` would render the template on the first send in a request
	 * and nothing on the second, because the buffer stays empty once the file
	 * is already included. Two renders in one process must both produce output.
	 */
	public function test_a_second_render_in_the_same_process_still_produces_output()
	{
		$first  = $this->render(SBR_PLUGIN_DIR);
		$second = $this->render(SBR_PLUGIN_DIR);

		$this->assertNotSame('', $second);
		$this->assertSame(strlen($first), strlen($second));
	}
}
