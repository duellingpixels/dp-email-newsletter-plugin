<?php

declare(strict_types=1);

use DpemailWP\Database\TableResolver;
use DpemailWP\Subscriber\Manager;

/**
 * Integration coverage for the public subscriber-tagging API
 * (ensure_tag / add_subscriber_tag / remove_subscriber_tag) added to
 * Subscriber\Manager. These need a real MySQL connection, so they run under the
 * WordPress test suite (WP_TESTS_DIR) in CI — not the DB-less Brain\Monkey unit
 * suite. (The unit suite proves the branch logic, hook order and cache calls;
 * this suite proves what stubs cannot.)
 *
 * What this proves that the unit tests cannot:
 *   - tags.slug UNIQUE makes ensure_tag genuinely create-or-get.
 *   - subscriber_tags UNIQUE(subscriber_id, tag_id) makes a duplicate attach
 *     impossible, and subscriber_count stays accurate (no double count, never
 *     negative) across real add/remove.
 *   - The tagged subscriber is visible to the TableResolver-based read path the
 *     broadcast/segment consumption relies on.
 *
 * Prefix mode is PINNED to dpemail_ (dpemail_use_new_prefix = true) and the
 * tables are built standalone so TableResolver resolves to exactly these tables.
 * NOTE: consumption is asserted via Manager::get_subscriber_tags() /
 * get_tags_for_subscribers() (TableResolver-based). SegmentQueryBuilder is
 * deliberately NOT exercised here: it hard-codes the emailit_ prefix
 * (SegmentQueryBuilder.php:292,302) and would not see these dpemail_ tables —
 * that pre-existing divergence is out of scope for this API (spec §9 Q5).
 */
final class SubscriberTaggingApiTest extends WP_UnitTestCase
{
    private string $tags;
    private string $subscriber_tags;
    private string $subscribers;
    private int $subscriber_id;

    public function setUp(): void
    {
        parent::setUp();
        global $wpdb;

        // Pin prefix mode so TableResolver resolves to the dpemail_ tables below.
        update_option('dpemail_use_new_prefix', true);
        TableResolver::reset();

        $this->subscribers = $wpdb->prefix . 'dpemail_subscribers';
        $this->tags = $wpdb->prefix . 'dpemail_tags';
        $this->subscriber_tags = $wpdb->prefix . 'dpemail_subscriber_tags';
        $charset = $wpdb->get_charset_collate();

        $wpdb->query("DROP TABLE IF EXISTS {$this->subscriber_tags}");
        $wpdb->query("DROP TABLE IF EXISTS {$this->tags}");
        $wpdb->query("DROP TABLE IF EXISTS {$this->subscribers}");

        $wpdb->query(
            "CREATE TABLE {$this->subscribers} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                email varchar(255) NOT NULL,
                status varchar(20) NOT NULL DEFAULT 'active',
                PRIMARY KEY (id),
                UNIQUE KEY email (email)
            ) {$charset}"
        );

