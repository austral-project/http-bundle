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

namespace Austral\HttpBundle\Command;

use Austral\HttpBundle\Maintenance\SiteClosure;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Austral Close Command: austral:http:close.
 *
 * Closes the whole site, the admin included, before a restoration or a migration of the database. It does not read the
 * database. On a closed site, it replaces the duration.
 *
 *   php bin/console austral:http:close
 *   php bin/console austral:http:close --retry-after=600
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class CloseCommand extends Command
{
  /**
   * Name of the command.
   */
  public const string NAME = 'austral:http:close';

  /**
   * CloseCommand constructor
   *
   * @param SiteClosure $siteClosure
   */
  public function __construct(
    private readonly SiteClosure $siteClosure,
  ) {
    parent::__construct(self::NAME);
  }

  /**
   * {@inheritDoc}
   */
  protected function configure(): void
  {
    $this->setDescription('Closes the whole site, the admin included (503)')
      ->addOption('retry-after', null, InputOption::VALUE_REQUIRED, 'Seconds before the site opens again (default: austral_http.maintenance.retry_after)')
      ->setHelp(<<<'HELP'
        The <info>%command.name%</info> command closes the whole site, the admin included, while the database is restored or migrated:

          <info>php %command.full_name%</info>

        With <comment>--retry-after</comment>, the visitors are told when the site is back:

          <info>php %command.full_name% --retry-after=600</info>

        The site stays closed until <info>austral:http:open</info>, even when the duration is over.
        HELP);
  }

  /**
   * {@inheritDoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);

    $option = $input->getOption('retry-after');
    if (null !== $option && (!\is_string($option) || 1 !== preg_match('/^[1-9]\d{0,6}$/D', $option)))
    {
      $io->error('--retry-after must be a number of seconds, from 1 to 9999999.');

      return self::INVALID;
    }
    try
    {
      $alreadyClosed = $this->siteClosure->isClosed();
      $this->siteClosure->close(null === $option ? null : (int) $option);
    }
    catch (\Exception $e)
    {
      $io->error(\sprintf('The site cannot be closed: %s', $e->getMessage()));

      return self::FAILURE;
    }
    if (!$this->siteClosure->isClosed())
    {
      $io->error(['The site is not closed: its file is written but not found.', "File: {$this->siteClosure->getFile()}"]);

      return self::FAILURE;
    }
    $io->success([
      $alreadyClosed ? 'The site was already closed, its duration is updated.' : 'The site is closed.',
      "File: {$this->siteClosure->getFile()}",
    ]);

    return self::SUCCESS;
  }
}
