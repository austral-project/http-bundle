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

namespace Austral\HttpBundle\Tests\Fixtures;

/**
 * Stream wrapper that accepts every writing and keeps nothing.
 */
final class TestLostFileStream
{
  /**
   * Set by PHP.
   *
   * @var resource|null
   */
  public $context;

  /**
   * stream_open
   *
   * @return bool
   */
  public function stream_open(): bool
  {
    return true;
  }

  /**
   * stream_write
   *
   * @param string $data
   *
   * @return int
   */
  public function stream_write(string $data): int
  {
    return \strlen($data);
  }

  /**
   * stream_metadata
   *
   * @return bool
   */
  public function stream_metadata(): bool
  {
    return true;
  }

  /**
   * mkdir
   *
   * @return bool
   */
  public function mkdir(): bool
  {
    return true;
  }

  /**
   * rename
   *
   * @return bool
   */
  public function rename(): bool
  {
    return true;
  }

  /**
   * url_stat
   *
   * @return false
   */
  public function url_stat(): false
  {
    return false;
  }
}
