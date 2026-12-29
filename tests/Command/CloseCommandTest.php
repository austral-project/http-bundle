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

use Austral\HttpBundle\Command\CloseCommand;
use Austral\HttpBundle\Maintenance\SiteClosure;
use Austral\HttpBundle\Tests\Fixtures\TestClock;
use Austral\HttpBundle\Tests\Fixtures\TestLostFileStream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * austral:http:close: the site is closed only when the command succeeds.
 */
#[CoversClass(CloseCommand::class)]
final class CloseCommandTest extends TestCase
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

  public function testTheSiteIsClosed(): void
  {
    $closure = $this->closure();
    $tester = new CommandTester(new CloseCommand($closure));

    self::assertSame(Command::SUCCESS, $tester->execute([]));
    self::assertStringContainsString('The site is closed.', $tester->getDisplay());
    self::assertStringContainsString("File: {$this->directory}/closed.json", $tester->getDisplay());
    self::assertTrue($closure->isClosed());
    self::assertSame(3600, $closure->getRetryAfter());
  }

  public function testTheDurationOfAClosedSiteIsUpdated(): void
  {
    $closure = $this->closure();
    $tester = new CommandTester(new CloseCommand($closure));
    self::assertSame(Command::SUCCESS, $tester->execute(['--retry-after' => '600']));
    self::assertSame(600, $closure->getRetryAfter());

    self::assertSame(Command::SUCCESS, $tester->execute(['--retry-after' => '1200']));
    self::assertStringContainsString('already closed', $tester->getDisplay());
    self::assertSame(1200, $closure->getRetryAfter());
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function invalidDurations(): iterable
  {
    yield 'empty' => [''];
    yield 'zero' => ['0'];
    yield 'negative' => ['-60'];
    yield 'decimal' => ['1.5'];
    yield 'with a unit' => ['10min'];
    yield 'with a line break' => ["600\n"];
    yield 'too long' => ['10000000'];
  }

  #[DataProvider('invalidDurations')]
  public function testAnInvalidDurationIsRefused(string $retryAfter): void
  {
    $closure = $this->closure();
    $tester = new CommandTester(new CloseCommand($closure));

    self::assertSame(Command::INVALID, $tester->execute(['--retry-after' => $retryAfter]));
    self::assertStringContainsString('--retry-after must be a number of seconds', $tester->getDisplay());
    self::assertFalse($closure->isClosed());
  }

  /**
   * A file in the path of the directory: the writing fails for root too.
   */
  public function testAFailureIsNotASuccess(): void
  {
    file_put_contents($this->directory.'/file', '');
    $closure = new SiteClosure($this->directory.'/file/closed.json');
    $tester = new CommandTester(new CloseCommand($closure));

    self::assertSame(Command::FAILURE, $tester->execute([]));
    self::assertStringContainsString('The site cannot be closed', $tester->getDisplay());
    self::assertFalse($closure->isClosed());
  }

  /**
   * The file is written without error, and is not there.
   */
  public function testASiteThatIsNotClosedIsAFailure(): void
  {
    stream_wrapper_register('austral-lost', TestLostFileStream::class);
    try
    {
      $tester = new CommandTester(new CloseCommand(new SiteClosure('austral-lost://shared/closed.json')));

      self::assertSame(Command::FAILURE, $tester->execute([]));
      self::assertStringContainsString('The site is not closed', $tester->getDisplay());
      self::assertStringContainsString('austral-lost://shared/closed.json', $tester->getDisplay());
    }
    finally
    {
      stream_wrapper_unregister('austral-lost');
    }
  }

  public function testAFileThatIsNotAbsoluteIsAFailure(): void
  {
    $tester = new CommandTester(new CloseCommand(new SiteClosure('var/closed.json')));

    self::assertSame(Command::FAILURE, $tester->execute([]));
    self::assertStringContainsString('got "var/closed.json"', $tester->getDisplay());
  }

  private function closure(): SiteClosure
  {
    return new SiteClosure($this->directory.'/closed.json', 3600, new TestClock());
  }
}
