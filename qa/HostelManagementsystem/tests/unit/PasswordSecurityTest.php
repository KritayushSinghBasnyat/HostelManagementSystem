<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once 'C:/xampp/htdocs/HostelManagementsystem/hostel/includes/password_security.php';

final class PasswordSecurityTest extends TestCase
{
    public function testNewPasswordHashIsRecognizedAndVerifies(): void
    {
        $plain = 'synthetic-unit-test-password-42';
        $stored = hostel_password_hash($plain);

        self::assertNotSame($plain, $stored);
        self::assertTrue(hostel_password_is_php_hash($stored));
        self::assertTrue(password_verify($plain, $stored));
    }

    public function testCorrectPasswordMatchesRecognizedPhpHash(): void
    {
        $stored = hostel_password_hash('synthetic-correct-password');

        self::assertTrue(hostel_password_matches($stored, 'synthetic-correct-password'));
    }

    public function testIncorrectPasswordDoesNotMatchRecognizedPhpHash(): void
    {
        $stored = hostel_password_hash('synthetic-correct-password');

        self::assertFalse(hostel_password_matches($stored, 'synthetic-incorrect-password'));
    }

    public function testHashForEmptySubmittedPasswordDoesNotMatchNonemptyHash(): void
    {
        $stored = hostel_password_hash('synthetic-nonempty-password');

        self::assertFalse(hostel_password_matches($stored, ''));
    }

    public function testHistoricalLiteralTextCompatibilityRequiresExactMatch(): void
    {
        $stored = 'legacy-test-pass-4821';

        self::assertTrue(hostel_password_is_supported_legacy_plaintext($stored));
        self::assertTrue(hostel_password_matches($stored, $stored));
        self::assertFalse(hostel_password_matches($stored, 'legacy-test-pass-4822'));
    }

    public function testEmptyAndNullByteLegacyValuesAreRejected(): void
    {
        self::assertFalse(hostel_password_is_supported_legacy_plaintext(''));
        self::assertFalse(hostel_password_matches('', ''));

        $withNullByte = "synthetic\0value";
        self::assertFalse(hostel_password_is_supported_legacy_plaintext($withNullByte));
        self::assertFalse(hostel_password_matches($withNullByte, $withNullByte));
    }

    public function testMalformedPhpHashLookingValueIsNotAcceptedAsLiteralText(): void
    {
        $unsupported = '$2y$synthetic-not-a-valid-hash';

        self::assertFalse(hostel_password_is_php_hash($unsupported));
        self::assertFalse(hostel_password_is_supported_legacy_plaintext($unsupported));
        self::assertFalse(hostel_password_matches($unsupported, $unsupported));
    }

    #[DataProvider('unsupportedEncodedValues')]
    public function testRecognizedEncodedLegacyFormatsAreRejected(string $stored): void
    {
        self::assertFalse(hostel_password_is_supported_legacy_plaintext($stored));
        self::assertFalse(hostel_password_matches($stored, $stored));
    }

    public static function unsupportedEncodedValues(): iterable
    {
        yield 'md5 marker' => ['md5:synthetic-digest'];
        yield 'sha256 marker' => ['sha256:synthetic-digest'];
        yield 'bcrypt marker' => ['bcrypt$synthetic-digest'];
        yield 'hex digest shape' => [str_repeat('a', 64)];
        yield 'base64 encoded shape' => ['c3ludGhldGljLXBhc3N3b3Jk'];
        yield 'percent encoded shape' => ['synthetic%2Dpassword'];
    }
}
