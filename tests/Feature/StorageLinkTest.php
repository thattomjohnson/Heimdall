<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Tests\TestCase;

/**
 * The public/storage link is made at boot. On a fresh container several processes boot at once,
 * and a lost race used to throw "symlink(): File exists", which stopped the migrate step (0.9.0 login 500).
 */
class StorageLinkTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/storage-link-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/target', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['link', 'dangling'] as $name) {
            if (is_link($this->dir.'/'.$name)) {
                unlink($this->dir.'/'.$name);
            }
        }
        @rmdir($this->dir.'/target');
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function provider(): AppServiceProvider
    {
        return new AppServiceProvider($this->app);
    }

    public function test_makes_the_link_when_missing(): void
    {
        $link = $this->dir.'/link';

        $this->assertTrue($this->provider()->ensureStorageLink($link, $this->dir.'/target'));
        $this->assertSame($this->dir.'/target', readlink($link));
    }

    public function test_leaves_an_existing_link_alone(): void
    {
        $link = $this->dir.'/link';
        symlink($this->dir.'/target', $link);

        $this->assertFalse($this->provider()->ensureStorageLink($link, $this->dir.'/target'));
        $this->assertSame($this->dir.'/target', readlink($link));
    }

    public function test_a_link_that_cannot_be_made_does_not_throw(): void
    {
        // A dangling link looks missing to file_exists(), so symlink() is tried and fails (PHP follows the
        // dangling link, and its folder doesn't exist). A lost race fails the same way, with "File exists".
        // Either must be logged, not thrown, and the link left as it is.
        $link = $this->dir.'/dangling';
        symlink($this->dir.'/no-such-folder/gone', $link);

        $this->assertFalse($this->provider()->ensureStorageLink($link, $this->dir.'/target'));
        $this->assertSame($this->dir.'/no-such-folder/gone', readlink($link));
    }
}
