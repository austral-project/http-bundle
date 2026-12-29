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

namespace Austral\HttpBundle\Tests\Maintenance;

use Austral\HttpBundle\Maintenance\SiteClosure;
use Austral\HttpBundle\Tests\Fixtures\TestClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The closure of the whole site: the presence of the file closes the site, whatever it contains.
 */
#[CoversClass(SiteClosure::class)]
final class SiteClosureTest extends TestCase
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

  public function testCloseAndOpen(): void
  {
    $closure = new SiteClosure($this->file());
    self::assertFalse($closure->isClosed(), 'Open by default.');

    $closure->close();
    self::assertTrue($closure->isClosed());
    self::assertTrue(new SiteClosure($this->file())->isClosed(), 'Closed for every process.');

    $closure->open();
    self::assertFalse($closure->isClosed());
    self::assertFileDoesNotExist($this->file());

    $closure->open();
    self::assertFalse($closure->isClosed(), 'Opening an open site does nothing.');
  }

  /**
   * A long-running process keeps the same service: the file is read at every call.
   */
  public function testTheFileOfAnotherProcessIsSeen(): void
  {
    $closure = new SiteClosure($this->file());
    $other = new SiteClosure($this->file());
    self::assertFalse($closure->isClosed());

    $other->close(600);
    self::assertTrue($closure->isClosed());

    $other->open();
    self::assertFalse($closure->isClosed());
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function contentsWithoutDuration(): iterable
  {
    yield 'empty' => [''];
    yield 'truncated JSON' => ['{"openAt": 18'];
    yield 'not JSON' => ['closed'];
    yield 'null' => ['null'];
    yield 'a number' => ['42'];
    yield 'a list' => ['[]'];
    yield 'no duration' => ['{"openAt": null}'];
    yield 'a date that is not a timestamp' => ['{"openAt": "tomorrow"}'];
  }

  #[DataProvider('contentsWithoutDuration')]
  public function testThePresenceOfTheFileIsEnough(string $content): void
  {
    file_put_contents($this->file(), $content);
    $closure = new SiteClosure($this->file(), 900);

    self::assertTrue($closure->isClosed());
    self::assertSame(900, $closure->getRetryAfter());
  }

  public function testTheSecondsLeft(): void
  {
    $clock = new TestClock();
    $closure = new SiteClosure($this->file(), 3600, $clock);
    $closure->close(600);
    self::assertSame(600, $closure->getRetryAfter());

    $clock->timestamp += 599;
    self::assertSame(1, $closure->getRetryAfter());

    ++$clock->timestamp;
    self::assertSame(SiteClosure::OVERDUE_RETRY_AFTER, $closure->getRetryAfter(), 'The duration is over.');

    $clock->timestamp += 86400;
    self::assertSame(SiteClosure::OVERDUE_RETRY_AFTER, $closure->getRetryAfter(), 'Never negative.');
    self::assertTrue($closure->isClosed(), 'The site does not open by itself.');
  }

  public function testClosingAgainReplacesTheDuration(): void
  {
    $clock = new TestClock();
    $closure = new SiteClosure($this->file(), 3600, $clock);
    $closure->close(600);
    $clock->timestamp += 500;

    $closure->close(1200);
    self::assertSame(1200, $closure->getRetryAfter());

    $closure->close();
    self::assertSame(3600, $closure->getRetryAfter(), 'Without duration, the one of the configuration.');
  }

  /**
   * @return iterable<string, array{int}>
   */
  public static function invalidDurations(): iterable
  {
    yield 'zero' => [0];
    yield 'negative' => [-60];
  }

  #[DataProvider('invalidDurations')]
  public function testAnInvalidDurationDoesNotCloseTheSite(int $retryAfter): void
  {
    $closure = new SiteClosure($this->file());
    try
    {
      $closure->close($retryAfter);
      self::fail('The duration must be refused.');
    }
    catch (\InvalidArgumentException $e)
    {
      self::assertStringContainsString((string) $retryAfter, $e->getMessage());
    }
    self::assertFalse($closure->isClosed());
  }

  public function testTheMissingDirectoryIsCreated(): void
  {
    $closure = new SiteClosure($this->directory.'/shared/state/closed.json');
    $closure->close();

    self::assertTrue($closure->isClosed());
  }

  /**
   * A file in the path of the directory: the writing fails for root too.
   */
  public function testAPathThatCannotBeWritten(): void
  {
    file_put_contents($this->directory.'/file', '');
    $closure = new SiteClosure($this->directory.'/file/closed.json');

    $this->expectException(IOException::class);

    $closure->close();
  }

  /**
   * A directory given by mistake in the configuration: it does not close the site, and nothing removes its files.
   */
  public function testADirectoryInsteadOfTheFile(): void
  {
    new Filesystem()->dumpFile($this->file().'/kept.txt', 'kept');
    $closure = new SiteClosure($this->file());

    self::assertFalse($closure->isClosed());
    $closure->open();
    self::assertStringEqualsFile($this->file().'/kept.txt', 'kept');

    $this->expectException(IOException::class);
    try
    {
      $closure->close();
    }
    finally
    {
      self::assertStringEqualsFile($this->file().'/kept.txt', 'kept');
    }
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function filesNotAbsolute(): iterable
  {
    yield 'empty' => [''];
    yield 'relative' => ['var/closed.json'];
    yield 'relative with a dot' => ['./closed.json'];
  }

  /**
   * The value of an environment variable is only known here: an error, not a site that looks open.
   */
  #[DataProvider('filesNotAbsolute')]
  public function testAFileThatIsNotAbsoluteIsRefused(string $file): void
  {
    $closure = new SiteClosure($file);

    foreach ([$closure->isClosed(...), $closure->close(...), $closure->open(...), $closure->getRetryAfter(...), $closure->getFile(...)] as $method)
    {
      try
      {
        $method();
        self::fail('The file must be refused.');
      }
      catch (\InvalidArgumentException $e)
      {
        self::assertStringContainsString('must be an absolute path', $e->getMessage());
      }
    }
  }

  /**
   * @return iterable<string, array{string}>
   */
  public static function links(): iterable
  {
    yield 'relative target' => ['shared/target.json'];
    yield 'absolute target' => ['%directory%/shared/target.json'];
    yield 'link to a link' => ['second.json'];
  }

  /**
   * The target does not exist when the site is open.
   */
  #[DataProvider('links')]
  public function testTheTargetOfALinkIsWrittenAndRemoved(string $target): void
  {
    $shared = $this->directory.'/shared/target.json';
    new Filesystem()->mkdir($this->directory.'/shared');
    symlink('shared/target.json', $this->directory.'/second.json');
    symlink(str_replace('%directory%', $this->directory, $target), $this->file());
    $closure = new SiteClosure($this->file());
    self::assertFalse($closure->isClosed());

    foreach ([1, 2] as $time)
    {
      $closure->close(600);
      self::assertTrue($closure->isClosed());
      self::assertFileExists($shared);
      self::assertTrue(is_link($this->file()), "The link stays when the site is closed, time {$time}.");

      $closure->open();
      self::assertFalse($closure->isClosed());
      self::assertFileDoesNotExist($shared);
      self::assertTrue(is_link($this->file()), "The link stays when the site is opened, time {$time}.");
    }
  }

  public function testALinkToADirectoryRemovesNothing(): void
  {
    new Filesystem()->dumpFile($this->directory.'/shared/kept.txt', 'kept');
    symlink('shared', $this->file());
    $closure = new SiteClosure($this->file());

    self::assertFalse($closure->isClosed());
    $closure->open();
    self::assertStringEqualsFile($this->directory.'/shared/kept.txt', 'kept');

    $this->expectException(IOException::class);
    try
    {
      $closure->close();
    }
    finally
    {
      self::assertStringEqualsFile($this->directory.'/shared/kept.txt', 'kept');
    }
  }

  public function testALinkToItselfIsRefused(): void
  {
    symlink('closed.json', $this->file());

    $this->expectException(IOException::class);
    $this->expectExceptionMessage('cannot be followed');

    new SiteClosure($this->file())->close();
  }

  private function file(): string
  {
    return $this->directory.'/closed.json';
  }
}
