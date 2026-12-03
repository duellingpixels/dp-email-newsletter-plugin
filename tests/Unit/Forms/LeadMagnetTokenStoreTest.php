<?php

use PHPUnit\Framework\TestCase;
use DpemailWP\Forms\LeadMagnetTokenStore;

if (!function_exists('wp_generate_password')) {
    function wp_generate_password($length = 12, $special_chars = true, $extra_special_chars = false) {
        return substr(str_repeat('a1b2c3d4e5f6g7h8', 4), 0, (int) $length);
    }
}
if (!function_exists('current_time')) {
    function current_time($type) { return '2025-01-01 00:00:00'; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, $options = 0, $depth = 512) { return json_encode($data, $options, $depth); }
}

final class LeadMagnetTokenStoreTest extends TestCase
{
    public function testHashIsDeterministicSha256(): void
    {
        $this->assertSame(hash('sha256', 'abc'), LeadMagnetTokenStore::hash('abc'));
        $this->assertSame(64, strlen(LeadMagnetTokenStore::hash('abc')));
    }

    public function testDownloadKeyAndConfirmKeyUseDistinctPrefixes(): void
    {
        $dl = LeadMagnetTokenStore::download_key('tok');
        $lm = LeadMagnetTokenStore::confirm_key('tok');
        $this->assertStringStartsWith('dpemail_dl_', $dl);
        $this->assertStringStartsWith('dpemail_lm_', $lm);
        $this->assertStringEndsWith(hash('sha256', 'tok'), $dl);
        $this->assertNotSame($dl, $lm);
    }

    public function testGenerateTokenIs32Chars(): void
    {
        $this->assertSame(32, strlen(LeadMagnetTokenStore::generate_token()));
    }

    public function testIsValidTreatsZeroAsNoExpiry(): void
    {
        $this->assertTrue(LeadMagnetTokenStore::is_valid(['expires' => 0]));
    }

    public function testIsValidRejectsPastExpiryAcceptsFuture(): void
    {
        $this->assertFalse(LeadMagnetTokenStore::is_valid(['expires' => time() - 10]));
        $this->assertTrue(LeadMagnetTokenStore::is_valid(['expires' => time() + 1000]));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public array $inserted = [];
            public ?object $row = null;
            public function prepare($q, ...$a) { return vsprintf(str_replace(['%s','%d'], ['%s','%d'], $q), $a); }
            public function get_var($q = null) { return null; }
            public function get_row($q = null) { return $this->row; }
            public function insert($table, $data) { $this->inserted = $data; return 1; }
            public function update($table, $data, $where) { return 1; }
            public function delete($table, $where, $formats = null) { return 1; }
        };
    }

    public function testStoreInsertsJsonRecordUnderHashedKey(): void
    {
        $store = new LeadMagnetTokenStore('wp_emailit_subscriber_meta');
        $ok = $store->store(7, LeadMagnetTokenStore::download_key('tok'), ['attachment_id' => 42, 'expires' => 0]);
        $this->assertTrue($ok);
        $this->assertSame(7, $GLOBALS['wpdb']->inserted['subscriber_id']);
        $this->assertStringStartsWith('dpemail_dl_', $GLOBALS['wpdb']->inserted['meta_key']);
        $this->assertSame(['attachment_id' => 42, 'expires' => 0], json_decode($GLOBALS['wpdb']->inserted['meta_value'], true));
    }

    public function testFindReturnsSubscriberAndDecodedRecord(): void
    {
        $GLOBALS['wpdb']->row = (object) [
            'subscriber_id' => '9',
            'meta_value' => json_encode(['attachment_id' => 5, 'expires' => 0]),
        ];
        $store = new LeadMagnetTokenStore('wp_emailit_subscriber_meta');
        $hit = $store->find(LeadMagnetTokenStore::download_key('tok'));
        $this->assertSame(9, $hit['subscriber_id']);
        $this->assertSame(5, $hit['record']['attachment_id']);
    }

    public function testFindReturnsNullWhenMissing(): void
    {
        $store = new LeadMagnetTokenStore('wp_emailit_subscriber_meta');
        $this->assertNull($store->find(LeadMagnetTokenStore::download_key('nope')));
    }

    public function testFindReturnsNullWhenMetaValueIsNotAnArray(): void
    {
        $GLOBALS['wpdb']->row = (object) ['subscriber_id' => '3', 'meta_value' => '"corrupt-not-an-array"'];
        $store = new LeadMagnetTokenStore('wp_emailit_subscriber_meta');
        $this->assertNull($store->find(LeadMagnetTokenStore::download_key('x')));
    }
}
