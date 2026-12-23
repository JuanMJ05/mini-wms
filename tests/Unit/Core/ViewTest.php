<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Core;

use InvalidArgumentException;
use MiniWms\Core\View;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ViewTest extends TestCase
{
    private string $directory;

    private View $view;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mini-wms-view-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory . '/hello.php', 'Hello <?= e($name) ?>');
        file_put_contents($this->directory . '/layout.php', '<main><?= $content ?></main>');
        $this->view = new View($this->directory);
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/hello.php');
        unlink($this->directory . '/layout.php');
        rmdir($this->directory);
    }

    #[Test]
    public function escapesOutputAndWrapsItInTheLayout(): void
    {
        $html = $this->view->render('hello', ['name' => '<b>"Ann"</b>']);

        self::assertSame('<main>Hello &lt;b&gt;&quot;Ann&quot;&lt;/b&gt;</main>', $html);
    }

    #[Test]
    public function rendersSharedDataWithoutALayout(): void
    {
        $this->view->share('name', 'Ann');

        self::assertSame('Hello Ann', $this->view->render('hello', [], null));
    }

    #[Test]
    public function rejectsPathTraversal(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->view->render('../hello');
    }
}
