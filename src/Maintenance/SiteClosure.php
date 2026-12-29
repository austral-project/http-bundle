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

namespace Austral\HttpBundle\Maintenance;

use Psr\Clock\ClockInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * Austral Site Closure.
 *
 * Closes the whole site, the admin included, while the database is restored or migrated: neither the closure nor its
 * answer (MaintenanceListener::onRequestClosed()) reads the database. The site is closed as long as the file of
 * austral_http.maintenance.closed_file exists, whatever it contains: a file that cannot be read keeps the site closed.
 * The file is read at every call, a long-running process (FrankenPHP...) sees the site close and open. When it is a
 * symbolic link, its target is written and removed, the link stays.
 *
 *   php bin/console austral:http:close --retry-after=600
 *   php bin/console austral:http:open
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class SiteClosure
{
  /**
   * Seconds of getRetryAfter() once the duration given to close() is over and the site still closed.
   */
  public const int OVERDUE_RETRY_AFTER = 60;

  /**
   * Symbolic links followed from the file, as Linux does.
   */
  private const int MAX_LINKS = 40;

  /**
   * SiteClosure constructor
   *
   * @param string              $file       austral_http.maintenance.closed_file: an absolute path
   * @param int                 $retryAfter austral_http.maintenance.retry_after: seconds, for a closure without duration
   * @param ClockInterface|null $clock      The current date, the system clock when null
   */
  public function __construct(
    private readonly string $file,
    private readonly int $retryAfter = 3600,
    private readonly ?ClockInterface $clock = null,
  ) {
  }

  /**
   * close
   * Closes the site; on a closed site, replaces the duration. An IOException of Filesystem goes through when the file
   * cannot be written.
   *
   * @param int|null $retryAfter Seconds before the site opens again, null when not known
   *
   * @return void
   *
   * @throws \InvalidArgumentException When the duration is not positive
   */
  public function close(?int $retryAfter = null): void
  {
    if (null !== $retryAfter && $retryAfter < 1)
    {
      throw new \InvalidArgumentException(\sprintf('The duration of the closure must be a positive number of seconds, got %d.', $retryAfter));
    }
    $now = $this->now();
    new Filesystem()->dumpFile($this->target(), json_encode([
      'closedAt' => $now,
      'openAt' => null === $retryAfter ? null : $now + $retryAfter,
    ], \JSON_THROW_ON_ERROR));
  }

  /**
   * open
   * Opens the site, nothing when it is not closed. An IOException of Filesystem goes through when the file cannot be
   * removed.
   *
   * @return void
   */
  public function open(): void
  {
    // Only a file: Filesystem::remove() empties a directory given by mistake in the configuration
    if ($this->isClosed())
    {
      new Filesystem()->remove($this->target());
    }
  }

  /**
   * isClosed
   *
   * @return bool True when the whole site is closed
   */
  public function isClosed(): bool
  {
    $file = $this->getFile();
    clearstatcache(true, $file);

    return is_file($file);
  }

  /**
   * getRetryAfter
   *
   * @return int Seconds left when a duration was given to close(), else austral_http.maintenance.retry_after
   */
  public function getRetryAfter(): int
  {
    $content = @file_get_contents($this->getFile());
    $closure = false === $content ? null : json_decode($content, true);
    $openAt = \is_array($closure) ? ($closure['openAt'] ?? null) : null;
    if (!\is_int($openAt))
    {
      return $this->retryAfter;
    }
    $left = $openAt - $this->now();

    return $left > 0 ? $left : self::OVERDUE_RETRY_AFTER;
  }

  /**
   * getFile
   *
   * @return string The file that closes the site
   *
   * @throws \InvalidArgumentException When the file is not an absolute path: the commands and the site would not see the same file
   */
  public function getFile(): string
  {
    if (!Path::isAbsolute($this->file))
    {
      throw new \InvalidArgumentException(\sprintf('austral_http.maintenance.closed_file must be an absolute path, got "%s".', $this->file));
    }

    return $this->file;
  }

  /**
   * target
   *
   * @return string The file, or the target of its symbolic links, which can be missing
   *
   * @throws IOException When the symbolic links do not end
   */
  private function target(): string
  {
    $file = $this->getFile();
    clearstatcache(true, $file);
    for ($links = 0; is_link($file); ++$links)
    {
      $target = readlink($file);
      if (false === $target || $links >= self::MAX_LINKS)
      {
        throw new IOException(\sprintf('The symbolic link "%s" cannot be followed.', $this->file), path: $this->file);
      }
      $file = Path::isAbsolute($target) ? $target : \dirname($file).'/'.$target;
    }

    return $file;
  }

  /**
   * now
   *
   * @return int Timestamp of the current date
   */
  private function now(): int
  {
    return ($this->clock?->now() ?? new \DateTimeImmutable())->getTimestamp();
  }
}
