<?php

declare(strict_types=1);

use DpemailWP\Database\TableResolver;
use DpemailWP\Segmentation\SegmentQueryBuilder;

/**
 * Pins SegmentQueryBuilder to TableResolver-resolved table names (requires WP test suite).
 *
 * Forces new-prefix mode in setUp so the resolved names are dpemail_* and any
 * hard-coded emailit_* literal is detectable in the generated SQL.
 */
class SegmentQueryBuilderPrefixTest extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        update_option('dpemail_use_new_prefix', true);
        TableResolver::reset();
        (new \DpemailWP\Database\Schema())->create_tables();
        TableResolver::reset();
    }

    public function tearDown(): void
    {
        TableResolver::reset();
        parent::tearDown();
    }

    /**
     * Builds a query with a subscriber_tag has_any condition and asserts:
     *  - the JOIN uses the TableResolver-resolved dpemail_subscriber_tags name
     *  - the literal emailit_subscriber_tags string is absent
     */
    public function testTagHasAnyConditionUsesResolvedTable(): void
    {
        global $wpdb;

        $conditions = [
            'operator' => 'AND',
            'rules' => [
                [
                    'type'     => 'subscriber_tag',
                    'operator' => 'has_any',
                    'value'    => [1, 2],
                ],
            ],
        ];

        $subscribers_table = TableResolver::get('subscribers');
        $builder = new SegmentQueryBuilder($wpdb);
        $sql = $builder->build_query($conditions, $subscribers_table);

        $expected_table = TableResolver::get('subscriber_tags');

        $this->assertStringContainsString(
            $expected_table,
            $sql,
            'The JOIN must reference the TableResolver-resolved subscriber_tags table name.',
        );
        $this->assertStringNotContainsString(
            'emailit_subscriber_tags',
            $sql,
            'Hard-coded emailit_subscriber_tags must not appear in the generated SQL.',
        );
    }

    /**
     * Builds a query with a subscriber_tag has_all condition (2 tag IDs) and asserts:
     *  - both the outer JOIN and the inner subquery use the resolved table name
     *  - the literal emailit_subscriber_tags string is absent
     */
    public function testTagHasAllSubqueryUsesResolvedTable(): void
    {
        global $wpdb;

        $conditions = [
            'operator' => 'AND',
            'rules' => [
                [
                    'type'     => 'subscriber_tag',
                    'operator' => 'has_all',
                    'value'    => [3, 7],
                ],
            ],
        ];

        $subscribers_table = TableResolver::get('subscribers');
        $builder = new SegmentQueryBuilder($wpdb);
        $sql = $builder->build_query($conditions, $subscribers_table);

        $expected_table = TableResolver::get('subscriber_tags');

        $this->assertStringContainsString(
            $expected_table,
            $sql,
            'The has_all subquery must reference the TableResolver-resolved subscriber_tags table name.',
        );
        $this->assertStringNotContainsString(
            'emailit_subscriber_tags',
            $sql,
            'Hard-coded emailit_subscriber_tags must not appear in the has_all generated SQL.',
        );
    }

    /**
     * Builds a query with a subscriber_meta equals condition and asserts:
     *  - the JOIN uses the TableResolver-resolved dpemail_subscriber_meta name
     *  - the literal emailit_subscriber_meta string is absent
     */
    public function testMetaConditionUsesResolvedTable(): void
    {
        global $wpdb;

        $conditions = [
            'operator' => 'AND',
            'rules' => [
                [
                    'type'     => 'subscriber_meta',
                    'operator' => 'equals',
                    'meta_key' => 'industry',
                    'value'    => 'tech',
                ],
            ],
        ];

        $subscribers_table = TableResolver::get('subscribers');
        $builder = new SegmentQueryBuilder($wpdb);
        $sql = $builder->build_query($conditions, $subscribers_table);

        $expected_table = TableResolver::get('subscriber_meta');

        $this->assertStringContainsString(
            $expected_table,
            $sql,
            'The JOIN must reference the TableResolver-resolved subscriber_meta table name.',
        );
        $this->assertStringNotContainsString(
            'emailit_subscriber_meta',
            $sql,
            'Hard-coded emailit_subscriber_meta must not appear in the generated SQL.',
        );
    }

    /**
     * Builds a query with an email_engagement condition where count > 1 (the subquery
     * branch that already used TableResolver for subscribers/events but previously
     * hard-coded the outer JOIN's events table). Asserts:
     *  - the outer JOIN uses the TableResolver-resolved dpemail_events name
     *  - the subquery uses the TableResolver-resolved dpemail_events name
     *  - the literal emailit_events string is absent anywhere in the SQL
     *
     * This is the regression-magnet path: count > 1 mixes the resolved subquery with
     * what was the hard-coded outer JOIN before this fix.
     */
    public function testEngagementCountGreaterThanOneUsesResolvedTables(): void
    {
        global $wpdb;

        $conditions = [
            'operator' => 'AND',
            'rules' => [
                [
                    'type'            => 'email_engagement',
                    'engagement_type' => 'opened',
                    'operator'        => 'within_days',
                    'value'           => 30,
                    'count'           => 3,
                ],
            ],
        ];

        $subscribers_table = TableResolver::get('subscribers');
        $builder = new SegmentQueryBuilder($wpdb);
        $sql = $builder->build_query($conditions, $subscribers_table);

        $expected_events_table = TableResolver::get('events');

        $this->assertStringContainsString(
            $expected_events_table,
            $sql,
            'The generated SQL must reference the TableResolver-resolved events table name.',
        );
        $this->assertStringNotContainsString(
            'emailit_events',
            $sql,
            'Hard-coded emailit_events must not appear anywhere in the generated SQL (including the outer JOIN).',
        );
    }
}
