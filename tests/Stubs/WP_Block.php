<?php

declare(strict_types=1);

// Minimal stand-in for WordPress's WP_Block: render callbacks only read parsed_block.
if (!class_exists('WP_Block')) {
    class WP_Block
    {
        /** @var array<string,mixed> */
        public $parsed_block = [];

        /** @param array<string,mixed> $parsed_block */
        public function __construct(array $parsed_block = [])
        {
            $this->parsed_block = $parsed_block;
        }
    }
}
