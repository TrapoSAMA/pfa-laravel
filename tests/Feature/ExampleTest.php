<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

final class ExampleTest extends TestCase
{
    public function test_unconfigured_installation_displays_the_welcome_page(): void
    {
        config(['postfixadmin.configured' => false]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Welcome to Postfix Admin');
    }

    public function test_configured_installation_redirects_to_admin_login(): void
    {
        config([
            'postfixadmin.configured' => true,
        ]);

        $this->get('/')->assertRedirect(route('postfixadmin.admin.login'));
        $this->get('/main.php')->assertRedirect(route('postfixadmin.admin.login'));
    }

    public function test_mailbox_portal_redirects_to_mailbox_login(): void
    {

        $this->get('/users')->assertRedirect(route('postfixadmin.mailbox.login'));
        $this->get('/users/index.php')->assertRedirect(route('postfixadmin.mailbox.login'));
        $this->withSession(['pfa.admin' => ['username' => 'admin']])
            ->get('/users/main.php')
            ->assertRedirect(route('postfixadmin.mailbox.login'));
    }
}
