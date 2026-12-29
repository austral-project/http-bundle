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

use Psr\Clock\ClockInterface;

/**
 * Clock set by the tests.
 */
final class TestClock implements ClockInterface
{
  /**
   * TestClock constructor
   *
   * @param int $timestamp
   */
  public function __construct(
    public int $timestamp = 1_800_000_000,
  ) {
  }

  /**
   * {@inheritDoc}
   */
  public function now(): \DateTimeImmutable
  {
    return new \DateTimeImmutable('@'.$this->timestamp);
  }
}
