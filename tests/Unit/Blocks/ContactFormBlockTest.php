<?php

use PHPUnit\Framework\TestCase;

// Stub add_action only — extend this list when testing register_block() or enqueue_editor_assets()
if (!function_exists('add_action')) {
    function add_action($hook, $callback, $priority = 10, $args = 1) {}
}

$GLOBALS['__cf_registered'] = null;
if (!function_exists('register_block_type')) {
    function register_block_type($name, $args = []) { $GLOBALS['__cf_registered'] = $args; return true; }
}

final class ContactFormBlockTest extends TestCase
{
    public function testDefaultFieldsContainsAllEightBuiltIns(): void
    {
        $block = new \DpemailWP\Blocks\ContactForm();
        $fields = $block->get_default_fields();

        $names = array_column($fields, 'name');
        $this->assertContains('first_name', $names);
        $this->assertContains('last_name', $names);
        $this->assertContains('email', $names);
        $this->assertContains('phone', $names);
        $this->assertContains('company', $names);
        $this->assertContains('subject', $names);
        $this->assertContains('message', $names);
        $this->assertContains('newsletter_optin', $names);
        $this->assertCount(8, $fields);
    }

    public function testDefaultFieldsHaveCorrectKind(): void
    {
        $block = new \DpemailWP\Blocks\ContactForm();
        $fields = $block->get_default_fields();

        foreach ($fields as $field) {
            $this->assertSame('built_in', $field['kind']);
        }
    }

    public function testDefaultFieldsLockedFieldsAreRequired(): void
    {
        $block = new \DpemailWP\Blocks\ContactForm();
        $fields = $block->get_default_fields();
        $by_name = array_column($fields, null, 'name');

        foreach (['first_name', 'last_name', 'email', 'message'] as $locked) {
            $this->assertTrue($by_name[$locked]['required'], "$locked must be required");
            $this->assertTrue($by_name[$locked]['enabled'], "$locked must be enabled");
        }
    }

    public function testDefaultFieldsIdsFollowConvention(): void
    {
        $block = new \DpemailWP\Blocks\ContactForm();
        $fields = $block->get_default_fields();

        foreach ($fields as $field) {
            $this->assertSame('built_in:' . $field['name'], $field['id']);
        }
    }

    public function testRenderFromBlockProducesFormTag(): void
    {
        if (!\function_exists('wp_nonce_field')) {
            $this->markTestSkipped('WordPress stubs not available');
        }

        $handler = new \DpemailWP\Forms\ContactForm();
        $atts = [
            'title'      => 'Get In Touch',
            'showTitle'  => true,
            'buttonText' => 'Send',
            'fields'     => [
                ['id' => 'built_in:first_name', 'kind' => 'built_in', 'name' => 'first_name', 'label' => 'First Name', 'type' => 'text', 'required' => true, 'enabled' => true],
                ['id' => 'built_in:email',      'kind' => 'built_in', 'name' => 'email',      'label' => 'Email',      'type' => 'email','required' => true, 'enabled' => true],
                ['id' => 'built_in:message',    'kind' => 'built_in', 'name' => 'message',    'label' => 'Message',    'type' => 'textarea','required' => true, 'enabled' => true],
            ],
        ];

        ob_start();
        $handler->render_from_block($atts);
        $html = ob_get_clean();

        $this->assertStringContainsString('<form', $html);
        $this->assertStringContainsString('Get In Touch', $html);
        $this->assertStringContainsString('name="first_name"', $html);
        $this->assertStringContainsString('name="email"', $html);
    }

