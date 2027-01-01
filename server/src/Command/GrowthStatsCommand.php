<?php

namespace App\Command;

use App\Stats\GrowthStats;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Раз в минуту по cron с --record пишет онлайн лаунчера, без опций печатает отчёт. */
#[AsCommand(name: 'app:stats:growth', description: 'Первые запуски DayZ, D7 и поминутный онлайн лаунчера')]
final class GrowthStatsCommand extends Command
{
    public function __construct(private readonly GrowthStats $stats)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('record', null, InputOption::VALUE_NONE, 'Записать онлайн за устоявшуюся минуту');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(json_encode(
            $input->getOption('record') ? $this->stats->recordMinute() : $this->stats->report(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));

        return Command::SUCCESS;
    }
}
