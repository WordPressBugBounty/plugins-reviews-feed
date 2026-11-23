<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once dirname(__DIR__) . '/Doubles/InvitationsWpdbDouble.php';

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Tests\Unit\Doubles\InvitationsWpdbDouble;

/**
 * Shared setup for Review Invitations tests that read or write the database: a `wpdb`
 * double, empty option and transient mocks, and error_log() captured to a temp file.
 */
abstract class InvitationsDbTestCase extends TestCase
{
	/** @var mixed */
	private $saved_wpdb;

	/** @var string */
	private $log_file = '';

	/** @var string|false */
	private $saved_log;

	protected function setUp(): void
	{
		parent::setUp();
		global $wpdb, $wp_options_mock, $wp_transients_mock;

		$this->saved_wpdb   = $wpdb ?? null;
		$wpdb               = new InvitationsWpdbDouble();
		$wp_options_mock    = array();
		$wp_transients_mock = array();

		$this->log_file  = (string) tempnam(sys_get_temp_dir(), 'sbr-inv-log');
		$this->saved_log = ini_get('error_log');
		ini_set('error_log', $this->log_file);
		unset($GLOBALS['sbr_test_mail_spy']);
	}

	protected function tearDown(): void
	{
		global $wpdb, $wp_options_mock, $wp_transients_mock;

		$wpdb               = $this->saved_wpdb;
		$wp_options_mock    = array();
		$wp_transients_mock = array();
		ini_set('error_log', $this->saved_log === false ? '' : $this->saved_log);
		@unlink($this->log_file);
		unset($GLOBALS['sbr_test_mail_spy']);
		parent::tearDown();
	}

	protected function db(): InvitationsWpdbDouble
	{
		return $GLOBALS['wpdb'];
	}

	protected function log(): string
	{
		return (string) file_get_contents($this->log_file);
	}

	/**
	 * @param object $object
	 * @param string $method
	 * @param mixed  ...$args
	 *
	 * @return mixed
	 */
	protected function call_private($object, $method, ...$args)
	{
		$ref = new \ReflectionMethod($object, $method);
		$ref->setAccessible(true);

		return $ref->invoke($object, ...$args);
	}
}
