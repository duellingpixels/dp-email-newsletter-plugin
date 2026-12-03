<?php

declare(strict_types=1);

namespace DpemailWP\Tests\Unit\Subscriber;

use Brain\Monkey;
use Brain\Monkey\Functions;
use DpemailWP\Database\TableResolver;
use DpemailWP\Subscriber\Manager;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for the public subscriber-tagging API on Subscriber\Manager:
 * ensure_tag(), add_subscriber_tag(), remove_subscriber_tag().
 *
 * These tests exercise the *logic* — return values, validation branches,
 * which hooks fire, cache invalidation, the re-SELECT-on-insert-failure
 * decisioning, and the rows-affected delete guard. They use a focused fake
 * $wpdb that returns programmed lookups; the real UNIQUE-key / count / segment
 * behaviour against a live database is proven by the Integration suite.
 */
final class ManagerTaggingTest extends TestCase
{
    /** @var FakeTaggingWpdb */
    private $wpdb;

    private $originalWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        // Constructor side effects + helpers used by the methods under test.
        Functions\when('add_action')->justReturn(true);
        Functions\when('apply_filters')->returnArg(2);
        Functions\when('get_option')->justReturn([]);
        Functions\when('current_time')->justReturn('2026-06-04 00:00:00');

        // Slug + display-name sanitisers (lightweight stand-ins for WP's).
        Functions\when('sanitize_title')->alias(static function ($s) {
            $s = strtolower((string) $s);
            $s = preg_replace('/[^a-z0-9]+/', '-', $s);
            return trim((string) $s, '-');
        });
        Functions\when('sanitize_text_field')->alias(static function ($s) {
            $s = preg_replace('/<[^>]*>/', '', (string) $s);
            return trim(preg_replace('/[\r\n\t ]+/', ' ', (string) $s));
        });

        // Capture side-effecting calls for assertions.
        $GLOBALS['__dpemail_actions'] = [];
        $GLOBALS['__dpemail_cache_deletes'] = [];
        Functions\when('do_action')->alias(static function (...$args) {
            $GLOBALS['__dpemail_actions'][] = $args;
        });
        Functions\when('wp_cache_delete')->alias(static function ($key, $group = '') {
            $GLOBALS['__dpemail_cache_deletes'][] = [$key, $group];
            return true;
        });

        // Prime TableResolver so ::get() returns fixed names without touching $wpdb.
        $cache = new \ReflectionProperty(TableResolver::class, 'cache');
        $cache->setValue(null, [
            'tags' => 'wp_dpemail_tags',
            'subscriber_tags' => 'wp_dpemail_subscriber_tags',
            'subscribers' => 'wp_dpemail_subscribers',
        ]);

