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
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Austral Open Command: austral:http:open.
 *
 * Opens the site closed by austral:http:close. It does not read the database.
 *
 *   php bin/console austral:http:open
 *
 * @author Matthieu Beurel <matthieu@austral.dev>
 */
final class OpenCommand extends Command
{
  /**
   * Name of the command.
   */
  public const string NAME = 'austral:http:open';

  /**
   * OpenCommand constructor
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
    $this->setDescription('Opens the site closed by austral:http:close')
      ->setHelp(<<<'HELP'
        The <info>%command.name%</info> command opens the site closed by <info>austral:http:close</info>:

          <info>php %command.full_name%</info>
        HELP);
  }

  /**
   * {@inheritDoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $io = new SymfonyStyle($input, $output);

    try
    {
      if (!$this->siteClosure->isClosed())
      {
        $io->note(['The site was not closed.', "File: {$this->siteClosure->getFile()}"]);

        return self::SUCCESS;
      }
      $this->siteClosure->open();
    }
    catch (\Exception $e)
    {
      $io->error(\sprintf('The site cannot be opened: %s', $e->getMessage()));

      return self::FAILURE;
    }
    $io->success(['The site is open.', "File: {$this->siteClosure->getFile()}"]);

    return self::SUCCESS;
  }
}
