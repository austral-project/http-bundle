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

use Psr\Log\AbstractLogger;

/**
 * Logger that keeps the records, read by the tests.
 */
final class TestLogger extends AbstractLogger
{
  /**
   * @var list<array{level: mixed, message: string, context: array<mixed>}>
   */
  public array $records = [];

  /**
   * log
   *
   * @param mixed              $level
   * @param string|\Stringable $message
   * @param array<mixed>       $context
   *
   * @return void
   */
  public function log($level, string|\Stringable $message, array $context = []): void
  {
    $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
  }
}
