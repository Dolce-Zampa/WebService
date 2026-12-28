<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PS\Webservice\Service\AdminApi\LocalizedValue;

final class LocalizedValueTest extends TestCase
{
    public function test_pick_prefers_exact_locale_then_fallback_then_first_non_empty_string(): void
    {
        self::assertSame('Cani', LocalizedValue::pick(['it-IT' => 'Cani', 'en-US' => 'Dogs'], 'it-IT', 'en-US'));
        self::assertSame('Dogs', LocalizedValue::pick(['en-US' => 'Dogs', 'fr-FR' => 'Chiens'], 'it-IT', 'en-US'));
        self::assertSame('Chiens', LocalizedValue::pick(['fr-FR' => '  Chiens  ', 'de-DE' => 'Hunde'], 'it-IT', 'en-US'));
        self::assertSame('Trimmed', LocalizedValue::pick(['it-IT' => '  Trimmed  '], 'it-IT'));
    }

    public function test_pick_returns_null_when_empty_or_only_non_strings(): void
    {
        self::assertNull(LocalizedValue::pick([], 'it-IT'));
        self::assertNull(LocalizedValue::pick(['it-IT' => '   '], 'it-IT'));
        self::assertNull(LocalizedValue::pick(['it-IT' => 123, 'en-US' => ['x'], 'fr-FR' => null], 'it-IT', 'en-US'));
        self::assertSame('Valid', LocalizedValue::pick(['it-IT' => 123, 'en-US' => '  ', 'de-DE' => 'Valid'], 'it-IT', 'en-US'));
    }

    public function test_pick_from_nested_and_flat_maps(): void
    {
        self::assertSame('Cani', LocalizedValue::pickFrom(['names' => ['it-IT' => 'Cani']], 'names', 'it-IT'));
        self::assertSame('Cani', LocalizedValue::pickFrom(['names[it-IT]' => 'Cani'], 'names', 'it-IT'));
        self::assertSame('Chats', LocalizedValue::pickFrom(['names[fr-FR]' => 'Chats', 'names[de-DE]' => 'Katzen'], 'names', 'it-IT'));
        self::assertNull(LocalizedValue::pickFrom(['other' => ['it-IT' => 'Cani']], 'names', 'it-IT'));
        self::assertSame('Direct', LocalizedValue::pickFrom(['names' => ' Direct '], 'names', 'it-IT'));
    }
}