        $this->originalWpdb = $GLOBALS['wpdb'] ?? null;
        $this->wpdb = new FakeTaggingWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->originalWpdb;
        TableResolver::reset();
        (new \ReflectionProperty(Manager::class, 'instance'))->setValue(null, null);
        unset($GLOBALS['__dpemail_actions'], $GLOBALS['__dpemail_cache_deletes']);
        Monkey\tearDown();
        parent::tearDown();
    }

    private function actions(): array
    {
        return $GLOBALS['__dpemail_actions'];
    }

    private function cacheDeletes(): array
    {
        return $GLOBALS['__dpemail_cache_deletes'];
    }

    /** Find the recorded insert for a given table, or null. */
    private function insertInto(string $table): ?array
    {
        foreach ($this->wpdb->inserts as [$t, $data]) {
            if ($t === $table) {
                return $data;
            }
        }
        return null;
    }

    // ---- ensure_tag ------------------------------------------------------

    public function testEnsureTagCreatesNewTagAndReturnsInsertId(): void
    {
        $this->wpdb->slugReturn = null;        // not found
        $this->wpdb->nextInsertId = 42;

        $id = (new Manager())->ensure_tag('Summit 2026 Melbourne');

        $this->assertSame(42, $id);
        $data = $this->insertInto('wp_dpemail_tags');
        $this->assertNotNull($data, 'expected an insert into the tags table');
        $this->assertSame('Summit 2026 Melbourne', $data['name']);
        $this->assertSame('summit-2026-melbourne', $data['slug']);
        $this->assertSame('#3498db', $data['color']);
        $this->assertSame(0, $data['subscriber_count']);
        $this->assertSame([['dpemail_all_tags_with_counts', 'dpemail']], $this->cacheDeletes());
    }

    public function testEnsureTagReturnsExistingIdWithoutInserting(): void
    {
        $this->wpdb->slugReturn = 7;           // already exists

        $id = (new Manager())->ensure_tag('VIP');

        $this->assertSame(7, $id);
        $this->assertNull($this->insertInto('wp_dpemail_tags'), 'must not insert when tag exists');
        $this->assertSame([], $this->cacheDeletes(), 'no cache bust on a pure read');
    }

    public function testEnsureTagDoesNotOverwriteExistingTagWhenArgsGiven(): void
    {
        $this->wpdb->slugReturn = 7;

        $id = (new Manager())->ensure_tag('VIP', ['color' => '#ff0000', 'description' => 'big spenders']);

        $this->assertSame(7, $id);
        $this->assertNull($this->insertInto('wp_dpemail_tags'));
        $this->assertSame([], $this->wpdb->queries, 'no UPDATE to overwrite an existing tag');
    }

    public function testEnsureTagEmptyNameReturnsZero(): void
    {
        $id = (new Manager())->ensure_tag('   ');

        $this->assertSame(0, $id);
        $this->assertNull($this->insertInto('wp_dpemail_tags'));
    }

    public function testEnsureTagNameSanitizingToEmptySlugReturnsZero(): void
    {
        $id = (new Manager())->ensure_tag('!!!');

        $this->assertSame(0, $id);
        $this->assertNull($this->insertInto('wp_dpemail_tags'));
    }

    public function testEnsureTagAppliesColorAndDescriptionOnCreate(): void
    {
        $this->wpdb->slugReturn = null;
        $this->wpdb->nextInsertId = 5;

        (new Manager())->ensure_tag('Gold', ['color' => '#ffd700', 'description' => 'Gold tier']);

        $data = $this->insertInto('wp_dpemail_tags');
        $this->assertSame('#ffd700', $data['color']);
        $this->assertSame('Gold tier', $data['description']);
    }

    public function testEnsureTagStoresSanitizedDisplayName(): void
    {
        $this->wpdb->slugReturn = null;
        $this->wpdb->nextInsertId = 9;

        (new Manager())->ensure_tag('<b>VIP</b>');

        $data = $this->insertInto('wp_dpemail_tags');
        $this->assertSame('VIP', $data['name'], 'display name must be sanitised of markup');
        $this->assertSame('vip', $data['slug']);
    }

    public function testEnsureTagInsertRaceReturnsConcurrentWinnersId(): void
    {
        // First slug SELECT misses; insert fails (UNIQUE race); re-SELECT finds 99.
        $this->wpdb->slugReturn = [null, 99];
        $this->wpdb->insertResult = false;

        $id = (new Manager())->ensure_tag('Race');

        $this->assertSame(99, $id);
        $this->assertSame([], $this->cacheDeletes(), 'this caller did not insert — no cache bust');
    }

    public function testEnsureTagInsertFailureWithNoRowReturnsZero(): void
    {
        // Insert fails AND re-SELECT still empty => genuine DB error.
        $this->wpdb->slugReturn = [null, null];
        $this->wpdb->insertResult = false;

        $id = (new Manager())->ensure_tag('Broken');

        $this->assertSame(0, $id);
    }

    // ---- add_subscriber_tag ---------------------------------------------

    public function testAddSubscriberTagWithStringCreatesAttachesAndFiresBothHooks(): void
    {
        $this->wpdb->subscriberReturn = (object) ['id' => 10, 'email' => 's@example.org'];
        $this->wpdb->slugReturn = null;                 // ensure_tag creates
        $this->wpdb->nextInsertId = 42;
        $this->wpdb->tagRowReturn = (object) ['id' => 42, 'name' => 'Summit'];
        $this->wpdb->pairReturn = null;                 // relationship absent

        $ok = (new Manager())->add_subscriber_tag(10, 'Summit 2026 Melbourne');

        $this->assertTrue($ok);
        $this->assertNotNull($this->insertInto('wp_dpemail_subscriber_tags'), 'relationship must be inserted');
        // Both hooks fire, 3-arg automation hook BEFORE 2-arg admin-parity hook.
        $tagged = ['dpemail_subscriber_tagged', 10, 42, 'Summit'];
        $added = ['dpemail_subscriber_tag_added', 10, 42];
        $this->assertContains($tagged, $this->actions());
        $this->assertContains($added, $this->actions());
        $taggedIdx = array_search($tagged, $this->actions(), true);
        $addedIdx = array_search($added, $this->actions(), true);
        $this->assertLessThan($addedIdx, $taggedIdx, '3-arg hook must fire before the 2-arg hook');
        $this->assertNotEmpty($this->wpdb->queries, 'subscriber_count must be incremented');
        $this->assertContains(['dpemail_all_tags_with_counts', 'dpemail'], $this->cacheDeletes());
    }

    public function testAddSubscriberTagWithIntAttachesExistingTag(): void
    {
        $this->wpdb->subscriberReturn = (object) ['id' => 10];
        $this->wpdb->tagRowReturn = (object) ['id' => 7, 'name' => 'Gold'];
        $this->wpdb->pairReturn = null;

        $ok = (new Manager())->add_subscriber_tag(10, 7);

        $this->assertTrue($ok);
        $this->assertNull($this->insertInto('wp_dpemail_tags'), 'int tag must not create a tag');
        $this->assertNotNull($this->insertInto('wp_dpemail_subscriber_tags'));
        $this->assertContains(['dpemail_subscriber_tagged', 10, 7, 'Gold'], $this->actions());
    }

    public function testAddSubscriberTagIsIdempotentWhenPairAlreadyExists(): void
    {
        $this->wpdb->subscriberReturn = (object) ['id' => 10];
        $this->wpdb->tagRowReturn = (object) ['id' => 7, 'name' => 'Gold'];
        $this->wpdb->pairReturn = 5;                    // already attached

        $ok = (new Manager())->add_subscriber_tag(10, 7);

        $this->assertTrue($ok);
        $this->assertNull($this->insertInto('wp_dpemail_subscriber_tags'), 'no insert on idempotent no-op');
        $this->assertSame([], $this->actions(), 'no hooks on idempotent no-op');
        $this->assertSame([], $this->wpdb->queries, 'no count change on idempotent no-op');
        $this->assertSame([], $this->cacheDeletes(), 'no cache bust on idempotent no-op');
    }

    public function testAddSubscriberTagUnknownSubscriberReturnsFalse(): void
    {
        $this->wpdb->subscriberReturn = null;           // subscriber missing

        $ok = (new Manager())->add_subscriber_tag(999, 7);

        $this->assertFalse($ok);
        $this->assertNull($this->insertInto('wp_dpemail_subscriber_tags'));
        $this->assertSame([], $this->actions());
    }

    public function testAddSubscriberTagUnknownIntTagReturnsFalse(): void
    {
        $this->wpdb->subscriberReturn = (object) ['id' => 10];
        $this->wpdb->tagRowReturn = null;               // no such tag id

        $ok = (new Manager())->add_subscriber_tag(10, 999);

        $this->assertFalse($ok);
        $this->assertNull($this->insertInto('wp_dpemail_subscriber_tags'));
        $this->assertSame([], $this->actions());
    }

    public function testAddSubscriberTagStringResolvingToEmptyReturnsFalse(): void
    {
        $this->wpdb->subscriberReturn = (object) ['id' => 10];

        $ok = (new Manager())->add_subscriber_tag(10, '!!!');

        $this->assertFalse($ok);
        $this->assertNull($this->insertInto('wp_dpemail_subscriber_tags'));
        $this->assertSame([], $this->actions());
    }

    public function testAddSubscriberTagDuplicateInsertRaceReturnsTrueWithoutSideEffects(): void
    {
        $this->wpdb->subscriberReturn = (object) ['id' => 10];
        $this->wpdb->tagRowReturn = (object) ['id' => 7, 'name' => 'Gold'];
        // Pre-check misses, insert fails (race), re-check finds the winner's row.
        $this->wpdb->pairReturn = [null, 5];
        $this->wpdb->insertResult = false;

        $ok = (new Manager())->add_subscriber_tag(10, 7);

        $this->assertTrue($ok);
        $this->assertSame([], $this->actions(), 'this caller did not insert — no hooks');
        $this->assertSame([], $this->wpdb->queries, 'no count change when this caller did not insert');
        $this->assertSame([], $this->cacheDeletes());
    }

    public function testAddSubscriberTagInsertErrorReturnsFalse(): void
    {
        $this->wpdb->subscriberReturn = (object) ['id' => 10];
        $this->wpdb->tagRowReturn = (object) ['id' => 7, 'name' => 'Gold'];
        $this->wpdb->pairReturn = [null, null];         // re-check still empty => real error
        $this->wpdb->insertResult = false;

        $ok = (new Manager())->add_subscriber_tag(10, 7);

        $this->assertFalse($ok);
        $this->assertSame([], $this->actions());
    }

    // ---- remove_subscriber_tag ------------------------------------------

    public function testRemoveSubscriberTagDetachesDecrementsAndFiresHook(): void
    {
        $this->wpdb->tagIdReturn = 7;                   // int tag exists
        $this->wpdb->deleteResult = 1;                  // one row removed

        $ok = (new Manager())->remove_subscriber_tag(10, 7);

        $this->assertTrue($ok);
        $this->assertNotEmpty($this->wpdb->deletes, 'relationship must be deleted');
        $this->assertNotEmpty($this->wpdb->queries, 'subscriber_count must be decremented');
        $this->assertContains(['dpemail_subscriber_tag_removed', 10, 7], $this->actions());
        $this->assertContains(['dpemail_all_tags_with_counts', 'dpemail'], $this->cacheDeletes());
    }

    public function testRemoveSubscriberTagAbsentPairIsIdempotentWithoutDecrement(): void
    {
        $this->wpdb->tagIdReturn = 7;
        $this->wpdb->deleteResult = 0;                  // nothing removed

        $ok = (new Manager())->remove_subscriber_tag(10, 7);

        $this->assertTrue($ok, 'already-absent relationship is the desired end state');
        $this->assertSame([], $this->wpdb->queries, 'no decrement when nothing was deleted');
        $this->assertSame([], $this->actions());
        $this->assertSame([], $this->cacheDeletes());
    }

    public function testRemoveSubscriberTagWithStringResolvesViaSlug(): void
    {
        $this->wpdb->slugReturn = 7;                    // slug → id
        $this->wpdb->deleteResult = 1;

        $ok = (new Manager())->remove_subscriber_tag(10, 'Gold');

        $this->assertTrue($ok);
        $this->assertContains(['dpemail_subscriber_tag_removed', 10, 7], $this->actions());
    }

    public function testRemoveSubscriberTagUnknownStringTagReturnsFalse(): void
    {
        $this->wpdb->slugReturn = null;                 // tag doesn't exist

        $ok = (new Manager())->remove_subscriber_tag(10, 'ghost');

        $this->assertFalse($ok);
        $this->assertSame([], $this->wpdb->deletes, 'no delete attempted for unknown tag');
    }

    public function testRemoveSubscriberTagUnknownIntTagReturnsFalse(): void
    {
        $this->wpdb->tagIdReturn = null;                // no such tag id

        $ok = (new Manager())->remove_subscriber_tag(10, 999);

        $this->assertFalse($ok);
        $this->assertSame([], $this->wpdb->deletes);
    }

    public function testRemoveSubscriberTagDeleteErrorReturnsFalse(): void
    {
        $this->wpdb->tagIdReturn = 7;
        $this->wpdb->deleteResult = false;              // DB error

        $ok = (new Manager())->remove_subscriber_tag(10, 7);

        $this->assertFalse($ok);
        $this->assertSame([], $this->actions());
        $this->assertSame([], $this->wpdb->queries, 'no decrement on delete error');
    }

    // ---- instance() ------------------------------------------------------

    public function testInstanceReturnsSameMemoizedManager(): void
    {
        $a = Manager::instance();
        $b = Manager::instance();

        $this->assertInstanceOf(Manager::class, $a);
        $this->assertSame($a, $b, 'instance() must memoise a single Manager');
    }
}

