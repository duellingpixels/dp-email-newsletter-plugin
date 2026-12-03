<?php

declare(strict_types=1);

namespace DpemailWP\Blocks;

class Categories
{
    public function __construct()
    {
        add_filter('block_categories_all', $this->register_block_categories(...), 10, 2);
    }

    /**
     * Register custom block categories
     */
    public function register_block_categories($categories, $post): array
    {
        return array_merge(
            $categories,
            [
                [
                    'slug' => 'dpemail',
                    'title' => __('DpemailWP', 'dp-email-newsletter'),
                    'icon' => 'email-alt',
                ],
            ],
        );
    }
}