    public function testDisabledBuiltInFieldAbsentFromOutput(): void
    {
        if (!\function_exists('wp_nonce_field')) {
            $this->markTestSkipped('WordPress stubs not available');
        }

        $handler = new \DpemailWP\Forms\ContactForm();
        $atts = [
            'title'  => '',
            'fields' => [
                ['id' => 'built_in:first_name', 'kind' => 'built_in', 'name' => 'first_name', 'label' => 'First Name', 'type' => 'text',  'required' => true,  'enabled' => true],
                ['id' => 'built_in:phone',      'kind' => 'built_in', 'name' => 'phone',      'label' => 'Phone',      'type' => 'tel',   'required' => false, 'enabled' => false],
                ['id' => 'built_in:email',      'kind' => 'built_in', 'name' => 'email',      'label' => 'Email',      'type' => 'email', 'required' => true,  'enabled' => true],
                ['id' => 'built_in:message',    'kind' => 'built_in', 'name' => 'message',    'label' => 'Message',    'type' => 'textarea','required' => true, 'enabled' => true],
            ],
        ];

        ob_start();
        $handler->render_from_block($atts);
        $html = ob_get_clean();

        $this->assertStringNotContainsString('name="phone"', $html);
        $this->assertStringContainsString('name="first_name"', $html);
    }

    public function testRegisterBlockDeclaresNewAttributes(): void
    {
        if (!function_exists('register_block_type') || !function_exists('add_action')) {
            $this->markTestSkipped('WordPress stubs not available');
        }

        $GLOBALS['__cf_registered'] = null;
        (new \DpemailWP\Blocks\ContactForm())->register_block();

        $args = $GLOBALS['__cf_registered'];
        $this->assertIsArray($args, 'register_block_type should have been called');
        $this->assertArrayHasKey('blockId', $args['attributes']);
        $this->assertArrayHasKey('notificationEmails', $args['attributes']);
        $this->assertSame('', $args['attributes']['blockId']['default']);
        $this->assertSame('', $args['attributes']['notificationEmails']['default']);
    }

    public function testRenderEmitsBlockIdHiddenFieldWhenSet(): void
    {
        if (!\function_exists('wp_nonce_field')) {
            $this->markTestSkipped('WordPress stubs not available');
        }

        $handler = new \DpemailWP\Forms\ContactForm();
        $atts = [
            'title'   => '',
            'blockId' => 'cf-test123',
            'fields'  => [
                ['id' => 'built_in:email',   'kind' => 'built_in', 'name' => 'email',   'label' => 'Email',   'type' => 'email',    'required' => true, 'enabled' => true],
                ['id' => 'built_in:message', 'kind' => 'built_in', 'name' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => true, 'enabled' => true],
            ],
        ];

        ob_start();
        $handler->render_from_block($atts);
        $html = ob_get_clean();

        $this->assertStringContainsString('name="dpemail_block_id"', $html);
        $this->assertStringContainsString('value="cf-test123"', $html);
    }

    public function testCustomFieldRenderedAtCorrectPosition(): void
    {
        if (!\function_exists('wp_nonce_field')) {
            $this->markTestSkipped('WordPress stubs not available');
        }

        $handler = new \DpemailWP\Forms\ContactForm();
        $atts = [
            'title'  => '',
            'fields' => [
                ['id' => 'built_in:email',   'kind' => 'built_in', 'name' => 'email',   'label' => 'Email',   'type' => 'email',   'required' => true,  'enabled' => true],
                ['id' => 'custom:budget',    'kind' => 'custom',   'name' => 'budget',  'label' => 'Budget',  'type' => 'select',  'required' => false, 'enabled' => true, 'options' => ['Low', 'High'], 'placeholder' => '', 'value' => ''],
                ['id' => 'built_in:message', 'kind' => 'built_in', 'name' => 'message', 'label' => 'Message', 'type' => 'textarea','required' => true,  'enabled' => true],
            ],
        ];

        ob_start();
        $handler->render_from_block($atts);
        $html = ob_get_clean();

        $emailPos  = strpos($html, 'name="email"');
        $budgetPos = strpos($html, 'name="custom_budget"');
        $msgPos    = strpos($html, 'name="message"');

        $this->assertLessThan($budgetPos, $emailPos, 'email should appear before budget');
        $this->assertLessThan($msgPos, $budgetPos, 'budget should appear before message');
    }
}