/**
 * Minimal programmable $wpdb fake for the tagging tests. Returns lookups by
 * inspecting the (prepared) SQL string and records inserts/queries/deletes.
 */
class FakeTaggingWpdb
{
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public int $rows_affected = 0;
    public string $last_error = '';

    /** @var array<int, array{0:string,1:array}> */
    public array $inserts = [];
    /** @var string[] */
    public array $queries = [];
    /** @var array<int, array{0:string,1:array}> */
    public array $deletes = [];

    /** Lookup return for "WHERE slug = …" (tags). int|null, or a queue (array) consumed in order. */
    public $slugReturn = null;
    /** Lookup return for tags "WHERE id = …" (get_var existence + get_row {id,name}). */
    public $tagIdReturn = null;
    public $tagRowReturn = null;
    /** Lookup return for subscriber_tags "WHERE subscriber_id = … AND tag_id = …". */
    public $pairReturn = null;
    /** get_row from subscribers "WHERE id = …". */
    public $subscriberReturn = null;

    public $insertResult = 1;
    public int $nextInsertId = 1;
    public $deleteResult = 1;

    public function prepare($query, ...$args)
    {
        if (\count($args) === 1 && \is_array($args[0])) {
            $args = $args[0];
        }
        $i = 0;
        return preg_replace_callback('/%[sdfF]/', static function () use (&$i, $args) {
            $v = $args[$i] ?? '';
            $i++;
            return \is_scalar($v) ? (string) $v : '';
        }, (string) $query);
    }

