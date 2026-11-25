<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Helpers\Data_Encryption;

/**
 * SMASH-2292: maybe_encrypt() tries decrypt() first, and plain text that is valid base64 but decodes
 * to fewer bytes than the IV ("Awesome service" -> 10) reached openssl_decrypt(), which warned
 * "IV passed is only N bytes long".
 */
final class Smash2292DecryptShortIvTest extends TestCase
{
	/** Produced by encrypt() on the base branch (development @ ece54f60) with the key/salt below. */
	private const STORED_CIPHERTEXT = 'rzwKpHzAdOZM7Ritw5Sq/3k1bmpQaHFNNTN5VStuTVF3a0J5OHlTaUgxMDNNSW5NZml4YmZaRTMrbWg1QlE9PQ==';

	private const REMOTE = ['key' => 'smash-2292-test-key', 'salt' => 'smash-2292-test-salt'];

	/** @var list<string> */
	private $warnings = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->warnings = [];
		set_error_handler(function (int $errno, string $errstr): bool {
			$this->warnings[] = $errstr;
			return true;
		});
	}

	protected function tearDown(): void
	{
		restore_error_handler();
		parent::tearDown();
	}

	/**
	 * Both decode as strict base64 to fewer than 16 bytes. The second is 20 characters long, so a
	 * guard on the raw input's length instead of the decoded value would still let it through.
	 *
	 * @return array<string, array{string}>
	 */
	public static function base64_looking_review_text(): array
	{
		return [
			'decodes to 10 bytes' => ['Awesome service'],
			'20 chars, decodes to 13 bytes' => ['Really great service'],
		];
	}

	/**
	 * @dataProvider base64_looking_review_text
	 */
	public function test_maybe_encrypt_of_base64_looking_text_logs_no_warning_and_round_trips(string $text): void
	{
		$this->assertNotFalse(base64_decode($text, true), 'fixture must be valid base64 to reach the guarded path');

		$encryption = new Data_Encryption();
		$encrypted  = $encryption->maybe_encrypt($text);

		$this->assertIsString($encrypted);
		$this->assertNotSame($text, $encrypted);
		$this->assertSame($text, $encryption->maybe_decrypt($encrypted));
		$this->assertSame([], $this->warnings);
	}

	/**
	 * @dataProvider base64_looking_review_text
	 */
	public function test_decrypt_rejects_text_too_short_to_hold_an_iv_without_a_warning(string $text): void
	{
		$encryption = new Data_Encryption();

		$this->assertFalse($encryption->decrypt($text));
		$this->assertSame($text, $encryption->maybe_decrypt($text));
		$this->assertSame([], $this->warnings);
	}

	public function test_a_value_encrypted_before_the_fix_still_decrypts(): void
	{
		$encryption = new Data_Encryption(self::REMOTE);

		$this->assertSame('Great cameras!', $encryption->decrypt(self::STORED_CIPHERTEXT));
		$this->assertSame('Great cameras!', $encryption->maybe_decrypt(self::STORED_CIPHERTEXT));

		// maybe_encrypt() of an already-encrypted value re-encrypts the plain text, never the ciphertext.
		$reencrypted = $encryption->maybe_encrypt(self::STORED_CIPHERTEXT);
		$this->assertSame('Great cameras!', $encryption->maybe_decrypt($reencrypted));
		$this->assertSame([], $this->warnings);
	}

	public function test_encrypting_an_empty_string_still_round_trips(): void
	{
		// The shortest real ciphertext: IV plus the encrypted salt, still longer than the IV alone.
		$encryption = new Data_Encryption();
		$encrypted  = $encryption->encrypt('');

		$this->assertIsString($encrypted);
		$this->assertGreaterThan(openssl_cipher_iv_length('aes-256-ctr'), strlen((string) base64_decode($encrypted, true)));
		$this->assertSame('', $encryption->decrypt($encrypted));
		$this->assertSame([], $this->warnings);
	}
}
