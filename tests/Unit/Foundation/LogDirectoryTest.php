<?php

declare(strict_types=1);

namespace Tests\Yard\DigiD\Foundation;

use Tests\Yard\DigiD\TestCase;
use WP_Mock;

use function Yard\DigiD\Foundation\Helpers\is_inside_directory;
use function Yard\DigiD\Foundation\Helpers\log_directory;
use function Yard\DigiD\Foundation\Helpers\storage_path;
use function Yard\DigiD\Foundation\Helpers\wordpress_document_root;

class LogDirectoryTest extends TestCase
{
    private string $root;
    private mixed $documentRoot;

    public function setUp(): void
    {
        WP_Mock::setUp();

        $this->root = sys_get_temp_dir() . '/digid-log-directory-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/public/logs', 0777, true);
        mkdir($this->root . '/storage/logs', 0777, true);

        $this->documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '/public';
    }

    public function tearDown(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->documentRoot;

        foreach (['public/logs', 'public', 'storage/logs', 'storage', ''] as $directory) {
            @rmdir(rtrim($this->root . '/' . $directory, '/'));
        }

        WP_Mock::tearDown();
    }

    /** @test */
    public function it_defaults_to_the_logs_directory_in_the_project_storage(): void
    {
        WP_Mock::onFilter('owc_gravityforms_digid_log_directory')
            ->with(storage_path('logs'))
            ->reply($this->root . '/storage/logs');

        $this->assertSame(realpath($this->root . '/storage/logs'), log_directory());
    }

    /** @test */
    public function it_refuses_a_directory_inside_the_document_root(): void
    {
        WP_Mock::onFilter('owc_gravityforms_digid_log_directory')
            ->with(storage_path('logs'))
            ->reply($this->root . '/public/logs');

        $this->assertNull(log_directory());
    }

    /** @test */
    public function it_refuses_the_document_root_itself(): void
    {
        WP_Mock::onFilter('owc_gravityforms_digid_log_directory')
            ->with(storage_path('logs'))
            ->reply($this->root . '/public/');

        $this->assertNull(log_directory());
    }

    /** @test */
    public function it_refuses_a_directory_that_does_not_exist(): void
    {
        WP_Mock::onFilter('owc_gravityforms_digid_log_directory')
            ->with(storage_path('logs'))
            ->reply($this->root . '/missing');

        $this->assertNull(log_directory());
    }

    /** @test */
    public function it_refuses_every_directory_when_the_document_root_cannot_be_established(): void
    {
        // In the tests ABSPATH is empty, so the document root cannot be derived from WordPress either.
        unset($_SERVER['DOCUMENT_ROOT']);
        WP_Mock::onFilter('owc_gravityforms_digid_log_directory')
            ->with(storage_path('logs'))
            ->reply($this->root . '/storage/logs');

        $this->assertNull(log_directory());
    }

    /** @test */
    public function it_refuses_every_directory_when_the_document_root_does_not_exist(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->root . '/missing';
        WP_Mock::onFilter('owc_gravityforms_digid_log_directory')
            ->with(storage_path('logs'))
            ->reply($this->root . '/storage/logs');

        $this->assertNull(log_directory());
    }

    /** @test */
    public function it_derives_the_document_root_of_a_wordpress_installation_in_a_subdirectory(): void
    {
        mkdir($this->root . '/public/wp');
        touch($this->root . '/public/index.php');

        try {
            $this->assertSame(realpath($this->root . '/public'), wordpress_document_root($this->root . '/public/wp/'));
        } finally {
            unlink($this->root . '/public/index.php');
            rmdir($this->root . '/public/wp');
        }
    }

    /** @test */
    public function it_derives_the_document_root_of_a_standard_wordpress_installation(): void
    {
        $this->assertSame(realpath($this->root . '/public'), wordpress_document_root($this->root . '/public/'));
    }

    /** @test */
    public function it_derives_no_document_root_without_a_wordpress_path(): void
    {
        $this->assertNull(wordpress_document_root(''));
        $this->assertNull(wordpress_document_root('/'));
        $this->assertNull(wordpress_document_root($this->root . '/missing/'));
    }

    /** @test */
    public function it_does_not_mistake_a_sibling_of_the_document_root_for_a_directory_inside_it(): void
    {
        mkdir($this->root . '/public-logs');
        WP_Mock::onFilter('owc_gravityforms_digid_log_directory')
            ->with(storage_path('logs'))
            ->reply($this->root . '/public-logs');

        try {
            $this->assertSame(realpath($this->root . '/public-logs'), log_directory());
        } finally {
            rmdir($this->root . '/public-logs');
        }
    }

    /** @test */
    public function it_recognises_a_windows_directory_inside_the_document_root(): void
    {
        $this->assertTrue(is_inside_directory('C:\\inetpub\\wwwroot\\logs', ['C:\\inetpub\\wwwroot'], true));
        $this->assertTrue(is_inside_directory('C:\\inetpub\\wwwroot', ['C:\\inetpub\\wwwroot\\'], true));
        $this->assertTrue(is_inside_directory('c:\\InetPub\\WWWRoot\\logs', ['C:\\inetpub\\wwwroot'], true));
        $this->assertFalse(is_inside_directory('C:\\inetpub\\wwwroot-logs', ['C:\\inetpub\\wwwroot'], true));
        $this->assertFalse(is_inside_directory('C:\\digid\\logs', ['C:\\inetpub\\wwwroot'], true));
    }

    /** @test */
    public function it_only_ignores_case_when_asked(): void
    {
        $this->assertFalse(is_inside_directory('/var/WWW/logs', ['/var/www'], false));
        $this->assertTrue(is_inside_directory('/var/www/logs', ['/var/www/'], false));
    }
}