    private function consume(&$value)
    {
        if (\is_array($value)) {
            return array_shift($value);
        }
        return $value;
    }

    public function get_var($sql)
    {
        $sql = (string) $sql;
        if (str_contains($sql, 'wp_dpemail_subscriber_tags') && str_contains($sql, 'subscriber_id =')) {
            return $this->consume($this->pairReturn);
        }
        if (str_contains($sql, 'WHERE slug =')) {
            return $this->consume($this->slugReturn);
        }
        if (str_contains($sql, 'wp_dpemail_tags') && str_contains($sql, 'WHERE id =')) {
            return $this->consume($this->tagIdReturn);
        }
        return null;
    }

    public function get_row($sql)
    {
        $sql = (string) $sql;
        if (str_contains($sql, 'wp_dpemail_subscribers') && str_contains($sql, 'WHERE id =')) {
            return $this->subscriberReturn;
        }
        if (str_contains($sql, 'wp_dpemail_tags') && str_contains($sql, 'WHERE id =')) {
            return $this->tagRowReturn;
        }
        return null;
    }

    public function insert($table, $data)
    {
        $this->inserts[] = [$table, $data];
        if ($this->insertResult === false) {
            $this->rows_affected = 0;
            return false;
        }
        $this->insert_id = $this->nextInsertId;
        $this->rows_affected = 1;
        return 1;
    }

    public function delete($table, $where, $format = null)
    {
        $this->deletes[] = [$table, $where];
        if ($this->deleteResult === false) {
            $this->rows_affected = 0;
            return false;
        }
        $this->rows_affected = (int) $this->deleteResult;
        return $this->deleteResult;
    }

    public function query($sql)
    {
        $this->queries[] = (string) $sql;
        return 1;
    }
}
