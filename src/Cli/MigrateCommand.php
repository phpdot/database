<?php

declare(strict_types=1);

/**
 * Runs the pending database migrations, lists their state, or prints the SQL they would run.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Cli;

use PHPdot\Console\Command;
use PHPdot\Database\Migration\Migrator;
use PHPdot\Path\Contract\PathRegistryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'database:migrate', description: 'Run pending database migrations, oldest filename first.')]
final class MigrateCommand extends Command
{
    public function __construct(
        private readonly Migrator $migrator,
        private readonly PathRegistryInterface $path,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('pretend', null, InputOption::VALUE_NONE, 'Print the SQL each pending migration would run, changing nothing.');
        $this->addOption('status', null, InputOption::VALUE_NONE, 'List every migration with its state instead of running anything.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $directory = $this->path->get('database') . '/migrations';

        if ($input->getOption('status') === true) {
            foreach ($this->migrator->status($directory) as $row) {
                $output->writeln(sprintf(
                    '%s  %s%s',
                    $row['status'] === 'ran' ? '✔' : '…',
                    $row['migration'],
                    $row['batch'] === null ? '' : sprintf(' (batch %d)', $row['batch']),
                ));
            }

            return self::SUCCESS;
        }

        if ($input->getOption('pretend') === true) {
            foreach ($this->migrator->pretend($directory) as $dry) {
                $output->writeln('<comment>' . $dry['migration'] . '</comment>');

                foreach ($dry['queries'] as $query) {
                    $output->writeln('  ' . $query);
                }
            }

            return self::SUCCESS;
        }

        $ran = $this->migrator->run($directory);

        if ($ran === []) {
            $output->writeln('Nothing to migrate.');
        }

        foreach ($ran as $migration) {
            $output->writeln('<info>MIGRATED</info> ' . $migration);
        }

        return self::SUCCESS;
    }
}