        // Faithful to Schema::create_tags_table() — the slug UNIQUE is the point.
        $wpdb->query(
            "CREATE TABLE {$this->tags} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                name varchar(255) NOT NULL,
                slug varchar(255) NOT NULL,
                description text,
                color varchar(7) DEFAULT '#3498db',
                subscriber_count int(11) DEFAULT 0,
                created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY unique_slug (slug),
                KEY name (name)
            ) {$charset}"
        );

        // Faithful to Schema::create_subscriber_tags_table() — UNIQUE pair + FKs.
        $wpdb->query(
            "CREATE TABLE {$this->subscriber_tags} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                subscriber_id bigint(20) unsigned NOT NULL,
                tag_id bigint(20) unsigned NOT NULL,
                created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY unique_subscriber_tag (subscriber_id, tag_id),
                KEY subscriber_id (subscriber_id),
                KEY tag_id (tag_id),
                FOREIGN KEY (subscriber_id) REFERENCES {$this->subscribers}(id) ON DELETE CASCADE,
                FOREIGN KEY (tag_id) REFERENCES {$this->tags}(id) ON DELETE CASCADE
            ) {$charset}"
        );

        $wpdb->insert($this->subscribers, ['email' => 'tagme@example.com', 'status' => 'active']);
        $this->subscriber_id = (int) $wpdb->insert_id;
    }

    public function tearDown(): void
    {
        global $wpdb;
        $wpdb->query("DROP TABLE IF EXISTS {$this->subscriber_tags}");
        $wpdb->query("DROP TABLE IF EXISTS {$this->tags}");
        $wpdb->query("DROP TABLE IF EXISTS {$this->subscribers}");
        delete_option('dpemail_use_new_prefix');
        TableResolver::reset();
        parent::tearDown();
    }

    private function count_rows(string $table): int
    {
        global $wpdb;
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
    }

    private function subscriber_count(int $tag_id): int
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT subscriber_count FROM {$this->tags} WHERE id = %d",
            $tag_id,
        ));
    }

    public function test_ensure_tag_is_create_or_get(): void
    {
        $manager = new Manager();

        $first = $manager->ensure_tag('Summit 2026 Melbourne');
        $again = $manager->ensure_tag('  summit 2026 melbourne  '); // same slug

        self::assertGreaterThan(0, $first);
        self::assertSame($first, $again, 'same slug must resolve to the same id');
        self::assertSame(1, $this->count_rows($this->tags), 'no second tag row created');
    }

    public function test_add_subscriber_tag_attaches_and_counts_once(): void
    {
        $manager = new Manager();

        $ok = $manager->add_subscriber_tag($this->subscriber_id, 'summit-melbourne');

        self::assertTrue($ok);
        self::assertSame(1, $this->count_rows($this->subscriber_tags));
        $tag_id = $manager->ensure_tag('summit-melbourne');
        self::assertSame(1, $this->subscriber_count($tag_id));
    }

    public function test_add_subscriber_tag_is_idempotent_no_double_count(): void
    {
        $manager = new Manager();

        $manager->add_subscriber_tag($this->subscriber_id, 'vip');
        $manager->add_subscriber_tag($this->subscriber_id, 'vip');
        $manager->add_subscriber_tag($this->subscriber_id, 'vip');

        self::assertSame(1, $this->count_rows($this->subscriber_tags), 'UNIQUE pair prevents duplicates');
        self::assertSame(1, $this->subscriber_count($manager->ensure_tag('vip')));
    }

    public function test_remove_subscriber_tag_decrements_and_floors_at_zero(): void
    {
        $manager = new Manager();
        $tag_id = $manager->ensure_tag('cancelme');
        $manager->add_subscriber_tag($this->subscriber_id, $tag_id);

        self::assertTrue($manager->remove_subscriber_tag($this->subscriber_id, $tag_id));
        self::assertSame(0, $this->count_rows($this->subscriber_tags));
        self::assertSame(0, $this->subscriber_count($tag_id));

        // Removing again is an idempotent no-op and must not go negative.
        self::assertTrue($manager->remove_subscriber_tag($this->subscriber_id, $tag_id));
        self::assertSame(0, $this->subscriber_count($tag_id));
    }

    public function test_add_fires_automation_hook_with_three_args(): void
    {
        $captured = [];
        add_action('dpemail_subscriber_tagged', static function ($sid, $tid, $name) use (&$captured) {
            $captured = [$sid, $tid, $name];
        }, 10, 3);

        $manager = new Manager();
        $tag_id = $manager->ensure_tag('Automation Trigger');
        $manager->add_subscriber_tag($this->subscriber_id, $tag_id);

        self::assertSame([$this->subscriber_id, $tag_id, 'Automation Trigger'], $captured);
    }

    public function test_admin_tag_cache_is_invalidated_on_add(): void
    {
        wp_cache_set('dpemail_all_tags_with_counts', ['stale'], 'dpemail', 900);

        (new Manager())->add_subscriber_tag($this->subscriber_id, 'fresh');

        self::assertFalse(
            wp_cache_get('dpemail_all_tags_with_counts', 'dpemail'),
            'public add must bust the admin tag cache',
        );
    }

    public function test_tagged_subscriber_visible_to_tableresolver_read_path(): void
    {
        $manager = new Manager();
        $tag_id = $manager->ensure_tag('melbourne-attendees');
        $manager->add_subscriber_tag($this->subscriber_id, $tag_id);

        // The consumption side (broadcast/segment) reads via TableResolver.
        $tags = $manager->get_subscriber_tags($this->subscriber_id);
        self::assertCount(1, $tags);
        self::assertSame($tag_id, (int) $tags[0]->id);

        $batched = $manager->get_tags_for_subscribers([$this->subscriber_id]);
        self::assertArrayHasKey($this->subscriber_id, $batched);
        self::assertCount(1, $batched[$this->subscriber_id]);
    }
}
