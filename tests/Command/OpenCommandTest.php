<?php

/*
 * This file is part of the Austral Http Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Austral\HttpBundle\Tests\Command;

use Austral\HttpBundle\Command\OpenCommand;
use Austral\HttpBundle\Maintenance\SiteClosure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * austral:http:open: a site already open is not an error, a file that stays is one.
 */
#[CoversClass(OpenCommand::class)]
final class OpenCommandTest extends TestCase
{
  private string $directory;

  protected function setUp(): void
  {
    $this->directory = sys_get_temp_dir().'/austral-closure-'.bin2hex(random_bytes(8));
    new Filesystem()->mkdir($this->directory);
  }

  protected function tearDown(): void
  {
    new Filesystem()->remove($this->directory);
  }

  public function testTheSiteIsOpened(): void
  {
    $closure = new SiteClosure($this->directory.'/closed.json');
    $closure->close();
    $tester = new CommandTester(new OpenCommand($closure));

    self::assertSame(Command::SUCCESS, $tester->execute([]));
    self::assertStringContainsString('The site is open.', $tester->getDisplay());
    self::assertStringContainsString("File: {$this->directory}/closed.json", $tester->getDisplay());
    self::assertFalse($closure->isClosed());

    self::assertSame(Command::SUCCESS, $tester->execute([]));
    self::assertStringContainsString('The site was not closed.', $tester->getDisplay());
  }

  public function testAFileThatIsNotAbsoluteIsAFailure(): void
  {
    $tester = new CommandTester(new OpenCommand(new SiteClosure('var/closed.json')));

    self::assertSame(Command::FAILURE, $tester->execute([]));
    self::assertStringContainsString('got "var/closed.json"', $tester->getDisplay());
  }

  /**
   * A file of /proc: nobody can remove it, root neither.
   */
  public function testAFailureIsNotASuccess(): void
  {
    if (!is_file('/proc/version'))
    {
      self::markTestSkipped('Needs /proc (Linux).');
    }
    $closure = new SiteClosure('/proc/version');
    $tester = new CommandTester(new OpenCommand($closure));

    self::assertSame(Command::FAILURE, $tester->execute([]));
    self::assertStringContainsString('The site cannot be opened', $tester->getDisplay());
    self::assertTrue($closure->isClosed());
  }
}
